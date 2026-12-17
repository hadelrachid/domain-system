<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_media\Repositories\PdoMediaAssetRepository;
use DomainSystem\Plugins\domain_media\Services\GdMediaVariantGenerator;
use DomainSystem\Plugins\domain_media\Services\MediaCacheService;
use DomainSystem\Plugins\domain_media\Services\MediaHostPolicy;
use DomainSystem\Plugins\domain_media\Services\MediaIngestionService;
use DomainSystem\Plugins\domain_media\Services\MediaUrlIndex;
use PDO;
use PHPUnit\Framework\TestCase;

final class DomainMediaIngestionV2Test extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        if (
            !class_exists(MediaIngestionService::class)
            || !class_exists(PdoMediaAssetRepository::class)
            || !class_exists(GdMediaVariantGenerator::class)
        ) {
            $this->markTestSkipped('Plugin domain_media v2.0 indisponível no modo Core OS Isolado.');
        }

        $this->tempDir = sys_get_temp_dir() . '/ds_media_v2_' . bin2hex(random_bytes(4));
        @mkdir($this->tempDir . '/public', 0750, true);
        @mkdir($this->tempDir . '/locks', 0750, true);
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

    private function makeSamplePng(int $w = 400, int $h = 300): string
    {
        if (function_exists('imagecreatetruecolor') && function_exists('imagepng')) {
            $im = imagecreatetruecolor($w, $h);
            $color = imagecolorallocate($im, 212, 175, 55);
            imagefilledrectangle($im, 0, 0, $w, $h, $color);
            ob_start();
            imagepng($im);
            $bin = (string)ob_get_clean();
            imagedestroy($im);
            return $bin;
        }
        return (string)base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='
        );
    }

    public function testIngestionGeneratesThumbGalleryOriginalDeduplicatesAndSurvivesTempCachePurge(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $repo = new PdoMediaAssetRepository($pdo);
        $policy = new MediaHostPolicy([], static fn (string $h): array => ['104.18.10.20']);
        $generator = new GdMediaVariantGenerator();

        $samplePng = $this->makeSamplePng(400, 300);
        $downloads = 0;

        $service = new MediaIngestionService(
            assetRepo: $repo,
            hostPolicy: $policy,
            variantGenerator: $generator,
            publicRoot: $this->tempDir . '/public',
            locksDir: $this->tempDir . '/locks',
            httpFetcher: static function () use (&$downloads, $samplePng): array {
                $downloads++;
                return ['status' => 200, 'body' => $samplePng];
            }
        );

        $url = 'https://ae01.alicdn.com/kf/product-hero-400x300.png';
        // Deduplicação: enfileirar mesma URL para 2 produtos cria 1 único ativo
        $h1 = $service->enqueue($url, '101');
        $h2 = $service->enqueue($url, '202');
        $this->assertSame($h1, $h2);
        $this->assertSame(1, $repo->getStatusCounts()['pending']);

        // Processa lote -> gera thumb (160x120), gallery (400x300) e original
        $res = $service->processBatch(10);
        $this->assertSame(1, $res['processed']);
        $this->assertSame(1, $res['ready']);
        $this->assertSame(1, $downloads);

        $asset = $repo->findBySourceHash($h1);
        $this->assertNotNull($asset);
        $this->assertSame('ready', $asset->status);
        $this->assertStringStartsWith('/assets/media/products/', (string)$asset->thumbPath);
        $this->assertStringStartsWith('/assets/media/products/', (string)$asset->galleryPath);

        // Entrega estática direta (LiteSpeed) sem PHP
        $thumbUrl = $service->resolveReadyStaticUrl($url, 'https://rachidd.com', 'thumb');
        $galleryUrl = $service->resolveReadyStaticUrl($url, 'https://rachidd.com', 'gallery');
        $this->assertNotNull($thumbUrl);
        $this->assertNotNull($galleryUrl);
        $this->assertStringContainsString('_thumb.', $thumbUrl);
        $this->assertStringContainsString('_gallery.', $galleryUrl);

        // Verifica dimensão real da thumbnail gerada se GD WebP disponível
        if (function_exists('imagecreatefromstring') && function_exists('imagewebp')) {
            $thumbFile = $this->tempDir . '/public' . $asset->thumbPath;
            $info = @getimagesize($thumbFile);
            $this->assertIsArray($info);
            $this->assertSame(160, $info[0]);
            $this->assertSame(120, $info[1]);
        }

        // Limpar o cache temporário (MediaCacheService::purgeAll) JAMAIS apaga arquivos permanentes
        $tempCache = new MediaCacheService(
            urlIndex: new MediaUrlIndex($this->tempDir . '/map.json'),
            hostPolicy: $policy,
            cacheDir: $this->tempDir . '/temp_cache'
        );
        $tempCache->purgeAll();

        $this->assertFileExists($this->tempDir . '/public' . $asset->thumbPath);
        $this->assertFileExists($this->tempDir . '/public' . $asset->galleryPath);
    }

    public function testIngestionHandlesGdFallbackInvalidPayloadSourceExpiredAndStaleRecovery(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $repo = new PdoMediaAssetRepository($pdo);
        $policy = new MediaHostPolicy([], static fn (string $h): array => ['104.18.10.20']);

        // 1. GD desabilitado -> fallback gracioso para binário original
        $gdOff = new GdMediaVariantGenerator(forceDisableGd: true);
        $png = $this->makeSamplePng(20, 20);
        $out = $gdOff->generateVariants($png, 'image/png');
        $this->assertFalse($out['resized']);
        $this->assertSame($png, $out['thumb']['body']);

        // 2. HTTP 404 -> source_expired; HTML disfarçado -> failed/expired
        $service = new MediaIngestionService(
            assetRepo: $repo,
            hostPolicy: $policy,
            variantGenerator: $gdOff,
            publicRoot: $this->tempDir . '/public',
            locksDir: $this->tempDir . '/locks',
            httpFetcher: static function (string $url): array {
                if (str_contains($url, 'gone.jpg')) {
                    return ['status' => 404, 'body' => ''];
                }
                return ['status' => 200, 'body' => '<html>not image</html>'];
            }
        );

        $hGone = $service->enqueue('https://ae01.alicdn.com/kf/gone.jpg', '1');
        $hHtml = $service->enqueue('https://ae01.alicdn.com/kf/fake.jpg', '2');
        $res = $service->processBatch(10);
        $this->assertSame(2, $res['failed']);
        $this->assertSame('source_expired', $repo->findBySourceHash($hGone)?->status);
        $this->assertSame('source_expired', $repo->findBySourceHash($hHtml)?->status);

        // 3. Recuperação de job preso em processing > 5 min
        $pdo->exec("UPDATE domain_media_assets SET status = 'processing', updated_at = '2020-01-01 00:00:00' WHERE source_hash = '{$hGone}'");
        $recovered = $repo->recoverStaleProcessing(300);
        $this->assertSame(1, $recovered);
        $this->assertSame('pending', $repo->findBySourceHash($hGone)?->status);
    }

    public function testLocalizedProductPresenterEmitsSeparateThumbAndGalleryVariants(): void
    {
        if (
            !class_exists(\DomainSystem\Plugins\domain_drop\Services\LocalizedProductPresenter::class)
            || !class_exists(\DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto::class)
        ) {
            $this->markTestSkipped('domain_drop indisponível no modo Core OS Isolado.');
        }

        $product = new \DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto(
            aliexpressId: '100599',
            title: 'Tênis Esportivo',
            slug: 'tenis-esportivo',
            costPriceUsd: 10.0,
            salePriceBrl: 149.90,
            mainImageUrl: 'https://ae01.alicdn.com/kf/main.jpg',
            images: [
                'https://ae01.alicdn.com/kf/main.jpg',
                'https://ae01.alicdn.com/kf/side.jpg',
            ],
            status: 'published',
            id: 99
        );

        $presenter = new \DomainSystem\Plugins\domain_drop\Services\LocalizedProductPresenter(
            mediaUrlResolver: static fn (string $u, string $variant = 'gallery'): string =>
                'https://rachidd.com/assets/media/products/' . substr(hash('sha256', $u), 0, 24) . '_' . $variant . '.webp'
        );

        $out = $presenter->presentDto($product);
        $this->assertStringEndsWith('_gallery.webp', $out->mainImageUrl);
        $this->assertStringEndsWith('_gallery.webp', $out->images[1]);
        $this->assertStringEndsWith('_thumb.webp', (string)$out->attributes['thumb_images'][0]);
        $this->assertStringEndsWith('_thumb.webp', (string)$out->attributes['thumb_images'][1]);
    }

    public function testSharedImagePreservesManyToManyProductLinks(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $repo = new PdoMediaAssetRepository($pdo);

        $url = 'https://ae01.alicdn.com/kf/shared_nn_photo.jpg';
        $hash = substr(hash('sha256', $url), 0, 24);

        $repo->upsertPending($hash, $url, 'prod_101');
        $repo->upsertPending($hash, $url, 'prod_202');
        $repo->upsertPending($hash, $url, 'prod_101'); // duplicado idempotente

        $counts = $repo->getStatusCounts();
        $this->assertSame(1, $counts['total'], 'Deve manter apenas 1 ativo físico deduplicado por source_hash');

        $linked = $repo->getLinkedProductIds($hash);
        $this->assertSame(['prod_101', 'prod_202'], $linked, 'Relação N:N deve preservar todos os produtos que compartilham a mesma imagem');
    }

    public function testDomainDropCatalogSaveTriggersMediaEnqueueIncludingVariantImageUrlAndPresenterResolvesIt(): void
    {
        if (
            !class_exists(\DomainSystem\Plugins\domain_drop\Repositories\PdoDropshipCatalogRepository::class)
            || !class_exists(\DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto::class)
            || !class_exists(\DomainSystem\Plugins\domain_drop\Services\LocalizedProductPresenter::class)
        ) {
            $this->markTestSkipped('domain_drop indisponível no modo Core OS Isolado.');
        }

        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $captured = [];
        $repo = new \DomainSystem\Plugins\domain_drop\Repositories\PdoDropshipCatalogRepository(
            $pdo,
            null,
            null,
            static function (int $productId, \DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto $product) use (&$captured): void {
                $captured[] = [
                    'product_id' => $productId,
                    'urls'       => \DomainSystem\Plugins\domain_drop\Repositories\PdoDropshipCatalogRepository::extractProductImageUrls($product),
                ];
            }
        );

        $product = new \DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto(
            aliexpressId: '1005998877',
            title: 'Jaqueta Térmica',
            slug: 'jaqueta-termica',
            costPriceUsd: 18.0,
            salePriceBrl: 219.90,
            mainImageUrl: 'https://ae01.alicdn.com/kf/jacket_main.jpg',
            images: [
                'https://ae01.alicdn.com/kf/jacket_main.jpg',
                'https://ae01.alicdn.com/kf/jacket_back.jpg',
            ],
            attributes: [
                'variants' => [
                    ['sku' => 'BLK', 'image_url' => 'https://ae01.alicdn.com/kf/jacket_black.jpg'],
                    ['sku' => 'RED', 'image' => 'https://ae01.alicdn.com/kf/jacket_red.jpg'],
                ],
            ],
            status: 'published'
        );

        $savedId = $repo->save($product);
        $this->assertGreaterThan(0, $savedId);
        $this->assertCount(1, $captured);
        $this->assertSame($savedId, $captured[0]['product_id']);
        $this->assertSame([
            'https://ae01.alicdn.com/kf/jacket_main.jpg',
            'https://ae01.alicdn.com/kf/jacket_back.jpg',
            'https://ae01.alicdn.com/kf/jacket_black.jpg',
            'https://ae01.alicdn.com/kf/jacket_red.jpg',
        ], $captured[0]['urls']);

        $presenter = new \DomainSystem\Plugins\domain_drop\Services\LocalizedProductPresenter(
            mediaUrlResolver: static fn (string $u, string $variant = 'gallery'): string =>
                'https://rachidd.com/assets/media/products/' . substr(hash('sha256', $u), 0, 24) . '_' . $variant . '.webp'
        );
        $presented = $presenter->presentDto($product);
        $this->assertStringEndsWith('_gallery.webp', (string)$presented->attributes['variants'][0]['image_url']);
        $this->assertStringEndsWith('_thumb.webp', (string)$presented->attributes['variants'][0]['thumb_image']);
        $this->assertStringEndsWith('_gallery.webp', (string)$presented->attributes['variants'][1]['image']);
    }

    public function testMediaAdminControllerRunIngestBatchSupportsJsonAutoDrain(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $repo = new PdoMediaAssetRepository($pdo);
        $policy = new MediaHostPolicy([], static fn (string $h): array => ['104.18.10.20']);
        $gen = new GdMediaVariantGenerator(forceDisableGd: true);

        $pngBin = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=', true);
        $service = new MediaIngestionService(
            assetRepo: $repo,
            hostPolicy: $policy,
            variantGenerator: $gen,
            publicRoot: $this->tempDir . '/public',
            locksDir: $this->tempDir . '/locks',
            httpFetcher: static fn (string $url, ?string $ip): array => ['status' => 200, 'body' => (string)$pngBin]
        );
        $service->enqueue('https://ae01.alicdn.com/kf/ajax_drain.png', 'p77');

        $session = $this->createMock(\DomainSystem\Core\Contracts\SessionManagerInterface::class);
        $session->method('getCsrfToken')->willReturn('tok_test');
        $session->method('validateCsrfToken')->willReturn(true);

        $controller = new \DomainSystem\Plugins\domain_media\Controllers\MediaAdminController(
            configStore: new \DomainSystem\Plugins\domain_media\Services\MediaConfigStore($this->tempDir . '/cfg.json'),
            cacheService: new MediaCacheService(new MediaUrlIndex($this->tempDir . '/map.json'), $policy, $this->tempDir . '/cache'),
            urlIndex: new MediaUrlIndex($this->tempDir . '/map.json'),
            hostPolicy: $policy,
            session: $session,
            ingestionService: $service
        );

        $req = new \DomainSystem\Core\Http\Request([], ['format' => 'json', 'limit' => '10'], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/media/ingest']);
        $resp = $controller->runIngestBatch($req);
        $this->assertSame(200, $resp->getStatusCode());
        $data = json_decode($resp->getContent(), true);
        $this->assertTrue($data['success'] ?? false);
        $this->assertSame(1, $data['batch']['ready'] ?? 0);
        $this->assertSame(0, $data['stats']['pending'] ?? -1);
    }
}
