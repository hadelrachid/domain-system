<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Core\Contracts\SessionManagerInterface;
use DomainSystem\Core\Http\Request;
use DomainSystem\Core\Http\Responses\ViewResponse;
use DomainSystem\Plugins\domain_media\Controllers\MediaAdminController;
use DomainSystem\Plugins\domain_media\Controllers\MediaProxyController;
use DomainSystem\Plugins\domain_media\DTO\MediaCacheResult;
use DomainSystem\Plugins\domain_media\Services\MediaCacheService;
use DomainSystem\Plugins\domain_media\Services\MediaConfigStore;
use DomainSystem\Plugins\domain_media\Services\MediaHostPolicy;
use DomainSystem\Plugins\domain_media\Services\MediaUrlIndex;
use PHPUnit\Framework\TestCase;

final class DomainMediaPluginTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        if (!class_exists(MediaCacheService::class) || !class_exists(MediaProxyController::class)) {
            $this->markTestSkipped('Plugin domain_media indisponível no modo Core OS Isolado.');
        }

        $this->tempDir = sys_get_temp_dir() . '/ds_domain_media_' . bin2hex(random_bytes(4));
        @mkdir($this->tempDir, 0750, true);
    }

    protected function tearDown(): void
    {
        if ($this->tempDir !== '' && is_dir($this->tempDir)) {
            $this->removeDir($this->tempDir);
        }
    }

    private function removeDir(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $item) {
            if (is_dir($item)) {
                $this->removeDir($item);
            } else {
                @unlink($item);
            }
        }
        @rmdir($dir);
    }

    public function testHostPolicyEnforcesHttpsWhitelistAndAntiSsrf(): void
    {
        $policy = new MediaHostPolicy(
            ['cdn.parceiro.com'],
            static function (string $host): array {
                return match ($host) {
                    'ae01.alicdn.com'  => ['104.18.10.20', '2606:4700::6812:a14'],
                    'evil.private.tld' => ['127.0.0.1'],
                    'ipv6.loop.tld'    => ['::1'],
                    'ipv6.ula.tld'     => ['104.18.10.20', 'fc00::1'],
                    'aws.meta.tld'     => ['169.254.169.254'],
                    default            => ['93.184.216.34'],
                };
            }
        );

        $this->assertTrue($policy->isAllowedUrl('https://ae01.alicdn.com/kf/sample.jpg'));
        $this->assertTrue($policy->isAllowedUrl('https://cdn.parceiro.com/img.webp'));
        $this->assertFalse($policy->isAllowedUrl('http://ae01.alicdn.com/kf/sample.jpg'));
        $this->assertFalse($policy->isAllowedUrl('https://127.0.0.1/secret.jpg'));
        $this->assertFalse($policy->isAllowedUrl('https://untrusted.example.com/a.jpg'));
        $this->assertFalse($policy->isAllowedUrl('https://user:pass@ae01.alicdn.com/a.jpg'));

        $this->assertTrue($policy->isPublicHost('ae01.alicdn.com'));
        $this->assertSame(['104.18.10.20', '2606:4700::6812:a14'], $policy->resolvePublicIps('ae01.alicdn.com'));
        $this->assertFalse($policy->isPublicHost('localhost'));
        $this->assertFalse($policy->isPublicHost('evil.private.tld'));
        $this->assertFalse($policy->isPublicHost('ipv6.loop.tld'));
        $this->assertFalse($policy->isPublicHost('ipv6.ula.tld')); // Fail-closed se qualquer AAAA for ULA privada
        $this->assertFalse($policy->isPublicHost('aws.meta.tld'));
    }

    public function testCacheServiceHandlesMissHitRejectionAndUnregisteredHash(): void
    {
        $index = new MediaUrlIndex($this->tempDir . '/map.json');
        $policy = new MediaHostPolicy([], static fn (string $h): array => ['104.18.10.20']);

        // 1x1 PNG válido (magic bytes reais)
        $validPng = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='
        );
        $calls = 0;

        $pinnedIpsSeen = [];
        $service = new MediaCacheService(
            urlIndex: $index,
            hostPolicy: $policy,
            cacheDir: $this->tempDir . '/cache',
            maxCacheMb: 20,
            ttlDays: 30,
            httpFetcher: static function (string $url, ?string $pinnedIp = null) use (&$calls, &$pinnedIpsSeen, $validPng): array {
                $calls++;
                if ($pinnedIp !== null) {
                    $pinnedIpsSeen[] = $pinnedIp;
                }
                if (str_contains($url, 'not-an-image')) {
                    return ['status' => 200, 'body' => '<html><body>not an image</body></html>'];
                }
                return ['status' => 200, 'body' => (string)$validPng];
            }
        );

        // Hash não registrado -> 404 (bloqueia open proxy)
        $unreg = $service->fetchOrCache(str_repeat('a', 24), 'png');
        $this->assertInstanceOf(MediaCacheResult::class, $unreg);
        $this->assertSame(404, $unreg->status);
        $this->assertSame(0, $calls);

        // Registra URL válida -> 1ª chamada MISS com DNS pin, 2ª chamada HIT sem novo download
        $entry = $index->registerUrl('https://ae01.alicdn.com/kf/test-item.png');
        $miss = $service->fetchOrCache($entry['hash'], $entry['ext']);
        $this->assertSame(200, $miss->status);
        $this->assertSame('MISS', $miss->cache);
        $this->assertSame('image/png', $miss->mime);
        $this->assertSame(1, $calls);
        $this->assertSame(['104.18.10.20'], $pinnedIpsSeen);

        $hit = $service->fetchOrCache($entry['hash'], $entry['ext']);
        $this->assertSame(200, $hit->status);
        $this->assertSame('HIT', $hit->cache);
        $this->assertSame(1, $calls);

        // Conteúdo HTML disfarçado de .png -> 415 Unsupported Media Type
        $badEntry = $index->registerUrl('https://ae01.alicdn.com/kf/not-an-image.png');
        $rejected = $service->fetchOrCache($badEntry['hash'], $badEntry['ext']);
        $this->assertSame(415, $rejected->status);

        // Controller serve 200 + ETag e 304 Not Modified quando If-None-Match bate
        $controller = new MediaProxyController($service);
        $req200 = new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/media/cache/' . $entry['filename']]);
        $res200 = $controller->serve($req200, $entry['filename']);
        $this->assertSame(200, $res200->getStatusCode());
        $this->assertSame('HIT', $res200->getHeader('X-DomainMedia-Cache'));

        $etag = (string)$res200->getHeader('ETag');
        $req304 = new Request([], [], [
            'REQUEST_METHOD'     => 'GET',
            'REQUEST_URI'        => '/media/cache/' . $entry['filename'],
            'HTTP_IF_NONE_MATCH' => $etag,
        ]);
        $res304 = $controller->serve($req304, $entry['filename']);
        $this->assertSame(304, $res304->getStatusCode());

        // Filename inválido -> 400
        $res400 = $controller->serve($req200, '../../etc/passwd');
        $this->assertSame(400, $res400->getStatusCode());
    }

    public function testConfigStorePersistsSanitizedSettings(): void
    {
        $store = new MediaConfigStore($this->tempDir . '/domain_media.json');
        $saved = $store->save([
            'enabled'      => true,
            'max_cache_mb' => 120,
            'ttl_days'     => 45,
            'extra_hosts'  => "https://cdn.loja.com/path\ncdn2.loja.com",
        ]);

        $this->assertTrue($saved['enabled']);
        $this->assertSame(120, $saved['max_cache_mb']);
        $this->assertSame(45, $saved['ttl_days']);
        $this->assertSame(['cdn.loja.com', 'cdn2.loja.com'], $saved['extra_hosts']);

        $reloaded = $store->load();
        $this->assertSame($saved, $reloaded);
    }

    public function testAdminControllerRendersViewResponseWithoutTypeError(): void
    {
        $store = new MediaConfigStore($this->tempDir . '/domain_media.json');
        $index = new MediaUrlIndex($this->tempDir . '/map.json');
        $policy = new MediaHostPolicy();
        $cache = new MediaCacheService($index, $policy, $this->tempDir . '/cache');

        $session = $this->createMock(SessionManagerInterface::class);
        $session->method('get')->willReturn('');
        $session->method('getCsrfToken')->willReturn('csrf_test_token_123');

        $admin = new MediaAdminController($store, $cache, $index, $policy, $session);
        $req = new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/media']);
        $res = $admin->index($req);

        $this->assertInstanceOf(ViewResponse::class, $res);
        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringContainsString('DomainMedia', (string)$res->getContent());
        $this->assertStringContainsString('csrf_test_token_123', (string)$res->getContent());
    }

    public function testPurgeDuringInFlightDownloadDoesNotResurrectStaleFile(): void
    {
        $index = new MediaUrlIndex($this->tempDir . '/map_race.json');
        $policy = new MediaHostPolicy([], static fn (string $h): array => ['104.18.10.20']);
        $validPng = (string)base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='
        );

        $serviceRef = null;
        $service = new MediaCacheService(
            urlIndex: $index,
            hostPolicy: $policy,
            cacheDir: $this->tempDir . '/cache_race',
            maxCacheMb: 20,
            ttlDays: 30,
            httpFetcher: static function () use (&$serviceRef, $validPng): array {
                // Simula um purgeAll() ocorrendo no meio do download remoto
                usleep(5000);
                if ($serviceRef instanceof MediaCacheService) {
                    $serviceRef->purgeAll();
                }
                return ['status' => 200, 'body' => $validPng];
            }
        );
        $serviceRef = $service;

        $entry = $index->registerUrl('https://ae01.alicdn.com/kf/race.png');
        $res = $service->fetchOrCache($entry['hash']);

        // Resposta ainda é entregue ao cliente, mas o arquivo NÃO ressuscita em disco após purgeAll()
        $this->assertSame(200, $res->status);
        $this->assertSame(0, $service->getStats()['files']);
    }

    public function testSeoFallbackLayoutGuardNeverWrapsBinaryImageResponses(): void
    {
        $guard = new \DomainSystem\Core\Theme\SeoFallbackLayoutGuard(dirname(__DIR__, 2));
        $binary = "RIFF\x00\x00\x00\x00WEBPVP8 ";

        foreach (['/media/cache/3de39bad0c075be66c7cf85e', '/api/media/3de39bad0c075be66c7cf85e'] as $uri) {
            $req = new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $uri]);
            $res = new \DomainSystem\Core\Http\Response($binary, 200, ['Content-Type' => 'image/webp']);
            $out = $guard->wrapIfUnwrapped($req, $res);
            $this->assertSame($binary, $out->getContent());
            $this->assertStringNotContainsString('<!DOCTYPE', (string)$out->getContent());
        }
    }

    public function testRobotsTxtAllowsApiMediaAndCachePolicyPreservesImmutableMediaHeaders(): void
    {
        if (class_exists(\DomainSystem\Plugins\seo\Services\RobotsTxtGenerator::class)) {
            $robots = (new \DomainSystem\Plugins\seo\Services\RobotsTxtGenerator())->generate('https://rachidd.com');
            $this->assertStringContainsString("Allow: /api/media/\n", $robots);
            $this->assertStringContainsString("Disallow: /api\n", $robots);
        }

        $policy = new \DomainSystem\Core\Http\CachePolicy();

        // /api/media/{hash} preserva Cache-Control público imutável (30 dias)
        $mediaReq = new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/api/media/3de39bad0c075be66c7cf85e']);
        $mediaRes = new \DomainSystem\Core\Http\Response('img', 200, [
            'Content-Type'  => 'image/webp',
            'Cache-Control' => 'public, max-age=2592000, immutable',
        ]);
        $mediaOut = $policy->apply($mediaReq, $mediaRes);
        $this->assertSame('public, max-age=2592000, immutable', $mediaOut->getHeader('Cache-Control'));

        // /api/mcp continua recebendo no-store estrito
        $mcpReq = new Request([], [], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/api/mcp']);
        $mcpRes = new \DomainSystem\Core\Http\Response('{}', 200, ['Content-Type' => 'application/json']);
        $mcpOut = $policy->apply($mcpReq, $mcpRes);
        $this->assertStringContainsString('no-store', (string)$mcpOut->getHeader('Cache-Control'));
    }

    public function testLocalizedProductPresenterRewritesStorefrontImagesViaMediaPlugAndFallsBackCleanly(): void
    {
        if (
            !class_exists(\DomainSystem\Plugins\domain_drop\Services\LocalizedProductPresenter::class)
            || !class_exists(\DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto::class)
        ) {
            $this->markTestSkipped('domain_drop indisponível no modo Core OS Isolado.');
        }

        $product = new \DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto(
            aliexpressId: '100501',
            title: 'Calça Montaria',
            slug: 'calca-montaria',
            costPriceUsd: 5.0,
            salePriceBrl: 89.90,
            mainImageUrl: 'https://ae01.alicdn.com/kf/main.jpg',
            images: [
                'https://ae01.alicdn.com/kf/main.jpg',
                'https://ae01.alicdn.com/kf/gallery2.jpg',
            ],
            attributes: [
                'variants' => [
                    ['sku' => 'SKU1', 'image' => 'https://ae01.alicdn.com/kf/var1.jpg'],
                ],
            ],
            status: 'published',
            id: 50
        );

        // 1. Sem DomainMedia ativo (resolver = null): mantém URLs originais intactas
        $presenterOff = new \DomainSystem\Plugins\domain_drop\Services\LocalizedProductPresenter();
        $outOff = $presenterOff->presentDto($product);
        $this->assertSame('https://ae01.alicdn.com/kf/main.jpg', $outOff->mainImageUrl);

        // 2. Com DomainMedia ativo: reescreve main, galeria e variantes para /media/cache/{hash}
        $presenterOn = new \DomainSystem\Plugins\domain_drop\Services\LocalizedProductPresenter(
            mediaUrlResolver: static fn (string $u): string => 'https://rachidd.com/media/cache/' . substr(hash('sha256', $u), 0, 24)
        );
        $outOn = $presenterOn->presentDto($product);
        $this->assertStringStartsWith('https://rachidd.com/media/cache/', $outOn->mainImageUrl);
        $this->assertStringStartsWith('https://rachidd.com/media/cache/', $outOn->images[1]);
        $this->assertStringStartsWith('https://rachidd.com/media/cache/', (string)$outOn->attributes['variants'][0]['image']);
    }
}
