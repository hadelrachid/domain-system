<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Core\Events\EventDispatcher;
use DomainSystem\Plugins\domain_blog\DTO\BlogPostDto;
use DomainSystem\Plugins\domain_blog\DTO\ContentBlockDto;
use DomainSystem\Plugins\domain_blog\Repositories\PdoBlogPostRepository;
use DomainSystem\Plugins\domain_blog\Services\BlogAiConfigStore;
use DomainSystem\Plugins\domain_blog\Services\LinkedProductPostSyncService;
use DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface;
use DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface;
use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use DomainSystem\Plugins\domain_drop\Services\SupplierHealthSentinelService;
use PDO;
use PHPUnit\Framework\TestCase;

final class DomainDropBlogLinkedProductSyncTest extends TestCase
{
    private string $tmpConfig = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (
            !class_exists(SupplierHealthSentinelService::class)
            || !class_exists(LinkedProductPostSyncService::class)
            || !class_exists(PdoBlogPostRepository::class)
        ) {
            $this->markTestSkipped('Plugins domain_drop e/ou domain_blog não estão instalados no ambiente core-isolated.');
        }

        $this->tmpConfig = sys_get_temp_dir() . '/ds_blog_sync_cfg_' . bin2hex(random_bytes(5)) . '.json';
    }

    protected function tearDown(): void
    {
        if ($this->tmpConfig !== '' && is_file($this->tmpConfig)) {
            @unlink($this->tmpConfig);
        }
        parent::tearDown();
    }

    public function testSentinelPauseDispatchesEventAndPausesLinkedBlogPostsWithoutTouchingDrafts(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $blogRepo = new PdoBlogPostRepository($pdo);
        $cfgStore = new BlogAiConfigStore($this->tmpConfig);
        $sync = new LinkedProductPostSyncService($blogRepo, $cfgStore);

        // 1. Artigo publicado vinculado pelo campo explícito linkedProductId
        $idExplicit = $blogRepo->save(new BlogPostDto(
            title: 'Review Microfone USB Explicito',
            slug: 'review-microfone-explicito',
            status: BlogPostDto::STATUS_PUBLISHED,
            publishedAt: '2026-12-20 10:00:00',
            linkedProductId: 1344
        ));

        // 2. Artigo publicado vinculado apenas pelo card product_offer
        $idCard = $blogRepo->save(new BlogPostDto(
            title: 'Guia Microfone Card',
            slug: 'guia-microfone-card',
            blocks: [new ContentBlockDto('product_offer', ['product_id' => 1344, 'title' => 'Microfone'], 0)],
            status: BlogPostDto::STATUS_PUBLISHED,
            publishedAt: '2026-12-20 11:00:00'
        ));

        // 3. Rascunho vinculado (nunca deve ser publicado ou alterado indevidamente)
        $idDraft = $blogRepo->save(new BlogPostDto(
            title: 'Rascunho Microfone',
            slug: 'rascunho-microfone',
            status: BlogPostDto::STATUS_DRAFT,
            linkedProductId: 1344
        ));

        // 4. Artigo publicado de outro produto (não deve ser afetado)
        $idOther = $blogRepo->save(new BlogPostDto(
            title: 'Review Teclado RGB',
            slug: 'review-teclado-rgb',
            status: BlogPostDto::STATUS_PUBLISHED,
            linkedProductId: 9999
        ));

        // Conecta o EventDispatcher do Core OS entre DomainDrop e DomainBlog (zero acoplamento direto)
        $events = new EventDispatcher();
        $events->addListener('domain_drop.product.unavailable', static function ($payload) use ($sync): void {
            if (is_array($payload) && (int)($payload['product_id'] ?? 0) > 0) {
                $sync->handleProductUnavailable((int)$payload['product_id'], (string)($payload['reason'] ?? ''));
            }
        });
        $events->addListener('domain_drop.product.available', static function ($payload) use ($sync): void {
            if (is_array($payload) && (int)($payload['product_id'] ?? 0) > 0) {
                $sync->handleProductAvailable((int)$payload['product_id']);
            }
        });

        // Simula Sentinela detectando produto #1344 offline no AliExpress
        $product = new DropshipProductDto(
            aliexpressId: '1005008468927760',
            title: 'Microfone USB',
            slug: 'microfone-usb',
            costPriceUsd: 5.0,
            salePriceBrl: 47.61,
            mainImageUrl: 'https://example.com/mic.jpg',
            status: 'published',
            id: 1344
        );
        $catalogRepo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $catalogRepo->expects($this->atLeastOnce())->method('save');

        $apiOffline = $this->createMock(AliExpressApiClientInterface::class);
        $apiOffline->method('getProductDetails')->willReturn([
            'aliexpress_ds_product_get_response' => ['rsp_code' => '200', 'result' => []],
        ]);
        $apiOffline->method('getLastError')->willReturn('');

        $sentinel = new SupplierHealthSentinelService($catalogRepo, $apiOffline, null, $events);
        $res = $sentinel->checkProduct($product, false);

        $this->assertSame('paused_offline', $res['action']);
        $this->assertSame(BlogPostDto::STATUS_PAUSED, $blogRepo->findById($idExplicit)?->status);
        $this->assertSame('2026-12-20 10:00:00', $blogRepo->findById($idExplicit)?->publishedAt);
        $this->assertSame(1344, $blogRepo->findById($idExplicit)?->linkedProductId);
        $this->assertSame(BlogPostDto::STATUS_PAUSED, $blogRepo->findById($idCard)?->status);
        $this->assertSame(BlogPostDto::STATUS_DRAFT, $blogRepo->findById($idDraft)?->status);
        $this->assertSame(BlogPostDto::STATUS_PUBLISHED, $blogRepo->findById($idOther)?->status);

        // Simula produto voltando ao ar -> reativa apenas os pausados (nunca o draft)
        $events->dispatch('domain_drop.product.available', ['product_id' => 1344]);

        $this->assertSame(BlogPostDto::STATUS_PUBLISHED, $blogRepo->findById($idExplicit)?->status);
        $this->assertSame(BlogPostDto::STATUS_PUBLISHED, $blogRepo->findById($idCard)?->status);
        $this->assertSame(BlogPostDto::STATUS_DRAFT, $blogRepo->findById($idDraft)?->status);
    }

    public function testAutoPauseRespectsDisabledSetting(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $blogRepo = new PdoBlogPostRepository($pdo);
        $cfgStore = new BlogAiConfigStore($this->tmpConfig);
        $cfgStore->saveMultiProviderConfig([
            'provider'                          => 'local',
            'auto_pause_on_product_unavailable' => false,
            'auto_resume_on_product_available'  => false,
        ]);

        $id = $blogRepo->save(new BlogPostDto(
            title: 'Artigo Mantido',
            slug: 'artigo-mantido',
            status: BlogPostDto::STATUS_PUBLISHED,
            linkedProductId: 500
        ));

        $sync = new LinkedProductPostSyncService($blogRepo, $cfgStore);
        $this->assertSame(0, $sync->handleProductUnavailable(500, 'offline'));
        $this->assertSame(BlogPostDto::STATUS_PUBLISHED, $blogRepo->findById($id)?->status);
    }
}
