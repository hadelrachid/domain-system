<?php

declare(strict_types=1);

namespace DomainSystem\Tests\Unit;

use DomainSystem\Core\Http\Request;
use DomainSystem\Plugins\nobreak_shield\Services\TrafficGuardService;
use PHPUnit\Framework\TestCase;

class NoBreakTrafficGuardAndCrawlResilienceTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/ds_nobreak_test_' . uniqid('', true);
        mkdir($this->tmpDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
        parent::tearDown();
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $this->removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    public function testBadBotsAreBlockedImmediatelyWith403WhileGooglebotIsAllowed(): void
    {
        $guard = new TrafficGuardService($this->tmpDir, 25, 60, 15, 8, 16);

        $badResp = $guard->inspect('/produto/calca-montaria', 'GET', '45.10.20.30', 'Mozilla/5.0 (compatible; Bytespider; https://zhanzhang.toutiao.com/)');
        $this->assertNotNull($badResp);
        $this->assertSame(403, $badResp->getStatusCode());

        $ahrefsResp = $guard->inspect('/loja', 'GET', '45.10.20.31', 'Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)');
        $this->assertNotNull($ahrefsResp);
        $this->assertSame(403, $ahrefsResp->getStatusCode());

        $googleResp = $guard->inspect('/produto/calca-montaria', 'GET', '66.249.73.237', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)');
        $this->assertNull($googleResp, 'Googlebot nunca pode receber 403');
        $guard->releaseSlot();
    }

    public function testGooglebotRateLimitReturns429WithRetryAfterHeader(): void
    {
        $guard = new TrafficGuardService($this->tmpDir, 2, 60, 15, 8, 16);
        $ua = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

        $this->assertNull($guard->inspect('/produto/item-1', 'GET', '66.249.73.10', $ua));
        $guard->releaseSlot();
        $this->assertNull($guard->inspect('/produto/item-2', 'GET', '66.249.73.10', $ua));
        $guard->releaseSlot();

        $throttled = $guard->inspect('/produto/item-3', 'GET', '66.249.73.10', $ua);
        $this->assertNotNull($throttled);
        $this->assertSame(429, $throttled->getStatusCode());
        $this->assertSame('30', $throttled->getHeader('Retry-After'));
    }

    public function testConcurrencySemaphoreReturns503WaitingRoomWhenAllSlotsAreBusy(): void
    {
        $guard1 = new TrafficGuardService($this->tmpDir, 25, 60, 15, 1, 1);
        $guard2 = new TrafficGuardService($this->tmpDir, 25, 60, 15, 1, 1);

        // Slot 0 ocupado por um visitante humano
        $this->assertNull($guard1->inspect('/produto/calca-montaria', 'GET', '189.10.10.1', 'Mozilla/5.0 Chrome/120.0'));

        // Segundo visitante simultâneo quando maxSlots = 1 recebe Sala de Espera 503 + Retry-After
        $waiting = $guard2->inspect('/produto/calca-montaria', 'GET', '189.10.10.2', 'Mozilla/5.0 Chrome/120.0');
        $this->assertNotNull($waiting);
        $this->assertSame(503, $waiting->getStatusCode());
        $this->assertSame('5', $waiting->getHeader('Retry-After'));
        $this->assertStringContainsString('fila automática', $waiting->getContent());

        // Ao liberar slot do primeiro, o segundo passa livremente
        $guard1->releaseSlot();
        $this->assertNull($guard2->inspect('/produto/calca-montaria', 'GET', '189.10.10.2', 'Mozilla/5.0 Chrome/120.0'));
        $guard2->releaseSlot();
    }

    public function testWebhooksAdminAndRobotsAreExemptFromTrafficGuard(): void
    {
        $guard = new TrafficGuardService($this->tmpDir, 1, 1, 1, 1, 1);

        $this->assertNull($guard->inspect('/webhook/stripe', 'POST', '54.187.174.169', 'Stripe/1.0'));
        $this->assertNull($guard->inspect('/webhook/stripe', 'POST', '54.187.174.169', 'Stripe/1.0'));
        $this->assertNull($guard->inspect('/robots.txt', 'GET', '66.249.73.237', 'Bytespider'));
        $this->assertNull($guard->inspect('/produto/abc', 'GET', '10.0.0.1', 'Bytespider', true));

        // Red-Team C-4: /webhook/fake e /admin/login (não autenticado) NÃO são isentos!
        $fakeWebhook = $guard->inspect('/webhook/fake', 'POST', '45.10.10.1', 'Bytespider');
        $this->assertNotNull($fakeWebhook);
        $this->assertSame(403, $fakeWebhook->getStatusCode());

        // Red-Team H-3: Spoofing "Bytespider Googlebot" continua bloqueado com 403
        $spoofedBad = $guard->inspect('/produto/x', 'GET', '45.10.10.2', 'Bytespider Googlebot/2.1');
        $this->assertNotNull($spoofedBad);
        $this->assertSame(403, $spoofedBad->getStatusCode());

        // Red-Team H-3: Spoofing "Googlebot" em /admin/login respeita sensitiveLimitPerMin (1), não goodBotLimit (25)
        $guardSensitive = new TrafficGuardService($this->tmpDir . '/sens', 25, 60, 1, 8, 16);
        $this->assertNull($guardSensitive->inspect('/admin/login', 'GET', '45.10.10.3', 'Googlebot/2.1'));
        $guardSensitive->releaseSlot();
        $rSens2 = $guardSensitive->inspect('/admin/login', 'GET', '45.10.10.3', 'Googlebot/2.1');
        $this->assertNotNull($rSens2);
        $this->assertSame(429, $rSens2->getStatusCode());

        // Red-Team H-2: Garbage collection remove arquivos rl_*.dat expirados
        $oldFile = $this->tmpDir . '/rl_expired_test.dat';
        file_put_contents($oldFile, '100:1');
        touch($oldFile, time() - 600);
        $pruned = $guard->pruneExpiredRateFiles(300, 100);
        $this->assertGreaterThanOrEqual(1, $pruned);
        $this->assertFileDoesNotExist($oldFile);
    }

    public function testRobotsTxtAndSitemapFileCacheWith304NotModified(): void
    {
        if (
            !class_exists(\DomainSystem\Plugins\seo\Services\RobotsTxtGenerator::class)
            || !class_exists(\DomainSystem\Plugins\seo\Controllers\SeoPublicFeedController::class)
        ) {
            $this->markTestSkipped('Plugin seo não presente no ambiente core-isolated.');
        }

        $robots = (new \DomainSystem\Plugins\seo\Services\RobotsTxtGenerator())->generate('https://rachidd.com');
        $this->assertStringContainsString('Disallow: /carrinho', $robots);
        $this->assertStringContainsString('Disallow: /i18n/', $robots);
        $this->assertStringContainsString('Disallow: /*?redirect=', $robots);
        $this->assertStringContainsString('Sitemap: https://rachidd.com/sitemap.xml', $robots);

        $callCount = 0;
        $runtime = $this->createMock(\DomainSystem\Core\Contracts\OsRuntimeInterface::class);
        $runtime->method('applyFilter')->willReturnCallback(function (string $hook, $val) use (&$callCount) {
            $callCount++;
            return $val;
        });

        $cacheDir = $this->tmpDir . '/seo_cache';
        $ctrl = new \DomainSystem\Plugins\seo\Controllers\SeoPublicFeedController(
            new \DomainSystem\Plugins\seo\Services\XmlSitemapGenerator(),
            new \DomainSystem\Plugins\seo\Services\RobotsTxtGenerator(),
            $runtime,
            null,
            $cacheDir,
            900
        );

        $req1 = new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/sitemap.xml', 'HTTP_HOST' => 'rachidd.com']);
        $res1 = $ctrl->sitemap($req1);
        $this->assertSame(200, $res1->getStatusCode());
        $etag = $res1->getHeader('ETag');
        $this->assertNotEmpty($etag);
        $this->assertSame(1, $callCount);

        // 2ª chamada vem do cache em arquivo sem rodar query/filter no banco
        $res2 = $ctrl->sitemap($req1);
        $this->assertSame(200, $res2->getStatusCode());
        $this->assertSame(1, $callCount, '2ª chamada ao sitemap.xml deve usar o cache em disco');

        // 3ª chamada com If-None-Match devolve 304 Not Modified
        $req3 = new Request([], [], [
            'REQUEST_METHOD'     => 'GET',
            'REQUEST_URI'        => '/sitemap.xml',
            'HTTP_HOST'          => 'rachidd.com',
            'HTTP_IF_NONE_MATCH' => $etag,
        ]);
        $res3 = $ctrl->sitemap($req3);
        $this->assertSame(304, $res3->getStatusCode());
        $this->assertSame('', $res3->getContent());
    }

    public function testTrafficGuardFiresAlertEmailOncePerCooldownWindowOn429And503(): void
    {
        $alerts = [];
        $callback = static function (string $eventKey, array $ctx) use (&$alerts): void {
            $alerts[] = ['event' => $eventKey, 'ctx' => $ctx];
        };

        $guard1 = new TrafficGuardService($this->tmpDir, 1, 60, 15, 1, 1, $callback, 900);
        $ua = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

        // 1ª req passa
        $this->assertNull($guard1->inspect('/produto/a', 'GET', '66.249.73.50', $ua));
        $guard1->releaseSlot();

        // 2ª e 3ª reqs estouram 429 — mas alerta só pode disparar 1 vez (cooldown 15 min)
        $r2 = $guard1->inspect('/produto/b', 'GET', '66.249.73.50', $ua);
        $r3 = $guard1->inspect('/produto/c', 'GET', '66.249.73.50', $ua);
        $this->assertSame(429, $r2->getStatusCode());
        $this->assertSame(429, $r3->getStatusCode());
        $this->assertCount(1, $alerts, 'Cooldown deve impedir flood de e-mails durante rajada 429');
        $this->assertSame('rate_limit_429', $alerts[0]['event']);
        $this->assertSame('/produto/b', $alerts[0]['ctx']['uri']);

        // Agora testa 503 (Sala de Espera / Semáforo cheio)
        $guardA = new TrafficGuardService($this->tmpDir, 25, 60, 15, 1, 1, $callback, 900);
        $guardB = new TrafficGuardService($this->tmpDir, 25, 60, 15, 1, 1, $callback, 900);
        $this->assertNull($guardA->inspect('/produto/x', 'GET', '189.20.20.1', 'Mozilla/5.0 Chrome/120.0'));
        $r503 = $guardB->inspect('/produto/y', 'GET', '189.20.20.2', 'Mozilla/5.0 Chrome/120.0');
        $guardA->releaseSlot();

        $this->assertSame(503, $r503->getStatusCode());
        $this->assertCount(2, $alerts);
        $this->assertSame('concurrency_503', $alerts[1]['event']);
        $this->assertSame(503, $alerts[1]['ctx']['status']);
    }

    public function testBotIdentityVerifierValidatesLegitimateAndSpoofedGooglebotAndBingbot(): void
    {
        $rdns = static function (string $ip): string {
            return match ($ip) {
                '35.190.10.5'  => 'crawl-35-190-10-5.googlebot.com',
                '20.15.10.8'   => 'msnbot-20-15-10-8.search.msn.com',
                '45.10.20.99'  => 'vps-attacker.example.net',
                '185.10.20.99' => 'crawl-fake.googlebot.com', // rDNS falso sem forward match!
                default        => $ip,
            };
        };
        $fdns = static function (string $host): array {
            return match ($host) {
                'crawl-35-190-10-5.googlebot.com' => ['35.190.10.5'],
                'msnbot-20-15-10-8.search.msn.com' => ['20.15.10.8'],
                'crawl-fake.googlebot.com' => ['66.249.66.1'], // Não bate com 185.10.20.99!
                default => [],
            };
        };

        $verifier = new \DomainSystem\Plugins\nobreak_shield\Services\BotIdentityVerifier(
            $this->tmpDir . '/bot_id',
            86400,
            $rdns,
            $fdns,
            true
        );

        // 1. Googlebot legítimo (CIDR oficial e FCrDNS)
        $this->assertSame(
            \DomainSystem\Plugins\nobreak_shield\Contracts\BotIdentityVerifierInterface::STATUS_VERIFIED_GOOD_BOT,
            $verifier->verify('66.249.73.237', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)')
        );
        $this->assertSame(
            \DomainSystem\Plugins\nobreak_shield\Contracts\BotIdentityVerifierInterface::STATUS_VERIFIED_GOOD_BOT,
            $verifier->verify('35.190.10.5', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)')
        );

        // 2. Bingbot legítimo (CIDR oficial e FCrDNS)
        $this->assertSame(
            \DomainSystem\Plugins\nobreak_shield\Contracts\BotIdentityVerifierInterface::STATUS_VERIFIED_GOOD_BOT,
            $verifier->verify('40.77.167.42', 'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)')
        );
        $this->assertSame(
            \DomainSystem\Plugins\nobreak_shield\Contracts\BotIdentityVerifierInterface::STATUS_VERIFIED_GOOD_BOT,
            $verifier->verify('20.15.10.8', 'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)')
        );

        // 3. Googlebot falsificado (IP comum e IP com rDNS forjado sem forward match)
        $this->assertSame(
            \DomainSystem\Plugins\nobreak_shield\Contracts\BotIdentityVerifierInterface::STATUS_SPOOFED_BOT,
            $verifier->verify('45.10.20.99', 'Mozilla/5.0 (compatible; Googlebot/2.1)')
        );
        $this->assertSame(
            \DomainSystem\Plugins\nobreak_shield\Contracts\BotIdentityVerifierInterface::STATUS_SPOOFED_BOT,
            $verifier->verify('185.10.20.99', 'Mozilla/5.0 (compatible; Googlebot/2.1)')
        );

        // 4. Bingbot falsificado
        $this->assertSame(
            \DomainSystem\Plugins\nobreak_shield\Contracts\BotIdentityVerifierInterface::STATUS_SPOOFED_BOT,
            $verifier->verify('45.10.20.99', 'Mozilla/5.0 (compatible; bingbot/2.0)')
        );

        // 5. Spoofed Googlebot recebe limite estrito (sensitiveLimit=1), não goodBotLimit (25), e não rouba slot de bot legítimo!
        $guardSpoof = new TrafficGuardService($this->tmpDir . '/spoof', 25, 60, 1, 1, 2, null, 900, $verifier);
        $guardReal  = new TrafficGuardService($this->tmpDir . '/spoof', 25, 60, 1, 1, 2, null, 900, $verifier);

        $this->assertNull($guardSpoof->inspect('/produto/a', 'GET', '45.10.20.99', 'Googlebot/2.1'));
        // Enquanto o spoofed segura um slot anônimo, o Googlebot REAL consegue seu slot de bot sem sofrer 503!
        $this->assertNull($guardReal->inspect('/produto/b', 'GET', '66.249.73.237', 'Googlebot/2.1'));
        $guardReal->releaseSlot();
        $guardSpoof->releaseSlot();

        // 2ª requisição do spoofed estoura sensitiveLimitPerMin=1 com 429
        $throttledSpoof = $guardSpoof->inspect('/produto/c', 'GET', '45.10.20.99', 'Googlebot/2.1');
        $this->assertNotNull($throttledSpoof);
        $this->assertSame(429, $throttledSpoof->getStatusCode());
    }

    public function testSemaphoreReleasesSlotOnExceptionAndFailsOpenWhenStorageUnavailable(): void
    {
        $guard1 = new TrafficGuardService($this->tmpDir . '/exc', 25, 60, 15, 1, 1);
        $guard2 = new TrafficGuardService($this->tmpDir . '/exc', 25, 60, 15, 1, 1);

        try {
            $this->assertNull($guard1->inspect('/produto/x', 'GET', '189.30.30.1', 'Mozilla/5.0 Chrome/120.0'));
            throw new \RuntimeException('Simulated controller exception');
        } catch (\RuntimeException $e) {
            $guard1->releaseSlot();
        }

        // Após exceção + releaseSlot(), o próximo visitante adquire o slot normalmente
        $this->assertNull($guard2->inspect('/produto/x', 'GET', '189.30.30.2', 'Mozilla/5.0 Chrome/120.0'));
        $guard2->releaseSlot();

        // Diretório de proteção indisponível (caminho aponta para um arquivo, não diretório) faz fail-open seguro
        $blockingFile = $this->tmpDir . '/not_a_dir';
        file_put_contents($blockingFile, 'x');
        $guardFailOpen = new TrafficGuardService($blockingFile, 25, 60, 15, 1, 1);
        $this->assertNull($guardFailOpen->inspect('/produto/y', 'GET', '189.30.30.3', 'Mozilla/5.0 Chrome/120.0'));
    }

    public function testStatusNoneDoesNotReceiveVerifiedGoodBotPrivilege(): void
    {
        // goodBotLimit=1, anonLimit=3 -> STATUS_NONE ("Applebot") deve usar anonLimit=3, nunca gbot=1!
        $guard = new TrafficGuardService($this->tmpDir . '/none_priv', 1, 3, 1, 1, 3);
        $ua = 'Mozilla/5.0 (compatible; Applebot/0.1)';

        $this->assertNull($guard->inspect('/produto/1', 'GET', '17.58.10.1', $ua));
        $guard->releaseSlot();
        $this->assertNull($guard->inspect('/produto/2', 'GET', '17.58.10.1', $ua));
        $guard->releaseSlot();
        $this->assertNull($guard->inspect('/produto/3', 'GET', '17.58.10.1', $ua));
        $guard->releaseSlot();

        $r4 = $guard->inspect('/produto/4', 'GET', '17.58.10.1', $ua);
        $this->assertNotNull($r4);
        $this->assertSame(429, $r4->getStatusCode());
        $this->assertSame('15', $r4->getHeader('Retry-After')); // Retry-After de anônimo (15s), não de bot verificado (30s)
    }

    public function testCircuitBreakerPersistsRouteFailureThresholdAcrossPhpRequests(): void
    {
        $cfgDir = $this->tmpDir . '/cb_persist';
        mkdir($cfgDir, 0777, true);
        $configPath = $cfgDir . '/plugins.json';
        $disarmedPath = $cfgDir . '/disarmed.json';
        file_put_contents($configPath, json_encode(['buggy_mod' => true]));
        file_put_contents($disarmedPath, json_encode([]));

        $makeEx = static function (): \Exception {
            $ex = new \Exception('Functional bug in route');
            $prop = new \ReflectionProperty(\Exception::class, 'file');
            $prop->setValue($ex, '/var/www/src/Plugins/buggy_mod/Controllers/DemoController.php');
            return $ex;
        };

        // 3 instâncias distintas de CircuitBreaker (simulando 3 requisições PHP separadas na mesma janela de 60s)
        $cb1 = new \DomainSystem\Core\Error\CircuitBreaker($configPath, $disarmedPath, new \DomainSystem\Core\Storage\AtomicJsonStore());
        $this->assertNull($cb1->recordRouteException($makeEx(), 3), '1ª falha isolada não pode desarmar plugin');

        $cb2 = new \DomainSystem\Core\Error\CircuitBreaker($configPath, $disarmedPath, new \DomainSystem\Core\Storage\AtomicJsonStore());
        $this->assertNull($cb2->recordRouteException($makeEx(), 3), '2ª falha ainda não atingiu limiar 3');

        $cb3 = new \DomainSystem\Core\Error\CircuitBreaker($configPath, $disarmedPath, new \DomainSystem\Core\Storage\AtomicJsonStore());
        $this->assertSame('buggy_mod', $cb3->recordRouteException($makeEx(), 3), '3ª falha na janela de 60s deve desarmar');
    }

    public function testSeoRedirectRepositoryDiskCacheAndInvalidation(): void
    {
        if (!class_exists(\DomainSystem\Plugins\seo\Repositories\PdoRedirectRepository::class)) {
            $this->markTestSkipped('Plugin seo não presente no ambiente core-isolated.');
        }

        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $cacheFile = $this->tmpDir . '/redirects_map.json';

        $repo = new \DomainSystem\Plugins\seo\Repositories\PdoRedirectRepository($pdo, $cacheFile, 300);
        $repo->save('/antigo', '/novo', 301);

        $first = $repo->findBySourcePath('/antigo');
        $this->assertNotNull($first);
        $this->assertSame('/novo', $first['target_url']);
        $this->assertFileExists($cacheFile, 'Mapa de redirecionamentos deve ser gravado em disco');

        // Atualiza regra -> cache deve ser invalidado e refletir novo destino imediatamente
        $repo->save('/antigo', '/novo-v2', 301);
        $updated = $repo->findBySourcePath('/antigo');
        $this->assertSame('/novo-v2', $updated['target_url']);

        // Deleta regra -> cache invalidado
        $repo->delete((int)$updated['id']);
        $this->assertNull($repo->findBySourcePath('/antigo'));
    }

    public function testStorefrontHomeProviderCachesReadAndInvalidatesOnCatalogChange(): void
    {
        if (!class_exists(\DomainSystem\Plugins\domain_drop\Services\Storefront\StorefrontHomeProvider::class)) {
            $this->markTestSkipped('Plugin domain_drop não presente no ambiente core-isolated.');
        }

        $catalog = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface::class);
        $mining  = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\ProductMiningServiceInterface::class);
        $catalog->expects($this->exactly(2))->method('list')->willReturn([]);

        $cacheDir = $this->tmpDir . '/drop_home_cache';
        $provider = new \DomainSystem\Plugins\domain_drop\Services\Storefront\StorefrontHomeProvider(
            $catalog,
            $mining,
            new \DomainSystem\Plugins\domain_drop\Services\Storefront\ProductCardPresenter(),
            null,
            null,
            $cacheDir,
            60
        );

        // 1ª chamada consulta o catálogo e grava cache; 2ª chamada lê do disco sem chamar list()!
        $res1 = $provider->build(12, 'https://rachidd.com');
        $res2 = $provider->build(12, 'https://rachidd.com');
        $this->assertSame('empty', $res1['state']);
        $this->assertSame($res1, $res2);

        // Invalidação limpa o cache e força nova leitura na 3ª chamada (total list() = 2)
        $removed = \DomainSystem\Plugins\domain_drop\Services\Storefront\StorefrontHomeProvider::invalidateCache($cacheDir);
        $this->assertGreaterThanOrEqual(1, $removed);
        $provider->build(12, 'https://rachidd.com');
    }
}
