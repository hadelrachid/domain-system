<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_media\Contracts\MediaVariantGeneratorInterface;
use DomainSystem\Plugins\domain_media\Repositories\PdoMediaAssetRepository;
use DomainSystem\Plugins\domain_media\Services\MediaHostPolicy;
use DomainSystem\Plugins\domain_media\Services\MediaIngestionService;
use PDO;
use PHPUnit\Framework\TestCase;

final class DomainMediaHygieneAndGarbageCollectorTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (
            !class_exists(MediaIngestionService::class)
            || !class_exists(PdoMediaAssetRepository::class)
        ) {
            $this->markTestSkipped('Plugin domain_media não está instalado no ambiente core-isolated.');
        }

        $this->tmpDir = sys_get_temp_dir() . '/ds_media_gc_' . bin2hex(random_bytes(5));
        @mkdir($this->tmpDir . '/public/assets/media/products', 0775, true);
        @mkdir($this->tmpDir . '/locks', 0775, true);
    }

    protected function tearDown(): void
    {
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->tmpDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $item) {
                if ($item->isDir()) {
                    @rmdir($item->getPathname());
                } else {
                    @unlink($item->getPathname());
                }
            }
            @rmdir($this->tmpDir);
        }
        parent::tearDown();
    }

    public function testPruneStaleLocksRemovesOldLocksAndKeepsRecentOnes(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $repo = new PdoMediaAssetRepository($pdo);
        $policy = new MediaHostPolicy([], static fn (string $h): array => ['8.8.8.8']);
        $gen = $this->createMock(MediaVariantGeneratorInterface::class);

        $svc = new MediaIngestionService($repo, $policy, $gen, $this->tmpDir . '/public', $this->tmpDir . '/locks');

        $oldLock = $this->tmpDir . '/locks/old_hash.lock';
        $freshLock = $this->tmpDir . '/locks/fresh_hash.lock';
        file_put_contents($oldLock, '');
        file_put_contents($freshLock, '');
        touch($oldLock, time() - 90000);
        touch($freshLock, time() - 10);

        $removed = $svc->pruneStaleLocks(86400);
        $this->assertSame(1, $removed);
        $this->assertFileDoesNotExist($oldLock);
        $this->assertFileExists($freshLock);
    }

    public function testPruneOrphansDeletesOnlyRemovedCatalogAssetsAndAbortsOnEmptyActiveList(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $repo = new PdoMediaAssetRepository($pdo);
        $policy = new MediaHostPolicy([], static fn (string $h): array => ['8.8.8.8']);
        $gen = $this->createMock(MediaVariantGeneratorInterface::class);

        $svc = new MediaIngestionService($repo, $policy, $gen, $this->tmpDir . '/public', $this->tmpDir . '/locks');

        $activeUrl = 'https://ae01.alicdn.com/kf/ActiveProductImage.jpg';
        $orphanUrl = 'https://ae01.alicdn.com/kf/DeletedProductImage.jpg';

        $activeHash = $svc->enqueue($activeUrl, '101');
        $orphanHash = $svc->enqueue($orphanUrl, '102');

        $productsDir = $this->tmpDir . '/public/assets/media/products';
        foreach ([$activeHash, $orphanHash] as $h) {
            file_put_contents("{$productsDir}/{$h}_original.webp", str_repeat('A', 2048));
            file_put_contents("{$productsDir}/{$h}_gallery.webp", str_repeat('B', 1024));
            file_put_contents("{$productsDir}/{$h}_thumb.webp", str_repeat('C', 512));
            $repo->markReady(
                $h,
                "/assets/media/products/{$h}_original.webp",
                "/assets/media/products/{$h}_gallery.webp",
                "/assets/media/products/{$h}_thumb.webp",
                'image/webp'
            );
        }

        // Guarda de segurança: lista ativa vazia nunca pode apagar nada
        $emptyRes = $svc->pruneOrphans([]);
        $this->assertSame(0, $emptyRes['removed_assets']);
        $this->assertSame(0, $emptyRes['removed_files']);
        $this->assertFileExists("{$productsDir}/{$orphanHash}_original.webp");

        // Limpeza real: apaga apenas as 3 variantes do produto removido e mantém o ativo intacto
        $res = $svc->pruneOrphans([$activeUrl]);
        $this->assertSame(1, $res['removed_assets']);
        $this->assertSame(3, $res['removed_files']);
        $this->assertFileExists("{$productsDir}/{$activeHash}_original.webp");
        $this->assertFileDoesNotExist("{$productsDir}/{$orphanHash}_original.webp");
        $this->assertFileDoesNotExist("{$productsDir}/{$orphanHash}_gallery.webp");
        $this->assertFileDoesNotExist("{$productsDir}/{$orphanHash}_thumb.webp");
        $this->assertNotNull($repo->findBySourceHash($activeHash));
        $this->assertNull($repo->findBySourceHash($orphanHash));
    }
}
