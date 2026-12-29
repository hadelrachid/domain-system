<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;

final class DomainManualPluginTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(\DomainSystem\Plugins\domain_manual\Plugin::class)) {
            $this->markTestSkipped('Plugin domain_manual ausente no ambiente core-isolated.');
        }
    }

    public function testRepositorySeedsDefaultsCrudAndExportImport(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // Valida compatibilidade direta com DatabaseConnectionInterface (core.db em produção)
        $dbConn = $this->createMock(\DomainSystem\Core\Contracts\DatabaseConnectionInterface::class);
        $dbConn->method('getPdo')->willReturn($pdo);

        $repo = new \DomainSystem\Plugins\domain_manual\Repositories\PdoManualRepository($dbConn);
        $repo->seedDefaultsIfEmpty();

        $all = $repo->findAll();
        $this->assertGreaterThanOrEqual(3, count($all));
        $this->assertNotNull($repo->findBySlug('primeiros-passos'));
        $this->assertNotNull($repo->findByPluginSlug('store_customizer'));
        $this->assertNotNull($repo->findByPluginSlug('domain_mail'));

        // Save customized article (and verify syncMissingOfficialManuals never overwrites user edits)
        $dto = \DomainSystem\Plugins\domain_manual\DTO\ManualArticleDto::fromRow([
            'slug'        => 'domain_mail',
            'plugin_slug' => 'domain_mail',
            'category'    => 'plugin',
            'title'       => 'DomainMail — SMTP Customizado pelo Admin',
            'subtitle'    => 'Configure Hostinger, Gmail ou Brevo.',
            'icon'        => '📧',
            'admin_url'   => '/admin/mail',
            'blocks_json' => [
                ['type' => 'markdown', 'heading' => 'Configuração', 'content' => 'Informe **host** e porta `465`.'],
                ['type' => 'youtube', 'title' => 'Aula SMTP', 'url' => 'https://youtu.be/dQw4w9WgXcQ', 'caption' => 'Passo a passo'],
                ['type' => 'checklist', 'title' => 'Validação', 'items' => ['Salvar SMTP', 'Enviar teste']],
            ],
            'status'      => 'published',
            'sort_order'  => 20,
        ]);

        $saved = $repo->save($dto);
        $this->assertSame('domain_mail', $saved->slug);
        $this->assertCount(3, $saved->blocks);

        // Re-running seedDefaultsIfEmpty must NOT overwrite the admin's edited title
        $repo->seedDefaultsIfEmpty();
        $afterSync = $repo->findBySlug('domain_mail');
        $this->assertNotNull($afterSync);
        $this->assertSame('DomainMail — SMTP Customizado pelo Admin', $afterSync->title);

        // Export & re-import into a fresh database
        $exported = $repo->exportAll();
        $this->assertGreaterThanOrEqual(3, count($exported));

        $pdo2 = new PDO('sqlite::memory:');
        $pdo2->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $repo2 = new \DomainSystem\Plugins\domain_manual\Repositories\PdoManualRepository($pdo2);
        $imported = $repo2->importBatch($exported);
        $this->assertSame(count($exported), $imported);
        $this->assertNotNull($repo2->findBySlug('domain_mail'));

        // Delete
        $this->assertTrue($repo->deleteBySlug('domain_mail'));
        $this->assertNull($repo->findBySlug('domain_mail'));
    }

    public function testBlockRendererHandlesYoutubeMarkdownChecklistAndBlocksXss(): void
    {
        $this->assertSame(
            'dQw4w9WgXcQ',
            \DomainSystem\Plugins\domain_manual\Services\ManualBlockRenderer::extractYoutubeId('https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=12s')
        );
        $this->assertSame(
            'dQw4w9WgXcQ',
            \DomainSystem\Plugins\domain_manual\Services\ManualBlockRenderer::extractYoutubeId('https://youtu.be/dQw4w9WgXcQ')
        );
        $this->assertSame(
            'dQw4w9WgXcQ',
            \DomainSystem\Plugins\domain_manual\Services\ManualBlockRenderer::extractYoutubeId('https://www.youtube.com/shorts/dQw4w9WgXcQ')
        );

        $html = \DomainSystem\Plugins\domain_manual\Services\ManualBlockRenderer::renderBlocks([
            ['type' => 'markdown', 'heading' => 'Teste <script>alert(1)</script>', 'content' => "Texto **forte** e <script>evil()</script>"],
            ['type' => 'youtube', 'title' => 'Vídeo', 'url' => 'https://youtu.be/dQw4w9WgXcQ', 'caption' => 'Legenda'],
            ['type' => 'image', 'url' => '/uploads/manuals/demo.png', 'alt' => 'Print', 'caption' => 'Tela'],
            ['type' => 'image', 'url' => 'javascript:alert(1)', 'alt' => 'Evil', 'caption' => ''],
            ['type' => 'callout', 'tone' => 'warning', 'title' => 'Atenção', 'content' => 'Cuidado'],
            ['type' => 'checklist', 'title' => 'Etapas', 'items' => ['Passo 1', 'Passo 2']],
            ['type' => 'code', 'title' => 'Shortcode', 'language' => 'text', 'content' => '[nav_menu location="header"]'],
        ], 'demo-doc', '/domain-system');

        $this->assertStringContainsString('youtube-nocookie.com/embed/dQw4w9WgXcQ', $html);
        $this->assertStringContainsString('/domain-system/uploads/manuals/demo.png', $html);
        $this->assertStringContainsString('<strong>forte</strong>', $html);
        $this->assertStringContainsString('dm-callout-warning', $html);
        $this->assertStringContainsString('demo-doc__b5__i0', $html);
        $this->assertStringContainsString('[nav_menu location=&quot;header&quot;]', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('javascript:alert', $html);
    }

    public function testInstalledPluginsCatalogDiscoversDomainManual(): void
    {
        $catalog = new \DomainSystem\Plugins\domain_manual\Services\InstalledPluginsCatalogService(DOMAIN_SYSTEM_ROOT);
        $plugins = $catalog->listInstalledPlugins();

        $this->assertArrayHasKey('domain_manual', $plugins);
        $this->assertSame('/admin/manuals', $plugins['domain_manual']['admin_url']);
    }

    public function testControllerIndexAndEditRenderCleanly(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $repo = new \DomainSystem\Plugins\domain_manual\Repositories\PdoManualRepository($pdo);
        $catalog = new \DomainSystem\Plugins\domain_manual\Services\InstalledPluginsCatalogService(DOMAIN_SYSTEM_ROOT);
        $session = $this->createMock(\DomainSystem\Core\Contracts\SessionManagerInterface::class);
        $session->method('get')->willReturn(null);
        $session->method('getCsrfToken')->willReturn('test-csrf-token');

        $controller = new \DomainSystem\Plugins\domain_manual\Controllers\ManualAdminController($repo, $catalog, $session);

        $indexResp = $controller->index(new \DomainSystem\Core\Http\Request(['doc' => 'store_customizer']));
        $this->assertSame(200, $indexResp->getStatusCode());
        $this->assertStringContainsString('Central de Manuais', $indexResp->getContent());
        $this->assertStringContainsString('Store Customizer', $indexResp->getContent());

        $editResp = $controller->edit(new \DomainSystem\Core\Http\Request(['doc' => 'store_customizer']));
        $this->assertSame(200, $editResp->getStatusCode());
        $this->assertStringContainsString('Blocos do Tutorial', $editResp->getContent());

        $saveResp = $controller->save(new \DomainSystem\Core\Http\Request([], [
            'csrf_token'  => 'test-csrf-token',
            'title'       => 'Guia Teste Controller',
            'slug'        => 'guia-teste-controller',
            'category'    => 'core',
            'blocks_json' => json_encode([['type' => 'markdown', 'heading' => 'Oi', 'content' => 'Corpo']]),
        ]));
        $this->assertSame(302, $saveResp->getStatusCode());
        $this->assertNotNull($repo->findBySlug('guia-teste-controller'));
    }
}
