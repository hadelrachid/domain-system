<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_blog\DTO\BlogPostDto;
use DomainSystem\Plugins\domain_blog\Services\BlogAdultContentClassifier;
use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use DomainSystem\Plugins\domain_drop\Services\Storefront\AdultContentClassifier;
use PHPUnit\Framework\TestCase;

final class AdultAgeGateClassifierTest extends TestCase
{
    public function testDomainDropAdultContentClassifierDetectsLingerieSexShopAndNormalProducts(): void
    {
        if (!class_exists(AdultContentClassifier::class) || !class_exists(DropshipProductDto::class)) {
            $this->markTestSkipped('Plugin domain_drop não está instalado no ambiente core-isolated.');
        }

        $this->assertTrue(AdultContentClassifier::isAdultCategory('Novidades & Uso Especial'));
        $this->assertTrue(AdultContentClassifier::isAdultCategory('Roupa Íntima & Pijamas'));
        $this->assertTrue(AdultContentClassifier::isAdultCategory('Lingeries & Sex Shop (+18)'));
        $this->assertFalse(AdultContentClassifier::isAdultCategory('Moda Fitness, Leggings & Academia'));
        $this->assertFalse(AdultContentClassifier::isAdultCategory('Eletrônicos & Gadget'));

        $lingerie = new DropshipProductDto(
            aliexpressId: '1005001',
            title: 'Conjunto Lingerie Renda Sensual',
            slug: 'conjunto-lingerie-renda-sensual',
            costPriceUsd: 6.00,
            salePriceBrl: 69.90,
            mainImageUrl: 'https://example.com/lingerie.jpg',
            category: 'Moda Feminina'
        );
        $this->assertTrue(AdultContentClassifier::isAdultProduct($lingerie));

        $legging = new DropshipProductDto(
            aliexpressId: '1005002',
            title: 'Calça Legging 3D Anticelulite Cintura Alta',
            slug: 'calca-legging-3d-anticelulite',
            costPriceUsd: 5.50,
            salePriceBrl: 58.74,
            mainImageUrl: 'https://example.com/legging.jpg',
            category: 'Moda Fitness, Leggings & Academia'
        );
        $this->assertFalse(AdultContentClassifier::isAdultProduct($legging));
    }

    public function testDomainBlogAdultContentClassifierDetectsAdultCategoriesAndTags(): void
    {
        if (!class_exists(BlogAdultContentClassifier::class) || !class_exists(BlogPostDto::class)) {
            $this->markTestSkipped('Plugin domain_blog não está instalado no ambiente core-isolated.');
        }

        $this->assertTrue(BlogAdultContentClassifier::isAdultCategory('Lingeries & Sex Shop (+18)'));
        $this->assertTrue(BlogAdultContentClassifier::isAdultCategory('Moda Íntima'));
        $this->assertFalse(BlogAdultContentClassifier::isAdultCategory('Moda Fitness & Bem-Estar'));

        $adultPost = new BlogPostDto(
            title: 'Guia de Lingerie Confortável',
            slug: 'guia-lingerie-confortavel',
            category: 'Moda & Roupas',
            tags: ['lingerie', '+18']
        );
        $this->assertTrue(BlogAdultContentClassifier::isAdultPost($adultPost));

        $fitnessPost = new BlogPostDto(
            title: 'Legging Seamless Push Up Vale a Pena?',
            slug: 'legging-seamless-push-up',
            category: 'Moda Fitness & Bem-Estar',
            tags: ['legging seamless', 'yoga']
        );
        $this->assertFalse(BlogAdultContentClassifier::isAdultPost($fitnessPost));
    }
}
