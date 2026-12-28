<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Core\Contracts\EventDispatcherInterface;
use DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface;
use DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface;
use DomainSystem\Plugins\domain_drop\Contracts\ShipmentRepositoryInterface;
use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use DomainSystem\Plugins\domain_drop\Services\Assembly\ProductAssemblyContext;
use DomainSystem\Plugins\domain_drop\Services\Assembly\Stations\ProductDetailExtractionStation;
use DomainSystem\Plugins\domain_drop\Services\DropshipTrackingService;
use DomainSystem\Plugins\domain_drop\Services\SupplierHealthSentinelService;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DomainDropDeepAuditFixesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (
            !class_exists(SupplierHealthSentinelService::class)
            || !class_exists(ProductDetailExtractionStation::class)
            || !class_exists(DropshipTrackingService::class)
        ) {
            $this->markTestSkipped('Plugin domain_drop não está instalado no ambiente core-isolated.');
        }
    }

    public function testSentinelPurgeReadsRealSupplierHealthAttributeKey(): void
    {
        $pausedBySentinel = new DropshipProductDto(
            id: 501,
            aliexpressId: '100500777888999',
            slug: 'produto-offline-sentinela',
            title: 'Produto Offline Sentinela',
            costPriceUsd: 10.0,
            salePriceBrl: 89.90,
            mainImageUrl: 'https://ae01.alicdn.com/a.jpg',
            status: 'paused',
            attributes: ['supplier_health' => SupplierHealthSentinelService::HEALTH_OFFLINE]
        );

        $deleted = [];
        $repo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $repo->method('list')->willReturn([$pausedBySentinel]);
        $repo->method('delete')->willReturnCallback(static function (int $id) use (&$deleted): bool {
            $deleted[] = $id;
            return true;
        });

        $api = $this->createMock(AliExpressApiClientInterface::class);
        $sentinel = new SupplierHealthSentinelService($repo, $api);
        $res = $sentinel->purgeOfflinePaused();

        $this->assertSame([501], $deleted);
        $this->assertSame(1, $res['deleted']);
    }

    public function testSentinelTreatsItemIdNotFoundAndCountryProhibitedAsFactualOffline(): void
    {
        $prod = new DropshipProductDto(
            id: 502,
            aliexpressId: '100500777888998',
            slug: 'produto-bloqueado-br',
            title: 'Produto Bloqueado BR',
            costPriceUsd: 10.0,
            salePriceBrl: 89.90,
            mainImageUrl: 'https://ae01.alicdn.com/b.jpg',
            status: 'published',
            attributes: []
        );

        $savedStatus = null;
        $repo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $repo->method('save')->willReturnCallback(static function (DropshipProductDto $dto) use (&$savedStatus): int {
            $savedStatus = $dto->status;
            return (int)$dto->id;
        });

        $api = $this->createMock(AliExpressApiClientInterface::class);
        $api->method('getProductDetails')->willThrowException(new RuntimeException('Item is not allowed to this country (ITEM_ID_NOT_FOUND)'));

        $sentinel = new SupplierHealthSentinelService($repo, $api);
        $res = $sentinel->checkProduct($prod);

        $this->assertSame('paused_offline', $res['action']);
        $this->assertSame('paused', $savedStatus);
    }

    public function testProductDetailStationAbortsOnThrownFactualOfflineExceptionEvenWithPriceAndImage(): void
    {
        $api = $this->createMock(AliExpressApiClientInterface::class);
        $api->method('getProductDetails')->willThrowException(new RuntimeException('ITEM_ID_NOT_FOUND'));

        $station = new ProductDetailExtractionStation($api);
        $ctx = new ProductAssemblyContext([
            'id'         => '100500777888997',
            'price'      => 79.90,
            'main_image' => 'https://ae01.alicdn.com/c.jpg',
        ]);

        $out = $station->process($ctx);
        $this->assertTrue($out->isAborted());
        $this->assertStringContainsString('ITEM_ID_NOT_FOUND', (string)$out->getAbortReason());
    }

    public function testAttachTrackingCodeDispatchesEventWhenShipmentDidNotExistPreviously(): void
    {
        $store = [];
        $shipmentRepo = $this->createMock(ShipmentRepositoryInterface::class);
        $shipmentRepo->method('findByOrderRef')->willReturnCallback(static function (string $ref) use (&$store): ?array {
            return $store[$ref] ?? null;
        });
        $shipmentRepo->method('upsertShipment')->willReturnCallback(static function (array $payload) use (&$store): int {
            $store[$payload['order_ref']] = $payload;
            return 1;
        });
        $shipmentRepo->method('updateTrackingState')->willReturnCallback(static function (string $ref, array $update) use (&$store): bool {
            $store[$ref] = array_merge($store[$ref] ?? [], $update);
            return true;
        });

        $dispatched = [];
        $events = $this->createMock(EventDispatcherInterface::class);
        $events->method('dispatch')->willReturnCallback(static function (string $event, $payload = null) use (&$dispatched): void {
            $dispatched[] = ['event' => $event, 'payload' => $payload];
        });

        $svc = new DropshipTrackingService($shipmentRepo, [], $events);
        $svc->attachTrackingCode('ORD_NEW_TRACK_01', 'NN502357195BR', 'CORREIOS', '8216808987679708');

        $this->assertCount(1, $dispatched);
        $this->assertSame('domain_drop.tracking.updated', $dispatched[0]['event']);
        $this->assertSame('NN502357195BR', $dispatched[0]['payload']['tracking_code']);
        $this->assertSame('', $dispatched[0]['payload']['previous_tracking_code']);
    }
}
