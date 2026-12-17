<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Core\Contracts\OsRuntimeInterface;
use DomainSystem\Core\Http\Request;
use PHPUnit\Framework\TestCase;

final class AgentReadinessEndpointsTest extends TestCase
{
    public function testRobotsTxtEmitsContentSignalAndMediaAllow(): void
    {
        if (!class_exists(\DomainSystem\Plugins\seo\Services\RobotsTxtGenerator::class)) {
            $this->markTestSkipped('Plugin seo indisponível no modo Core OS Isolado.');
        }

        $gen = new \DomainSystem\Plugins\seo\Services\RobotsTxtGenerator();
        $txt = $gen->generate('https://rachidd.com');

        $this->assertStringContainsString('Content-Signal: search=yes, ai-input=yes, ai-train=no', $txt);
        $this->assertStringContainsString('Allow: /api/media/', $txt);
        $this->assertStringContainsString('Disallow: /admin', $txt);
        $this->assertStringContainsString('Sitemap: https://rachidd.com/sitemap.xml', $txt);
    }

    public function testLlmsTxtReturnsDynamicMarkdownWithProductsAndBlog(): void
    {
        if (
            !class_exists(\DomainSystem\Plugins\seo\Controllers\SeoPublicFeedController::class)
            || !interface_exists(\DomainSystem\Plugins\seo\Contracts\SitemapGeneratorInterface::class)
            || !class_exists(\DomainSystem\Plugins\seo\Services\RobotsTxtGenerator::class)
        ) {
            $this->markTestSkipped('Plugin seo indisponível no modo Core OS Isolado.');
        }

        $runtime = $this->createMock(OsRuntimeInterface::class);
        $runtime->method('applyFilter')->willReturn([
            ['loc' => 'https://rachidd.com/loja'],
            ['loc' => 'https://rachidd.com/produto/macacao-fitness-canelado'],
            ['loc' => 'https://rachidd.com/blog/como-escolher-look-fitness'],
        ]);

        $controller = new \DomainSystem\Plugins\seo\Controllers\SeoPublicFeedController(
            sitemapGenerator: $this->createMock(\DomainSystem\Plugins\seo\Contracts\SitemapGeneratorInterface::class),
            robotsGenerator: new \DomainSystem\Plugins\seo\Services\RobotsTxtGenerator(),
            runtime: $runtime,
            cacheDir: null
        );

        $req = new Request([], [], [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI'    => '/llms.txt',
            'HTTP_HOST'      => 'rachidd.com',
            'HTTPS'          => 'on',
        ]);

        $resp = $controller->llmsTxt($req);
        $this->assertSame(200, $resp->getStatusCode());
        $body = $resp->getContent();
        $this->assertStringContainsString('# ', $body);
        $this->assertStringContainsString('/sitemap.xml', $body);
        $this->assertStringContainsString('/.well-known/mcp/server-card.json', $body);
        $this->assertStringContainsString('## Featured Products', $body);
        $this->assertStringContainsString('https://rachidd.com/produto/macacao-fitness-canelado', $body);
        $this->assertStringContainsString('## Blog & Guides', $body);
        $this->assertStringContainsString('https://rachidd.com/blog/como-escolher-look-fitness', $body);
    }

