<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_drop\Adapters\DropshipProductPurchasableAdapter;
use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use DomainSystem\Plugins\domain_drop\Repositories\PdoDropshipCatalogRepository;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Regressão Crítica: garante que ao editar o preço/comissão de um produto no DomainDrop,
 * o preço exibido no card (`salePriceBrl`), na página "Ver Detalhes" (variantes SKU)
 * e no botão "Comprar" (`DropshipProductPurchasableAdapter::getPrice()`) sejam 100% idênticos.
 */
final class DomainDropPriceSyncTest extends TestCase
{
    private PDO $pdo;
    private PdoDropshipCatalogRepository $repo;

    protected function setUp(): void
    {
        if (!class_exists(PdoDropshipCatalogRepository::class)) {
            $this->markTestSkipped('Plugin domain_drop não instalado neste ambiente isolado.');
        }
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->repo = new PdoDropshipCatalogRepository($this->pdo);
    }

    public function testUpdatePriceSyncsAllSkuVariantsAndCheckoutAdapterPrice(): void
    {
        $product = new DropshipProductDto(
            aliexpressId: '100500987654321',
            title: 'Fone Bluetooth Pro',
            slug: 'fone-bluetooth-pro',
            costPriceUsd: 20.00,
            salePriceBrl: 220.00,
            mainImageUrl: 'https://example.com/fone.webp',
            images: ['https://example.com/fone.webp'],
            category: 'Eletrônicos',
            description: 'Fone com cancelamento de ruído',
            rating: 4.9,
            ordersCount: 300,
            attributes: [
                'variants' => [
                    [
                        'sku_id'         => 'sku_black',
                        'options'        => ['Cor' => 'Preto'],
                        'price_brl'      => 220.00,
                        'cost_price_usd' => 20.00,
                        'stock'          => 50,
                    ],
                    [
                        'sku_id'         => 'sku_white',
                        'options'        => ['Cor' => 'Branco'],
                        'price_brl'      => 220.00,
                        'cost_price_usd' => 20.00,
                        'stock'          => 40,
                    ],
                ],
            ],
            status: 'published'
        );

        $id = $this->repo->save($product);
        $this->assertGreaterThan(0, $id);

        // Admin edita a comissão para 75% (preço de venda cai de R$ 220,00 para R$ 175,00)
        $this->assertTrue($this->repo->updatePrice($id, 175.00));

        $reloaded = $this->repo->findById($id);
        $this->assertNotNull($reloaded);
        $this->assertSame(175.00, $reloaded->salePriceBrl);

        // 1. Todas as variantes SKU ("Ver Detalhes") devem refletir exatamente R$ 175,00
        $variants = $reloaded->getVariants();
        $this->assertCount(2, $variants);
        foreach ($variants as $v) {
            $this->assertSame(175.00, $v->priceBrl, "Variante {$v->skuId} manteve preço antigo!");
        }

        // 2. O Checkout Adapter ("Comprar") com ou sem SKU selecionado deve cobrar exatamente R$ 175,00
        $adapterDefault = new DropshipProductPurchasableAdapter($reloaded);
        $adapterSku = new DropshipProductPurchasableAdapter($reloaded, 'sku_black');
        $this->assertSame(175.00, $adapterDefault->getPrice());
        $this->assertSame(175.00, $adapterSku->getPrice());

        // 3. Re-sincronização futura do AliExpress NÃO pode reverter o preço das variantes
        $incomingSync = new DropshipProductDto(
            aliexpressId: '100500987654321',
            title: 'Fone Bluetooth Pro',
            slug: 'fone-bluetooth-pro',
            costPriceUsd: 20.00,
            salePriceBrl: 250.00,
            mainImageUrl: 'https://example.com/fone.webp',
            images: ['https://example.com/fone.webp'],
            category: 'Eletrônicos',
            description: 'Fone com cancelamento de ruído',
            rating: 4.9,
            ordersCount: 350,
            attributes: [
                'variants' => [
                    ['sku_id' => 'sku_black', 'options' => ['Cor' => 'Preto'], 'price_brl' => 250.00, 'cost_price_usd' => 20.00, 'stock' => 50],
                    ['sku_id' => 'sku_white', 'options' => ['Cor' => 'Branco'], 'price_brl' => 250.00, 'cost_price_usd' => 20.00, 'stock' => 40],
                ],
            ],
            status: 'published'
        );

        $this->repo->save($incomingSync);
        $afterSync = $this->repo->findById($id);
        $this->assertSame(175.00, $afterSync->salePriceBrl);
        $this->assertSame(175.00, $afterSync->findVariantBySku('sku_black')->priceBrl);
    }

