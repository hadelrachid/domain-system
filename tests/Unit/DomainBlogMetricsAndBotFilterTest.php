<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Core\Contracts\SessionManagerInterface;
use DomainSystem\Core\Http\Request;
use DomainSystem\Plugins\domain_blog\Blocks\BlockRendererRegistry;
use DomainSystem\Plugins\domain_blog\Controllers\BlogFrontController;
use DomainSystem\Plugins\domain_blog\DTO\BlogPostDto;
use DomainSystem\Plugins\domain_blog\Repositories\PdoBlogPostRepository;
use DomainSystem\Plugins\domain_blog\Services\BlogTrafficBotFilter;
use PDO;
use PHPUnit\Framework\TestCase;

final class DomainBlogMetricsAndBotFilterTest extends TestCase
{
    private ?string $originalUa = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (
            !class_exists(PdoBlogPostRepository::class)
            || !class_exists(BlogTrafficBotFilter::class)
            || !class_exists(BlogFrontController::class)
        ) {
            $this->markTestSkipped('Plugin domain_blog não está instalado no ambiente core-isolated.');
        }

        $this->originalUa = $_SERVER['HTTP_USER_AGENT'] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->originalUa === null) {
            unset($_SERVER['HTTP_USER_AGENT']);
        } else {
            $_SERVER['HTTP_USER_AGENT'] = $this->originalUa;
        }
        parent::tearDown();
    }

    public function testBotFilterDistinguishesCrawlersFromHumanBrowsers(): void
    {
        $this->assertTrue(BlogTrafficBotFilter::isBot(''));
        $this->assertTrue(BlogTrafficBotFilter::isBot('Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'));
        $this->assertTrue(BlogTrafficBotFilter::isBot('curl/8.4.0'));
        $this->assertTrue(BlogTrafficBotFilter::isBot('Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 HeadlessChrome/120.0.0.0 Safari/537.36'));

        $this->assertFalse(BlogTrafficBotFilter::isBot('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36'));
        $this->assertFalse(BlogTrafficBotFilter::isBot('Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1'));
    }

    public function testRepositoryAndFrontControllerTrackHumanViewsOfferClicksAndCtr(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $repo = new PdoBlogPostRepository($pdo);

        $pubId = $repo->save(new BlogPostDto(
            title: 'Guia Pen Drive 2TB',
            slug: 'guia-pen-drive-2tb',
            status: BlogPostDto::STATUS_PUBLISHED
        ));
        $draftId = $repo->save(new BlogPostDto(
            title: 'Rascunho Privado',
            slug: 'rascunho-privado',
            status: BlogPostDto::STATUS_DRAFT
        ));

        $controller = new BlogFrontController($repo, BlockRendererRegistry::createDefault());

        // 1. Bot deve ser ignorado silenciosamente (204) sem incrementar
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
        $botRes = $controller->trackEvent(new Request([], ['type' => 'view'], ['REQUEST_METHOD' => 'POST']), (string)$pubId);
        $this->assertSame(204, $botRes->getStatusCode());
        $afterBot = $repo->findById($pubId);
        $this->assertNotNull($afterBot);
        $this->assertSame(0, $afterBot->viewsCount);

        // 2. Leitores humanos incrementam views e cliques em ofertas
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36';
        for ($i = 0; $i < 4; $i++) {
            $res = $controller->trackEvent(new Request([], ['type' => 'view'], ['REQUEST_METHOD' => 'POST']), (string)$pubId);
            $this->assertSame(204, $res->getStatusCode());
        }
        $clickRes = $controller->trackEvent(new Request([], ['type' => 'offer_click'], ['REQUEST_METHOD' => 'POST']), (string)$pubId);
        $this->assertSame(204, $clickRes->getStatusCode());

        // 3. Tipo inválido retorna 400
        $badRes = $controller->trackEvent(new Request([], ['type' => 'invalid'], ['REQUEST_METHOD' => 'POST']), (string)$pubId);
        $this->assertSame(400, $badRes->getStatusCode());

        // 4. Rascunhos não acumulam métricas
        $controller->trackEvent(new Request([], ['type' => 'view'], ['REQUEST_METHOD' => 'POST']), (string)$draftId);
        $draftAfter = $repo->findById($draftId);
        $this->assertNotNull($draftAfter);
        $this->assertSame(0, $draftAfter->viewsCount);

        // 5. Verifica contadores finais e CTR (1 clique / 4 leituras = 25.0%)
        $pubAfter = $repo->findById($pubId);
        $this->assertNotNull($pubAfter);
        $this->assertSame(4, $pubAfter->viewsCount);
        $this->assertSame(1, $pubAfter->offerClicksCount);
        $this->assertSame(25.0, $pubAfter->getOfferCtrPercent());

        // 6. Visita do admin logado via SessionManagerInterface é ignorada automaticamente
        $adminSession = $this->createMock(SessionManagerInterface::class);
        $adminSession->method('get')->willReturnCallback(static fn (string $k, mixed $d = null): mixed => $k === 'role' ? 'admin' : $d);
        $adminController = new BlogFrontController($repo, BlockRendererRegistry::createDefault(), null, null, null, null, $adminSession);
        $adminRes = $adminController->trackEvent(new Request([], ['type' => 'view'], ['REQUEST_METHOD' => 'POST']), (string)$pubId);
        $this->assertSame(204, $adminRes->getStatusCode());
        $afterAdmin = $repo->findById($pubId);
        $this->assertNotNull($afterAdmin);
        $this->assertSame(4, $afterAdmin->viewsCount);

        // 7. Reset de métricas zera leituras e cliques
        $this->assertSame(1, $repo->resetMetrics());
        $afterReset = $repo->findById($pubId);
        $this->assertNotNull($afterReset);
        $this->assertSame(0, $afterReset->viewsCount);
        $this->assertSame(0, $afterReset->offerClicksCount);
        $this->assertSame(0.0, $afterReset->getOfferCtrPercent());
    }
}
