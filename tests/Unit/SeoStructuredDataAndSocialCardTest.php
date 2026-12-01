<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\seo\Services\SchemaOrgBuilder;
use DomainSystem\Plugins\seo\Services\SeoManager;
use DomainSystem\Plugins\seo\Services\SocialCardMetaBuilder;
use PHPUnit\Framework\TestCase;

final class SeoStructuredDataAndSocialCardTest extends TestCase
{
    public function testBuildProductSchemaWithOfferAndAggregateRating(): void
    {
        $builder = new SchemaOrgBuilder();
        $schema = $builder->buildProduct([
            'name'         => 'Smartwatch Ultra AMOLED',
            'description'  => 'Relógio inteligente à prova d água com GPS.',
            'images'       => ['https://rachidd.xyz/img/watch-1.webp', 'https://rachidd.xyz/img/watch-2.webp'],
            'sku'          => 'AE-100500999',
            'brand'        => 'RachidD Store',
            'price'        => 249.9,
            'currency'     => 'BRL',
            'in_stock'     => true,
            'url'          => 'https://rachidd.xyz/produto/smartwatch-ultra',
            'rating_value' => 4.8,
            'review_count' => 142,
        ]);

        $this->assertSame('https://schema.org', $schema['@context']);
        $this->assertSame('Product', $schema['@type']);
        $this->assertSame('Smartwatch Ultra AMOLED', $schema['name']);
        $this->assertSame('AE-100500999', $schema['sku']);
        $this->assertSame('BRL', $schema['offers']['priceCurrency']);
        $this->assertSame('249.90', $schema['offers']['price']);
        $this->assertSame('https://schema.org/InStock', $schema['offers']['availability']);
        $this->assertSame('4.8', $schema['aggregateRating']['ratingValue']);
        $this->assertSame(142, $schema['aggregateRating']['reviewCount']);
    }

    public function testBuildCourseBreadcrumbAndOrganizationSchemas(): void
    {
        $builder = new SchemaOrgBuilder();

        $course = $builder->buildCourse([
            'name'          => 'Arquitetura SOLID em PHP 8.2',
            'description'   => 'Curso prático completo.',
            'url'           => 'https://rachidd.xyz/cursos/arquitetura-solid',
            'provider_name' => 'DomainAcademy',
            'price'         => 197.0,
        ]);
        $this->assertSame('Course', $course['@type']);
        $this->assertSame('DomainAcademy', $course['provider']['name']);
        $this->assertSame('197.00', $course['offers']['price']);

        $breadcrumb = $builder->buildBreadcrumb([
            ['name' => 'Início', 'url' => 'https://rachidd.xyz/'],
            ['name' => 'Loja', 'url' => 'https://rachidd.xyz/loja'],
            ['name' => 'Produto X'],
        ]);
        $this->assertSame('BreadcrumbList', $breadcrumb['@type']);
        $this->assertCount(3, $breadcrumb['itemListElement']);
        $this->assertSame(1, $breadcrumb['itemListElement'][0]['position']);
        $this->assertSame(3, $breadcrumb['itemListElement'][2]['position']);

        $org = $builder->buildOrganization([
            'name'    => 'RachidD Store',
            'url'     => 'https://rachidd.xyz',
            'logo'    => 'https://rachidd.xyz/logo.png',
            'same_as' => ['https://github.com/hadelrachid'],
        ]);
        $this->assertSame('Organization', $org['@type']);
        $this->assertSame(['https://github.com/hadelrachid'], $org['sameAs']);
    }

    public function testRenderScriptsPreventsScriptTagBreakoutXss(): void
    {
        $builder = new SchemaOrgBuilder();
        $schema = $builder->buildProduct([
            'name'        => 'Produto </script><script>alert(1)</script> & "Teste"',
            'description' => "Descrição com 'aspas' e <tags>",
            'price'       => 99.90,
        ]);

        $html = $builder->renderScripts([$schema]);

        $this->assertStringStartsWith('<script type="application/ld+json">', $html);
        // Não pode conter </script> literal dentro do JSON (JSON_HEX_TAG converte < e > para \u003C / \u003E)
        $innerJson = preg_replace('#^<script type="application/ld\+json">|</script>\s*$#', '', trim($html));
        $this->assertStringNotContainsString('</script>', (string)$innerJson);
        $this->assertStringNotContainsString('<script>', (string)$innerJson);

        $decoded = json_decode((string)$innerJson, true);
        $this->assertIsArray($decoded);
        $this->assertSame('Produto </script><script>alert(1)</script> & "Teste"', $decoded['name']);
    }

    public function testSocialCardMetaBuilderAndSeoManagerGenerateTags(): void
    {
        $seo = new SeoManager(null, new SchemaOrgBuilder(), new SocialCardMetaBuilder());

        $seo->setTitle('Fone Bluetooth ANC')
            ->setDescription('Cancelamento de ruído ativo com 40h de bateria.')
            ->setCanonical('https://rachidd.xyz/produto/fone-anc')
            ->setSocialCard([
                'type'        => 'product',
                'site_name'   => 'RachidD Store',
                'title'       => 'Fone Bluetooth ANC',
                'description' => 'Cancelamento de ruído ativo com 40h de bateria.',
                'image'       => 'https://rachidd.xyz/img/fone.webp',
                'url'         => 'https://rachidd.xyz/produto/fone-anc',
                'price'       => 189.50,
                'currency'    => 'BRL',
            ])
            ->addJsonLd((new SchemaOrgBuilder())->buildProduct([
                'name'  => 'Fone Bluetooth ANC',
                'price' => 189.50,
            ]));

        $tags = $seo->generateTags();

        $this->assertStringContainsString('<title>Fone Bluetooth ANC</title>', $tags);
        $this->assertStringContainsString('<link rel="canonical" href="https://rachidd.xyz/produto/fone-anc">', $tags);
        $this->assertStringContainsString('<meta property="og:type" content="product">', $tags);
        $this->assertStringContainsString('<meta property="og:title" content="Fone Bluetooth ANC">', $tags);
        $this->assertStringContainsString('<meta property="og:image" content="https://rachidd.xyz/img/fone.webp">', $tags);
        $this->assertStringContainsString('<meta property="product:price:amount" content="189.50">', $tags);
        $this->assertStringContainsString('<meta property="product:price:currency" content="BRL">', $tags);
        $this->assertStringContainsString('<meta name="twitter:card" content="summary_large_image">', $tags);
        $this->assertStringContainsString('<script type="application/ld+json">', $tags);
    }
}
