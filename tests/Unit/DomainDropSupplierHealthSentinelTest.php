<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_drop\Cards\TechProductCard;
use DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface;
use DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface;
use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use DomainSystem\Plugins\domain_drop\Services\SupplierHealthSentinelService;
use PHPUnit\Framework\TestCase;

final class DomainDropSupplierHealthSentinelTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(SupplierHealthSentinelService::class)) {
            $this->markTestSkipped('Plugin domain_drop não está presente no ambiente core-isolated.');
        }
    }

    public function testTransientNetworkTimeoutNeverPausesPublishedProduct(): void
    {
        $saved = null;
        $repo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $repo->method('save')->willReturnCallback(static function (DropshipProductDto $p) use (&$saved): int {
            $saved = $p;
            return (int)($p->id ?? 1);
        });

        $api = $this->createMock(AliExpressApiClientInterface::class);
        $api->method('getProductDetails')->willReturn([]);
        $api->method('getLastError')->willReturn('cURL error 28: Operation timed out');

        $product = new DropshipProductDto(
            aliexpressId: '100500111222',
            title: 'Fone Bluetooth',
            slug: 'fone-bluetooth',
            costPriceUsd: 10.0,
            salePriceBrl: 99.90,
            mainImageUrl: 'https://rachidd.com/img.webp',
            status: 'published',
            id: 10
        );

        $sentinel = new SupplierHealthSentinelService($repo, $api);
        $res = $sentinel->checkProduct($product);

        $this->assertSame('transient_error', $res['action']);
        $this->assertSame('published', $res['status']);
        $this->assertNotNull($saved);
        $this->assertSame('published', $saved->status, 'Timeout de rede nunca pode pausar produto publicado.');
        $this->assertSame(1, $saved->attributes['supplier_health_consecutive_failures']);
        $this->assertNotSame('offline', $saved->attributes['supplier_health'] ?? '');
    }

    public function testFactualOfflineProductIsAutoPausedAndMarkedOfflineWithRedCardBorder(): void
    {
        $saved = null;
        $repo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $repo->method('save')->willReturnCallback(static function (DropshipProductDto $p) use (&$saved): int {
            $saved = $p;
            return (int)($p->id ?? 1);
        });

        $api = $this->createMock(AliExpressApiClientInterface::class);
        $api->method('getProductDetails')->willReturn([
            'ae_item_base_info_dto' => ['product_status_type' => 'offline'],
        ]);

        $product = new DropshipProductDto(
            aliexpressId: '100500333444',
            title: 'Suporte de Tela',
            slug: 'suporte-de-tela',
            costPriceUsd: 12.0,
            salePriceBrl: 119.90,
            mainImageUrl: 'https://rachidd.com/img.webp',
            status: 'published',
            id: 22
        );

        $sentinel = new SupplierHealthSentinelService($repo, $api);
        $res = $sentinel->checkProduct($product);

        $this->assertSame('paused_offline', $res['action']);
        $this->assertSame('paused', $res['status']);
        $this->assertSame('offline', $res['health']);
        $this->assertNotNull($saved);
        $this->assertSame('paused', $saved->status);
        $this->assertSame('offline', $saved->attributes['supplier_health']);
        $this->assertTrue((bool)$saved->attributes['supplier_auto_paused']);

        // Verifica renderização do destaque vermelho no card administrativo
        $cardHtml = (new TechProductCard($saved, ['baseUrl' => '', 'rate' => 5.5]))->render();
        $this->assertStringContainsString('supplier-health-alert', $cardHtml);
        $this->assertStringContainsString('#ef4444', $cardHtml);
        $this->assertStringContainsString('Fornecedor Offline — Pronto para Excluir', $cardHtml);
        $this->assertStringContainsString('recheckSupplierHealth(22', $cardHtml);
    }

    public function testZeroStockAcrossAllVariantsAutoPausesAndMarksOutOfStock(): void
    {
        $saved = null;
        $repo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $repo->method('save')->willReturnCallback(static function (DropshipProductDto $p) use (&$saved): int {
            $saved = $p;
            return (int)($p->id ?? 1);
        });

        $api = $this->createMock(AliExpressApiClientInterface::class);
        $api->method('getProductDetails')->willReturn([
            'ae_item_base_info_dto' => ['product_status_type' => 'onSelling'],
            'ae_item_sku_info_dtos' => [
                'ae_item_sku_info_d_t_o' => [
                    ['sku_id' => 'SKU1', 'sku_available_stock' => 0],
                    ['sku_id' => 'SKU2', 'sku_available_stock' => 0],
                ],
            ],
        ]);

        $product = new DropshipProductDto(
            aliexpressId: '100500555666',
            title: 'Relógio Smart',
            slug: 'relogio-smart',
            costPriceUsd: 15.0,
            salePriceBrl: 149.90,
            mainImageUrl: 'https://rachidd.com/img.webp',
            status: 'published',
            id: 33
        );

        $sentinel = new SupplierHealthSentinelService($repo, $api);
        $res = $sentinel->checkProduct($product);

        $this->assertSame('paused_out_of_stock', $res['action']);
        $this->assertSame('paused', $res['status']);
        $this->assertSame('out_of_stock', $res['health']);
        $this->assertNotNull($saved);
        $this->assertSame('paused', $saved->status);
        $this->assertSame('out_of_stock', $saved->attributes['supplier_health']);
    }

    public function testOwnInventoryProductsAreNeverTouchedByExternalSentinel(): void
    {
        $repo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $repo->expects($this->never())->method('save');

        $api = $this->createMock(AliExpressApiClientInterface::class);
        $api->expects($this->never())->method('getProductDetails');

        $ownProduct = new DropshipProductDto(
            aliexpressId: 'OWN_9991',
            title: 'Camiseta Estoque Próprio',
            slug: 'camiseta-estoque-proprio',
            costPriceUsd: 0.0,
            salePriceBrl: 79.90,
            mainImageUrl: 'https://rachidd.com/img.webp',
            attributes: ['fulfillment_mode' => 'own_inventory', 'stock_quantity' => 5],
            status: 'published',
            id: 44
        );

        $sentinel = new SupplierHealthSentinelService($repo, $api);
        $res = $sentinel->checkProduct($ownProduct);

        $this->assertSame('skipped_own', $res['action']);
        $this->assertSame('published', $res['status']);
    }

    public function testRecheckWithAutoReactivateRestoresHealthyPausedProduct(): void
    {
        $saved = null;
        $repo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $repo->method('save')->willReturnCallback(static function (DropshipProductDto $p) use (&$saved): int {
            $saved = $p;
            return (int)($p->id ?? 1);
        });

        $api = $this->createMock(AliExpressApiClientInterface::class);
        $api->method('getProductDetails')->willReturn([
            'ae_item_base_info_dto' => ['product_status_type' => 'onSelling'],
            'ae_item_sku_info_dtos' => [
                'ae_item_sku_info_d_t_o' => [
                    ['sku_id' => 'SKU1', 'sku_available_stock' => 18],
                ],
            ],
        ]);

        $pausedProduct = new DropshipProductDto(
            aliexpressId: '100500777888',
            title: 'Mini PC Recuperado',
            slug: 'mini-pc-recuperado',
            costPriceUsd: 100.0,
            salePriceBrl: 999.00,
            mainImageUrl: 'https://rachidd.com/img.webp',
            attributes: ['supplier_health' => 'out_of_stock', 'supplier_auto_paused' => true],
            status: 'paused',
            id: 55
        );

        $sentinel = new SupplierHealthSentinelService($repo, $api);
        $res = $sentinel->checkProduct($pausedProduct, true);

        $this->assertSame('ok', $res['action']);
        $this->assertSame('published', $res['status']);
        $this->assertSame(18, $res['total_stock']);
        $this->assertNotNull($saved);
        $this->assertSame('published', $saved->status);
        $this->assertSame('ok', $saved->attributes['supplier_health']);
        $this->assertFalse((bool)$saved->attributes['supplier_auto_paused']);
    }

    public function testManuallyPausedProductIsNeverAutoReactivatedOnRecheck(): void
    {
        $saved = null;
        $repo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $repo->method('save')->willReturnCallback(static function (DropshipProductDto $p) use (&$saved): int {
            $saved = $p;
            return (int)($p->id ?? 1);
        });

        $api = $this->createMock(AliExpressApiClientInterface::class);
        $api->method('getProductDetails')->willReturn([
            'ae_item_base_info_dto' => ['product_status_type' => 'onSelling'],
            'ae_item_sku_info_dtos' => [
                'ae_item_sku_info_d_t_o' => [
                    ['sku_id' => 'SKU1', 'sku_available_stock' => 10],
                ],
            ],
        ]);

        $manuallyPaused = new DropshipProductDto(
            aliexpressId: '100500888999',
            title: 'Produto Pausado Manualmente',
            slug: 'produto-pausado-manualmente',
            costPriceUsd: 20.0,
            salePriceBrl: 199.00,
            mainImageUrl: 'https://rachidd.com/img.webp',
            attributes: ['supplier_auto_paused' => false],
            status: 'paused',
            id: 66
        );

        $sentinel = new SupplierHealthSentinelService($repo, $api);
        $res = $sentinel->checkProduct($manuallyPaused, true);

        $this->assertSame('ok', $res['action']);
        $this->assertSame('paused', $res['status'], 'Produto pausado manualmente nunca deve ser republicado sem ação explícita.');
        $this->assertNotNull($saved);
        $this->assertSame('paused', $saved->status);
    }

    public function testApiExceptionWithFactualItemNotFoundPausesWhileGatewayOfflineAndNumeric404DoNot(): void
    {
        $savedList = [];
        $repo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $repo->method('save')->willReturnCallback(static function (DropshipProductDto $p) use (&$savedList): int {
            $savedList[] = $p;
            return (int)($p->id ?? 1);
        });

        // 1. Exceção factual ITEM_NOT_FOUND -> deve pausar como offline
        $apiNotFound = $this->createMock(AliExpressApiClientInterface::class);
        $apiNotFound->method('getProductDetails')->willThrowException(new \RuntimeException('AliExpress API Error: ITEM_NOT_FOUND'));

        $p1 = new DropshipProductDto(
            aliexpressId: '100500111999',
            title: 'Item Removido',
            slug: 'item-removido',
            costPriceUsd: 10.0,
            salePriceBrl: 99.00,
            mainImageUrl: 'https://rachidd.com/img.webp',
            status: 'published',
            id: 77
        );
        $res1 = (new SupplierHealthSentinelService($repo, $apiNotFound))->checkProduct($p1);
        $this->assertSame('paused_offline', $res1['action']);
        $this->assertSame('paused', $res1['status']);

        // 2. Exceção transitória com "404" dentro de request_id e "gateway offline" -> NÃO pode pausar
        $apiTransient = $this->createMock(AliExpressApiClientInterface::class);
        $apiTransient->method('getProductDetails')->willThrowException(new \RuntimeException('gateway temporarily offline request_id=2101404891'));

        $p2 = new DropshipProductDto(
            aliexpressId: '100500404999',
            title: 'Item Saudável',
            slug: 'item-saudavel',
            costPriceUsd: 10.0,
            salePriceBrl: 99.00,
            mainImageUrl: 'https://rachidd.com/img.webp',
            status: 'published',
            id: 78
        );
        $res2 = (new SupplierHealthSentinelService($repo, $apiTransient))->checkProduct($p2);
        $this->assertSame('transient_error', $res2['action']);
        $this->assertSame('published', $res2['status']);
    }

    public function testDetectsHiddenOrDelistedProductsViaIopRspEnvelope(): void
    {
        $repo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $repo->method('save')->willReturn(90);

        $p = new DropshipProductDto(
            aliexpressId: '100500888777',
            title: 'Produto Ocultado no Fornecedor',
            slug: 'produto-ocultado',
            costPriceUsd: 10.0,
            salePriceBrl: 99.00,
            mainImageUrl: 'https://rachidd.com/img.webp',
            status: 'published',
            id: 90
        );

        // Caso 1: IOP retorna rsp_code=200 com result vazio [] (anúncio ocultado/removido para BR)
        $apiEmpty200 = $this->createMock(AliExpressApiClientInterface::class);
        $apiEmpty200->method('getProductDetails')->willReturn([
            'aliexpress_ds_product_get_response' => [
                'rsp_code' => '200',
                'rsp_msg'  => 'Call succeeds',
                'result'   => [],
            ],
        ]);
        $r1 = (new SupplierHealthSentinelService($repo, $apiEmpty200))->checkProduct($p);
        $this->assertSame('paused_offline', $r1['action']);
        $this->assertSame('paused', $r1['status']);

        // Caso 2: IOP retorna rsp_code != 200 com rsp_msg indicando produto indisponível
        $apiNotAvail = $this->createMock(AliExpressApiClientInterface::class);
        $apiNotAvail->method('getProductDetails')->willReturn([
            'aliexpress_ds_product_get_response' => [
                'rsp_code' => '400',
                'rsp_msg'  => 'Product is not available',
            ],
        ]);
        $r2 = (new SupplierHealthSentinelService($repo, $apiNotAvail))->checkProduct($p);
        $this->assertSame('paused_offline', $r2['action']);
        $this->assertSame('paused', $r2['status']);
    }
}
