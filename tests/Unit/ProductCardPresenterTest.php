<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use DomainSystem\Plugins\domain_drop\Services\Storefront\ProductCardPresenter;
use PHPUnit\Framework\TestCase;

final class ProductCardPresenterTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(ProductCardPresenter::class) || !class_exists(DropshipProductDto::class)) {
            $this->markTestSkipped('Plugin domain_drop não está disponível no ambiente isolado.');
        }
    }

    public function testProductWithoutRatingDiscountShippingOrOriginOmitsInventedClaims(): void
    {
        $dto = new DropshipProductDto(
            aliexpressId: '100500111',
            title: 'Produto Sem Metadados',
            slug: 'produto-sem-metadados',
            costPriceUsd: 5.0,
            salePriceBrl: 49.90,
            mainImageUrl: 'https://cdn.example.test/p.jpg',
            category: 'Eletrônicos',
            rating: 0.0,
            ordersCount: 0,
            attributes: [],
            id: 42
        );

        $card = (new ProductCardPresenter())->present($dto, 'https://loja.test');

        $this->assertSame(42, $card['id']);
        $this->assertSame(49.90, $card['price_brl']);
        $this->assertSame('https://loja.test/produto/produto-sem-metadados', $card['url']);
        $this->assertSame('https://loja.test/checkout/produto/42', $card['checkout_url']);
        $this->assertArrayNotHasKey('was_price_brl', $card);
        $this->assertArrayNotHasKey('discount_pct', $card);
        $this->assertArrayNotHasKey('rating', $card);
        $this->assertArrayNotHasKey('stars', $card);
        $this->assertArrayNotHasKey('orders', $card);
        $this->assertArrayNotHasKey('reviews', $card);
        $this->assertArrayNotHasKey('free_shipping', $card);
        $this->assertArrayNotHasKey('shipping_brl', $card);
        $this->assertSame('UNKNOWN', $card['origin']);
    }

    public function testProductWithRealDiscountRatingOrdersAndBrazilOriginExposesVerifiedData(): void
    {
        $dto = new DropshipProductDto(
            aliexpressId: '100500222',
            title: 'Fone Bluetooth Nacional',
            slug: 'fone-bluetooth-nacional',
            costPriceUsd: 12.0,
            salePriceBrl: 120.00,
            mainImageUrl: 'https://cdn.example.test/fone.jpg',
            category: 'Áudio',
            rating: 4.7,
            ordersCount: 315,
            attributes: [
                'preco_original_brl' => 150.00,
                'ship_from'          => 'BR',
                'frete_gratis'       => true,
                'delivery_estimate'  => '3 a 7 dias úteis',
            ],
            id: 99
        );

        $card = (new ProductCardPresenter())->present($dto);

        $this->assertSame(150.00, $card['was_price_brl']);
        $this->assertSame(20, $card['discount_pct']);
        $this->assertSame(4.7, $card['rating']);
        $this->assertSame(5, $card['stars']);
        $this->assertSame(315, $card['orders']);
        $this->assertSame('BR', $card['origin']);
        $this->assertTrue($card['free_shipping']);
        $this->assertSame('3 a 7 dias úteis', $card['delivery_estimate']);
    }

    public function testProductWithPaidShippingNeverClaimsFreeShipping(): void
    {
        $dto = new DropshipProductDto(
            aliexpressId: '100500333',
            title: 'Relógio Importado',
            slug: 'relogio-importado',
            costPriceUsd: 15.0,
            salePriceBrl: 180.00,
            mainImageUrl: 'https://cdn.example.test/relogio.jpg',
            rating: 0.0,
            ordersCount: 0,
            attributes: [
                'ship_from'    => 'CN',
                'frete_gratis' => true,
                'frete_tipo'   => 'pago',
                'frete_valor'  => 24.90,
                'reviews_count'=> 12,
            ],
            id: 101
        );

        $card = (new ProductCardPresenter())->present($dto);

        $this->assertSame('CN', $card['origin']);
        $this->assertFalse($card['free_shipping']);
        $this->assertSame(24.90, $card['shipping_brl']);
        $this->assertSame(12, $card['reviews']);
        $this->assertArrayNotHasKey('orders', $card);
        $this->assertArrayNotHasKey('rating', $card);
    }

    public function testOriginalPriceLowerOrEqualToSalePriceIsOmitted(): void
    {
        $dto = new DropshipProductDto(
            aliexpressId: '100500444',
            title: 'Item Sem Desconto Real',
            slug: 'item-sem-desconto',
            costPriceUsd: 10.0,
            salePriceBrl: 100.00,
            mainImageUrl: 'https://cdn.example.test/item.jpg',
            rating: 4.5,
            ordersCount: 0,
            attributes: [
                'preco_original_brl' => 95.00,
            ],
            id: 102
        );

        $card = (new ProductCardPresenter())->present($dto);

        $this->assertArrayNotHasKey('was_price_brl', $card);
        $this->assertArrayNotHasKey('discount_pct', $card);
    }
}
