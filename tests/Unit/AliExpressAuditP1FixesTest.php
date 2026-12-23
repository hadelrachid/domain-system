<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface;
use DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface;
use DomainSystem\Plugins\domain_drop\Contracts\DropshipOrderRepositoryInterface;
use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use DomainSystem\Plugins\domain_drop\Services\AbstractTrackingContainer;
use DomainSystem\Plugins\domain_drop\Services\AliExpressOrderDispatchService;
use DomainSystem\Plugins\domain_drop\Services\LiveStockGuardService;
use DomainSystem\Plugins\domain_drop\Services\OAuth\ConfigOAuthTokenRepository;
use DomainSystem\Plugins\domain_drop\Services\SupplierDispatchQueueService;
use DomainSystem\Plugins\domain_drop\Services\Tracking\AliExpressTrackingProvider;
use PHPUnit\Framework\TestCase;

final class AliExpressAuditP1FixesTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(AliExpressOrderDispatchService::class)) {
            $this->markTestSkipped('Plugin domain_drop não está instalado no ambiente core-isolated.');
        }

        $this->tmpDir = sys_get_temp_dir() . '/ds_ae_p1_' . bin2hex(random_bytes(5));
        @mkdir($this->tmpDir, 0775, true);
    }

    protected function tearDown(): void
    {
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            foreach (glob($this->tmpDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->tmpDir);
        }
        parent::tearDown();
    }

    public function testBrazilPhoneWithDdd55IsPreservedAndDdi55IsStripped(): void
    {
        $svc = new AliExpressOrderDispatchService(
            $this->createMock(AliExpressApiClientInterface::class),
            $this->createMock(DropshipOrderRepositoryInterface::class)
        );

        // Celular do RS (DDD 55) sem DDI: 11 dígitos -> NÃO pode arrancar o 55!
        $addrRs = $svc->buildLogisticsAddress(
            ['customer_name' => 'Joao Silva', 'customer_document' => '12345678901'],
            ['street' => 'Rua A', 'number' => '10', 'city' => 'Santa Maria', 'state' => 'RS', 'zip' => '97010000', 'phone' => '(55) 99999-8888', 'country' => 'BR']
        );
        $this->assertSame('55999998888', $addrRs['mobile_no']);

        // Celular com DDI 55 + DDD 12: 13 dígitos -> deve arrancar o DDI 55!
        $addrSp = $svc->buildLogisticsAddress(
            ['customer_name' => 'Joao Silva', 'customer_document' => '12345678901'],
            ['street' => 'Rua A', 'number' => '10', 'city' => 'Sao Paulo', 'state' => 'SP', 'zip' => '01001000', 'phone' => '+55 (12) 99642-1820', 'country' => 'BR']
        );
        $this->assertSame('12996421820', $addrSp['mobile_no']);
    }

    public function testTrackingProviderDoesNotMarkUndeliveredAsDelivered(): void
    {
        $api = $this->createMock(AliExpressApiClientInterface::class);
        $api->method('queryTrackingInfo')->willReturn([
            'details' => [
                ['event_desc' => 'Package undelivered - recipient absent', 'event_date' => '2026-12-23 10:00:00'],
            ],
        ]);

        $provider = new AliExpressTrackingProvider($api);
        $res = $provider->fetchTracking([
            'tracking_code'     => 'NM123456789BR',
            'provider_order_id' => '8216808987679708',
        ]);

        $this->assertIsArray($res);
        $this->assertSame(AbstractTrackingContainer::STATUS_EXCEPTION, $res['status']);
    }

    public function testConfigOAuthTokenRepositoryReportsExpiredTokenAsExpired(): void
    {
        $cfgDir = $this->tmpDir . '/config/plugins';
        @mkdir($cfgDir, 0775, true);
        $cfgFile = $cfgDir . '/domain_drop.json';
        file_put_contents($cfgFile, json_encode([
            'access_token'            => 'tok_expired_123',
            'refresh_token'           => 'ref_123',
            'access_token_expires_at' => time() - 3600,
        ]));

        $repo = new ConfigOAuthTokenRepository($this->tmpDir);
        $token = $repo->load();

        $this->assertNotNull($token);
        $this->assertTrue($token->isExpired(), 'Token com access_token_expires_at no passado deve reportar isExpired() === true.');
    }

    public function testLiveStockGuardSupportsBooleanSkuStockAndFailsClosedOnInvalidEnvelope(): void
    {
        $product = new DropshipProductDto(
            aliexpressId: '1005008468927760',
            title: 'Microfone USB',
            slug: 'microfone-usb',
            costPriceUsd: 5.0,
            salePriceBrl: 47.61,
            mainImageUrl: 'https://example.com/mic.jpg',
            status: 'published',
            id: 1344
        );

        $catalogRepo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $catalogRepo->method('findById')->with(1344)->willReturn($product);

        // 1. sku_stock booleano true não pode ser tratado como estoque 0
        $apiBoolStock = $this->createMock(AliExpressApiClientInterface::class);
        $apiBoolStock->method('getProductDetails')->willReturn([
            'aliexpress_ds_product_get_response' => [
                'rsp_code' => '200',
                'result'   => [
                    'ae_item_base_info_dto' => ['product_status_type' => 'onSelling'],
                    'ae_item_sku_info_dtos' => [
                        ['sku_id' => 'SKU_1', 'sku_stock' => true],
                    ],
                ],
            ],
        ]);
        $guardOk = new LiveStockGuardService($catalogRepo, $apiBoolStock, 180, $this->tmpDir . '/cache1');
        $resOk = $guardOk->checkAvailability(1344, 'SKU_1', 1);
        $this->assertTrue($resOk['available']);

        // 2. Envelope inválido sem result (raw_response HTTP 200) deve falhar fechado (available=false, transient_error=true)
        $apiInvalid = $this->createMock(AliExpressApiClientInterface::class);
        $apiInvalid->method('getProductDetails')->willReturn([
            'raw_response' => '<html>Gateway Error</html>',
            'http_code'    => 200,
        ]);
        $guardFailClosed = new LiveStockGuardService($catalogRepo, $apiInvalid, 180, $this->tmpDir . '/cache2');
        $resFail = $guardFailClosed->checkAvailability(1344, 'SKU_1', 1);
        $this->assertFalse($resFail['available']);
        $this->assertTrue($resFail['transient_error']);
    }

    public function testDispatchQueueRecordsTerminalCooldownAfterStockConflict(): void
    {
        $queue = new SupplierDispatchQueueService($this->tmpDir . '/dispatch_queue.json');
        $queue->enqueue('ORD_STOCK_CONFLICT_1', true);

        $dispatcher = new class implements \DomainSystem\Plugins\domain_drop\Contracts\AliExpressOrderDispatchServiceInterface {
            public function dispatchOrder(string $orderRef, bool $tryToPay = true, string $payCurrency = 'BRL'): array
            {
                return [
                    'success'         => false,
                    'supplier_status' => 'stock_conflict',
                    'message'         => 'OUT_OF_STOCK',
                ];
            }
        };

        $stats = $queue->processPending($dispatcher, 5);
        $this->assertSame(1, $stats['failed']);
        $this->assertSame(0, $stats['deferred']);
        $this->assertTrue($queue->isInTerminalCooldown('ORD_STOCK_CONFLICT_1'));
    }
}
