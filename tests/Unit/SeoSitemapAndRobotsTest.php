<?php

declare(strict_types=1);

namespace Tests\Unit;

use DOMDocument;
use DomainSystem\Core\Contracts\OsRuntimeInterface;
use DomainSystem\Core\Http\Request;
use DomainSystem\Plugins\seo\Controllers\SeoPublicFeedController;
use DomainSystem\Plugins\seo\Services\RobotsTxtGenerator;
use DomainSystem\Plugins\seo\Services\XmlSitemapGenerator;
use PHPUnit\Framework\TestCase;

final class SeoSitemapAndRobotsTest extends TestCase
{
    public function testXmlSitemapIsWellFormedEscapedAndDeduplicated(): void
    {
        $generator = new XmlSitemapGenerator();

        $xml = $generator->generateXml([
            [
                'loc'        => 'https://rachidd.xyz/',
                'lastmod'    => '2026-12-01 18:30:00',
                'changefreq' => 'daily',
                'priority'   => 1.0,
            ],
            // Duplicada — deve ser ignorada
            [
                'loc'        => 'https://rachidd.xyz/',
                'changefreq' => 'weekly',
                'priority'   => 0.5,
            ],
            // Com caracteres especiais (&) que exigem ENT_XML1
            [
                'loc'        => 'https://rachidd.xyz/loja?cat=Casa&sort=preco',
                'lastmod'    => '2026-12-01',
                'changefreq' => 'weekly',
                'priority'   => 0.8,
            ],
            // Inválida (javascript:) — deve ser descartada
            [
                'loc'        => 'javascript:alert(1)',
                'priority'   => 0.9,
            ],
            // Inválida (relativa) — deve ser descartada
            [
                'loc'        => '/admin',
            ],
        ]);

        // Valida XML bem-formado com DOMDocument estrito
        $dom = new DOMDocument();
        $this->assertTrue($dom->loadXML($xml), 'Sitemap XML não é bem-formado.');

        $urls = $dom->getElementsByTagName('url');
        $this->assertSame(2, $urls->length);

        $this->assertStringContainsString('<loc>https://rachidd.xyz/</loc>', $xml);
        $this->assertStringContainsString('<loc>https://rachidd.xyz/loja?cat=Casa&amp;sort=preco</loc>', $xml);
        $this->assertStringContainsString('<lastmod>2026-12-01</lastmod>', $xml);
        $this->assertStringContainsString('<priority>1.0</priority>', $xml);
        $this->assertStringNotContainsString('javascript:', $xml);
        $this->assertStringNotContainsString('/admin', $xml);
    }

    public function testRobotsTxtBlocksPrivateRoutesAndIncludesSitemap(): void
    {
        $generator = new RobotsTxtGenerator();
        $txt = $generator->generate('https://rachidd.xyz/', ['/painel-secreto', 'temp']);

        $this->assertStringContainsString("User-agent: *\nAllow: /", $txt);
        $this->assertStringContainsString("Disallow: /admin\n", $txt);
        $this->assertStringContainsString("Disallow: /login\n", $txt);
        $this->assertStringContainsString("Disallow: /checkout\n", $txt);
        $this->assertStringContainsString("Disallow: /minha-conta\n", $txt);
        $this->assertStringContainsString("Disallow: /api\n", $txt);
        $this->assertStringContainsString("Disallow: /webhook\n", $txt);
        $this->assertStringContainsString("Disallow: /painel-secreto\n", $txt);
        $this->assertStringContainsString("Disallow: /temp\n", $txt);
        $this->assertStringContainsString("Sitemap: https://rachidd.xyz/sitemap.xml\n", $txt);
    }

    public function testSeoPublicFeedControllerCollectsHookEntriesAndSetsHeaders(): void
    {
        $fakeRuntime = new class implements OsRuntimeInterface {
            public function getLink(string $linkName) { return null; }
            public function contributeTo(string $slotName, mixed $payload): void {}
            public function onHook(string $hookName, callable $callback, int $priority = 0): void {}
            public function dispatchHook(string $hookName, mixed ...$payload): void {}
            public function applyFilter(string $filterName, mixed $value, mixed ...$args): mixed
            {
                if ($filterName === 'seo.sitemap.collect' && is_array($value)) {
                    $base = (string)($args[0] ?? 'https://rachidd.xyz');
                    $value[] = [
                        'loc'        => $base . '/produto/lampada-led-smart',
                        'lastmod'    => '2026-12-01',
                        'changefreq' => 'daily',
                        'priority'   => '0.8',
                    ];
                    $value[] = [
                        'loc'        => $base . '/cursos/arquitetura-solid',
                        'changefreq' => 'weekly',
                        'priority'   => '0.8',
                    ];
                }
                if ($filterName === 'seo.robots.disallow' && is_array($value)) {
                    $value[] = '/rascunhos';
                }
                return $value;
            }
            public function bind(string $abstract, callable|string $concrete): void {}
            public function singleton(string $abstract, callable|string $concrete): void {}
            public function make(string $class) { return null; }
            public function has(string $abstract): bool { return false; }
            public function hasLink(string $linkName): bool { return false; }
            public function registerCapability(string $slug, string $context = ''): void {}
        };

        $controller = new SeoPublicFeedController(
            new XmlSitemapGenerator(),
            new RobotsTxtGenerator(),
            $fakeRuntime
        );

        $prevHost = $_SERVER['HTTP_HOST'] ?? null;
        $prevHttps = $_SERVER['HTTPS'] ?? null;
        $_SERVER['HTTP_HOST'] = 'rachidd.xyz';
        $_SERVER['HTTPS'] = 'on';

        try {
            $req = new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/sitemap.xml', 'HTTP_HOST' => 'rachidd.xyz', 'HTTPS' => 'on']);
            $sitemapResp = $controller->sitemap($req);
            $this->assertSame(200, $sitemapResp->getStatusCode());
            $this->assertStringContainsString('application/xml', (string)$sitemapResp->getHeader('Content-Type'));

            $dom = new DOMDocument();
            $this->assertTrue($dom->loadXML($sitemapResp->getContent()));
            $this->assertSame(3, $dom->getElementsByTagName('url')->length);
            $this->assertStringContainsString('/produto/lampada-led-smart', $sitemapResp->getContent());
            $this->assertStringContainsString('/cursos/arquitetura-solid', $sitemapResp->getContent());

            $robotsReq = new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/robots.txt', 'HTTP_HOST' => 'rachidd.xyz', 'HTTPS' => 'on']);
            $robotsResp = $controller->robots($robotsReq);
            $this->assertSame(200, $robotsResp->getStatusCode());
            $this->assertStringContainsString('text/plain', (string)$robotsResp->getHeader('Content-Type'));
            $this->assertStringContainsString('Disallow: /rascunhos', $robotsResp->getContent());
            $this->assertStringContainsString('Sitemap: https://rachidd.xyz/sitemap.xml', $robotsResp->getContent());
        } finally {
            if ($prevHost === null) { unset($_SERVER['HTTP_HOST']); } else { $_SERVER['HTTP_HOST'] = $prevHost; }
            if ($prevHttps === null) { unset($_SERVER['HTTPS']); } else { $_SERVER['HTTPS'] = $prevHttps; }
        }
    }
}
