<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Core\Contracts\SessionManagerInterface;
use DomainSystem\Core\Http\Request;
use DomainSystem\Plugins\domain_drop\Contracts\CurrencyConverterInterface;
use DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface;
use DomainSystem\Plugins\domain_drop\Contracts\ProductMiningServiceInterface;
use DomainSystem\Plugins\domain_drop\Controllers\DropshipAdminController;
use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use PHPUnit\Framework\TestCase;

final class DomainDropVariantPricingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(DropshipAdminController::class)) {
            $this->markTestSkipped('Plugin domain_drop não está instalado no ambiente core-isolated.');
        }
    }

    public function testUpdatePricePersistsPerVariantPricesAndSetsLowestAsBasePrice(): void
    {
        $product = new DropshipProductDto(
            aliexpressId: '1005009996749',
            title: 'Pen Drive USB 3.0',
            slug: 'pen-drive-usb-3-0',
            costPriceUsd: 4.00,
            salePriceBrl: 40.38,
            mainImageUrl: 'https://example.com/pen.jpg',
            attributes: [
                'variants' => [
                    ['sku_id' => 'sku_16', 'options' => ['Tamanho' => '16GB'], 'price_brl' => 40.38, 'cost_price_usd' => 4.0, 'stock' => 50],
                    ['sku_id' => 'sku_64', 'options' => ['Tamanho' => '64GB'], 'price_brl' => 40.38, 'cost_price_usd' => 4.0, 'stock' => 50],
                    ['sku_id' => 'sku_128', 'options' => ['Tamanho' => '128GB'], 'price_brl' => 40.38, 'cost_price_usd' => 4.0, 'stock' => 50],
                ],
            ],
            status: 'published',
            id: 1345
        );

        $savedDto = null;
        $repo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $repo->method('findById')->with(1345)->willReturn($product);
        $repo->expects($this->once())->method('save')->willReturnCallback(static function (DropshipProductDto $dto) use (&$savedDto): int {
            $savedDto = $dto;
            return 1345;
        });

        $currency = $this->createMock(CurrencyConverterInterface::class);
        $currency->method('getExchangeRate')->willReturn(5.0);

        $session = $this->createMock(SessionManagerInterface::class);
        $session->method('validateCsrfToken')->willReturn(true);
        $session->method('getCsrfToken')->willReturn('tok');

        $controller = new DropshipAdminController(
            $repo,
            $this->createMock(ProductMiningServiceInterface::class),
            $currency,
            $session
        );

        $variantPayload = json_encode([
            ['sku_id' => 'sku_16', 'cost_brl' => 24.64, 'price_brl' => 49.28],
            ['sku_id' => 'sku_64', 'cost_brl' => 50.46, 'price_brl' => 100.92],
            ['sku_id' => 'sku_128', 'cost_brl' => 67.22, 'price_brl' => 134.44],
        ]);

        $req = new Request(
            request: [
                'csrf_token'          => 'tok',
                'cost_price_brl'      => '24.64',
                'sale_price_brl'      => '49.28',
                'variant_prices_json' => $variantPayload,
                'ajax'                => '1',
            ],
            server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']
        );

        $resp = $controller->updatePrice($req, '1345');
        $this->assertSame(200, $resp->getStatusCode());
        $this->assertInstanceOf(DropshipProductDto::class, $savedDto);
        $this->assertSame(49.28, $savedDto->salePriceBrl);

        $variants = $savedDto->attributes['variants'] ?? [];
        $this->assertCount(3, $variants);
        $this->assertSame(49.28, (float)$variants[0]['price_brl']);
        $this->assertSame(100.92, (float)$variants[1]['price_brl']);
        $this->assertSame(134.44, (float)$variants[2]['price_brl']);
    }
}