    public function testSelfHealingHydrateFixesAlreadyEditedProductsWithStaleVariantPrices(): void
    {
        // Simula produto JÁ editado em produção antes da correção:
        // sale_price_brl = 140.00 + manual_overrides.sale_price_brl, mas variant.price_brl ainda = 200.00 no banco
        $staleAttrs = json_encode([
            'manual_overrides' => ['sale_price_brl' => '2026-12-01 20:00:00'],
            'variants' => [
                ['sku_id' => 'sku_64', 'options' => ['Modelo' => '64GB'], 'price_brl' => 200.00, 'cost_price_usd' => 15.0, 'stock' => 20],
                ['sku_id' => 'sku_128', 'options' => ['Modelo' => '128GB'], 'price_brl' => 240.00, 'cost_price_usd' => 18.0, 'stock' => 20],
            ],
        ]);

        $stmt = $this->pdo->prepare("
            INSERT INTO domain_drop_catalog
                (aliexpress_id, title, slug, cost_price_usd, sale_price_brl, main_image_url, images, category, description, rating, orders_count, attributes, status, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            '100500111222333', 'Gadget Teste', 'gadget-teste', 15.0, 140.00,
            'https://example.com/g.webp', '[]', 'Eletrônicos', 'Desc', 4.8, 100,
            $staleAttrs, 'published', '2026-12-01 19:00:00', '2026-12-01 20:00:00',
        ]);

        $loaded = $this->repo->findBySlug('gadget-teste');
        $this->assertNotNull($loaded);
        $this->assertSame(140.00, $loaded->salePriceBrl);
        // Variante base (64GB) auto-corrigida para exatos R$ 140,00; 128GB escalada proporcionalmente (240 * 140 / 200 = 168.00)
        $this->assertSame(140.00, $loaded->findVariantBySku('sku_64')->priceBrl);
        $this->assertSame(168.00, $loaded->findVariantBySku('sku_128')->priceBrl);
    }

    public function testPurchasableAdapterExposesFreeAndPaidStandardShippingAccurately(): void
    {
        $paidProduct = new DropshipProductDto(
            aliexpressId: '100500555666',
            title: 'Produto Frete Pago',
            slug: 'produto-frete-pago',
            costPriceUsd: 10.0,
            salePriceBrl: 120.00,
            mainImageUrl: 'https://example.com/p.webp',
            images: [],
            category: 'Casa',
            description: 'Desc',
            attributes: [
                'frete_gratis' => false,
                'frete_tipo'   => 'pago',
                'frete_valor'  => 24.90,
            ],
            status: 'published',
            id: 42
        );

        $paidAdapter = new DropshipProductPurchasableAdapter($paidProduct);
        $this->assertFalse($paidAdapter->isFreeShipping());
        $this->assertSame(24.90, $paidAdapter->getStandardShippingPrice());

        $freeProduct = new DropshipProductDto(
            aliexpressId: '100500555667',
            title: 'Produto Frete Gratis',
            slug: 'produto-frete-gratis',
            costPriceUsd: 10.0,
            salePriceBrl: 120.00,
            mainImageUrl: 'https://example.com/p.webp',
            images: [],
            category: 'Casa',
            description: 'Desc',
            attributes: ['frete_gratis' => true, 'frete_tipo' => 'gratis', 'frete_valor' => 0.0],
            status: 'published',
            id: 43
        );

        $freeAdapter = new DropshipProductPurchasableAdapter($freeProduct);
        $this->assertTrue($freeAdapter->isFreeShipping());
        $this->assertSame(0.0, $freeAdapter->getStandardShippingPrice());
    }

    public function testSyncSingleProductQueriesFreightAndUpdatesDeliveryEstimateWhenProductGetOmitsIt(): void
    {
        $product = new DropshipProductDto(
            aliexpressId: '1005007575302849',
            title: 'Câmera Lenovo 5MP',
            slug: 'camera-lenovo-5mp',
            costPriceUsd: 20.0,
            salePriceBrl: 200.00,
            mainImageUrl: 'https://example.com/cam.webp',
            images: [],
            category: 'Eletrônicos',
            description: 'Desc',
            attributes: [
                'cost_price_brl'    => 100.00,
                'stock_quantity'    => 50,
                'delivery_estimate' => '12 a 20 Jan',
            ],
            status: 'published',
            id: null
        );
        $savedId = $this->repo->save($product);

        $apiClient = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface::class);
        $apiClient->method('getProductDetails')->willReturn([
            'ae_item_base_info_dto' => ['product_status_type' => 'onSelling'],
            'ae_item_sku_info_dtos' => [
                'ae_item_sku_info_d_t_o' => [
                    [
                        'sku_id'              => '120000123456',
                        'sku_available_stock' => 50,
                        'offer_sale_price'    => '100.00',
                        'currency_code'       => 'BRL',
                    ],
                ],
            ],
            // Sem delivery_time no product.get -> deve acionar queryFreight!
        ]);
        $apiClient->expects($this->once())
            ->method('queryFreight')
            ->with($this->callback(static fn (array $req): bool => ($req['productId'] ?? '') === '1005007575302849' && ($req['selectedSkuId'] ?? '') === '120000123456'))
            ->willReturn([
                'delivery_options' => [
                    'delivery_option_d_t_o' => [
                        [
                            'code'              => 'CAINIAO_STANDARD',
                            'min_delivery_days' => 12,
                            'max_delivery_days' => 20,
                        ],
                    ],
                ],
            ]);

        $syncService = new \DomainSystem\Plugins\domain_drop\Services\ProductPriceSyncService(
            catalogRepo: $this->repo,
            apiClient: $apiClient
        );

        $res = $syncService->syncSingleProduct($savedId);
        $this->assertTrue($res['success']);
        $this->assertSame('updated', $res['action']);
        $this->assertStringContainsString('Entrega estimada: 12 a 20 dias', $res['message']);

        $reloaded = $this->repo->findById($savedId);
        $this->assertNotNull($reloaded);
        $this->assertSame('Entrega estimada: 12 a 20 dias', (string)($reloaded->attributes['delivery_estimate'] ?? ''));
    }
}
