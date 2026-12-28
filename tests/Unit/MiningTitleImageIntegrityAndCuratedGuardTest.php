<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class MiningTitleImageIntegrityAndCuratedGuardTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(\DomainSystem\Plugins\domain_drop\Services\ProductMiningService::class)) {
            $this->markTestSkipped('Plugin domain_drop ausente no ambiente core-isolated.');
        }
    }

    public function testLiveConfiguredApiBlocksLegacyCuratedFallbackDuringMassMining(): void
    {
        $tmpCfg = sys_get_temp_dir() . '/dd_live_guard_' . uniqid() . '.json';
        file_put_contents($tmpCfg, json_encode([
            'app_key'    => '501234',
            'app_secret' => 'live_secret_xyz_999',
        ]));

        try {
            $api = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface::class);
            $api->method('searchProducts')->willReturn([]);

            $currency = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\CurrencyConverterInterface::class);
            $ai = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\AiProductEnricherInterface::class);
            $repo = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface::class);
            $repo->expects($this->never())->method('save');

            $service = new class($api, $currency, $ai, $repo, null, $tmpCfg) extends \DomainSystem\Plugins\domain_drop\Services\ProductMiningService {
                protected function mineLiveFromAliExpressSearch(string $category, int $limit, bool $autoPersist, string $warehouseOrigin = 'ALL'): array
                {
                    return [];
                }
            };

            $mined = $service->mineTrendingProducts('Eletrônicos & Gadget', 5, true, 'volume_desc', 'ALL');
            $this->assertSame([], $mined, 'Com API AliExpress configurada, não deve injetar itens estáticos do CuratedCatalogProvider.');
            $diag = $service->getLastBatchDiagnostics();
            $this->assertTrue((bool)($diag['curated_fallback_blocked'] ?? false));
        } finally {
            @unlink($tmpCfg);
        }
    }

    public function testProductDetailStationAtomicallySyncsMainImageWithOfficialGallery(): void
    {
        $api = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface::class);
        $api->method('getProductDetails')->willReturn([
            'aliexpress_ds_product_get_response' => [
                'rsp_code' => 200,
                'result'   => [
                    'ae_item_base_info_dto' => [
                        'subject'             => 'Fone Bluetooth Real QCY T13 ANC',
                        'product_status_type' => 'onSelling',
                        'currency_code'       => 'BRL',
                    ],
                    'ae_multimedia_info_dto' => [
                        'image_urls' => 'https://ae-pic-a1.aliexpress-media.com/kf/REAL_QCY_MAIN.jpg;https://ae-pic-a1.aliexpress-media.com/kf/REAL_QCY_2.jpg',
                    ],
                    'ae_item_sku_info_dtos' => [
                        'ae_item_sku_info_d_t_o' => [
                            [
                                'sku_id'              => '1200001',
                                'offer_sale_price'    => '89.90',
                                'sku_available_stock' => 25,
                                'currency_code'       => 'BRL',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $ctx = new \DomainSystem\Plugins\domain_drop\Services\Assembly\ProductAssemblyContext([
            'id'         => '1005009999999999',
            'title'      => 'Título antigo de busca',
            'main_image' => 'https://ae-pic-a1.aliexpress-media.com/kf/WRONG_HAIRBRUSH_IMAGE.jpg',
            'price'      => 89.90,
        ]);

        $station = new \DomainSystem\Plugins\domain_drop\Services\Assembly\Stations\ProductDetailExtractionStation($api);
        $out = $station->process($ctx);

        $this->assertFalse($out->isAborted());
        $this->assertSame('Fone Bluetooth Real QCY T13 ANC', $out->get('title'));
        $this->assertSame(
            'https://ae-pic-a1.aliexpress-media.com/kf/REAL_QCY_MAIN.jpg',
            $out->get('main_image'),
            'A imagem principal DEVE ser sincronizada atomicamente com ae_multimedia_info_dto.image_urls[0] do mesmo produto.'
        );
    }

    public function testProductDetailStationAbortsEmptyResponseWhenLiveApiDetailRequired(): void
    {
        $api = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface::class);
        $api->method('getProductDetails')->willReturn([]);

        $ctx = new \DomainSystem\Plugins\domain_drop\Services\Assembly\ProductAssemblyContext([
            'id'         => '1005006245648839',
            'title'      => 'Item Fantasma Curado',
            'main_image' => 'https://ae-pic-a1.aliexpress-media.com/kf/Saf56a139d0034b62b7e6ecac7f3f90fao.jpg',
            'price'      => 11.00,
        ], ['require_live_api_detail' => true]);

        $station = new \DomainSystem\Plugins\domain_drop\Services\Assembly\Stations\ProductDetailExtractionStation($api);
        $out = $station->process($ctx);

        $this->assertTrue($out->isAborted(), 'Sem resposta viva de aliexpress.ds.product.get, item não deve passar em produção.');
    }

    public function testMediaSanitizationStationRejectsUnsplashStockPlaceholdersInLiveMode(): void
    {
        $ctx = new \DomainSystem\Plugins\domain_drop\Services\Assembly\ProductAssemblyContext([
            'id'         => '1005005967732299',
            'main_image' => 'https://images.unsplash.com/photo-1590658268037-6bf12165a8df?w=800',
            'images'     => ['https://images.unsplash.com/photo-1590658268037-6bf12165a8df?w=800'],
        ], ['block_stock_placeholders' => true]);

        $station = new \DomainSystem\Plugins\domain_drop\Services\Assembly\Stations\MediaSanitizationStation(false);
        $out = $station->process($ctx);

        $this->assertTrue($out->isAborted(), 'Fotos genéricas do Unsplash devem ser bloqueadas na mineração ao vivo.');
    }

    public function testPurgeOfflinePausedAlsoRemovesGhostAndUnsplashDraftsWhilePreservingHealthyDrafts(): void
    {
        $ghostDraft = new \DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto(
            aliexpressId: '1005006245648839',
            title: 'Fone de Ouvido TWS Bluetooth Pro Cancelamento Ativo de Ruído',
            slug: 'fone-tws-fantasma-8839',
            costPriceUsd: 11.0,
            salePriceBrl: 142.92,
            mainImageUrl: 'https://ae-pic-a1.aliexpress-media.com/kf/Saf56a139d0034b62b7e6ecac7f3f90fao.jpg',
            images: ['https://ae-pic-a1.aliexpress-media.com/kf/Saf56a139d0034b62b7e6ecac7f3f90fao.jpg'],
            category: 'Eletrônicos & Gadget',
            attributes: [],
            status: 'draft',
            id: 1352
        );

        $unsplashDraft = new \DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto(
            aliexpressId: '1005007777771376',
            title: 'Modelador com Capa Unsplash',
            slug: 'modelador-unsplash-1376',
            costPriceUsd: 25.0,
            salePriceBrl: 199.0,
            mainImageUrl: 'https://images.unsplash.com/photo-1590658268037-6bf12165a8df?w=800',
            images: ['https://images.unsplash.com/photo-1590658268037-6bf12165a8df?w=800', 'https://ae01.alicdn.com/kf/real.jpg'],
            category: 'Beleza',
            attributes: ['stock_quantity' => 2072, 'delivery_estimate' => 'Entrega estimada em até 7 dias'],
            status: 'draft',
            id: 1376
        );

        $healthyDraft = new \DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto(
            aliexpressId: '1005008888881413',
            title: 'Jaqueta Corta-Vento Real',
            slug: 'jaqueta-real-1413',
            costPriceUsd: 18.0,
            salePriceBrl: 127.87,
            mainImageUrl: 'https://ae-pic-a1.aliexpress-media.com/kf/S6f9914b5837a49c4bd84c7c2f657bb55Q.jpg',
            images: ['https://ae-pic-a1.aliexpress-media.com/kf/S6f9914b5837a49c4bd84c7c2f657bb55Q.jpg', 'https://ae01.alicdn.com/kf/2.jpg'],
            category: 'Moda',
            attributes: ['stock_quantity' => 480, 'delivery_estimate' => 'Entrega estimada em até 7 dias'],
            status: 'draft',
            id: 1413
        );

        $deletedIds = [];
        $repo = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface::class);
        $repo->method('list')->willReturnCallback(static function (array $filters, int $limit, int $offset) use ($ghostDraft, $unsplashDraft, $healthyDraft): array {
            if ($offset > 0) {
                return [];
            }
            if (($filters['status'] ?? '') === 'draft') {
                return [$ghostDraft, $unsplashDraft, $healthyDraft];
            }
            return [];
        });
        $repo->method('delete')->willReturnCallback(static function (int $id) use (&$deletedIds): bool {
            $deletedIds[] = $id;
            return true;
        });

        $api = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface::class);
        $sentinel = new \DomainSystem\Plugins\domain_drop\Services\SupplierHealthSentinelService($repo, $api);
        try {
            $res = $sentinel->purgeOfflinePaused(null);

            $this->assertSame(2, $res['deleted']);
            $this->assertSame(2, $res['deleted_ghost_drafts']);
            $this->assertSame([1352, 1376], $deletedIds);
        } finally {
            $blocklist = new \DomainSystem\Plugins\domain_drop\Services\DeletedProductBlocklist();
            $blocklist->unblock('1005006245648839');
            $blocklist->unblock('1005007777771376');
        }
    }

    public function testManualImportSingleProductAndBrowserSourceDefaultToDraftSupervisionQueue(): void
    {
        $tmpCfg = sys_get_temp_dir() . '/dd_draft_default_' . uniqid() . '.json';
        file_put_contents($tmpCfg, json_encode(['enabled' => true]));

        try {
            $api = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface::class);
            $api->method('getProductDetails')->willReturn([
                'aliexpress_ds_product_get_response' => [
                    'rsp_code' => 200,
                    'result'   => [
                        'ae_item_base_info_dto' => [
                            'product_id'          => '1005009123456789',
                            'subject'             => 'Jaqueta Impermeável Manual',
                            'product_status_type' => 'onSelling',
                            'currency_code'       => 'BRL',
                        ],
                        'ae_multimedia_info_dto' => [
                            'image_urls' => 'https://ae-pic-a1.aliexpress-media.com/kf/S6f9914b5837a49c4bd84c7c2f657bb55Q.jpg',
                        ],
                        'ae_item_sku_info_dtos' => [
                            'ae_item_sku_info_d_t_o' => [
                                [
                                    'sku_id'              => '1200009',
                                    'offer_sale_price'    => '80.00',
                                    'sku_available_stock' => 50,
                                    'currency_code'       => 'BRL',
                                ],
                            ],
                        ],
                    ],
                ],
            ]);

            $currency = new \DomainSystem\Plugins\domain_drop\Services\CurrencyConverterService();
            $ai = new \DomainSystem\Plugins\domain_drop\Services\AiProductEnricherService();
            $savedStatuses = [];
            $repo = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface::class);
            $repo->method('save')->willReturnCallback(static function (\DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto $dto) use (&$savedStatuses): int {
                $savedStatuses[] = $dto->status;
                return 999;
            });
            $repo->method('findById')->willReturn(null);

            $service = new \DomainSystem\Plugins\domain_drop\Services\ProductMiningService(
                $api,
                $currency,
                $ai,
                $repo,
                null,
                $tmpCfg
            );

            $single = $service->importSingleProduct('1005009123456789');
            $this->assertSame('draft', $single->status, 'Importação manual por URL/ID deve ir para draft (Fila de Supervisão) por padrão.');

            $rawHtml = '<html><head><meta property="og:title" content="Jaqueta Browser Teste - AliExpress"><meta property="og:image" content="https://ae-pic-a1.aliexpress-media.com/kf/S6f9914b5837a49c4bd84c7c2f657bb55Q.jpg"><link rel="canonical" href="https://pt.aliexpress.com/item/1005009123456790.html"></head><body><div>dis!BRL!180.00!99.00!</div></body></html>';
            $fromBrowser = $service->importFromBrowserSource($rawHtml, 'Moda, Roupas & Vestuário');
            $this->assertSame('draft', $fromBrowser->status, 'Importação manual por HTML do navegador deve ir para draft (Fila de Supervisão) por padrão.');
            $this->assertSame(['draft', 'draft'], $savedStatuses);
        } finally {
            @unlink($tmpCfg);
        }
    }
}
