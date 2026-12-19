<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_blog\Blocks\BlockRendererRegistry;
use DomainSystem\Plugins\domain_blog\Blocks\CalloutBlockRenderer;
use DomainSystem\Plugins\domain_blog\Blocks\ComparisonGridBlockRenderer;
use DomainSystem\Plugins\domain_blog\Blocks\CouponBoxBlockRenderer;
use DomainSystem\Plugins\domain_blog\Blocks\ReviewVerdictBlockRenderer;
use DomainSystem\Plugins\domain_blog\Blocks\StepsBlockRenderer;
use DomainSystem\Plugins\domain_blog\Blocks\TocBlockRenderer;
use DomainSystem\Plugins\domain_blog\DTO\ContentBlockDto;
use DomainSystem\Plugins\domain_blog\Services\BlogBlueprintImporterService;
use DomainSystem\Plugins\domain_blog\Services\ContentBlockValidator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DomainBlogExtendedBlocksTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(BlockRendererRegistry::class) || !class_exists(ReviewVerdictBlockRenderer::class)) {
            $this->markTestSkipped('Plugin domain_blog (v2.8.0+) não instalado neste ambiente (core-isolated).');
        }
    }

    public function testReviewVerdictRendersScoreAndCriteriaBars(): void
    {
        $renderer = new ReviewVerdictBlockRenderer();
        $html = $renderer->render(new ContentBlockDto('review_verdict', [
            'title'    => 'Veredito MLLSE M2',
            'score'    => '8.8',
            'badge'    => 'Melhor Custo-Benefício',
            'summary'  => 'Ótimo para escritório e estudos.',
            'criteria' => "Custo-Benefício | 9.5\nDesempenho | 8.2",
        ], 0));

        $this->assertStringContainsString('dblog-verdict', $html);
        $this->assertStringContainsString('8,8', $html);
        $this->assertStringContainsString('Melhor Custo-Benefício', $html);
        $this->assertStringContainsString('width:95%', $html);
        $this->assertStringContainsString('width:82%', $html);
    }

    public function testComparisonGridRendersCardsAndDistinguishesExternalVsInternalLinks(): void
    {
        $renderer = new ComparisonGridBlockRenderer();
        $html = $renderer->render(new ContentBlockDto('comparison_grid', [
            'title' => 'Qual Escolher?',
            'items' => [
                [
                    'name'        => 'Mini PC Loja',
                    'badge'       => 'Melhor Geral',
                    'price_label' => 'R$ 1.020,32',
                    'highlights'  => ['8GB RAM', 'SSD 128GB'],
                    'cta_label'   => 'Comprar na Loja',
                    'cta_url'     => '/produto/mini-pc-mllse',
                ],
                [
                    'name'        => 'Fone Parceiro',
                    'badge'       => 'Mais Barato',
                    'price_label' => 'R$ 189,90',
                    'highlights'  => "ANC 40dB\nBluetooth 5.3",
                    'cta_label'   => 'Ver na Shopee',
                    'cta_url'     => 'https://shope.ee/abc123',
                ],
            ],
        ], 0));

        $this->assertStringContainsString('dblog-compare-grid', $html);
        $this->assertStringContainsString('href="/produto/mini-pc-mllse"', $html);
        $this->assertStringContainsString('href="https://shope.ee/abc123"', $html);
        $this->assertStringContainsString('rel="sponsored nofollow noopener noreferrer"', $html);
    }

    public function testCouponBoxRendersCopyAttributeAndEscapesXss(): void
    {
        $renderer = new CouponBoxBlockRenderer();
        $html = $renderer->render(new ContentBlockDto('coupon_box', [
            'code'          => 'RACHID10',
            'title'         => 'Desconto <script>x</script>',
            'description'   => 'Acima de R$ 100',
            'expires_label' => 'Hoje',
            'cta_url'       => 'https://s.click.aliexpress.com/e/_xyz',
        ], 0));

        $this->assertStringContainsString('data-dblog-copy="RACHID10"', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('rel="sponsored nofollow noopener noreferrer"', $html);
    }

    public function testCalloutAndStepsRenderCleanSemanticHtml(): void
    {
        $callout = (new CalloutBlockRenderer())->render(new ContentBlockDto('callout', [
            'variant' => 'warning',
            'title'   => 'Voltagem',
            'text'    => 'Verifique se o plugue é **bivolt**.',
        ], 0));
        $this->assertStringContainsString('dblog-callout--warning', $callout);
        $this->assertStringContainsString('<strong>bivolt</strong>', $callout);

        $steps = (new StepsBlockRenderer())->render(new ContentBlockDto('steps', [
            'title' => 'Instalação',
            'items' => "Ligue na tomada | Use a fonte original\nConecte o HDMI | Escolha a porta HDMI 1",
        ], 0));
        $this->assertStringContainsString('dblog-steps-list', $steps);
        $this->assertStringContainsString('Ligue na tomada', $steps);
        $this->assertStringContainsString('Conecte o HDMI', $steps);
    }

    public function testTocGeneratesMatchingAnchorsOnHeadingsWhenPresent(): void
    {
        $registry = BlockRendererRegistry::createDefault();
        $blocks = [
            new ContentBlockDto('toc', ['title' => 'Índice', 'max_level' => 3], 0),
            new ContentBlockDto('heading', ['level' => 2, 'text' => 'Especificações Técnicas'], 1),
            new ContentBlockDto('heading', ['level' => 3, 'text' => 'Desempenho Real'], 2),
            new ContentBlockDto('heading', ['level' => 4, 'text' => 'Nota Rodapé'], 3),
        ];

        $html = $registry->renderAll($blocks);
        $this->assertStringContainsString('class="dblog-toc"', $html);
        $this->assertStringContainsString('href="#sec-especificacoes-tecnicas"', $html);
        $this->assertStringContainsString('id="sec-especificacoes-tecnicas"', $html);
        $this->assertStringContainsString('href="#sec-desempenho-real"', $html);
        $this->assertStringNotContainsString('href="#sec-nota-rodape"', $html);
    }

    public function testValidatorRejectsInvalidCalloutVariantAndOutOfRangeScore(): void
    {
        $validator = new ContentBlockValidator();

        try {
            $validator->validateAndHydrate([
                ['type' => 'callout', 'data' => ['variant' => 'hacked', 'text' => 'x']],
            ]);
            $this->fail('Esperava InvalidArgumentException para variante callout inválida.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('callout', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $validator->validateAndHydrate([
            ['type' => 'review_verdict', 'data' => ['score' => 15]],
        ]);
    }

    public function testBlueprintImporterAcceptsAllSixNewBlocks(): void
    {
        $importer = new BlogBlueprintImporterService();
        $payload = (string)json_encode([
            'title'  => 'Guia Completo',
            'blocks' => [
                ['type' => 'toc', 'data' => ['title' => 'Neste artigo', 'max_level' => 3]],
                ['type' => 'heading', 'data' => ['level' => 2, 'text' => 'Análise']],
                ['type' => 'callout', 'data' => ['variant' => 'tip', 'text' => 'Boa dica']],
                ['type' => 'steps', 'data' => ['title' => 'Como usar', 'items' => [['title' => 'Abrir', 'description' => 'Retire da caixa']]]],
                ['type' => 'comparison_grid', 'data' => ['title' => 'Opções', 'items' => [['name' => 'Modelo A', 'cta_url' => '/produto/a']]]],
                ['type' => 'coupon_box', 'data' => ['code' => 'VIP10', 'title' => 'Cupom VIP']],
                ['type' => 'review_verdict', 'data' => ['score' => 9.0, 'badge' => 'Aprovado', 'summary' => 'Excelente']],
            ],
        ]);

        $res = $importer->importRawPayload($payload);
        $this->assertTrue($res['success']);
        $this->assertSame(7, $res['blocks_accepted']);
        $this->assertSame(0, $res['blocks_discarded']);
    }

    public function testValidatorRejectsMoreThan30Steps(): void
    {
        $validator = new ContentBlockValidator();
        $steps = [];
        for ($i = 1; $i <= 31; $i++) {
            $steps[] = ['title' => "Passo {$i}", 'description' => 'Detalhe'];
        }

        $this->expectException(InvalidArgumentException::class);
        $validator->validateAndHydrate([
            ['type' => 'steps', 'data' => ['items' => $steps]],
        ]);
    }
}