    public function testMcpServerCardExposesPublicDiscoveryWithoutSecrets(): void
    {
        if (!class_exists(\DomainSystem\Plugins\domain_mcp\Controllers\McpEndpointController::class)) {
            $this->markTestSkipped('Plugin domain_mcp indisponível no modo Core OS Isolado.');
        }

        $controller = new \DomainSystem\Plugins\domain_mcp\Controllers\McpEndpointController(
            tokenStore: $this->createMock(\DomainSystem\Plugins\domain_mcp\Contracts\McpTokenStoreInterface::class),
            rateLimiter: $this->createMock(\DomainSystem\Plugins\domain_mcp\Contracts\McpRateLimiterInterface::class),
            dispatcher: new \DomainSystem\Plugins\domain_mcp\Services\McpJsonRpcDispatcher(
                new \DomainSystem\Plugins\domain_mcp\Services\McpRegistry()
            ),
            auditLogger: $this->createMock(\DomainSystem\Plugins\domain_mcp\Contracts\McpAuditLoggerInterface::class)
        );

        $req = new Request([], [], [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI'    => '/.well-known/mcp/server-card.json',
            'HTTP_HOST'      => 'rachidd.com',
            'HTTPS'          => 'on',
        ]);

        $resp = $controller->serverCard($req);
        $this->assertSame(200, $resp->getStatusCode());
        $data = json_decode($resp->getContent(), true);
        $this->assertIsArray($data);
        $this->assertSame('DomainSystem MCP Server', $data['serverInfo']['name'] ?? '');
        $this->assertSame('2025-03-26', $data['protocolVersion'] ?? '');
        $this->assertSame('streamable-http', $data['transport']['type'] ?? '');
        $this->assertStringEndsWith('/api/mcp', (string)($data['transport']['endpoint'] ?? ''));
        $this->assertSame('bearer', $data['authentication']['type'] ?? '');
        $this->assertStringNotContainsString('dsmcp_', $resp->getContent());
    }

    public function testSeoMiddlewareAdvertisesLinkHeadersOnHomeAndServesMarkdownWhenRequested(): void
    {
        if (
            !class_exists(\DomainSystem\Plugins\seo\Middlewares\SeoMiddleware::class)
            || !interface_exists(\DomainSystem\Plugins\seo\Contracts\HtmlOptimizerInterface::class)
            || !interface_exists(\DomainSystem\Plugins\seo\Contracts\SeoManagerInterface::class)
        ) {
            $this->markTestSkipped('Plugin seo indisponível no modo Core OS Isolado.');
        }

        $optimizer = $this->createMock(\DomainSystem\Plugins\seo\Contracts\HtmlOptimizerInterface::class);
        $optimizer->method('compressHtml')->willReturnCallback(static fn (string $h): string => $h);
        $seoMgr = $this->createMock(\DomainSystem\Plugins\seo\Contracts\SeoManagerInterface::class);

        $mw = new \DomainSystem\Plugins\seo\Middlewares\SeoMiddleware($optimizer, $seoMgr);

        // 1. Navegador normal recebe HTML + header Link + Vary: Accept
        $htmlReq = new Request([], [], [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI'    => '/',
            'HTTP_HOST'      => 'rachidd.com',
            'HTTPS'          => 'on',
            'HTTP_ACCEPT'    => 'text/html,application/xhtml+xml,*/*;q=0.8',
        ]);
        $htmlResp = $mw->handle($htmlReq, static fn (): \DomainSystem\Core\Http\Response =>
            new \DomainSystem\Core\Http\Response('<!DOCTYPE html><html><body>Home</body></html>', 200, ['Content-Type' => 'text/html; charset=UTF-8'])
        );
        $this->assertSame(200, $htmlResp->getStatusCode());
        $this->assertStringContainsString('</llms.txt>; rel="describedby"', (string)$htmlResp->getHeader('Link'));
        $this->assertSame('Accept', (string)$htmlResp->getHeader('Vary'));

        // 2. Agente pedindo Accept: text/markdown recebe Markdown limpo
        $mdReq = new Request([], [], [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI'    => '/',
            'HTTP_HOST'      => 'rachidd.com',
            'HTTPS'          => 'on',
            'HTTP_ACCEPT'    => 'text/markdown',
        ]);
        $mdResp = $mw->handle($mdReq, static fn (): \DomainSystem\Core\Http\Response =>
            new \DomainSystem\Core\Http\Response('<html>Should not be called</html>', 200)
        );
        $this->assertSame(200, $mdResp->getStatusCode());
        $this->assertStringContainsString('text/markdown', (string)$mdResp->getHeader('Content-Type'));
        $this->assertStringContainsString('# ', $mdResp->getContent());
        $this->assertStringContainsString('/llms.txt', $mdResp->getContent());
    }
}
