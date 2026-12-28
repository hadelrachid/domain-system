<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface;
use DomainSystem\Plugins\domain_drop\Services\Assembly\ProductAssemblyContext;
use DomainSystem\Plugins\domain_drop\Services\Assembly\Stations\ProductDetailExtractionStation;
use PHPUnit\Framework\TestCase;

final class ProductDetailLiveAvailabilityGateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(ProductDetailExtractionStation::class) || !class_exists(ProductAssemblyContext::class)) {
            $this->markTestSkipped('Plugin domain_drop não está instalado no ambiente core-isolated.');
        }
    }

    public function testAbortsOfflineProductStatusType(): void
    {
        $client = $this->createMock(AliExpressApiClientInterface::class);
        $client->method('getProductDetails')->willReturn([
            'result' => [
                'ae_item_base_info_dto' => [
                    'subject'             => 'Produto Removido',
                    'product_status_type' => 'offline',
                ],
                'ae_item_sku_info_dtos' => [
                    ['sku_id' => '1', 'offer_sale_price' => '12.50', 'sku_available_stock' => 50],
                ],
            ],
        ]);

        $station = new ProductDetailExtractionStation($client);
        $ctx = new ProductAssemblyContext(['id' => '100500999888777', 'price' => 50.0, 'main_image' => 'https://ae01.alicdn.com/x.jpg']);
        $out = $station->process($ctx);

        $this->assertTrue($out->isAborted());
        $this->assertStringContainsString('product_status_type=offline', (string)$out->getAbortReason());
    }

    public function testAbortsZeroStockSkus(): void
    {
        $client = $this->createMock(AliExpressApiClientInterface::class);
        $client->method('getProductDetails')->willReturn([
            'result' => [
                'ae_item_base_info_dto' => [
                    'subject'             => 'Produto Esgotado',
                    'product_status_type' => 'onSelling',
                ],
                'ae_item_sku_info_dtos' => [
                    ['sku_id' => '1', 'offer_sale_price' => '12.50', 'sku_available_stock' => 0],
                    ['sku_id' => '2', 'offer_sale_price' => '14.00', 'sku_available_stock' => 0],
                ],
            ],
        ]);

        $station = new ProductDetailExtractionStation($client);
        $ctx = new ProductAssemblyContext(['id' => '100500999888778', 'price' => 50.0, 'main_image' => 'https://ae01.alicdn.com/x.jpg']);
        $out = $station->process($ctx);

        $this->assertTrue($out->isAborted());
        $this->assertStringContainsString('estoque total = 0', (string)$out->getAbortReason());
    }

    public function testAbortsWhenProductGetReturnsExplicitNotFoundError(): void
    {
        $client = $this->createMock(AliExpressApiClientInterface::class);
        $client->method('getProductDetails')->willReturn([
            'error_response' => [
                'code' => '50',
                'msg'  => 'ITEM_ID_NOT_FOUND',
            ],
        ]);

        $station = new ProductDetailExtractionStation($client);
        $ctx = new ProductAssemblyContext(['id' => '100500999888779', 'price' => 50.0, 'main_image' => 'https://ae01.alicdn.com/x.jpg']);
        $out = $station->process($ctx);

        $this->assertTrue($out->isAborted());
        $this->assertStringContainsString('ITEM_ID_NOT_FOUND', (string)$out->getAbortReason());
    }

    public function testPassesActiveOnSellingProductWithAvailableStock(): void
    {
        $client = $this->createMock(AliExpressApiClientInterface::class);
        $client->method('getProductDetails')->willReturn([
            'result' => [
                'ae_item_base_info_dto' => [
                    'subject'             => 'Produto Ativo Real',
                    'product_status_type' => 'onSelling',
                ],
                'item_main_image_url'   => 'https://ae01.alicdn.com/ok.jpg',
                'ae_item_sku_info_dtos' => [
                    ['sku_id' => '1', 'offer_sale_price' => '15.90', 'sku_available_stock' => 25],
                ],
            ],
        ]);

        $station = new ProductDetailExtractionStation($client);
        $ctx = new ProductAssemblyContext(['id' => '100500999888780']);
        $out = $station->process($ctx);

        $this->assertFalse($out->isAborted());
        $this->assertSame('Produto Ativo Real', $out->get('title'));
    }
}
