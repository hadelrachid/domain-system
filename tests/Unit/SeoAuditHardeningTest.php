<?php

declare(strict_types=1);

namespace DomainSystem\Tests\Unit;

use DomainSystem\Core\Contracts\MiddlewareInterface;
use DomainSystem\Core\Http\Request;
use DomainSystem\Plugins\seo\Contracts\PageSpeedAuditInterface;
use DomainSystem\Plugins\seo\Contracts\PageSpeedAuditRepositoryInterface;
use DomainSystem\Plugins\seo\Contracts\RedirectRepositoryInterface;
use DomainSystem\Plugins\seo\Controllers\SeoAdminController;
use DomainSystem\Plugins\seo\Controllers\SeoRedirectAdminController;
use DomainSystem\Plugins\seo\Middlewares\RedirectMiddleware;
use DomainSystem\Plugins\seo\Middlewares\SeoMiddleware;
use DomainSystem\Plugins\seo\Services\AssetPipeline;
use DomainSystem\Plugins\seo\Services\HtmlOptimizer;
use DomainSystem\Plugins\seo\Services\NativeAssetMinifier;
use DomainSystem\Plugins\seo\Services\PageSpeedAuditService;
use DomainSystem\Plugins\seo\Services\RedirectResolver;
use DomainSystem\Plugins\seo\Services\SeoManager;
use PHPUnit\Framework\TestCase;

/**
 * Testes de regressão da auditoria cruzada (ChatGPT + Claude) sobre o plugin SEO (v2.9.5).
 */
