<?php

declare(strict_types=1);

namespace DomainSystem\Tests\Unit;

use DomainSystem\Plugins\seo\Services\SchemaOrgBuilder;
use PHPUnit\Framework\TestCase;

final class DomainSeoSchemaMerchantTest extends TestCase
{
    public function testBuildProductEmitsMerchantReturnPolicyShippingDetailsIdentifiersAndTruncatesLongName(): void
    {
        $builder = new SchemaOrgBuilder();
        $longTitle = str_repeat('Leggings de Ioga Sem Costura Alta Elasticidade Academia ', 4); // > 200 chars

        $schema = $builder->buildProduct([
            'name'             => $longTitle,
            'sku'              => '100500999888',
            'mpn'              => '100500999888',
            'gtin'             => '7891234567895',
            'brand'            => 'RachidD',
            'price'            => 107.98,
            'currency'         => 'BRL',
            'in_stock'         => true,
            'url'              => 'https://rachidd.com/produto/leggings-ioga',
            'return_policy'    => ['country' => 'BR', 'days' => 7, 'free_return' => true],
            'shipping_details' => ['country' => 'BR', 'rate' => 0.0, 'currency' => 'BRL', 'handling_min' => 1, 'handling_max' => 2, 'transit_min' => 3, 'transit_max' => 7],
        ]);

        // 1. Nome truncado para <= 150 caracteres (exigência Google Merchant)
        $this->assertLessThanOrEqual(150, mb_strlen($schema['name'], 'UTF-8'));
        $this->assertStringEndsWith('...', $schema['name']);

        // 2. Identificadores globais (brand, mpn, gtin)
        $this->assertSame('RachidD', $schema['brand']['name']);
        $this->assertSame('100500999888', $schema['mpn']);
        $this->assertSame('7891234567895', $schema['gtin']);

        // 3. hasMerchantReturnPolicy (CDC 7 dias BR)
        $rp = $schema['offers']['hasMerchantReturnPolicy'];
        $this->assertSame('MerchantReturnPolicy', $rp['@type']);
        $this->assertSame('BR', $rp['applicableCountry']);
        $this->assertSame(7, $rp['merchantReturnDays']);
        $this->assertSame('https://schema.org/FreeReturn', $rp['returnFees']);

        // 4. shippingDetails (Frete Grátis BR + prazo)
        $sd = $schema['offers']['shippingDetails'];
        $this->assertSame('OfferShippingDetails', $sd['@type']);
        $this->assertSame('0.00', $sd['shippingRate']['value']);
        $this->assertSame('BRL', $sd['shippingRate']['currency']);
        $this->assertSame('BR', $sd['shippingDestination']['addressCountry']);
        $this->assertSame(3, $sd['deliveryTime']['transitTime']['minValue']);
        $this->assertSame(7, $sd['deliveryTime']['transitTime']['maxValue']);

        // 5. Sem avaliações reais => NÃO fabrica review nem aggregateRating falsos
        $this->assertArrayNotHasKey('review', $schema);
        $this->assertArrayNotHasKey('aggregateRating', $schema);
    }

    public function testBuildProductEmitsRealCustomerReviewsAndAggregateRatingWhenPresent(): void
    {
        $builder = new SchemaOrgBuilder();
        $schema = $builder->buildProduct([
            'name'         => 'Kit 6 Pares Meias Algodão',
            'price'        => 49.90,
            'rating_value' => 5.0,
            'review_count' => 1,
            'reviews'      => [
                [
                    'author'  => 'Maria Silva',
                    'rating'  => 5,
                    'comment' => 'Excelente qualidade e entrega rápida!',
                    'date'    => '2026-12-10 10:00:00',
                ],
            ],
        ]);

        $this->assertArrayHasKey('review', $schema);
        $this->assertCount(1, $schema['review']);
        $this->assertSame('Maria Silva', $schema['review'][0]['author']['name']);
        $this->assertSame('5.0', $schema['review'][0]['reviewRating']['ratingValue']);
        $this->assertSame('2026-12-10', $schema['review'][0]['datePublished']);
        $this->assertSame('5.0', $schema['aggregateRating']['ratingValue']);
        $this->assertSame(1, $schema['aggregateRating']['reviewCount']);
    }
}
