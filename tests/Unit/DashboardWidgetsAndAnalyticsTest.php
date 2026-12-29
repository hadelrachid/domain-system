<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Core\Http\Request;
use DomainSystem\Core\Http\Response;
use PDO;
use PHPUnit\Framework\TestCase;

final class DashboardWidgetsAndAnalyticsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (
            !class_exists(\DomainSystem\Plugins\analytics\Plugin::class)
            || !class_exists(\DomainSystem\Plugins\domain_drop\Widgets\DropshipWidgetProvider::class)
            || !class_exists(\DomainSystem\Plugins\commerce\Widgets\CommerceWidgetProvider::class)
            || !class_exists(\DomainSystem\Plugins\domain_blog\Widgets\BlogWidgetProvider::class)
        ) {
            $this->markTestSkipped('Plugins Ring 3 de widgets/analytics ausentes no ambiente core-isolated.');
        }
    }

    public function testAnalyticsMiddlewareInjectsTrackerOnlyOnPublicHtmlAndSkipsAdmin(): void
    {
        $mw = new \DomainSystem\Plugins\analytics\Middlewares\AnalyticsTrackerMiddleware(null);

        $publicReq = new Request([], [], ['REQUEST_URI' => '/produto/jaqueta', 'REQUEST_METHOD' => 'GET']);
        $publicRes = $mw->handle($publicReq, static fn () => new Response('<html><body><h1>Loja</h1></body></html>', 200, ['Content-Type' => 'text/html']));
        $this->assertStringContainsString('data-ds-analytics-tracker="1"', $publicRes->getContent());
        $this->assertStringContainsString('/api/analytics/track', $publicRes->getContent());

        $adminReq = new Request([], [], ['REQUEST_URI' => '/admin/dashboard', 'REQUEST_METHOD' => 'GET']);
        $adminRes = $mw->handle($adminReq, static fn () => new Response('<html><body><h1>Admin</h1></body></html>', 200, ['Content-Type' => 'text/html']));
        $this->assertStringNotContainsString('data-ds-analytics-tracker', $adminRes->getContent());
    }

    public function testAnalyticsTrackerRecordsHumanVisitsIgnoresBotsAndPopulatesWidget(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $controller = new \DomainSystem\Plugins\analytics\Controllers\TrackerController($pdo);

        // 1. Bot deve ser ignorado
        $botReq = (new Request([], [], ['REMOTE_ADDR' => '2001:4860:7:303::91', 'HTTP_USER_AGENT' => 'Mozilla/5.0 Chrome/120']))
            ->withJsonBody(['type' => 'pageview', 'source' => '/produto/teste']);
        $botRes = $controller->track($botReq);
        $this->assertStringContainsString('ignored_bot', $botRes->getContent());

        // 2. Humano real deve ser registrado
        $humanReq = (new Request([], [], ['REMOTE_ADDR' => '177.115.55.98', 'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/122.0']))
            ->withJsonBody(['type' => 'pageview', 'source' => '/produto/teste']);
        $humanRes = $controller->track($humanReq);
        $this->assertStringContainsString('"ok"', $humanRes->getContent());

        // 3. Widget deve refletir 1 visualização e 1 visitante único
        $widget = new \DomainSystem\Plugins\analytics\Widgets\AnalyticsWidgetProvider($pdo);
        $html = $widget->renderWidget('anl_pageviews_month');
        $this->assertStringContainsString('>1</h1>', $html);
        $this->assertStringContainsString('>1</span>', $html);
    }

    public function testDomainDropCommerceAndBlogWidgetsRenderCountsAndQuickLinks(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $pdo->exec("CREATE TABLE domain_drop_catalog (id INTEGER PRIMARY KEY, status TEXT)");
        $pdo->exec("INSERT INTO domain_drop_catalog (status) VALUES ('published'), ('published'), ('draft')");
        $pdo->exec("CREATE TABLE domain_drop_orders (id INTEGER PRIMARY KEY, status TEXT)");
        $pdo->exec("INSERT INTO domain_drop_orders (status) VALUES ('pending')");

        $dropWidget = new \DomainSystem\Plugins\domain_drop\Widgets\DropshipWidgetProvider($pdo);
        $dropHtml = $dropWidget->renderWidget('domain_drop_overview');
        $this->assertStringContainsString('/admin/dropship', $dropHtml);
        $this->assertStringContainsString('>2</div>', $dropHtml);
        $this->assertStringContainsString('>1</div>', $dropHtml);

        $pdo->exec("CREATE TABLE commerce_orders (id INTEGER PRIMARY KEY, status TEXT, total REAL, created_at DATETIME)");
        $now = date('Y-m-d H:i:s');
        $pdo->exec("INSERT INTO commerce_orders (status, total, created_at) VALUES ('paid', 199.90, '{$now}'), ('pending', 50.00, '{$now}')");

        $commWidget = new \DomainSystem\Plugins\commerce\Widgets\CommerceWidgetProvider($pdo);
        $commHtml = $commWidget->renderWidget('commerce_overview');
        $this->assertStringContainsString('R$ 199,90', $commHtml);
        $this->assertStringContainsString('/admin/commerce', $commHtml);

        $pdo->exec("CREATE TABLE blog_posts (id INTEGER PRIMARY KEY, status TEXT)");
        $pdo->exec("INSERT INTO blog_posts (status) VALUES ('published'), ('published'), ('published'), ('draft')");

        $blogWidget = new \DomainSystem\Plugins\domain_blog\Widgets\BlogWidgetProvider($pdo);
        $blogHtml = $blogWidget->renderWidget('domain_blog_overview');
        $this->assertStringContainsString('>3</div>', $blogHtml);
        $this->assertStringContainsString('/admin/blog/new', $blogHtml);
    }
}