final class SeoAuditHardeningTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (
            !class_exists(NativeAssetMinifier::class)
            || !class_exists(HtmlOptimizer::class)
            || !class_exists(PageSpeedAuditService::class)
            || !class_exists(RedirectMiddleware::class)
        ) {
            $this->markTestSkipped('Plugin SEO não está presente neste ambiente isolado.');
        }
    }

    public function testMinifyJsPreservesStringsTemplateLiteralsAndRegexes(): void
    {
        $minifier = new NativeAssetMinifier();
        $js = "var a = `//cdn.exemplo.com/x.js`;\nvar b = \"ver //doc\";\nvar r = /\\/\\//;";

        $out = $minifier->minifyJs($js);

        $this->assertStringContainsString('`//cdn.exemplo.com/x.js`', $out);
        $this->assertStringContainsString('"ver //doc"', $out);
        $this->assertStringContainsString('/\\/\\//', $out);
    }

    public function testMinifyCssPreservesCalcDescendantHoverAndQuotedColons(): void
    {
        $minifier = new NativeAssetMinifier();
        $css = ".a { width: calc(100% - 10px + 2px); }\n.b :hover { color: red; }\n.c::after { content: ' : '; }";

        $out = $minifier->minifyCss($css);

        $this->assertStringContainsString('calc(100% - 10px + 2px)', $out);
        $this->assertStringContainsString('.b :hover{color:red}', $out);
        $this->assertStringContainsString("content:' : '", $out);
    }

    public function testHtmlOptimizerFallsBackGracefullyOnPcreBacktrackFailure(): void
    {
        $optimizer = new HtmlOptimizer();
        $hugeScript = '<script>' . str_repeat('a', 5000) . '</script><div>  hello  </div>';

        $oldLimit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '50');
        try {
            $result = $optimizer->compressHtml($hugeScript);
            $this->assertSame($hugeScript, $result, 'Em falha de PCRE deve devolver o HTML original sem lançar TypeError.');
        } finally {
            if ($oldLimit !== false) {
                ini_set('pcre.backtrack_limit', (string)$oldLimit);
            }
        }
    }

    public function testRedirectResolverNormalizesPercentEncodedAccentedUrls(): void
    {
        $repo = $this->createMock(RedirectRepositoryInterface::class);
        $repo->method('findBySourcePath')->with('/produto-ação')->willReturn([
            'id'          => 7,
            'source_path' => '/produto-ação',
            'target_url'  => '/produto/novo-item',
            'status_code' => 301,
        ]);

        $resolver = new RedirectResolver($repo);
        $this->assertSame('/produto-ação', $resolver->normalizePath('/produto-a%C3%A7%C3%A3o'));

        $match = $resolver->resolve('/produto-a%C3%A7%C3%A3o');
        $this->assertIsArray($match);
        $this->assertSame('/produto/novo-item', $match['target_url']);
    }

    public function testCsrfFailsClosedWhenSessionIsNull(): void
    {
        $auditService = $this->createMock(PageSpeedAuditInterface::class);
        $auditRepo = $this->createMock(PageSpeedAuditRepositoryInterface::class);
        $adminCtrl = new SeoAdminController($auditService, $auditRepo, null);

        $resCache = $adminCtrl->clearCache(new Request([], [], ['HTTP_ACCEPT' => 'application/json']));
        $this->assertSame(403, $resCache->getStatusCode());

        $redirectRepo = $this->createMock(RedirectRepositoryInterface::class);
        $redirectCtrl = new SeoRedirectAdminController($redirectRepo, new RedirectResolver($redirectRepo), null);
        $resSave = $redirectCtrl->save(new Request([], [
            'source_path' => '/antigo',
            'target_url'  => '/novo',
        ], ['HTTP_ACCEPT' => 'application/json']));
        $this->assertSame(403, $resSave->getStatusCode());
    }

    public function testPageSpeedSsrfBlocksInternalMetadataAndPrivateIps(): void
    {
        $this->assertFalse(PageSpeedAuditService::isSafeRemoteUrl('http://169.254.169.254/latest/meta-data/'));
        $this->assertFalse(PageSpeedAuditService::isSafeRemoteUrl('http://127.0.0.1/admin'));
        $this->assertFalse(PageSpeedAuditService::isSafeRemoteUrl('http://10.0.0.1/'));
        $this->assertFalse(PageSpeedAuditService::isSafeRemoteUrl('http://192.168.1.1/'));
        $this->assertFalse(PageSpeedAuditService::isSafeRemoteUrl('http://[::1]/'));
        $this->assertFalse(PageSpeedAuditService::isSafeRemoteUrl('file:///etc/passwd'));
        $this->assertFalse(PageSpeedAuditService::isSafeRemoteUrl('http://user:pass@example.com/'));
        $this->assertFalse(PageSpeedAuditService::isSafeRemoteUrl('https://example.com:8080/'));
        $this->assertTrue(PageSpeedAuditService::isSafeRemoteUrl('https://example.com/'));
    }

    public function testPageSpeedInpUsesCruxAndOfficialInpNeverMaxPotentialFid(): void
    {
        $service = new PageSpeedAuditService();

        // 1. Deve ignorar max-potential-fid e usar CrUX quando disponível
        $reportCrux = [
            'loadingExperience' => [
                'metrics' => [
                    'INTERACTION_TO_NEXT_PAINT' => ['percentile' => 128],
                ],
            ],
            'lighthouseResult' => [
                'categories' => ['performance' => ['score' => 0.95]],
                'audits'     => [
                    'max-potential-fid' => ['displayValue' => '999 ms'],
                ],
            ],
        ];
        $parsedCrux = $service->parseGoogleLighthouseReport('https://example.com', 'mobile', $reportCrux, '2026-12-02 22:00:00');
        $this->assertSame('128 ms', $parsedCrux['inp']);
        $this->assertFalse($parsedCrux['is_estimated']);
        $this->assertTrue($parsedCrux['is_persistable']);

        // 2. Sem CrUX e sem interaction-to-next-paint, deve retornar 'N/A' (nunca max-potential-fid)
        $reportNoInp = [
            'lighthouseResult' => [
                'categories' => ['performance' => ['score' => 0.90]],
                'audits'     => [
                    'max-potential-fid' => ['displayValue' => '450 ms'],
                ],
            ],
        ];
        $parsedNoInp = $service->parseGoogleLighthouseReport('https://example.com', 'mobile', $reportNoInp, '2026-12-02 22:00:00');
        $this->assertSame('N/A', $parsedNoInp['inp']);
    }

    public function testAssetPipelineRejectsUnauthorizedRootsAndWrongExtensions(): void
    {
        $tmpDir = sys_get_temp_dir() . '/ds_seo_pipe_test_' . bin2hex(random_bytes(4));
        mkdir($tmpDir, 0755, true);
        $allowedRoot = $tmpDir . '/allowed';
        $forbiddenRoot = $tmpDir . '/secret';
        mkdir($allowedRoot, 0755, true);
        mkdir($forbiddenRoot, 0755, true);

        $validCss = $allowedRoot . '/app.css';
        $wrongExt = $allowedRoot . '/secret.env';
        $outsideCss = $forbiddenRoot . '/leak.css';
        file_put_contents($validCss, 'body { color: #fff; }');
        file_put_contents($wrongExt, 'DB_PASS=123');
        file_put_contents($outsideCss, 'body { background: red; }');

        try {
            $pipeline = new AssetPipeline(new NativeAssetMinifier(), $tmpDir . '/cache', '/assets/cache', [$allowedRoot]);
            $pipeline->enqueueCss($validCss);
            $pipeline->enqueueCss($wrongExt);
            $pipeline->enqueueCss($outsideCss);

            $this->assertCount(1, $pipeline->getCssFiles());
        } finally {
            foreach ([$validCss, $wrongExt, $outsideCss] as $f) {
                @unlink($f);
            }
            foreach (glob($tmpDir . '/cache/*') ?: [] as $cf) {
                @unlink($cf);
            }
            @rmdir($tmpDir . '/cache');
            @rmdir($allowedRoot);
            @rmdir($forbiddenRoot);
            @rmdir($tmpDir);
        }
    }

    public function testMiddlewaresImplementCoreMiddlewareInterface(): void
    {
        $redirectRepo = $this->createMock(RedirectRepositoryInterface::class);
        $redirectMw = new RedirectMiddleware(new RedirectResolver($redirectRepo), $redirectRepo);
        $seoMw = new SeoMiddleware(new HtmlOptimizer(), new SeoManager());

        $this->assertInstanceOf(MiddlewareInterface::class, $redirectMw);
        $this->assertInstanceOf(MiddlewareInterface::class, $seoMw);
    }

    public function testSeoManagerResetClearsMutableStateBetweenRequests(): void
    {
        $seo = new SeoManager();
        $seo->setTitle('Página A')
            ->setDescription('Desc A')
            ->setCanonical('https://example.com/a')
            ->addMeta('robots', 'noindex')
            ->addJsonLd(['@context' => 'https://schema.org', '@type' => 'WebPage']);

        $seo->reset();

        $this->assertSame('Domain System OS', $seo->getTitle());
        $tags = $seo->generateTags();
        $this->assertStringNotContainsString('Página A', $tags);
        $this->assertStringNotContainsString('Desc A', $tags);
        $this->assertStringNotContainsString('noindex', $tags);
        $this->assertStringNotContainsString('application/ld+json', $tags);
    }
}
