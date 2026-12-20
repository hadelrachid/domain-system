<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface;
use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use DomainSystem\Plugins\domain_drop\Mcp\CatalogUpdateProductTool;
use DomainSystem\Plugins\domain_drop\Services\AiProductEnricherService;
use DomainSystem\Plugins\domain_mcp\DTO\McpAuthContext;
use DomainSystem\Plugins\domain_mcp\Services\McpTokenStore;
use PHPUnit\Framework\TestCase;

final class DomainDropTitleAndMcpUpdateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(AiProductEnricherService::class) || !class_exists(CatalogUpdateProductTool::class)) {
            $this->markTestSkipped('Plugin domain_drop (v2.22.0+) não instalado neste ambiente (core-isolated).');
        }
    }

    public function testPolishTitlePreservesAcronymsLowercaseConnectorsAndRemovesDanglingEndings(): void
    {
        $enricher = new AiProductEnricherService();

        $t1 = $enricher->polishTitle('Mini Pc Mllse M2 Intel Gemini Lake Intel I3 4030U');
        $this->assertStringContainsString('Mini PC MLLSE M2', $t1);
        $this->assertStringContainsString('Intel i3 4030U', $t1);

        $t2 = $enricher->polishTitle('Suporte Ajustável Para Notebook – Base Dobrável Em Alumínio Até');
        $this->assertStringEndsNotWith('Até', $t2);
        $this->assertStringContainsString('para Notebook', $t2);
        $this->assertStringContainsString('em Alumínio', $t2);

        $t3 = $enricher->polishTitle('[Leggings de ioga sem costura] Leggings de ioga sem costura de alta elasticidade - Mulheres Fitness Quick Dry Push Up Calças esportivas - Sólidas cintura alta R');
        $this->assertStringNotContainsString('[', $t3);
        $this->assertStringEndsNotWith(' R', $t3);

        $t4 = $enricher->polishTitle('Par H4 H7 H8 H11 9005 Hb3 9006 Hb4 Led');
        $this->assertStringContainsString('H4 H7 H8 H11 9005 HB3 9006 HB4 LED', $t4);

        $t5 = $enricher->polishTitle('Kit Coleira Peitoral Cachorro E Gato Corda De Tração De');
        $this->assertStringEndsNotWith('De', $t5);
        $this->assertStringEndsNotWith('de', $t5);
    }

    public function testCatalogUpdateProductToolUpdatesEditorialFieldsWithoutTouchingPriceOrSlug(): void
    {
        if (!class_exists(McpAuthContext::class) || !class_exists(McpTokenStore::class)) {
            $this->markTestSkipped('Plugin domain_mcp não instalado neste ambiente.');
        }

        $this->assertArrayHasKey('catalog:write', McpTokenStore::AVAILABLE_SCOPES);

        $original = new DropshipProductDto(
            aliexpressId: '100500999',
            title: 'Mini Pc Mllse M2 Intel',
            slug: 'mini-pc-mllse-m2-intel',
            costPriceUsd: 95.50,
            salePriceBrl: 1020.32,
            mainImageUrl: 'https://example.com/pc.jpg',
            images: ['https://example.com/pc.jpg'],
            category: 'Eletrônicos',
            description: 'Descrição original',
            rating: 4.9,
            ordersCount: 150,
            attributes: ['ship_from' => 'BR'],
            status: 'published',
            id: 1340
        );

        $savedDto = null;
        $repo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $repo->method('findById')->with(1340)->willReturn($original);
        $repo->expects($this->once())->method('save')->willReturnCallback(function (DropshipProductDto $dto) use (&$savedDto): int {
            $savedDto = $dto;
            return 1340;
        });

        $tool = new CatalogUpdateProductTool($repo);
        $ctx = new McpAuthContext('tok_1', 'admin', ['catalog:read', 'catalog:write']);
        $res = $tool->execute([
            'id'       => 1340,
            'title'    => 'Mini PC MLLSE M2 Pro Intel 8GB RAM 128GB SSD',
            'subtitle' => 'Compacto, silencioso e pronto para escritório',
        ], $ctx);

        $this->assertTrue($res['updated']);
        $this->assertSame(['title', 'subtitle'], $res['changed_fields']);
        $this->assertInstanceOf(DropshipProductDto::class, $savedDto);
        $this->assertSame('Mini PC MLLSE M2 Pro Intel 8GB RAM 128GB SSD', $savedDto->title);
        $this->assertSame('Compacto, silencioso e pronto para escritório', $savedDto->attributes['subtitle']);
        $this->assertSame(1020.32, $savedDto->salePriceBrl);
        $this->assertSame(95.50, $savedDto->costPriceUsd);
        $this->assertSame('mini-pc-mllse-m2-intel', $savedDto->slug);
        $this->assertSame('published', $savedDto->status);
    }

    public function testGenerateSalesCopyPreservesTagLineBreaksAndAvoidsMidWordTruncation(): void
    {
        $enricher = new AiProductEnricherService();
        $rawHtml = '<h3>Disfarça Celulites</h3><p>Esta calça é projetada para conforto total.</p><h3>Barriga Chapa</h3><p>Design moderno com cintura alta.</p>';
        $copy = $enricher->generateSalesCopy($rawHtml, []);

        $this->assertStringNotContainsString('CelulitesEsta', $copy);
        $this->assertStringNotContainsString('total.Barriga', $copy);
        $this->assertStringContainsString('Disfarça Celulites<br>', $copy);
        $this->assertStringContainsString('Barriga Chapa<br>', $copy);
    }
}
