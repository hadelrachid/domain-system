<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_drop\Services\MarkdownRendererService;
use PHPUnit\Framework\TestCase;

final class MarkdownImageRenderingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(MarkdownRendererService::class)) {
            $this->markTestSkipped('Plugin domain_drop não está instalado no ambiente core-isolated.');
        }
    }

    public function testRendersMarkdownImagesResponsivelyAndPreservesUnderscoresInUrls(): void
    {
        $renderer = new MarkdownRendererService();
        $md = "## Tabela de Medidas\n\nConfira as medidas antes de escolher seu tamanho:\n\n![Tabela de Medidas - Conjunto de Lingerie Feminina](https://ae-pic-a1.aliexpress-media.com/kf/S9183582d5ecf4f209d4171fd67f73d55e_size_chart.jpg)";

        $html = $renderer->render($md);

        $this->assertStringContainsString('<img src="https://ae-pic-a1.aliexpress-media.com/kf/S9183582d5ecf4f209d4171fd67f73d55e_size_chart.jpg"', $html);
        $this->assertStringContainsString('alt="Tabela de Medidas - Conjunto de Lingerie Feminina"', $html);
        $this->assertStringContainsString('referrerpolicy="no-referrer"', $html);
        $this->assertStringNotContainsString('!<a ', $html);
        $this->assertStringNotContainsString('<em>size</em>', $html);
    }

    public function testBlocksUnsafeJavascriptImageUrls(): void
    {
        $renderer = new MarkdownRendererService();
        $html = $renderer->render('![XSS](javascript:alert(1))');

        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('javascript:', $html);
    }
}
