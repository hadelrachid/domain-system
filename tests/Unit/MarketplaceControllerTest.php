<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Core\Contracts\SessionManagerInterface;
use DomainSystem\Core\Http\Request;
use DomainSystem\Core\Http\Responses\ViewResponse;
use DomainSystem\Plugins\marketplace\Contracts\PackageInstallerInterface;
use DomainSystem\Plugins\marketplace\Controllers\MarketplaceController;
use DomainSystem\Plugins\marketplace\DTO\InstallResult;
use DomainSystem\Plugins\marketplace\DTO\MarketplaceItem;
use DomainSystem\Plugins\marketplace\Services\PluginDependencyResolver;
use DomainSystem\Plugins\marketplace\Services\PluginMarketplaceCatalog;
use DomainSystem\Plugins\marketplace\Services\ThemeMarketplaceCatalog;
use PHPUnit\Framework\TestCase;

final class MarketplaceControllerTest extends TestCase
{
    private string $tempRoot;

    protected function setUp(): void
    {
        $this->tempRoot = sys_get_temp_dir() . '/ds_mp_ctrl_test_' . bin2hex(random_bytes(4));
        mkdir($this->tempRoot . '/src/Plugins/flextheme/themes', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempRoot);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) && !is_link($path) ? $this->removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    private function createFakeSession(string $csrf = 'mp_csrf_valid'): SessionManagerInterface
    {
        return new class ($csrf) implements SessionManagerInterface {
            public array $flash = [];
            public array $data = [];
            public function __construct(private string $csrf) {}
            public function start(): void {}
            public function get(string $key, $default = null) { return $this->data[$key] ?? $default; }
            public function set(string $key, $value): void { $this->data[$key] = $value; }
            public function has(string $key): bool { return array_key_exists($key, $this->data); }
            public function remove(string $key): void { unset($this->data[$key]); }
            public function destroy(): void { $this->data = []; }
            public function regenerate(): void {}
            public function getCsrfToken(): string { return $this->csrf; }
            public function validateCsrfToken(?string $token): bool { return $token !== null && hash_equals($this->csrf, $token); }
            public function setFlash(string $type, string $msg): void { $this->flash = ['type' => $type, 'msg' => $msg]; }
            public function getFlash(): array { $f = $this->flash; $this->flash = []; return $f; }
        };
    }

    public function testRendersStoresAndInstallsPluginWithDependenciesAndCsrf(): void
    {
        $pluginsJson = (string)json_encode([
            'plugins' => [
                'commerce' => [
                    'slug'         => 'commerce',
                    'version'      => '2.8.8',
                    'description'  => 'E-commerce oficial',
                    'download_url' => 'https://github.com/hadelrachid/domain-system-plugins/releases/latest/download/commerce.zip',
                    'sha256'       => str_repeat('a', 64),
                    'size_bytes'   => 120000,
                ],
                'domain_drop' => [
                    'slug'         => 'domain_drop',
                    'version'      => '2.10.24',
                    'description'  => 'Dropshipping AliExpress',
                    'download_url' => 'https://github.com/hadelrachid/domain-system-plugins/releases/latest/download/domain_drop.zip',
                    'sha256'       => str_repeat('b', 64),
                    'size_bytes'   => 340000,
                ],
            ],
        ]);

        $themesJson = (string)json_encode([
            'themes' => [
                'rachidd_store' => [
                    'name'         => 'rachidd_store',
                    'title'        => 'RachidD Store',
                    'version'      => '1.0.2',
                    'description'  => 'Vitrine oficial',
                    'repository'   => 'https://github.com/hadelrachid/rachidd_store',
                    'download_url' => 'https://github.com/hadelrachid/rachidd_store/releases/latest/download/rachidd_store.zip',
                    'sha256'       => str_repeat('c', 64),
                    'size_bytes'   => 2104080,
                ],
            ],
        ]);

        $installedLog = [];
        $fakeInstaller = new class ($installedLog) implements PackageInstallerInterface {
            public function __construct(public array &$log) {}
            public function install(MarketplaceItem $item, string $targetBaseDir, string $type = 'plugin'): InstallResult
            {
                $this->log[] = $type . ':' . $item->slug;
                return new InstallResult(true, $item->slug, $type, $item->version, "Instalado {$item->slug}");
            }
        };

        $controller = new MarketplaceController(
            new PluginMarketplaceCatalog($this->tempRoot, httpFetcher: static fn () => $pluginsJson),
            new ThemeMarketplaceCatalog($this->tempRoot, httpFetcher: static fn () => $themesJson),
            $fakeInstaller,
            new PluginDependencyResolver(),
            $this->tempRoot,
            $this->createFakeSession('csrf_store_123')
        );

        // 1. Render Loja de Plugins
        $pResp = $controller->pluginsStore(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/plugins/store']));
        $this->assertInstanceOf(ViewResponse::class, $pResp);
        $this->assertStringContainsString('Loja de Plugins', $pResp->getContent());
        $this->assertStringContainsString('DomainDrop', $pResp->getContent());
        $this->assertStringContainsString('Dependência automática', $pResp->getContent());

        // 2. Render Loja de Temas
        $tResp = $controller->themesStore(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/themes/store']));
        $this->assertInstanceOf(ViewResponse::class, $tResp);
        $this->assertStringContainsString('Loja de Temas', $tResp->getContent());
        $this->assertStringContainsString('RachidD Store', $tResp->getContent());

        // 3. CSRF inválido -> 403
        $badReq = new Request([], ['slug' => 'domain_drop', 'csrf_token' => 'wrong'], ['REQUEST_METHOD' => 'POST', 'HTTP_ACCEPT' => 'application/json']);
        $this->assertSame(403, $controller->installPlugin($badReq)->getStatusCode());

        // 4. Instalar domain_drop -> instala commerce primeiro, depois domain_drop
        $okPluginReq = new Request(
            [],
            ['slug' => 'domain_drop', 'with_dependencies' => '1', 'csrf_token' => 'csrf_store_123'],
            ['REQUEST_METHOD' => 'POST', 'HTTP_ACCEPT' => 'application/json']
        );
        $okResp = $controller->installPlugin($okPluginReq);
        $this->assertSame(200, $okResp->getStatusCode());
        $payload = json_decode($okResp->getContent(), true);
        $this->assertTrue($payload['success']);
        $this->assertSame(['commerce', 'domain_drop'], $payload['installed']);
        $this->assertSame(['plugin:commerce', 'plugin:domain_drop'], $installedLog);

        // 5. Instalar tema rachidd_store
        $okThemeReq = new Request(
            [],
            ['slug' => 'rachidd_store', 'csrf_token' => 'csrf_store_123'],
            ['REQUEST_METHOD' => 'POST', 'HTTP_ACCEPT' => 'application/json']
        );
        $tInstallResp = $controller->installTheme($okThemeReq);
        $this->assertSame(200, $tInstallResp->getStatusCode());
        $this->assertContains('theme:rachidd_store', $installedLog);
    }
}
