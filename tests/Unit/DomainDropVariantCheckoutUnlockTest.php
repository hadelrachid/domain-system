<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use PHPUnit\Framework\TestCase;

final class DomainDropVariantCheckoutUnlockTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(DropshipProductDto::class)) {
            $this->markTestSkipped('Plugin domain_drop não está presente no ambiente core-isolated.');
        }
    }

    public function testGhostAxisInVariationAxesIsStrippedWhenAbsentFromVariantsOptions(): void
    {
        // Reproduz exatamente o caso real do Mini PC MLLSE M2:
        // variation_axes tinha "Pacote" => ["EU and US PLUG"], mas variants[0].options só tinha "Cor".
        $dto = new DropshipProductDto(
            aliexpressId: '1005006530105259',
            title: 'Mini PC MLLSE M2 Intel Gemini Lake Intel i3 4030U',
            slug: 'mini-pc-mllse-m2-intel-gemini-lake-intel-i3-4030u-5259',
            costPriceUsd: 117.28,
            salePriceBrl: 1020.32,
            mainImageUrl: 'https://rachidd.com/assets/media/products/mini-pc.webp',
            attributes: [
                'variation_axes' => [
                    'Cor'    => ['8Gb Ram 128Gb Ssd'],
                    'Pacote' => ['EU and US PLUG'],
                ],
                'variants' => [
                    [
                        'sku_id'         => '12000059623976466',
                        'sku_attr'       => '14:175#8GB RAM 128GB SSD;200000828:200003982#EU and US PLUG',
                        'options'        => ['Cor' => '8Gb Ram 128Gb Ssd'],
                        'price_brl'      => 1020.32,
                        'cost_price_usd' => 117.28,
                        'stock'          => 27,
                    ],
                ],
            ]
        );

        $axes = $dto->getVariationAxes();

        $this->assertArrayHasKey('Cor', $axes);
        $this->assertSame(['8Gb Ram 128Gb Ssd'], $axes['Cor']);
        $this->assertArrayNotHasKey('Pacote', $axes, 'Eixo fantasma ausente em variants.options nunca deve travar a compra.');
        $this->assertTrue($dto->isOptionAvailable('Cor', '8Gb Ram 128Gb Ssd'));
        // Mesmo se consultado diretamente, eixo não controlado por SKU não deve ser marcado como esgotado enquanto houver estoque
        $this->assertTrue($dto->isOptionAvailable('Pacote', 'EU and US PLUG'));
    }

    public function testVariationAxesPreservesOrderAndMergesMissingRealVariantOptions(): void
    {
        $dto = new DropshipProductDto(
            aliexpressId: '100500999',
            title: 'Camiseta Tech',
            slug: 'camiseta-tech',
            costPriceUsd: 10.0,
            salePriceBrl: 89.90,
            mainImageUrl: 'https://rachidd.com/img.webp',
            attributes: [
                'variation_axes' => [
                    'Tamanho' => ['G', 'M', 'P', 'Fantasma'],
                    'Cor'     => ['Preto'],
                ],
                'variants' => [
                    ['sku_id' => 'SKU1', 'options' => ['Cor' => 'Preto', 'Tamanho' => 'P'], 'stock' => 5],
                    ['sku_id' => 'SKU2', 'options' => ['Cor' => 'Azul', 'Tamanho' => 'M'], 'stock' => 3],
                    ['sku_id' => 'SKU3', 'options' => ['Cor' => 'Preto', 'Tamanho' => 'G'], 'stock' => 0],
                ],
            ]
        );

        $axes = $dto->getVariationAxes();

        $this->assertSame(['Tamanho', 'Cor'], array_keys($axes));
        $this->assertSame(['G', 'M', 'P'], $axes['Tamanho']);
        $this->assertSame(['Preto', 'Azul'], $axes['Cor']);
        $this->assertTrue($dto->isOptionAvailable('Tamanho', 'P'));
        $this->assertTrue($dto->isOptionAvailable('Tamanho', 'M'));
        $this->assertFalse($dto->isOptionAvailable('Tamanho', 'G'));
    }

    public function testInformationalAxesWithoutVariantsRemainPreserved(): void
    {
        $dto = new DropshipProductDto(
            aliexpressId: '100500888',
            title: 'Produto Sem SKU',
            slug: 'produto-sem-sku',
            costPriceUsd: 5.0,
            salePriceBrl: 49.90,
            mainImageUrl: 'https://rachidd.com/img.webp',
            attributes: [
                'variation_axes' => [
                    'Cor' => ['Preto', 'Branco'],
                ],
            ]
        );

        $this->assertSame(['Cor' => ['Preto', 'Branco']], $dto->getVariationAxes());
        $this->assertTrue($dto->isOptionAvailable('Cor', 'Preto'));
    }
}
