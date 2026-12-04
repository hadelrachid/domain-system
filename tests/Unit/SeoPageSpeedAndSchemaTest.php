<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\seo\Services\RobotsTxtGenerator;
use DomainSystem\Plugins\seo\Services\SchemaOrgBuilder;
use DomainSystem\Plugins\seo\Services\SeoManager;
use PHPUnit\Framework\TestCase;

final class SeoPageSpeedAndSchemaTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(SchemaOrgBuilder::class) || !class_exists(SeoManager::class) || !class_exists(RobotsTxtGenerator::class)) {
            $this->markTestSkipped('Plugin seo não está disponível no ambiente isolado.');
        }
    }

    public function testSchemaOrgBuilderBuildsWebSiteWithSearchAction(): void
    {
        $builder = new SchemaOrgBuilder();
        $schema = $builder->buildWebSite([
            'name'                => 'RachidD.com',
            'url'                 => 'https://rachidd.com',
            'search_url_template' => 'https://rachidd.com/loja?q={search_term_string}',
        ]);

        $this->assertSame('https://schema.org', $schema['@context']);
        $this->assertSame('WebSite', $schema['@type']);
        $this->assertSame('RachidD.com', $schema['name']);
        $this->assertSame('SearchAction', $schema['potentialAction']['@type']);
        $this->assertSame('https://rachidd.com/loja?q={search_term_string}', $schema['potentialAction']['target']['urlTemplate']);
        $this->assertSame('required name=search_term_string', $schema['potentialAction']['query-input']);
    }

    public function testSeoManagerTracksSocialCardDescriptionAndJsonLdState(): void
    {
        $seo = new SeoManager();
        $this->assertFalse($seo->hasSocialCard());
        $this->assertFalse($seo->hasJsonLd());
        $this->assertSame('', $seo->getDescription());

        $seo->setDescription('Curadoria especializada')
            ->setSocialCard(['title' => 'RachidD.com', 'url' => 'https://rachidd.com'])
            ->addJsonLd(['@context' => 'https://schema.org', '@type' => 'Organization', 'name' => 'RachidD.com']);

        $this->assertSame('Curadoria especializada', $seo->getDescription());
        $this->assertTrue($seo->hasSocialCard());
        $this->assertTrue($seo->hasJsonLd());

        $seo->reset();
        $this->assertFalse($seo->hasSocialCard());
        $this->assertFalse($seo->hasJsonLd());
        $this->assertSame('', $seo->getDescription());
    }

    public function testRobotsTxtDisallowsAuthAndCronTickRoutes(): void
    {
        $robots = (new RobotsTxtGenerator())->generate('https://rachidd.com');

        foreach (['/entrar', '/cadastro', '/sair', '/dropship/cron-tick', 'Sitemap: https://rachidd.com/sitemap.xml'] as $expected) {
            $this->assertStringContainsString($expected, $robots);
        }
    }

    public function testSeoMiddlewareWrapsHtmlFragmentUsingRealCoreRequestInput(): void
    {
        $optimizer = new \DomainSystem\Plugins\seo\Services\HtmlOptimizer();
        $seo = new SeoManager();
        $events = new \DomainSystem\Core\Events\EventDispatcher();

        $receivedCat = null;
        $events->addListener('theme.layout.data', static function (array $data) use (&$receivedCat): array {
            $receivedCat = $data['current_cat'] ?? null;
            $data['current_dept_code'] = 'tech';
            return $data;
        });

        $middleware = new \DomainSystem\Plugins\seo\Middlewares\SeoMiddleware($optimizer, $seo, $events, null);
        $request = new \DomainSystem\Core\Http\Request(
            ['cat' => 'Eletrônicos', 'q' => 'fone'],
            [],
            ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/loja?cat=Eletr%C3%B4nicos&q=fone']
        );

        $response = $middleware->handle(
            $request,
            static fn (): \DomainSystem\Core\Http\Response => new \DomainSystem\Core\Http\Response('<section>CONTEUDO_TESTE</section>')
        );

        $this->assertInstanceOf(\DomainSystem\Core\Http\Response::class, $response);
        $this->assertSame('Eletrônicos', $receivedCat);
        $this->assertStringContainsString('<html', $response->getContent());
        $this->assertStringContainsString('CONTEUDO_TESTE', $response->getContent());
    }

    public function testExtractGoogleApiErrorMessageExplainsPermissionDeniedAndQuota(): void
    {
        $body403 = json_encode([
            'error' => [
                'code'    => 403,
                'message' => 'Permission denied on the service.',
                'status'  => 'PERMISSION_DENIED',
            ],
        ]);

        $msg403 = \DomainSystem\Plugins\seo\Services\PageSpeedAuditService::extractGoogleApiErrorMessage((string)$body403, 403);
        $this->assertStringContainsString('HTTP 403', $msg403);
        $this->assertStringContainsString('PageSpeed Insights API', $msg403);
        $this->assertStringContainsString('HTTP Referrer', $msg403);

        $msg429 = \DomainSystem\Plugins\seo\Services\PageSpeedAuditService::extractGoogleApiErrorMessage('{}', 429);
        $this->assertStringContainsString('HTTP 429', $msg429);
    }
}
