<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Core\Contracts\SessionManagerInterface;
use DomainSystem\Core\Http\Request;
use DomainSystem\Plugins\seo\Contracts\PageSpeedAuditInterface;
use DomainSystem\Plugins\seo\Contracts\PageSpeedAuditRepositoryInterface;
use DomainSystem\Plugins\seo\Controllers\SeoAdminController;
use DomainSystem\Plugins\seo\Repositories\PdoPageSpeedAuditRepository;
use DomainSystem\Plugins\seo\Services\AssetCacheManager;
use DomainSystem\Plugins\seo\Services\PageSpeedAuditService;
use PDO;
use PHPUnit\Framework\TestCase;

final class SeoSecurityAndCacheTest extends TestCase
{
    private string $tempCacheDir;

    protected function setUp(): void
    {
        $this->tempCacheDir = sys_get_temp_dir() . '/ds_seo_cache_test_' . bin2hex(random_bytes(4));
        mkdir($this->tempCacheDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirRecursive($this->tempCacheDir);
    }

    private function removeDirRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirRecursive($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function createFakeSession(string $csrfToken = 'valid_csrf_token_123'): SessionManagerInterface
    {
        return new class ($csrfToken) implements SessionManagerInterface {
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

    private function createFakeAuditService(): PageSpeedAuditInterface
    {
        return new class implements PageSpeedAuditInterface {
            public function audit(string $url, string $strategy = 'mobile'): array
            {
                return [
                    'url'            => $url,
                    'strategy'       => $strategy,
                    'score'          => 96,
                    'source'         => 'local_native_profiler',
                    'lcp'            => '1.2 s',
                    'cls'            => '0.01',
                    'inp'            => '40 ms',
                    'fcp'            => '0.8 s',
                    'ttfb'           => '120 ms',
                    'metrics'        => [],
                    'opportunities'  => [],
                    'ai_diagnostics' => [],
                    'raw_report_url' => $this->getPublicTestUrl($url, $strategy),
                    'audited_at'     => date('Y-m-d H:i:s'),
                ];
            }

            public function getPublicTestUrl(string $url, string $strategy = 'mobile'): string
            {
                return 'https://pagespeed.web.dev/analysis?url=' . urlencode($url);
            }
        };
    }

    private function createInMemoryRepo(): PdoPageSpeedAuditRepository
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return new PdoPageSpeedAuditRepository($pdo);
    }

    public function testRepositoryImplementsInterface(): void
    {
        $repo = $this->createInMemoryRepo();
        $this->assertInstanceOf(PageSpeedAuditRepositoryInterface::class, $repo);
    }

    public function testRunAuditRejectsInvalidCsrfWith403Json(): void
    {
        $controller = new SeoAdminController(
            $this->createFakeAuditService(),
            $this->createInMemoryRepo(),
            $this->createFakeSession('expected_secret'),
            new AssetCacheManager($this->tempCacheDir)
        );

        $request = new Request(
            [],
            ['url' => 'https://example.org', 'strategy' => 'mobile', 'csrf_token' => 'wrong_token'],
            ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/seo/audit', 'HTTP_ACCEPT' => 'application/json']
        );

        $response = $controller->runAudit($request);
        $this->assertSame(403, $response->getStatusCode());

        $payload = json_decode($response->getContent(), true);
        $this->assertFalse($payload['success']);
    }

    public function testRunAuditSucceedsWithValidCsrfToken(): void
    {
        $repo = $this->createInMemoryRepo();
        $controller = new SeoAdminController(
            $this->createFakeAuditService(),
            $repo,
            $this->createFakeSession('valid_token_abc'),
            new AssetCacheManager($this->tempCacheDir)
        );

        $request = new Request(
            [],
            ['url' => 'https://rachidd.xyz', 'strategy' => 'mobile', 'csrf_token' => 'valid_token_abc'],
            ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/seo/audit', 'HTTP_ACCEPT' => 'application/json']
        );

        $response = $controller->runAudit($request);
        $this->assertSame(200, $response->getStatusCode());

        $payload = json_decode($response->getContent(), true);
        $this->assertTrue($payload['success']);
        $this->assertSame('https://rachidd.xyz', $payload['results']['mobile']['url']);
        $this->assertCount(1, $repo->getHistory(5));
    }

    public function testClearCacheEnforcesCsrfAndDeletesOnlyAllowedExtensions(): void
    {
        file_put_contents($this->tempCacheDir . '/style_min_123.css', 'body{color:#fff}');
        file_put_contents($this->tempCacheDir . '/app_min_456.js', 'console.log(1);');
        file_put_contents($this->tempCacheDir . '/keep_me.php', '<?php // protegido');
        mkdir($this->tempCacheDir . '/nested', 0777, true);
        file_put_contents($this->tempCacheDir . '/nested/inside.css', 'a{}');

        $cacheManager = new AssetCacheManager($this->tempCacheDir);
        $statsBefore = $cacheManager->getStats();
        $this->assertTrue($statsBefore['exists']);
        $this->assertSame(2, $statsBefore['file_count']);

        $controller = new SeoAdminController(
            $this->createFakeAuditService(),
            $this->createInMemoryRepo(),
            $this->createFakeSession('cache_csrf_ok'),
            $cacheManager
        );

        // 1. Token inválido -> 403
        $badReq = new Request(
            [],
            ['csrf_token' => 'invalid'],
            ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/seo/clear-cache', 'HTTP_ACCEPT' => 'application/json']
        );
        $this->assertSame(403, $controller->clearCache($badReq)->getStatusCode());

        // 2. Token válido via header X-CSRF-Token -> 200 e limpa apenas .css/.js diretos
        $okReq = new Request(
            [],
            [],
            [
                'REQUEST_METHOD'    => 'POST',
                'REQUEST_URI'       => '/admin/seo/clear-cache',
                'HTTP_ACCEPT'       => 'application/json',
                'HTTP_X_CSRF_TOKEN' => 'cache_csrf_ok',
            ]
        );
        $res = $controller->clearCache($okReq);
        $this->assertSame(200, $res->getStatusCode());

        $payload = json_decode($res->getContent(), true);
        $this->assertTrue($payload['success']);
        $this->assertSame(2, $payload['deleted_files']);
        $this->assertSame(0, $payload['stats']['file_count']);

        // Arquivos protegidos permanecem intactos
        $this->assertFileExists($this->tempCacheDir . '/keep_me.php');
        $this->assertFileExists($this->tempCacheDir . '/nested/inside.css');
    }

    public function testAssetCacheManagerHandlesNonExistentOrNullBytePathSafely(): void
    {
        $missing = new AssetCacheManager($this->tempCacheDir . '/does_not_exist');
        $stats = $missing->getStats();
        $this->assertFalse($stats['exists']);
        $this->assertSame(0, $missing->clearAll());

        $poisoned = new AssetCacheManager($this->tempCacheDir . "\0/etc");
        $this->assertSame(0, $poisoned->clearAll());
    }

    public function testResolveDefaultUrlIsDynamicAndNotHardcoded(): void
    {
        $controller = new SeoAdminController(
            $this->createFakeAuditService(),
            $this->createInMemoryRepo(),
            $this->createFakeSession()
        );

        $request = new Request(
            [],
            [],
            ['HTTP_HOST' => 'rachidd.xyz', 'HTTPS' => 'on']
        );

        $prevHttps = $_SERVER['HTTPS'] ?? null;
        $prevHost = $_SERVER['HTTP_HOST'] ?? null;
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['HTTP_HOST'] = 'rachidd.xyz';

        try {
            $resolved = $controller->resolveDefaultUrl($request);
            $this->assertStringNotContainsString('rachidd.com', $resolved);
            $this->assertStringContainsString('rachidd.xyz', $resolved);
        } finally {
            if ($prevHttps === null) {
                unset($_SERVER['HTTPS']);
            } else {
                $_SERVER['HTTPS'] = $prevHttps;
            }
            if ($prevHost === null) {
                unset($_SERVER['HTTP_HOST']);
            } else {
                $_SERVER['HTTP_HOST'] = $prevHost;
            }
        }
    }

    public function testSslVerificationStrictForPublicDomainsAndRelaxedOnlyForLocalhost(): void
    {
        $this->assertTrue(PageSpeedAuditService::shouldVerifySslForUrl('https://rachidd.xyz'));
        $this->assertTrue(PageSpeedAuditService::shouldVerifySslForUrl('https://example.com/loja'));
        $this->assertFalse(PageSpeedAuditService::shouldVerifySslForUrl('http://localhost/domain-system'));
        $this->assertFalse(PageSpeedAuditService::shouldVerifySslForUrl('https://127.0.0.1:8080'));
        $this->assertFalse(PageSpeedAuditService::shouldVerifySslForUrl('https://[::1]/test'));
        $this->assertFalse(PageSpeedAuditService::shouldVerifySslForUrl('http://site.local'));
        $this->assertFalse(PageSpeedAuditService::shouldVerifySslForUrl('http://site.test'));
    }
}
