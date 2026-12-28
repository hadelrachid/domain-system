<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface;
use DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface;
use DomainSystem\Plugins\domain_drop\Contracts\DropshipOrderRepositoryInterface;
use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use DomainSystem\Plugins\domain_drop\Services\SupplierHealthSentinelService;
use PHPUnit\Framework\TestCase;

final class SupplierHealthPurgeOfflineTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(SupplierHealthSentinelService::class) || !class_exists(DropshipProductDto::class)) {
            $this->markTestSkipped('Plugin domain_drop não está instalado no ambiente core-isolated.');
        }
    }

    public function testPurgeOfflinePausedDeletesOnlySentinelFlaggedWithoutOrdersAndNotOwnInventory(): void
    {
        $offlineNoOrders = new DropshipProductDto(
            id: 101,
            aliexpressId: '100500111111111',
            slug: 'offline-sem-pedido',
            title: 'Offline Sem Pedido',
            costPriceUsd: 10.0,
            salePriceBrl: 99.90,
            mainImageUrl: 'https://ae01.alicdn.com/a.jpg',
            status: 'paused',
            attributes: ['supplier_health_status' => SupplierHealthSentinelService::HEALTH_OFFLINE]
        );
        $outOfStockNoOrders = new DropshipProductDto(
            id: 102,
            aliexpressId: '100500222222222',
            slug: 'esgotado-sem-pedido',
            title: 'Esgotado Sem Pedido',
            costPriceUsd: 12.0,
            salePriceBrl: 119.90,
            mainImageUrl: 'https://ae01.alicdn.com/b.jpg',
            status: 'paused',
            attributes: ['supplier_health_status' => SupplierHealthSentinelService::HEALTH_OUT_OF_STOCK]
        );
        $offlineWithOrder = new DropshipProductDto(
            id: 103,
            aliexpressId: '100500333333333',
            slug: 'offline-com-pedido',
            title: 'Offline Com Pedido',
            costPriceUsd: 15.0,
            salePriceBrl: 149.90,
            mainImageUrl: 'https://ae01.alicdn.com/c.jpg',
            status: 'paused',
            attributes: ['supplier_health_status' => SupplierHealthSentinelService::HEALTH_OFFLINE]
        );
        $ownPaused = new DropshipProductDto(
            id: 104,
            aliexpressId: 'OWN_MEIAS_01',
            slug: 'estoque-proprio-pausado',
            title: 'Estoque Próprio Pausado',
            costPriceUsd: 5.0,
            salePriceBrl: 49.90,
            mainImageUrl: 'https://rachidd.com/meias.jpg',
            status: 'paused',
            attributes: ['supplier_health_status' => SupplierHealthSentinelService::HEALTH_OFFLINE]
        );
        $manualPaused = new DropshipProductDto(
            id: 105,
            aliexpressId: '100500555555555',
            slug: 'pausado-manualmente',
            title: 'Pausado Manualmente',
            costPriceUsd: 8.0,
            salePriceBrl: 79.90,
            mainImageUrl: 'https://ae01.alicdn.com/e.jpg',
            status: 'paused',
            attributes: []
        );

        $deletedIds = [];
        $catalogRepo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $catalogRepo->method('list')->willReturn([
            $offlineNoOrders,
            $outOfStockNoOrders,
            $offlineWithOrder,
            $ownPaused,
            $manualPaused,
        ]);
        $catalogRepo->method('delete')->willReturnCallback(static function (int $id) use (&$deletedIds): bool {
            $deletedIds[] = $id;
            return true;
        });

        $orderRepo = $this->createMock(DropshipOrderRepositoryInterface::class);
        $orderRepo->method('list')->willReturn([
            ['order_ref' => 'ORD_1', 'aliexpress_product_id' => '100500333333333'],
        ]);

        $apiClient = $this->createMock(AliExpressApiClientInterface::class);
        $sentinel = new SupplierHealthSentinelService($catalogRepo, $apiClient);

        $res = $sentinel->purgeOfflinePaused($orderRepo);

        $this->assertSame([101, 102], $deletedIds);
        $this->assertSame(2, $res['deleted']);
        $this->assertSame(1, $res['preserved_orders']);
        $this->assertSame(1, $res['preserved_own']);
        $this->assertSame(1, $res['preserved_manual']);
    }
}
