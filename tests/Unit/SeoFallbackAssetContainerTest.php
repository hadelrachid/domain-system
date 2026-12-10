<?php

declare(strict_types=1);

namespace DomainSystem\Tests\Unit;

use DomainSystem\Core\Contracts\NotificationManagerInterface;
use DomainSystem\Core\Error\CircuitBreaker;
use DomainSystem\Core\Http\Request;
use DomainSystem\Core\Http\Response;
use DomainSystem\Core\Monitoring\NotificationManager;
use DomainSystem\Core\Theme\FallbackSeoAssetContainer;
use DomainSystem\Core\Theme\SeoFallbackLayoutGuard;
use PHPUnit\Framework\TestCase;

final class SeoFallbackAssetContainerTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/ds_seo_fallback_' . uniqid('', true);
        mkdir($this->tempDir . '/temp', 0775, true);
        mkdir($this->tempDir . '/config', 0775, true);
        mkdir($this->tempDir . '/public/assets/cache', 0775, true);
        mkdir($this->tempDir . '/src/Plugins/flextheme/themes/default/layouts', 0775, true);
        mkdir($this->tempDir . '/src/Plugins/flextheme/themes/default/assets/css', 0775, true);
        mkdir($this->tempDir . '/src/Plugins/flextheme/themes/default/assets/js', 0775, true);

        file_put_contents($this->tempDir . '/src/Plugins/flextheme/themes/default/assets/css/app.css', 'body{background:#06090e;color:#fff;}');
        file_put_contents($this->tempDir . '/src/Plugins/flextheme/themes/default/assets/js/app.js', 'window.__dsFallbackLoaded=true;');
        file_put_contents(
            $this->tempDir . '/src/Plugins/flextheme/themes/default/layouts/main.php',
            '<?php $seo->setTitle("Loja Teste")->enqueueCss(dirname(__DIR__) . "/assets/css/app.css")->enqueueJs(dirname(__DIR__) . "/assets/js/app.js"); ?>'
            . '<!DOCTYPE html><html><head><?= $seo->generateTags() ?><?= $seo->renderCssTags() ?></head><body><?= $content ?><?= $seo->renderJsTags() ?></body></html>'
        );
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    public function testGuardDoesNotTouchAlreadyWrappedHtmlWhenSeoPluginIsActive(): void
    {
        $notif = new NotificationManager($this->tempDir);
        $guard = new SeoFallbackLayoutGuard($this->tempDir, null, null, $notif);

        $originalHtml = '<!DOCTYPE html><html><head><link rel="stylesheet" href="/assets/cache/seo-minified.css"></head><body><h1>SEO Ativo</h1></body></html>';
        $req = new Request([], [], ['REQUEST_URI' => '/loja']);
        $res = new Response($originalHtml, 200, ['Content-Type' => 'text/html; charset=UTF-8']);

        $out = $guard->wrapIfUnwrapped($req, $res);

        // PageSpeed garantido: HTML intacto, nenhum arquivo fallback criado, zero alerta no sininho
        $this->assertSame($originalHtml, $out->getContent());
        $this->assertDirectoryDoesNotExist($this->tempDir . '/public/assets/cache/fallback');
        $this->assertEmpty($notif->getUnread());
    }

    public function testGuardWrapsFragmentWithTempFallbackAssetsAndNotifiesAdminBellOnce(): void
    {
        $notif = new NotificationManager($this->tempDir);
        $guard = new SeoFallbackLayoutGuard($this->tempDir, null, null, $notif);

        $req = new Request([], [], ['REQUEST_URI' => '/loja']);
        $res = new Response('<section><h1>Vitrine da Loja</h1></section>', 200, ['Content-Type' => 'text/html; charset=UTF-8']);

        $out = $guard->wrapIfUnwrapped($req, $res);
        $html = $out->getContent();

        $this->assertStringContainsString('<!DOCTYPE html>', $html);
        $this->assertStringContainsString('Vitrine da Loja', $html);
        $this->assertStringContainsString('/assets/cache/fallback/fallback_', $html);
        $this->assertStringContainsString('.css', $html);
        $this->assertStringContainsString('.js', $html);
        $this->assertStringContainsString('defer', $html);

        // Verifica que os arquivos temporários foram realmente criados em public/assets/cache/fallback
        $cssFiles = glob($this->tempDir . '/public/assets/cache/fallback/fallback_*.css') ?: [];
        $jsFiles = glob($this->tempDir . '/public/assets/cache/fallback/fallback_*.js') ?: [];
        $this->assertCount(1, $cssFiles);
        $this->assertCount(1, $jsFiles);

        // Verifica alerta deduplicado no sininho do Admin (2ª requisição não duplica)
        $guard->wrapIfUnwrapped($req, new Response('<section>Outro fragmento</section>', 200, ['Content-Type' => 'text/html']));
        $unread = array_values($notif->getUnread());
        $this->assertCount(1, $unread);
        $this->assertSame('seo_fallback_active', $unread[0]['context']['code'] ?? null);
    }

    public function testCircuitBreakerPushesAdminBellAlertWhenSeoIsDisarmed(): void
    {
        file_put_contents($this->tempDir . '/config/plugins.json', json_encode(['seo' => true]));
        $notif = new NotificationManager($this->tempDir);
        $breaker = new CircuitBreaker(
            $this->tempDir . '/config/plugins.json',
            $this->tempDir . '/config/disarmed.json',
            new \DomainSystem\Core\Storage\AtomicJsonStore(),
            $notif
        );

        $ex = new \ErrorException('Fatal error in SeoManager', 0, E_ERROR, '/app/src/Plugins/seo/Services/SeoManager.php', 42);
        $disarmed = $breaker->recordRouteException($ex, 1);

        $this->assertSame('seo', $disarmed);
        $unread = array_values($notif->getUnread());
        $this->assertCount(1, $unread);
        $this->assertSame('error', $unread[0]['type']);
        $this->assertStringContainsString('SEO', $unread[0]['message']);
        $this->assertSame('seo_fallback_active', $unread[0]['context']['code'] ?? null);
    }

    public function testFallbackAssetContainerHandlesFluentSeoApi(): void
    {
        $container = new FallbackSeoAssetContainer(
            $this->tempDir . '/public/assets/cache/fallback',
            '/assets/cache/fallback'
        );
        $container->setTitle('Teste')->setDescription('Desc')->setCanonical('https://x.test')->setFavicon('/fav.svg')->addMeta('robots', 'index,follow');
        $tags = $container->generateTags();
        $this->assertStringContainsString('<title>Teste</title>', $tags);
        $this->assertStringContainsString('content="Desc"', $tags);
        $this->assertStringContainsString('DomainSystem SEO Fallback Container Active', $tags);
    }
}
