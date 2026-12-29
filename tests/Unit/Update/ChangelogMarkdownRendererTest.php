<?php

declare(strict_types=1);

namespace DomainSystem\Tests\Unit\Update;

use DomainSystem\SystemApps\SystemUpdater\Services\ChangelogMarkdownRenderer;
use PHPUnit\Framework\TestCase;

final class ChangelogMarkdownRendererTest extends TestCase
{
    public function testRendersMarkdownElementsAndEscapesXss(): void
    {
        $md = "## 🚀 Release v2.9.23\n\n---\n\n### Novidades\n- **Banners** em `/admin/themes` com [link](https://github.com/hadelrachid/domain-system).\n- Teste *itálico* e <script>alert(1)</script>";
        $html = ChangelogMarkdownRenderer::render($md);

        $this->assertStringContainsString('<h3 class="ds-cl-h3">🚀 Release v2.9.23</h3>', $html);
        $this->assertStringContainsString('<hr class="ds-cl-hr">', $html);
        $this->assertStringContainsString('<h4 class="ds-cl-h4">Novidades</h4>', $html);
        $this->assertStringContainsString('<strong>Banners</strong>', $html);
        $this->assertStringContainsString('<code class="ds-cl-code">/admin/themes</code>', $html);
        $this->assertStringContainsString('href="https://github.com/hadelrachid/domain-system"', $html);
        $this->assertStringContainsString('<em>itálico</em>', $html);
        $this->assertStringNotContainsString('<script>', $html);
    }

    public function testEmptyChangelogReturnsFriendlyFallback(): void
    {
        $html = ChangelogMarkdownRenderer::render('   ');
        $this->assertStringContainsString('Sem notas de lançamento informadas.', $html);
    }
}
