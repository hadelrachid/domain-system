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
}
