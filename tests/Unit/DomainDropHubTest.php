<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface;
use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use DomainSystem\Plugins\domain_drop\Repositories\PdoDropshipCatalogRepository;
use DomainSystem\Plugins\domain_drop\Services\AiProductEnricherService;
use DomainSystem\Plugins\domain_drop\Services\AliExpressApiClient;
use DomainSystem\Plugins\domain_drop\Services\CurrencyConverterService;
use DomainSystem\Plugins\domain_drop\Services\ProductMiningService;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Suíte de Testes Unitários do Hub DomainDrop (SOLID / Clean Architecture).
 */
class DomainDropHubTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        if (!is_dir(dirname(__DIR__, 2) . '/src/Plugins/commerce')) { $this->markTestSkipped('Plugin agregado externo [commerce] não está presente no checkout.'); return; }
        if (!is_dir(dirname(__DIR__, 2) . '/src/Plugins/domain_drop')) { $this->markTestSkipped('Plugin agregado externo [domain_drop] não está presente no checkout.'); return; }
        parent::setUp();
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // Executa a migração do DomainDrop em memória SQLite
        $migration = require dirname(__DIR__, 2) . '/src/Plugins/domain_drop/migrations/2026_11_10_000001_create_domain_drop_tables.php';
        if (is_array($migration) && isset($migration['up'])) {
            ($migration['up'])($this->pdo);
        }
    }

    public function testAliExpressSignatureGenerationFollowsOfficialProtocol(): void
    {
        $client = new AliExpressApiClient('test_app_key', 'test_secret');

        $params = [
            'app_key'     => 'test_app_key',
            'timestamp'   => '1700000000000',
            'sign_method' => 'sha256',
            'method'      => 'aliexpress.ds.product.get',
            'product_id'  => '1005001234567890',
        ];

        $signature = $client->generateSignature('aliexpress.ds.product.get', $params);

        // Verifica ordenação lexicográfica e concatenação
        ksort($params);
        $expectedQuery = '';
        foreach ($params as $k => $v) {
            $expectedQuery .= $k . $v;
        }
        $expectedSignature = strtoupper(hash_hmac('sha256', $expectedQuery, 'test_secret'));

        $this->assertSame($expectedSignature, $signature);
        $this->assertMatchesRegularExpression('/^[A-F0-9]{64}$/', $signature);
    }

    public function testCurrencyConverterCalculatesMarkupAndEnforcesMinimumMargin(): void
    {
        $tmpCache = sys_get_temp_dir() . '/test_exchange_rate_' . uniqid() . '.json';
        file_put_contents($tmpCache, json_encode(['USD' => 6.00]));

        $converter = new CurrencyConverterService($tmpCache, 3600);

        // Taxa de câmbio
        $rate = $converter->getExchangeRate('USD', 'BRL');
        $this->assertEqualsWithDelta(6.00, $rate, 0.01);

        // Custo $10.00 USD -> BRL R$ 60,00
        $costBrl = 10.00 * $rate;
        $this->assertEqualsWithDelta(60.00, $costBrl, 0.01);

        // Preço de venda com 100% markup -> R$ 120,00 (lucro R$ 60,00 >= R$ 30,00 min)
        $salePrice = $converter->calculateSalePrice(10.00, 100.0, 30.0);
        $this->assertEqualsWithDelta(120.00, $salePrice, 0.01);

        // Preço de venda para produto barato ($1.00 USD = R$ 6.00 BRL)
        // Com markup 50% daria R$ 9,00 (lucro R$ 3,00), mas minMargin é R$ 25,00 -> venda deve ser no mínimo R$ 31,00
        $cheapSalePrice = $converter->calculateSalePrice(1.00, 50.0, 25.0);
        $this->assertEqualsWithDelta(31.00, $cheapSalePrice, 0.01);

        @unlink($tmpCache);
    }

    public function testAiProductEnricherCleansSpamAndFormatsCopy(): void
    {
        $enricher = new AiProductEnricherService();

        $spamTitle = "2026 Hot Sale Dropship 100% New Free Shipping Best Quality Earphone TWS Wireless Bluetooth";
        $cleaned = $enricher->polishTitle($spamTitle);

        $this->assertStringNotContainsStringIgnoringCase('Hot Sale', $cleaned);
        $this->assertStringNotContainsStringIgnoringCase('Dropship', $cleaned);
        $this->assertStringNotContainsStringIgnoringCase('Free Shipping', $cleaned);
        $this->assertStringContainsString('Earphone', $cleaned);

        $copy = $enricher->generateSalesCopy("Fones sem fio ergonômicos com bateria de longa duração.", ['Bluetooth' => '5.3']);
        $this->assertStringContainsString('Qualidade Comprovada', $copy);
        $this->assertStringContainsString('Envio com Rastreio', $copy);
        $this->assertStringContainsString('Especificações Técnicas', $copy);
    }

    public function testPdoDropshipCatalogRepositoryCrudOperations(): void
    {
        $repo = new PdoDropshipCatalogRepository($this->pdo);

        $product = new DropshipProductDto(
            aliexpressId: '100500999888777',
            title: 'Smartwatch Ultra Pro Max 2026',
            slug: 'smartwatch-ultra-pro-max-2026',
            costPriceUsd: 15.50,
            salePriceBrl: 189.90,
            mainImageUrl: 'https://ae01.alicdn.com/kf/test_smartwatch.jpg',
            images: ['https://ae01.alicdn.com/kf/img1.jpg'],
            category: 'Eletrônicos',
            description: 'Relógio inteligente de alta precisão',
            rating: 4.8,
            ordersCount: 1500,
            attributes: ['cor' => 'preto'],
            status: 'published'
        );

        $savedId = $repo->save($product);
        $this->assertGreaterThan(0, $savedId);

        // Busca por ID
        $found = $repo->findById($savedId);
        $this->assertNotNull($found);
        $this->assertSame('Smartwatch Ultra Pro Max 2026', $found->title);
        $this->assertEqualsWithDelta(189.90, $found->salePriceBrl, 0.01);
        $this->assertSame(4.8, $found->rating);

        // Busca por AliExpress ID
        $foundByAe = $repo->findByAliExpressId('100500999888777');
        $this->assertNotNull($foundByAe);
        $this->assertSame($savedId, $foundByAe->id);

        // Listagem & Contagem
        $list = $repo->list(['category' => 'Eletrônicos']);
        $this->assertCount(1, $list);
        $this->assertSame(1, $repo->count(['category' => 'Eletrônicos']));

        $categories = $repo->getCategories();
        $this->assertContains('Eletrônicos', $categories);

        // Deletar
        $this->assertTrue($repo->delete($savedId));
        $this->assertNull($repo->findById($savedId));
        $this->assertSame(0, $repo->count());
    }

    public function testProductMiningServiceWithMockApiClient(): void
    {
        $mockApi = $this->createMock(AliExpressApiClientInterface::class);
        $mockApi->method('searchProducts')->willReturn([
            [
                'product_id' => '100500444555666',
                'product_title' => 'Hot Sale New Portable Mini Vacuum Cleaner Cordless',
                'target_sale_price' => '12.00',
                'product_main_image_url' => 'https://ae01.alicdn.com/kf/cleaner.jpg',
                'evaluate_rate' => '4.9',
                'volume' => 3200,
            ]
        ]);

        $mockApi->method('getProductDetails')->willReturn([
            'result' => [
                'product_id' => '100500444555666',
                'product_title' => 'Hot Sale New Portable Mini Vacuum Cleaner Cordless',
                'target_sale_price' => '12.00',
                'product_main_image_url' => 'https://ae01.alicdn.com/kf/cleaner.jpg',
                'evaluate_rate' => '4.9',
                'volume' => 3200,
            ]
        ]);

        $tmpCache = sys_get_temp_dir() . '/test_exchange_' . uniqid() . '.json';
        file_put_contents($tmpCache, json_encode(['USD' => 5.50]));
        $converter = new CurrencyConverterService($tmpCache);
        $enricher = new AiProductEnricherService();
        $repo = new PdoDropshipCatalogRepository($this->pdo);

        $miningService = new ProductMiningService(
            $mockApi,
            $converter,
            $enricher,
            $repo
        );

        // 1. Mineração em lote
        $mined = $miningService->mineTrendingProducts('Casa Inteligente', 1, true);
        $this->assertCount(1, $mined);

        $product = $mined[0];
        $this->assertSame('100500444555666', $product->aliexpressId);
        $this->assertStringNotContainsStringIgnoringCase('Hot Sale', $product->title);
        $this->assertEqualsWithDelta(12.00, $product->costPriceUsd, 0.01);
        $this->assertNotNull($product->id);

        // 2. Importação via URL completa
        $imported = $miningService->importSingleProduct('https://pt.aliexpress.com/item/100500444555666.html?spm=a2g0o.home');
        $this->assertSame($product->id, $imported->id);

        @unlink($tmpCache);
    }

    public function testProductMiningServiceParsesOfficialIopMultimediaGalleryAndSkus(): void
    {
        $mockApi = $this->createMock(AliExpressApiClientInterface::class);
        $mockApi->method('getProductDetails')->willReturn([
            'result' => [
                'ae_item_base_info_dto' => [
                    'product_id' => '1005013345247302',
                    'subject' => 'Pulseira Homem de Ferro para Apple Watch 49mm 45mm Silicone Ultra',
                    'detail' => '<p>Descrição rica com detalhes do produto</p>',
                    'avg_evaluation_rating' => '4.9',
                ],
                'ae_multimedia_info_dto' => [
                    'image_urls' => 'https://ae-pic-a1.aliexpress-media.com/kf/S034dd953aa8d4e5c9744115de0efc991x.jpg;https://ae-pic-a1.aliexpress-media.com/kf/Sf1fdef1c56604b1bbd4ba590e1f0bd72g.jpg;https://ae-pic-a1.aliexpress-media.com/kf/Sdffac8fe8ce64e7594b0017a48d2dcf6C.jpg',
                ],
                'ae_item_sku_info_dtos' => [
                    'ae_item_sku_info_d_t_o' => [
                        [
                            'sku_price' => '5.50',
                            'sku_image_url' => 'https://ae-pic-a1.aliexpress-media.com/kf/S6d426a8dcf3b480bb7d1e83ab6666db10/208x824.png',
                        ]
                    ]
                ],
                'target_sale_price' => '5.50',
            ]
        ]);

        $tmpCache = sys_get_temp_dir() . '/test_exchange_' . uniqid() . '.json';
        file_put_contents($tmpCache, json_encode(['USD' => 5.25]));
        $converter = new CurrencyConverterService($tmpCache);
        $enricher = new AiProductEnricherService();
        $repo = new PdoDropshipCatalogRepository($this->pdo);

        $miningService = new ProductMiningService($mockApi, $converter, $enricher, $repo);
        $dto = $miningService->importSingleProduct('1005013345247302');

        $this->assertSame('1005013345247302', $dto->aliexpressId);
        $this->assertStringContainsString('Pulseira Homem de Ferro', $dto->title);
        $this->assertSame('https://ae-pic-a1.aliexpress-media.com/kf/S034dd953aa8d4e5c9744115de0efc991x.jpg', $dto->mainImageUrl);
        // Galeria deve conter as 3 imagens do multimedia + 1 do SKU
        $this->assertCount(4, $dto->images);
        $this->assertContains('https://ae-pic-a1.aliexpress-media.com/kf/Sf1fdef1c56604b1bbd4ba590e1f0bd72g.jpg', $dto->images);
        $this->assertContains('https://ae-pic-a1.aliexpress-media.com/kf/S6d426a8dcf3b480bb7d1e83ab6666db10/208x824.png', $dto->images);

        @unlink($tmpCache);
    }

    public function testDropshipProductPurchasableAdapterIntegratesWithCommerce(): void
    {
        $product = new DropshipProductDto(
            aliexpressId: '100500123987',
            title: 'Lâmpada Inteligente RGB Wi-Fi',
            slug: 'lampada-inteligente-rgb-wifi',
            costPriceUsd: 5.00,
            salePriceBrl: 49.90,
            mainImageUrl: 'https://ae01.alicdn.com/lampada.jpg',
            images: [],
            category: 'Casa Inteligente',
            description: 'Controle de iluminação por voz e app.',
            rating: 4.9,
            ordersCount: 850,
            attributes: [],
            status: 'published',
            id: 42
        );

        $adapter = new \DomainSystem\Plugins\domain_drop\Adapters\DropshipProductPurchasableAdapter($product);

        $this->assertInstanceOf(\DomainSystem\Plugins\commerce\Contracts\PurchasableItemInterface::class, $adapter);
        $this->assertSame(42, $adapter->getId());
        $this->assertSame('dropship_product', $adapter->getItemType());
        $this->assertSame('Lâmpada Inteligente RGB Wi-Fi', $adapter->getTitle());
        $this->assertEqualsWithDelta(49.90, $adapter->getPrice(), 0.01);
        $this->assertTrue($adapter->isAvailable());
        $this->assertSame('https://ae01.alicdn.com/lampada.jpg', $adapter->getThumbnailUrl());
    }

    public function testPdoDropshipOrderRepositoryLifecycleAndFulfillment(): void
    {
        $repo = new \DomainSystem\Plugins\domain_drop\Repositories\PdoDropshipOrderRepository($this->pdo);

        $orderData = [
            'order_ref'          => 'ORD_DROP_TEST_2026',
            'customer_name'      => 'João da Silva',
            'customer_email'     => 'joao@exemplo.com',
            'customer_document'  => '12345678901',
            'shipping_address'    => ['cidade' => 'São Paulo', 'uf' => 'SP', 'cep' => '01001-000'],
            'status'             => 'paid',
            'total_paid_brl'     => 149.90,
        ];

        $orderId = $repo->create($orderData);
        $this->assertGreaterThan(0, $orderId);

        // Busca por referência
        $found = $repo->findByOrderRef('ORD_DROP_TEST_2026');
        $this->assertNotNull($found);
        $this->assertSame('João da Silva', $found['customer_name']);
        $this->assertSame('paid', $found['status']);
        $this->assertEqualsWithDelta(149.90, (float)$found['total_paid_brl'], 0.01);

        // Atualização de Fulfillment (AliExpress Order ID e Código de Rastreamento)
        $updated = $repo->updateFulfillment('ORD_DROP_TEST_2026', 'shipped', 'AE_ORDER_88776655', 'NL123456789BR');
        $this->assertTrue($updated);

        $shipped = $repo->findByOrderRef('ORD_DROP_TEST_2026');
        $this->assertNotNull($shipped);
        $this->assertSame('shipped', $shipped['status']);
        $this->assertSame('AE_ORDER_88776655', $shipped['aliexpress_order_id']);
        $this->assertSame('NL123456789BR', $shipped['tracking_code']);

        // Listagem com filtro
        $list = $repo->list(['status' => 'shipped']);
        $this->assertCount(1, $list);
        $this->assertSame('ORD_DROP_TEST_2026', $list[0]['order_ref']);
    }

    public function testDropshipShowcaseBlockAndProviderForFlexTheme(): void
    {
        $repo = new PdoDropshipCatalogRepository($this->pdo);

        // Salva um produto para a vitrine
        $product = new DropshipProductDto(
            aliexpressId: '100500777111',
            title: 'Caixa de Som Portátil Bluetooth Pro',
            slug: 'caixa-som-bluetooth-pro',
            costPriceUsd: 8.00,
            salePriceBrl: 89.90,
            mainImageUrl: 'https://ae01.alicdn.com/caixa.jpg',
            images: [],
            category: 'Eletrônicos',
            description: 'Som estéreo potente e à prova d água.',
            rating: 4.9,
            ordersCount: 4200,
            attributes: [],
            status: 'published'
        );
        $savedId = $repo->save($product);

        $registry = new \DomainSystem\Core\Theme\Parts\Blocks\BlockRegistry();
        $provider = new \DomainSystem\Plugins\domain_drop\Blocks\DropshipBlockProvider($repo);
        $provider->registerBlocks($registry);

        $this->assertTrue($registry->has('dropship_showcase'));
        $block = $registry->get('dropship_showcase');
        $this->assertNotNull($block);
        $this->assertSame('dropship_showcase', $block->getType());
        $this->assertSame('ecommerce', $block->getCategory());

        // Renderização com produtos
        $html = $block->render([
            'title'       => 'Ofertas Relâmpago Dropship',
            'columns'     => 4,
            'limit'       => 8,
            'button_text' => 'Quero Comprar',
        ]);

        $this->assertStringContainsString('Ofertas Relâmpago Dropship', $html);
        $this->assertStringContainsString('Caixa de Som Portátil Bluetooth Pro', $html);
        $this->assertStringContainsString('R$ 89,90', $html);
        $this->assertTrue(str_contains($html, 'checkout/produto/' . $savedId) || str_contains($html, 'Escolher Opções'));
        $this->assertTrue(str_contains($html, 'Quero Comprar') || str_contains($html, 'Escolher Opções'));
    }

    public function testDropshipFrontControllerStorefrontAndSingleProduct(): void
    {
        $repo = new PdoDropshipCatalogRepository($this->pdo);

        $product = new DropshipProductDto(
            aliexpressId: '100500888333',
            title: 'Mochila Impermeável Antifurto USB',
            slug: 'mochila-impermeavel-antifurto-usb',
            costPriceUsd: 14.00,
            salePriceBrl: 149.90,
            mainImageUrl: 'https://ae01.alicdn.com/mochila.jpg',
            images: ['https://ae01.alicdn.com/mochila.jpg', 'https://ae01.alicdn.com/mochila_side.jpg'],
            category: 'Acessórios',
            description: '<p>Mochila reforçada com entrada USB externa.</p>',
            rating: 4.8,
            ordersCount: 2300,
            attributes: [],
            status: 'published'
        );
        $savedId = $repo->save($product);

        $controller = new \DomainSystem\Plugins\domain_drop\Controllers\DropshipFrontController($repo);

        // 1. Vitrine da Loja (/loja)
        $requestStore = new \DomainSystem\Core\Http\Request(['cat' => 'Acessórios']);
        $responseStore = $controller->storefront($requestStore);

        $this->assertSame(200, $responseStore->getStatusCode());
        $bodyStore = $responseStore->getContent();
        $this->assertStringContainsString('Loja Oficial', $bodyStore);
        $this->assertStringContainsString('Mochila Impermeável Antifurto USB', $bodyStore);
        $this->assertStringContainsString('Acessórios', $bodyStore);
        $this->assertStringContainsString('R$ 149,90', $bodyStore);

        // 2. Página Dedicada do Produto (/produto/mochila-impermeavel-antifurto-usb)
        $requestProd = new \DomainSystem\Core\Http\Request();
        $responseProd = $controller->singleProduct($requestProd, 'mochila-impermeavel-antifurto-usb');

        $this->assertSame(200, $responseProd->getStatusCode());
        $bodyProd = $responseProd->getContent();
        $this->assertStringContainsString('Mochila Impermeável Antifurto USB', $bodyProd);
        $this->assertStringContainsString('Comprar Agora', $bodyProd);
        $this->assertStringContainsString('checkout/produto/' . $savedId, $bodyProd);
        $this->assertStringContainsString('Envio Internacional com Rastreio', $bodyProd);
    }

    public function testDropshipAdminControllerIndexRendersCatalogAndProductsCleanly(): void
    {
        $repo = new PdoDropshipCatalogRepository($this->pdo);

        // Adiciona um produto no repositório
        $product = new DropshipProductDto(
            aliexpressId: '10050011223344',
            title: 'Smartwatch Pro 2026 Amoled',
            slug: 'smartwatch-pro-2026-amoled',
            costPriceUsd: 20.00,
            salePriceBrl: 199.90,
            mainImageUrl: 'https://ae01.alicdn.com/watch.jpg',
            images: [],
            category: 'Eletrônicos',
            description: 'Relógio topo de linha.',
            rating: 4.9,
            ordersCount: 3000,
            attributes: [],
            status: 'published'
        );
        $repo->save($product);

        $mockApi = $this->createMock(AliExpressApiClientInterface::class);
        $tmpCache = sys_get_temp_dir() . '/test_admin_cache_' . uniqid() . '.json';
        file_put_contents($tmpCache, json_encode(['USD' => 5.50]));
        $converter = new CurrencyConverterService($tmpCache);
        $enricher = new AiProductEnricherService();
        $miningService = new ProductMiningService($mockApi, $converter, $enricher, $repo);

        $session = $this->createMock(\DomainSystem\Core\Contracts\SessionManagerInterface::class);
        $session->method('getCsrfToken')->willReturn('csrf_token_test');
        $session->method('getFlash')->willReturn(['type' => 'success', 'msg' => 'Bem-vindo ao DomainDrop!']);

        $tmpDir = sys_get_temp_dir() . '/ds_test_admin_' . uniqid();
        mkdir($tmpDir . '/config/plugins', 0777, true);

        $controller = new \DomainSystem\Plugins\domain_drop\Controllers\DropshipAdminController(
            catalogRepo: $repo,
            miningService: $miningService,
            currencyConverter: $converter,
            session: $session,
            orderRepo: new \DomainSystem\Plugins\domain_drop\Repositories\PdoDropshipOrderRepository($this->pdo),
            basePath: $tmpDir
        );

        $request = new \DomainSystem\Core\Http\Request();
        $response = $controller->index($request);

        $this->assertSame(200, $response->getStatusCode());
        $html = $response->getContent();
        $this->assertStringContainsString('DomainDrop Hub', $html);
        $this->assertStringContainsString('Smartwatch Pro 2026 Amoled', $html);
        $this->assertStringContainsString('R$ 199,90', $html);
        $this->assertStringContainsString('10050011223344', $html);

        // Limpeza
        @unlink($tmpCache);
        @unlink($tmpDir . '/config/plugins/domain_drop.json');
        @rmdir($tmpDir . '/config/plugins');
        @rmdir($tmpDir . '/config');
        @rmdir($tmpDir);
    }

    public function testDropshipAdminControllerPaginationWith50ItemsPerPage(): void
    {
        $repo = new PdoDropshipCatalogRepository($this->pdo);

        // Popula 60 produtos para testar paginação (Página 1: 50 itens, Página 2: 10 itens)
        for ($i = 1; $i <= 60; $i++) {
            $repo->save(new DropshipProductDto(
                aliexpressId: 'ae_page_test_' . $i,
                title: 'Produto Teste Paginacao ' . $i,
                slug: 'produto-teste-paginacao-' . $i,
                costPriceUsd: 10.00 + $i,
                salePriceBrl: 100.00 + $i,
                mainImageUrl: 'https://ae01.alicdn.com/img_' . $i . '.jpg',
                images: [],
                category: 'Eletrônicos & Gadget',
                description: 'Desc ' . $i,
                rating: 4.9,
                ordersCount: 1000 + $i,
                attributes: [],
                status: 'published'
            ));
        }

        $mockApi = $this->createMock(AliExpressApiClientInterface::class);
        $converter = new CurrencyConverterService();
        $enricher = new AiProductEnricherService();
        $miningService = new ProductMiningService($mockApi, $converter, $enricher, $repo);

        $session = $this->createMock(\DomainSystem\Core\Contracts\SessionManagerInterface::class);
        $session->method('getCsrfToken')->willReturn('csrf_token_test');
        $session->method('getFlash')->willReturn(null);

        $controller = new \DomainSystem\Plugins\domain_drop\Controllers\DropshipAdminController(
            catalogRepo: $repo,
            miningService: $miningService,
            currencyConverter: $converter,
            session: $session
        );

        // Página 1: Deve conter 48 produtos e indicar Página 1 de 2
        $reqP1 = new \DomainSystem\Core\Http\Request(['page' => '1']);
        $respP1 = $controller->index($reqP1);
        $htmlP1 = $respP1->getContent();
        $this->assertSame(200, $respP1->getStatusCode());
        $this->assertStringContainsString('Página 1 de 2', $htmlP1);
        $this->assertStringContainsString('48 por página', $htmlP1);

        // Página 2: Deve conter os 10 restantes e indicar Página 2 de 2
        $reqP2 = new \DomainSystem\Core\Http\Request(['page' => '2']);
        $respP2 = $controller->index($reqP2);
        $htmlP2 = $respP2->getContent();
        $this->assertSame(200, $respP2->getStatusCode());
        $this->assertStringContainsString('Página 2 de 2', $htmlP2);
    }

    public function testDropshipAdminControllerMiningActionPopulatesCatalog(): void
    {
        $repo = new PdoDropshipCatalogRepository($this->pdo);
        $this->assertSame(0, $repo->count());

        $mockApi = $this->createMock(AliExpressApiClientInterface::class);
        $mockApi->method('searchProducts')->willReturn([]); // Força uso do fallback curado

        $tmpCache = sys_get_temp_dir() . '/test_admin_mine_' . uniqid() . '.json';
        file_put_contents($tmpCache, json_encode(['USD' => 5.50]));
        $converter = new CurrencyConverterService($tmpCache);
        $enricher = new AiProductEnricherService();
        $miningService = new ProductMiningService($mockApi, $converter, $enricher, $repo);

        $session = $this->createMock(\DomainSystem\Core\Contracts\SessionManagerInterface::class);
        $session->method('getCsrfToken')->willReturn('valid_csrf');

        $tmpDir = sys_get_temp_dir() . '/ds_test_mine_' . uniqid();
        mkdir($tmpDir . '/config/plugins', 0777, true);

        $controller = new \DomainSystem\Plugins\domain_drop\Controllers\DropshipAdminController(
            catalogRepo: $repo,
            miningService: $miningService,
            currencyConverter: $converter,
            session: $session,
            orderRepo: null,
            basePath: $tmpDir
        );

        $request = new \DomainSystem\Core\Http\Request([], [
            'csrf_token' => 'valid_csrf',
            'category'   => 'Eletrônicos',
            'limit'      => '5',
        ]);

        $response = $controller->mine($request);
        $this->assertSame(302, $response->getStatusCode());

        // Verifica que os produtos foram minerados e persistidos no banco
        $this->assertGreaterThan(0, $repo->count());

        @unlink($tmpCache);
        @rmdir($tmpDir . '/config/plugins');
        @rmdir($tmpDir . '/config');
        @rmdir($tmpDir);
    }

    public function testDropshipAdminControllerSettingsAndOrders(): void
    {
        $repo = new PdoDropshipCatalogRepository($this->pdo);
        $orderRepo = new \DomainSystem\Plugins\domain_drop\Repositories\PdoDropshipOrderRepository($this->pdo);

        $mockApi = $this->createMock(AliExpressApiClientInterface::class);
        $tmpCache = sys_get_temp_dir() . '/test_admin_settings_' . uniqid() . '.json';
        file_put_contents($tmpCache, json_encode(['USD' => 5.50]));
        $converter = new CurrencyConverterService($tmpCache);
        $enricher = new AiProductEnricherService();
        $miningService = new ProductMiningService($mockApi, $converter, $enricher, $repo);

        $session = $this->createMock(\DomainSystem\Core\Contracts\SessionManagerInterface::class);
        $session->method('getCsrfToken')->willReturn('valid_csrf');

        $tmpDir = sys_get_temp_dir() . '/ds_test_settings_' . uniqid();
        mkdir($tmpDir . '/config/plugins', 0777, true);

        $controller = new \DomainSystem\Plugins\domain_drop\Controllers\DropshipAdminController(
            catalogRepo: $repo,
            miningService: $miningService,
            currencyConverter: $converter,
            session: $session,
            orderRepo: $orderRepo,
            basePath: $tmpDir
        );

        // 1. Settings view
        $settingsResp = $controller->settings(new \DomainSystem\Core\Http\Request());
        $this->assertSame(200, $settingsResp->getStatusCode());
        $this->assertStringContainsString('Configurações da API', $settingsResp->getContent());

        // 2. Save settings
        $saveReq = new \DomainSystem\Core\Http\Request([], [
            'csrf_token'                 => 'valid_csrf',
            'app_key'                    => '558628_test',
            'app_secret'                 => 'secret_12345',
            'access_token'               => 'token_oauth_xyz',
            'default_markup_percent'     => '120.0',
            'min_profit_margin_brl'      => '45.0',
            'price_sync_interval_hours'  => '4',
            'volatility_index_percent'   => '15.0',
            'price_sync_enabled'         => '1',
        ]);
        $saveResp = $controller->saveSettings($saveReq);
        $this->assertSame(302, $saveResp->getStatusCode());

        $savedConfig = json_decode((string)file_get_contents($tmpDir . '/config/plugins/domain_drop.json'), true);
        $this->assertSame('558628_test', $savedConfig['app_key']);
        $this->assertSame('secret_12345', $savedConfig['app_secret']);
        $this->assertSame('token_oauth_xyz', $savedConfig['access_token']);
        $this->assertEqualsWithDelta(120.0, (float)$savedConfig['default_markup_percent'], 0.01);
        $this->assertEqualsWithDelta(45.0, (float)$savedConfig['min_profit_margin_brl'], 0.01);
        $this->assertSame(4, (int)$savedConfig['price_sync_interval_hours']);
        $this->assertSame(14400, (int)$savedConfig['price_sync_interval_seconds']);
        $this->assertEqualsWithDelta(15.0, (float)$savedConfig['volatility_index_percent'], 0.01);

        // 3. Orders view
        $ordersResp = $controller->orders(new \DomainSystem\Core\Http\Request());
        $this->assertSame(200, $ordersResp->getStatusCode());
        $this->assertStringContainsString('Pedidos Dropshipping', $ordersResp->getContent());

        @unlink($tmpCache);
        @unlink($tmpDir . '/config/plugins/domain_drop.json');
        @rmdir($tmpDir . '/config/plugins');
        @rmdir($tmpDir . '/config');
        @rmdir($tmpDir);
    }

    public function testDropshipAdminControllerUpdatePriceAndRepositoryPriceUpdate(): void
    {
        $repo = new PdoDropshipCatalogRepository($this->pdo);

        $product = new DropshipProductDto(
            aliexpressId: '100500888999111',
            title: 'Alicate Desencapador de Fios Automático',
            slug: 'alicate-desencapador-de-fios-automatico',
            costPriceUsd: 12.00,
            salePriceBrl: 134.15,
            mainImageUrl: 'https://ae01.alicdn.com/kf/desencapador.jpg',
            images: ['https://ae01.alicdn.com/kf/desencapador.jpg'],
            category: 'Ferramentas',
            description: 'Alicate multifuncional para desencapar fios',
            rating: 4.9,
            ordersCount: 850,
            attributes: [],
            status: 'published'
        );
        $savedId = $repo->save($product);

        // 1. Testa método do repositório diretamente
        $this->assertTrue($repo->updatePrice($savedId, 79.90, 8.50));
        $updated = $repo->findById($savedId);
        $this->assertNotNull($updated);
        $this->assertEqualsWithDelta(79.90, $updated->salePriceBrl, 0.01);
        $this->assertEqualsWithDelta(8.50, $updated->costPriceUsd, 0.01);

        // 2. Testa endpoint do Controller via requisição AJAX/JSON
        $mockApi = $this->createMock(AliExpressApiClientInterface::class);
        $tmpCache = sys_get_temp_dir() . '/test_admin_price_' . uniqid() . '.json';
        file_put_contents($tmpCache, json_encode(['USD' => 5.50]));
        $converter = new CurrencyConverterService($tmpCache);
        $enricher = new AiProductEnricherService();
        $miningService = new ProductMiningService($mockApi, $converter, $enricher, $repo);

        $session = $this->createMock(\DomainSystem\Core\Contracts\SessionManagerInterface::class);
        $session->method('getCsrfToken')->willReturn('csrf_token_valid');

        $tmpDir = sys_get_temp_dir() . '/ds_test_price_' . uniqid();
        mkdir($tmpDir . '/config/plugins', 0777, true);

        $controller = new \DomainSystem\Plugins\domain_drop\Controllers\DropshipAdminController(
            catalogRepo: $repo,
            miningService: $miningService,
            currencyConverter: $converter,
            session: $session,
            orderRepo: new \DomainSystem\Plugins\domain_drop\Repositories\PdoDropshipOrderRepository($this->pdo),
            basePath: $tmpDir
        );

        // Teste com Custo informado em BRL (R$ 46,78) e Venda em BRL (R$ 79,90)
        $req = new \DomainSystem\Core\Http\Request(
            query: [],
            request: [
                'csrf_token'      => 'csrf_token_valid',
                'cost_price_brl'  => '46.78',
                'sale_price_brl'  => '79.90',
                'ajax'            => '1',
            ],
            server: [
                'HTTP_ACCEPT' => 'application/json',
            ]
        );

        $resp = $controller->updatePrice($req, (string)$savedId);
        $this->assertSame(200, $resp->getStatusCode());

        $payload = json_decode((string)$resp->getContent(), true);
        $this->assertTrue($payload['success']);
        $this->assertEqualsWithDelta(79.90, (float)$payload['sale_price_brl'], 0.01);
        $this->assertEqualsWithDelta(46.78, (float)$payload['cost_price_brl'], 0.1);
        $this->assertGreaterThan(0, (float)$payload['profit_brl']);
        $this->assertGreaterThan(0, (float)$payload['margin_percent']);

        // Verifica no banco
        $reloaded = $repo->findById($savedId);
        $this->assertEqualsWithDelta(79.90, $reloaded->salePriceBrl, 0.01);

        // 3. Testa método do repositório updateCategory diretamente
        $this->assertTrue($repo->updateCategory($savedId, 'Moda, Roupas & Vestuário'));
        $catUpdated = $repo->findById($savedId);
        $this->assertSame('Moda, Roupas & Vestuário', $catUpdated->category);

        // 4. Testa endpoint do Controller updateCategory via AJAX
        $reqCat = new \DomainSystem\Core\Http\Request(
            query: [],
            request: [
                'csrf_token' => 'csrf_token_valid',
                'category'   => 'Casa Inteligente & Organização',
                'ajax'       => '1',
            ],
            server: ['HTTP_ACCEPT' => 'application/json']
        );
        $respCat = $controller->updateCategory($reqCat, (string)$savedId);
        $this->assertSame(200, $respCat->getStatusCode());
        $payloadCat = json_decode((string)$respCat->getContent(), true);
        $this->assertTrue($payloadCat['success']);
        $this->assertSame('Casa Inteligente & Organização', $payloadCat['category']);

        $catReloaded = $repo->findById($savedId);
        $this->assertSame('Casa Inteligente & Organização', $catReloaded->category);

        // 5. Testa endpoint do Controller toggleDailyCycle via AJAX (pausa e reativa rotação 24h)
        $reqToggle = new \DomainSystem\Core\Http\Request(
            query: [],
            request: [
                'csrf_token' => 'csrf_token_valid',
                'ajax'       => '1',
            ],
            server: ['HTTP_ACCEPT' => 'application/json']
        );
        $respToggle = $controller->toggleDailyCycle($reqToggle);
        $this->assertSame(200, $respToggle->getStatusCode());
        $payloadToggle = json_decode((string)$respToggle->getContent(), true);
        $this->assertTrue($payloadToggle['success']);
        $this->assertArrayHasKey('auto_sync_enabled', $payloadToggle);

        // 6. Testa alteração de procedência / entreposto físico (updateOrigin)
        $this->assertTrue($repo->updateOrigin($savedId, 'BR'));
        $originReloaded = $repo->findById($savedId);
        $this->assertSame('BR', $originReloaded->attributes['ship_from']);
        $this->assertTrue($originReloaded->attributes['origem_brasil']);

        $reqOrigin = new \DomainSystem\Core\Http\Request(
            query: [],
            request: [
                'csrf_token' => 'csrf_token_valid',
                'origin'     => 'CN',
                'ajax'       => '1',
            ],
            server: ['HTTP_ACCEPT' => 'application/json']
        );
        $respOrigin = $controller->updateOrigin($reqOrigin, (string)$savedId);
        $this->assertSame(200, $respOrigin->getStatusCode());
        $payloadOrigin = json_decode((string)$respOrigin->getContent(), true);
        $this->assertTrue($payloadOrigin['success']);
        $this->assertSame('CN', $payloadOrigin['origin']);

        $originReloaded2 = $repo->findById($savedId);
        $this->assertSame('CN', $originReloaded2->attributes['ship_from']);
        $this->assertTrue($originReloaded2->attributes['origem_china']);

        @unlink($tmpCache);
        @unlink($tmpDir . '/config/plugins/domain_drop.json');
        @rmdir($tmpDir . '/config/plugins');
        @rmdir($tmpDir . '/config');
        @rmdir($tmpDir);
    }

    public function testOfficialCategoriesNormalization(): void
    {
        $this->assertSame('Eletrônicos & Telefonia', ProductMiningService::normalizeCategory('Eletrônicos'));
        $this->assertSame('Casa, Iluminação & Eletro', ProductMiningService::normalizeCategory('Casa Inteligente'));
        $this->assertSame('Beleza, Saúde & Maquiagem', ProductMiningService::normalizeCategory('Beleza & Estilo'));
        $this->assertSame('Ferramentas & Utilidades', ProductMiningService::normalizeCategory('Ferramentas'));
        $this->assertSame('Pet Shop', ProductMiningService::normalizeCategory('Pet Shop'));
        $this->assertSame('Peças & Acessórios Automotivos', ProductMiningService::normalizeCategory('Acessórios Auto'));
        $this->assertSame('Ferramentas & Utilidades', ProductMiningService::normalizeCategory('Geral'));
    }

    public function testDailyAutomatedRotationAndCycleInfoMetadata(): void
    {
        $tmpDir = sys_get_temp_dir() . '/drop_test_cycle_' . uniqid();
        @mkdir($tmpDir . '/config/plugins', 0777, true);
        $tmpConfigFile = $tmpDir . '/config/plugins/domain_drop.json';

        $apiClient = new class implements AliExpressApiClientInterface {
            public function execute(string $apiMethod, array $params = [], ?string $accessToken = null): array { return []; }
            public function searchProducts(array $params = []): array { return []; }
            public function getFeedItemIds(string $feedName = 'DS bestseller', ?string $categoryId = null, int $pageSize = 50, ?string $searchId = null): array { return ['total' => 0, 'products' => [], 'search_id' => '']; }
            public function getFeedNames(): array { return ['DS bestseller']; }
            public function textSearch(array $filters = []): array { return []; }
            public function getProductDetails(string|int $productId, string $targetLanguage = 'pt', string $targetCurrency = 'USD'): array { return []; }
            public function queryTrackingInfo(string $logisticsNo, string $origin = 'ESCROW', string $outRef = '', string $serviceName = 'CAINIAO', string $toArea = 'BR'): array { return []; }
            public function generateSignature(string $method, array $params): string { return ''; }
            public function getOfficialCategories(int|string $categoryId = 0, string $language = 'pt', bool $forceRefresh = false): array { return []; }
            public function getSkuAttributes(int|string $categoryId): array { return []; }
            public function getProductEanCode(string $eanCode): array { return []; }
            public function queryProductInventory(int|string $productId): array { return []; }
            public function updateBatchProductPrices(array $priceUpdates): array { return []; }
            public function getOAuthAuthorizeUrl(string $redirectUri, string $state = ''): string { return ''; }
            public function createAccessToken(string $code): array { return []; }
            public function refreshAccessToken(string $refreshToken): array { return []; }
            public function queryFreight(array $deliveryReq): array { return []; }
            public function getLastError(): ?string { return null; }
        };

        $converter = new CurrencyConverterService(defaultMarkupPercent: 100.0, minProfitBrl: 30.0);
        $enricher = new AiProductEnricherService();
        $repo = new PdoDropshipCatalogRepository($this->pdo);

        $scraper = new class implements \DomainSystem\Plugins\domain_drop\Contracts\ProductLinkScraperInterface {
            public function canHandle(string $urlOrId): bool { return false; }
            public function scrape(string $urlOrId): ?\DomainSystem\Plugins\domain_drop\DTO\ScrapedProductDto { return null; }
            public function parseRawHtml(string $rawSource, string $sourceUrl = ''): ?\DomainSystem\Plugins\domain_drop\DTO\ScrapedProductDto { return null; }
            public function isProductAlive(string $urlOrId): bool { return true; }
        };

        $mining = new ProductMiningService(
            apiClient: $apiClient,
            currencyConverter: $converter,
            aiEnricher: $enricher,
            repository: $repo,
            linkScraper: $scraper,
            configFilePath: $tmpConfigFile
        );

        // 1. Antes da primeira execução
        $infoBefore = $mining->getDailyCycleInfo();
        $this->assertTrue($infoBefore['is_due']);
        $this->assertSame(0, $infoBefore['last_cycle_at']);
        $officialCount = count(ProductMiningService::OFFICIAL_CATEGORIES);
        $this->assertCount($officialCount, $infoBefore['official_categories']);

        // 2. Executa ciclo diário com 2 produtos por categoria
        $result = $mining->runDailyAutomatedRotation(2);
        $this->assertTrue($result['success']);
        $this->assertGreaterThanOrEqual($officialCount * 2, $result['total_mined']);
        $this->assertCount($officialCount, $result['category_counts']);

        // 3. Após a execução, o ciclo deve estar ativo com ~24h restantes
        $infoAfter = $mining->getDailyCycleInfo();
        $this->assertFalse($infoAfter['is_due']);
        $this->assertGreaterThan(0, $infoAfter['last_cycle_at']);
        $this->assertGreaterThan(86300, $infoAfter['seconds_remaining']);
        $this->assertMatchesRegularExpression('/^(23|24):[0-9]{2}:[0-9]{2}$/', $infoAfter['formatted_remaining']);

        // 4. Todas as 6 categorias devem estar presentes no catálogo do repositório
        $dbCategories = $repo->getCategories();
        foreach (ProductMiningService::OFFICIAL_CATEGORIES as $officialCat) {
            $this->assertContains($officialCat, $dbCategories);
        }

        @unlink($tmpConfigFile);
        @rmdir($tmpDir . '/config/plugins');
        @rmdir($tmpDir . '/config');
        @rmdir($tmpDir);
    }

    public function testDropshipAdminControllerRunDailyCycle(): void
    {
        $tmpDir = sys_get_temp_dir() . '/drop_test_admin_cycle_' . uniqid();
        @mkdir($tmpDir . '/config/plugins', 0777, true);
        $tmpConfigFile = $tmpDir . '/config/plugins/domain_drop.json';

        $apiClient = new class implements AliExpressApiClientInterface {
            public function execute(string $apiMethod, array $params = [], ?string $accessToken = null): array { return []; }
            public function searchProducts(array $params = []): array { return []; }
            public function getFeedItemIds(string $feedName = 'DS bestseller', ?string $categoryId = null, int $pageSize = 50, ?string $searchId = null): array { return ['total' => 0, 'products' => [], 'search_id' => '']; }
            public function getFeedNames(): array { return ['DS bestseller']; }
            public function textSearch(array $filters = []): array { return []; }
            public function getProductDetails(string|int $productId, string $targetLanguage = 'pt', string $targetCurrency = 'USD'): array { return []; }
            public function queryTrackingInfo(string $logisticsNo, string $origin = 'ESCROW', string $outRef = '', string $serviceName = 'CAINIAO', string $toArea = 'BR'): array { return []; }
            public function generateSignature(string $method, array $params): string { return ''; }
            public function getOfficialCategories(int|string $categoryId = 0, string $language = 'pt', bool $forceRefresh = false): array { return []; }
            public function getSkuAttributes(int|string $categoryId): array { return []; }
            public function getProductEanCode(string $eanCode): array { return []; }
            public function queryProductInventory(int|string $productId): array { return []; }
            public function updateBatchProductPrices(array $priceUpdates): array { return []; }
            public function getOAuthAuthorizeUrl(string $redirectUri, string $state = ''): string { return ''; }
            public function createAccessToken(string $code): array { return []; }
            public function refreshAccessToken(string $refreshToken): array { return []; }
            public function queryFreight(array $deliveryReq): array { return []; }
            public function getLastError(): ?string { return null; }
        };

        $converter = new CurrencyConverterService(defaultMarkupPercent: 100.0, minProfitBrl: 30.0);
        $enricher = new AiProductEnricherService();
        $repo = new PdoDropshipCatalogRepository($this->pdo);

        $scraper = new class implements \DomainSystem\Plugins\domain_drop\Contracts\ProductLinkScraperInterface {
            public function canHandle(string $urlOrId): bool { return false; }
            public function scrape(string $urlOrId): ?\DomainSystem\Plugins\domain_drop\DTO\ScrapedProductDto { return null; }
            public function parseRawHtml(string $rawSource, string $sourceUrl = ''): ?\DomainSystem\Plugins\domain_drop\DTO\ScrapedProductDto { return null; }
            public function isProductAlive(string $urlOrId): bool { return true; }
        };

        $mining = new ProductMiningService(
            apiClient: $apiClient,
            currencyConverter: $converter,
            aiEnricher: $enricher,
            repository: $repo,
            linkScraper: $scraper,
            configFilePath: $tmpConfigFile
        );

        $session = $this->createMock(\DomainSystem\Core\Contracts\SessionManagerInterface::class);
        $session->method('getCsrfToken')->willReturn('valid_token_123');
        $session->method('validateCsrfToken')->willReturn(true);

        $controller = new \DomainSystem\Plugins\domain_drop\Controllers\DropshipAdminController(
            catalogRepo: $repo,
            miningService: $mining,
            currencyConverter: $converter,
            session: $session,
            basePath: $tmpDir
        );

        // Requisição AJAX válida
        $req = new \DomainSystem\Core\Http\Request(
            query: [],
            request: [
                'csrf_token' => 'valid_token_123',
                'items_per_category' => '2',
            ],
            server: [
                'HTTP_ACCEPT' => 'application/json',
            ]
        );

        $resp = $controller->runDailyCycle($req);
        $this->assertSame(200, $resp->getStatusCode());

        $data = json_decode((string)$resp->getContent(), true);
        $this->assertTrue($data['success']);
        $this->assertArrayHasKey('result', $data);
        $this->assertArrayHasKey('cycle', $data);
        $this->assertMatchesRegularExpression('/^(23|24):[0-9]{2}:[0-9]{2}$/', $data['cycle']['formatted_remaining']);

        @unlink($tmpConfigFile);
        @rmdir($tmpDir . '/config/plugins');
        @rmdir($tmpDir . '/config');
        @rmdir($tmpDir);
    }

    public function testImportFromBrowserSourceAndScraperRawHtmlParser(): void
    {
        $scraper = new \DomainSystem\Plugins\domain_drop\Services\AliExpressLinkScraperService();
        $rawHtml = '<html><head><meta property="og:title" content="Drone Dobravel 4K Câmera Dupla - AliExpress"><meta property="og:image" content="https://ae-pic-a1.aliexpress-media.com/kf/Sf81b4a7a3ae246c886c77f6f74fc939dn.jpg"><link rel="canonical" href="https://pt.aliexpress.com/item/1005006093867086.html"></head><body><div>dis!BRL!180.00!99.00!</div></body></html>';

        $scraped = $scraper->parseRawHtml($rawHtml);
        $this->assertNotNull($scraped);
        $this->assertSame('1005006093867086', $scraped->sourceId);
        $this->assertStringContainsString('Drone Dobravel 4K', $scraped->rawTitle);
        $this->assertSame('https://ae-pic-a1.aliexpress-media.com/kf/Sf81b4a7a3ae246c886c77f6f74fc939dn.jpg', $scraped->mainImageUrl);
        $this->assertSame(0, $scraped->ordersCount);
        $this->assertSame(0.0, $scraped->rating);
        $this->assertSame('nao', $scraped->attributes['Vendas_Informadas'] ?? null);

        $apiClient = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface::class);
        $converter = new CurrencyConverterService(defaultMarkupPercent: 100.0, minProfitBrl: 30.0);
        $enricher = new AiProductEnricherService();
        $repo = new PdoDropshipCatalogRepository($this->pdo);

        $mining = new ProductMiningService(
            apiClient: $apiClient,
            currencyConverter: $converter,
            aiEnricher: $enricher,
            repository: $repo,
            linkScraper: $scraper
        );

        $product = $mining->importFromBrowserSource($rawHtml, 'Eletrônicos & Telefonia');
        $this->assertSame('1005006093867086', $product->aliexpressId);
        $this->assertSame('Eletrônicos & Telefonia', $product->category);
        $this->assertSame('https://ae-pic-a1.aliexpress-media.com/kf/Sf81b4a7a3ae246c886c77f6f74fc939dn.jpg', $product->mainImageUrl);
        $this->assertGreaterThan(0.0, $product->salePriceBrl);
    }

    public function testSellerIdentificationAndCheckoutQuantityControls(): void
    {
        $repo = new PdoDropshipCatalogRepository($this->pdo);

        // 1. Produto nacional com identificação automática de vendedor
        $brProduct = new DropshipProductDto(
            aliexpressId: '1005013345247302',
            title: 'Carregador Turbo GaN 65W',
            slug: 'carregador-turbo-gan-65w',
            costPriceUsd: 12.00,
            salePriceBrl: 50.00,
            mainImageUrl: 'https://ae01.alicdn.com/gan.jpg',
            attributes: ['ship_from' => 'BR', 'origem_brasil' => true],
            status: 'published'
        );
        $savedId = $repo->save($brProduct);
        $savedProduct = $repo->findById($savedId);
        $this->assertNotNull($savedProduct);

        $sellerInfo = $savedProduct->getSellerInfo();
        $this->assertSame('VND-247302', $sellerInfo['seller_id']);
        $this->assertSame('Distribuidor Oficial BR #7302', $sellerInfo['store_name']);
        $this->assertSame('Entreposto Nacional (Brasil)', $sellerInfo['warehouse']);

        // 2. Produto com atributos explícitos de vendedor
        $customSeller = new DropshipProductDto(
            aliexpressId: '100500999888',
            title: 'Suporte Articulado',
            slug: 'suporte-articulado',
            costPriceUsd: 10.00,
            salePriceBrl: 89.90,
            mainImageUrl: 'https://ae01.alicdn.com/suporte.jpg',
            attributes: ['seller_id' => 'LOJA-SP-42', 'seller_name' => 'TechBR Distribuidora'],
            status: 'published'
        );
        $customInfo = $customSeller->getSellerInfo();
        $this->assertSame('LOJA-SP-42', $customInfo['seller_id']);
        $this->assertSame('TechBR Distribuidora', $customInfo['store_name']);

        // 3. SingleProduct exibe vendedor + seletor de quantidade
        $frontController = new \DomainSystem\Plugins\domain_drop\Controllers\DropshipFrontController($repo);
        $prodRes = $frontController->singleProduct(new \DomainSystem\Core\Http\Request(), 'carregador-turbo-gan-65w');
        $prodHtml = $prodRes->getContent();
        $this->assertStringContainsString('Distribuidor Oficial BR #7302', $prodHtml);
        $this->assertStringContainsString('VND-247302', $prodHtml);
        $this->assertStringContainsString('product-qty-input', $prodHtml);
        $this->assertStringContainsString('?qty=1', $prodHtml);

        // 4. Checkout exige login/cadastro quando visitante não está autenticado, e exibe checkout quando autenticado
        $unauthSession = $this->createMock(\DomainSystem\Core\Contracts\SessionManagerInterface::class);
        $unauthSession->method('get')->willReturnArgument(1);
        $unauthSession->method('getCsrfToken')->willReturn('csrf_test_token');

        $orderRepo = $this->createMock(\DomainSystem\Plugins\commerce\Contracts\OrderRepositoryInterface::class);
        $registry = new \DomainSystem\Plugins\commerce\Services\PaymentGatewayRegistry();
        $resolver = new \DomainSystem\Plugins\commerce\Services\PurchasableItemResolver();
        $resolver->registerResolver('dropship_product', function (int $id) use ($repo) {
            $p = $repo->findById($id);
            return $p ? new \DomainSystem\Plugins\domain_drop\Adapters\DropshipProductPurchasableAdapter($p) : null;
        });

        $unauthCheckout = new \DomainSystem\Plugins\commerce\Controllers\CheckoutController(
            session: $unauthSession,
            orderRepo: $orderRepo,
            gatewayRegistry: $registry,
            itemResolver: $resolver
        );
        $unauthRes = $unauthCheckout->showCheckout(
            new \DomainSystem\Core\Http\Request(['qty' => '3'], [], ['REQUEST_URI' => '/checkout/produto/' . $savedId]),
            $savedId
        );
        $this->assertSame(302, $unauthRes->getStatusCode());
        $this->assertStringContainsString('/entrar?redirect=', (string)$unauthRes->getHeader('Location'));

        $session = $this->createMock(\DomainSystem\Core\Contracts\SessionManagerInterface::class);
        $session->method('get')->willReturnCallback(function (string $key, mixed $default = null) {
            return match ($key) {
                'customer_id'    => 77,
                'customer_name'  => 'Cliente RachidD',
                'customer_email' => 'cliente@rachidd.com',
                default          => $default,
            };
        });
        $session->method('getCsrfToken')->willReturn('csrf_test_token');

        $checkoutController = new \DomainSystem\Plugins\commerce\Controllers\CheckoutController(
            session: $session,
            orderRepo: $orderRepo,
            gatewayRegistry: $registry,
            itemResolver: $resolver
        );

        $chkReq = new \DomainSystem\Core\Http\Request(['qty' => '3'], [], ['REQUEST_URI' => '/checkout/produto/' . $savedId]);
        $chkRes = $checkoutController->showCheckout($chkReq, $savedId);
        $chkHtml = $chkRes->getContent();

        $this->assertSame(200, $chkRes->getStatusCode());
        $this->assertStringContainsString('VND-247302', $chkHtml);
        $this->assertStringContainsString('Distribuidor Oficial BR #7302', $chkHtml);
        $this->assertStringContainsString('R$ 150,00', $chkHtml);
        $this->assertStringContainsString('adjustCheckoutQty(-1)', $chkHtml);
        $this->assertStringContainsString('removeCheckoutItem()', $chkHtml);
        $this->assertStringContainsString('restoreCheckoutItem()', $chkHtml);
        $this->assertStringContainsString('Ambiente Oficial RachidD.com', $chkHtml);
        $this->assertStringContainsString('Voltar para a vitrine RachidD.com', $chkHtml);
        $this->assertStringNotContainsString('<!DOCTYPE', $chkHtml);
    }

    public function testSdkCurationFiltersAndRanksByRatingApprovalsAndThermometer(): void
    {
        $candidates = [
            ['product_id' => 'low_rate', 'evaluate_rate' => '3.2', 'volume' => 5000, 'product_main_image_url' => 'https://ae01.alicdn.com/kf/low.jpg', 'target_sale_price' => 10.0],
            ['product_id' => 'good_mid', 'evaluate_rate' => '4.6', 'volume' => 400,  'product_main_image_url' => 'https://ae01.alicdn.com/kf/mid.jpg', 'target_sale_price' => 12.0],
            ['product_id' => 'top_star', 'evaluate_rate' => '5.0', 'volume' => 900,  'product_main_image_url' => 'https://ae01.alicdn.com/kf/star.jpg', 'target_sale_price' => 15.0],
            ['product_id' => 'top_vol',  'evaluate_rate' => '4.8', 'volume' => 4200, 'product_main_image_url' => 'https://ae01.alicdn.com/kf/vol.jpg', 'target_sale_price' => 18.0],
        ];

        // Filtra nota < 4.5 e ordena por notas
        $byRating = ProductMiningService::scoreAndSortByReputation($candidates, 'evaluate_rate_desc', 4.5, 50, 10);
        $this->assertCount(3, $byRating);
        $this->assertSame('top_star', $byRating[0]['product_id']);
        $this->assertSame('top_vol', $byRating[1]['product_id']);
        $this->assertSame('good_mid', $byRating[2]['product_id']);

        // Ordena por volume / aprovações
        $byVolume = ProductMiningService::scoreAndSortByReputation($candidates, 'volume_desc', 4.5, 50, 10);
        $this->assertSame('top_vol', $byVolume[0]['product_id']);

        // Termômetro: nota + aprovações maiores geram índice superior
        $highScore = ProductMiningService::calculateThermometerScore(4.9, 3200);
        $lowScore = ProductMiningService::calculateThermometerScore(3.5, 10);
        $this->assertGreaterThan($lowScore, $highScore);

        // SDK envia ship_from_country=BR e ship_to_country=BR e grava metadados de termômetro
        $capturedFilters = [];
        $mockApi = $this->createMock(AliExpressApiClientInterface::class);
        $mockApi->method('searchProducts')->willReturnCallback(function (array $filters) use (&$capturedFilters, $candidates) {
            $capturedFilters = $filters;
            return $candidates;
        });

        $converter = new CurrencyConverterService(defaultMarkupPercent: 100.0, minProfitBrl: 30.0);
        $mining = new ProductMiningService($mockApi, $converter, new AiProductEnricherService(), new PdoDropshipCatalogRepository($this->pdo));
        $mined = $mining->mineTrendingProducts('Eletrônicos & Gadget', 5, true, 'evaluate_rate_desc');

        $this->assertArrayNotHasKey('ship_from_country', $capturedFilters);
        $this->assertSame('BR', $capturedFilters['ship_to_country'] ?? '');
        $this->assertCount(3, $mined);
        $this->assertArrayHasKey('termometro_demanda', $mined[0]->attributes);
        $this->assertArrayHasKey('curadoria_nota', $mined[0]->attributes);
        $this->assertSame('UNKNOWN', $mined[0]->attributes['ship_from'] ?? '');
    }

    public function testImportLinkOrIdClassifiesClothingAndHouseholdAndExtractsSpecsAndStoreInfo(): void
    {
        $mockApi = $this->createMock(AliExpressApiClientInterface::class);
        $converter = new CurrencyConverterService();
        $enricher = new AiProductEnricherService();
        $repo = new PdoDropshipCatalogRepository($this->pdo);
        $mining = new ProductMiningService($mockApi, $converter, $enricher, $repo);

        // 1. Simula payload de importação do Macacão Feminino (IOP SDK)
        $jumpsuitPayload = [
            'itemId' => '1005007788991122',
            'product_title' => 'Macacão Feminino Canelado Moda Urbana Sem Mangas',
            'itemMainPic' => 'https://ae01.alicdn.com/kf/jumpsuit.jpg',
            'target_sale_price' => 15.00,
            'ae_item_property_dtos' => [
                'ae_item_property_d_t_o' => [
                    ['attr_name' => 'Artesanato de Tecelagem', 'attr_value' => 'tricô'],
                    ['attr_name' => 'Temporada', 'attr_value' => 'Toda a temporada'],
                    ['attr_name' => 'Tipo de tecido', 'attr_value' => 'Lençóis de algodão'],
                    ['attr_name' => 'Tipo de Item', 'attr_value' => 'Macacões e Playsuits'],
                    ['attr_name' => 'Material', 'attr_value' => 'Poliamida'],
                    ['attr_name' => 'Composição', 'attr_value' => '90%Poliamida 10% Elastano'],
                    ['attr_name' => 'Gênero', 'attr_value' => 'MULHERES'],
                ]
            ],
            'store_info' => [
                'store_name' => 'Beleza Store',
                'store_id' => '1102823656',
                'store_country_code' => 'Brasil',
                'opened_date' => 'mai 12, 2023',
            ],
            'size_chart' => [
                'chart_url' => 'https://ae01.alicdn.com/kf/sizechart.jpg',
            ],
        ];

        $jumpsuitDto = $mining->transformRawItemToDto($jumpsuitPayload);

        // Categoria NUNCA deve ser Eletrônicos & Gadget, e sim Moda, Roupas & Vestuário
        $this->assertSame('Moda, Roupas & Vestuário', $jumpsuitDto->category);
        $this->assertTrue($jumpsuitDto->hasVariants());
        $this->assertArrayHasKey('Tamanho', $jumpsuitDto->getVariationAxes());
        $this->assertArrayHasKey('Cor', $jumpsuitDto->getVariationAxes());
        $this->assertArrayHasKey('especificacoes', $jumpsuitDto->attributes);
        $this->assertSame('90%Poliamida 10% Elastano', $jumpsuitDto->attributes['especificacoes']['Composição']);
        $this->assertSame('tricô', $jumpsuitDto->attributes['especificacoes']['Artesanato de Tecelagem']);
        $this->assertSame('Beleza Store', $jumpsuitDto->attributes['store_name']);
        $this->assertSame('1102823656', $jumpsuitDto->attributes['store_id']);
        $this->assertSame('Brasil', $jumpsuitDto->attributes['store_country']);
        $this->assertSame('UNKNOWN', $jumpsuitDto->attributes['ship_from']);
        $this->assertArrayHasKey('tabela_tamanhos', $jumpsuitDto->attributes);

        // 2. Simula payload de importação de Prateleiras de Banheiro
        $shelfPayload = [
            'itemId' => '1005006655443322',
            'product_title' => 'Kit 2 Prateleiras Suporte Com Alto Adesivos Para Parede Banheiro',
            'itemMainPic' => 'https://ae01.alicdn.com/kf/prateleira.jpg',
            'target_sale_price' => 8.50,
        ];

        $shelfDto = $mining->transformRawItemToDto($shelfPayload);

        // Categoria NUNCA deve ser Veículos, e sim Casa Inteligente & Organização
        $this->assertSame('Casa Inteligente & Organização', $shelfDto->category);
        $this->assertNotEmpty($shelfDto->attributes['variants'] ?? []);
    }

    public function testUniversalAttributesAndColorVariantsForElectronicsAndJewelry(): void
    {
        $mockApi = $this->createMock(AliExpressApiClientInterface::class);
        $converter = new CurrencyConverterService();
        $enricher = new AiProductEnricherService();
        $repo = new PdoDropshipCatalogRepository($this->pdo);
        $mining = new ProductMiningService($mockApi, $converter, $enricher, $repo);

        // 1. Smartphone com cores (Preto, Prata, Rosa) e capacidades
        $phonePayload = [
            'itemId' => '1005009988776655',
            'product_title' => 'Smartphone 5G Pro Tela AMOLED 6.7 Câmera 108MP Bateria 5000mAh',
            'itemMainPic' => 'https://ae01.alicdn.com/kf/phone.jpg',
            'target_sale_price' => 120.0,
        ];
        $phoneDto = $mining->transformRawItemToDto($phonePayload);
        $this->assertNotEmpty($phoneDto->attributes['variants']);
        $this->assertArrayHasKey('Cor', $phoneDto->attributes['variation_axes']);
        $this->assertContains('Preto Grafite', $phoneDto->attributes['variation_axes']['Cor']);
        $this->assertContains('Prata Titânio', $phoneDto->attributes['variation_axes']['Cor']);
        $this->assertContains('Rosa Ouro (Rose Gold)', $phoneDto->attributes['variation_axes']['Cor']);
        $this->assertNotEmpty($phoneDto->attributes['cores_disponiveis']);

        // 2. Pulseira / Colar com cores metálicas e comprimentos
        $braceletPayload = [
            'itemId' => '1005008877665544',
            'product_title' => 'Pulseira Elegance Bracelete Banhado Ajustável Unissex',
            'itemMainPic' => 'https://ae01.alicdn.com/kf/bracelet.jpg',
            'target_sale_price' => 15.0,
        ];
        $braceletDto = $mining->transformRawItemToDto($braceletPayload);
        $this->assertNotEmpty($braceletDto->attributes['variants']);
        $this->assertArrayHasKey('Cor', $braceletDto->attributes['variation_axes']);
        $this->assertContains('Dourado (Banhado a Ouro 18K)', $braceletDto->attributes['variation_axes']['Cor']);
        $this->assertContains('Prateado (Prata 925)', $braceletDto->attributes['variation_axes']['Cor']);
        $this->assertContains('Ouro Rosa (Rose Gold)', $braceletDto->attributes['variation_axes']['Cor']);
        $this->assertArrayHasKey('Comprimento da Pulseira', $braceletDto->attributes['variation_axes']);

        // 3. Sutiã / Lingerie / Bralette (Women's Bras And Bralettes, Sutiã Com Bojo, Sutiã Sem Costura)
        $braPayload = [
            'itemId' => '1005007766554433',
            'product_title' => "Women's Bras And Bralettes, Sutiã Com Bojo, Sutiã Sem Costura,",
            'itemMainPic' => 'https://ae01.alicdn.com/kf/bra.jpg',
            'target_sale_price' => 12.0,
        ];
        $braDto = $mining->transformRawItemToDto($braPayload);
        $this->assertNotEmpty($braDto->attributes['variants']);
        $this->assertArrayHasKey('Cor', $braDto->attributes['variation_axes']);
        $this->assertArrayHasKey('Tamanho', $braDto->attributes['variation_axes']);
        $this->assertContains('Preto Clássico', $braDto->attributes['variation_axes']['Cor']);
        $this->assertContains('Nude / Bege', $braDto->attributes['variation_axes']['Cor']);
        $this->assertContains('P (38/40)', $braDto->attributes['variation_axes']['Tamanho']);
        $this->assertContains('Médio (M / 42)', $braDto->attributes['variation_axes']['Tamanho']);

        // 4. Calça Feminina Montaria com SKU bruto contendo APENAS COR (Preto) e SEM TAMANHO
        $pantsPayload = [
            'itemId' => '1005009988112233',
            'product_title' => 'Calça Feminina Cintura Alta Chapa Barriga Empina Bumbum Montaria',
            'itemMainPic' => 'https://ae01.alicdn.com/kf/pants.jpg',
            'target_sale_price' => 19.90,
            'ae_item_sku_info_dtos' => [
                'ae_item_sku_info_d_t_o' => [
                    [
                        'sku_id' => '1005009988112233-1',
                        'sku_price' => 19.90,
                        'sku_stock' => 150,
                        'ae_sku_property_dtos' => [
                            'ae_sku_property_d_t_o' => [
                                [
                                    'sku_property_name' => 'Color',
                                    'property_value_definition_name' => 'Preto',
                                ]
                            ]
                        ]
                    ]
                ]
            ]
        ];
        $pantsDto = $mining->transformRawItemToDto($pantsPayload);
        $this->assertNotEmpty($pantsDto->attributes['variants']);
        $this->assertArrayHasKey('Cor', $pantsDto->attributes['variation_axes']);
        $this->assertArrayHasKey('Tamanho', $pantsDto->attributes['variation_axes']);
        $this->assertContains('Preto', $pantsDto->attributes['variation_axes']['Cor']);
        $this->assertContains('Pequeno (P)', $pantsDto->attributes['variation_axes']['Tamanho']);
        $this->assertContains('Médio (M)', $pantsDto->attributes['variation_axes']['Tamanho']);
        $this->assertContains('Grande (G)', $pantsDto->attributes['variation_axes']['Tamanho']);
        $this->assertContains('Extra Grande (GG)', $pantsDto->attributes['variation_axes']['Tamanho']);
        $this->assertCount(4, $pantsDto->attributes['variants']);
        foreach ($pantsDto->attributes['variants'] as $v) {
            $this->assertArrayHasKey('Cor', $v['options']);
            $this->assertArrayHasKey('Tamanho', $v['options']);
            $this->assertSame('Preto', $v['options']['Cor']);
        }

        // 5. Auto-cura no Repositório para produto histórico salvo com apenas Cor
        $savedId = $repo->save(new \DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto(
            aliexpressId: '1005008899001122',
            title: 'Calça Legging Suplex Cintura Alta Montaria',
            slug: 'calca-legging-suplex-1122',
            costPriceUsd: 15.0,
            salePriceBrl: 89.90,
            mainImageUrl: 'https://ae01.alicdn.com/kf/legging.jpg',
            images: ['https://ae01.alicdn.com/kf/legging.jpg'],
            category: 'Moda, Roupas & Vestuário',
            description: 'Calça legging montaria',
            rating: 4.9,
            ordersCount: 120,
            attributes: [
                'variants' => [
                    ['sku_id' => 'leg-1', 'options' => ['Cor' => 'Preto'], 'price_brl' => 89.90, 'stock' => 50]
                ],
                'variation_axes' => [
                    'Cor' => ['Preto']
                ]
            ]
        ));
        $reloaded = $repo->findById($savedId);
        $this->assertNotNull($reloaded);
        $this->assertArrayHasKey('Tamanho', $reloaded->attributes['variation_axes']);
        $this->assertCount(4, $reloaded->attributes['variants']);
        $this->assertContains('Pequeno (P)', $reloaded->attributes['variation_axes']['Tamanho']);
    }

    public function testTrackOrderAndShippingPolicyPages(): void
    {
        $catalogRepo = new PdoDropshipCatalogRepository($this->pdo);
        $orderRepo = new \DomainSystem\Plugins\domain_drop\Repositories\PdoDropshipOrderRepository($this->pdo);
        $orderRepo->create([
            'order_ref'           => 'ORD-TRACK-999',
            'course_id'           => 21,
            'customer_name'       => 'Maria Silva',
            'customer_email'      => 'maria.silva@exemplo.com',
            'aliexpress_order_id' => '8182838485',
            'tracking_code'       => 'NM123456789BR',
            'status'              => 'shipped',
            'total_paid_brl'      => 149.90,
        ]);

        $mockApi = $this->createMock(AliExpressApiClientInterface::class);
        $mockApi->expects($this->once())
            ->method('queryTrackingInfo')
            ->with('NM123456789BR', 'ESCROW', '8182838485', 'CORREIOS', 'BR')
            ->willReturn([
                'official_website' => 'https://rastreamento.correios.com.br',
                'details'          => [
                    ['event_date' => '2026-11-11 10:00', 'event_desc' => 'Objeto em trânsito - São Paulo/SP', 'address' => 'CTE Benfica'],
                ],
            ]);

        $controller = new \DomainSystem\Plugins\domain_drop\Controllers\DropshipFrontController(
            catalogRepo: $catalogRepo,
            orderRepo: $orderRepo,
            apiClient: $mockApi
        );

        $trackRes = $controller->trackOrder(new \DomainSystem\Core\Http\Request(['codigo' => 'ORD-TRACK-999']));
        $trackHtml = $trackRes->getContent();
        $this->assertSame(200, $trackRes->getStatusCode());
        $this->assertStringContainsString('ORD-TRACK-999', $trackHtml);
        $this->assertStringContainsString('NM123456789BR', $trackHtml);
        $this->assertStringContainsString('ma***@exemplo.com', $trackHtml);
        $this->assertStringContainsString('Objeto em trânsito - São Paulo/SP', $trackHtml);
        $this->assertStringContainsString('rastreamento.correios.com.br', $trackHtml);

        $policyRes = $controller->shippingPolicy(new \DomainSystem\Core\Http\Request());
        $policyHtml = $policyRes->getContent();
        $this->assertSame(200, $policyRes->getStatusCode());
        $this->assertStringContainsString('Política de Envio', $policyHtml);
        $this->assertStringContainsString('Estoque Nacional no Brasil', $policyHtml);
        $this->assertStringContainsString('Remessa Conforme', $policyHtml);
    }

    public function testProductMiningServiceDoesNotInventOrdersAndDistinguishesUnknownFromZero(): void
    {
        $payload = [
            'data' => [
                'data' => [
                    'root' => [
                        'fields' => [
                            'mods' => [
                                'itemList' => [
                                    'content' => [
                                        [
                                            'productId' => '1005001111111111',
                                            'title'     => ['displayTitle' => 'Produto Sem Dados De Venda'],
                                            'image'     => ['imgUrl' => '//ae-pic-a1.aliexpress-media.com/kf/img1.jpg'],
                                            'prices'    => ['salePrice' => ['minPrice' => 89.90]],
                                            'evaluation'=> ['starRating' => 4.7],
                                            // Sem bloco 'trade' -> vendas desconhecidas
                                        ],
                                        [
                                            'productId' => '1005002222222222',
                                            'title'     => ['displayTitle' => 'Produto Com Zero Vendas Confirmado'],
                                            'image'     => ['imgUrl' => '//ae-pic-a1.aliexpress-media.com/kf/img2.jpg'],
                                            'prices'    => ['salePrice' => ['minPrice' => 59.90]],
                                            'evaluation'=> ['starRating' => 4.5],
                                            'trade'     => ['tradeDesc' => '0 vendidos'],
                                        ],
                                        [
                                            'productId' => '1005003333333333',
                                            'title'     => ['displayTitle' => 'Produto Com Vendas Reais'],
                                            'image'     => ['imgUrl' => '//ae-pic-a1.aliexpress-media.com/kf/img3.jpg'],
                                            'prices'    => ['salePrice' => ['minPrice' => 129.90]],
                                            'evaluation'=> ['starRating' => 4.9],
                                            'trade'     => ['tradeDesc' => '1.250 vendidos'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $fakeHtml = '<script>window._dida_config_._init_data_ = ' . json_encode($payload) . ';</script>';

        $mockApi = $this->createMock(AliExpressApiClientInterface::class);
        $converter = new CurrencyConverterService(defaultMarkupPercent: 100.0, minProfitBrl: 30.0);
        $enricher = new AiProductEnricherService();
        $repo = new PdoDropshipCatalogRepository($this->pdo);

        $mining = new class($mockApi, $converter, $enricher, $repo, $fakeHtml) extends ProductMiningService {
            public function __construct(
                AliExpressApiClientInterface $apiClient,
                \DomainSystem\Plugins\domain_drop\Contracts\CurrencyConverterInterface $currencyConverter,
                \DomainSystem\Plugins\domain_drop\Contracts\AiProductEnricherInterface $aiEnricher,
                \DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface $repository,
                private readonly string $stubHtml
            ) {
                parent::__construct($apiClient, $currencyConverter, $aiEnricher, $repository);
            }

            protected function fetchLiveSearchHtml(string $searchUrl): ?string
            {
                return $this->stubHtml;
            }

            public function runLiveSearchTest(string $category, int $limit, bool $autoPersist): array
            {
                return $this->mineLiveFromAliExpressSearch($category, $limit, $autoPersist);
            }
        };

        $items = $mining->runLiveSearchTest('Eletrônicos & Gadget', 5, false);

        $this->assertCount(3, $items);

        // 1. Vendas desconhecidas -> não inventa via rand(), mantém 0 e marca como não informadas
        $this->assertSame(0, $items[0]->ordersCount);
        $this->assertSame('nao', $items[0]->attributes['Vendas_Informadas'] ?? null);
        $this->assertStringContainsString('vendas não informadas', (string)($items[0]->attributes['Avaliações'] ?? ''));

        // 2. Zero vendas explícito -> mantém 0 e marca como informadas ('0 vendidos')
        $this->assertSame(0, $items[1]->ordersCount);
        $this->assertSame('sim', $items[1]->attributes['Vendas_Informadas'] ?? null);
        $this->assertStringContainsString('0 vendidos', (string)($items[1]->attributes['Avaliações'] ?? ''));

        // 3. Vendas reais -> extrai 1250 corretamente
        $this->assertSame(1250, $items[2]->ordersCount);
        $this->assertSame('sim', $items[2]->attributes['Vendas_Informadas'] ?? null);
        $this->assertStringContainsString('1250 vendidos', (string)($items[2]->attributes['Avaliações'] ?? ''));
    }

    public function testDomainDropDoesNotDisableSslPeerVerificationAnywhere(): void
    {
        $pluginRoot = dirname(__DIR__, 2) . '/src/Plugins/domain_drop';
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($pluginRoot));

        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $content = (string)file_get_contents($file->getPathname());
            $this->assertDoesNotMatchRegularExpression(
                '/CURLOPT_SSL_VERIFYPEER\s*(?:,|=>)\s*(?:false|0)\b/i',
                $content,
                'Falha de segurança SSL em ' . $file->getPathname()
            );
        }

        $miningSrc = (string)file_get_contents($pluginRoot . '/Services/ProductMiningService.php');
        $scraperSrc = (string)file_get_contents($pluginRoot . '/Services/AliExpressLinkScraperService.php');
        $this->assertMatchesRegularExpression('/CURLOPT_SSL_VERIFYPEER\s*,\s*true/', $miningSrc);
        $this->assertMatchesRegularExpression('/CURLOPT_SSL_VERIFYHOST\s*,\s*2/', $miningSrc);
        $this->assertMatchesRegularExpression('/CURLOPT_SSL_VERIFYPEER\s*,\s*true/', $scraperSrc);
        $this->assertMatchesRegularExpression('/CURLOPT_SSL_VERIFYHOST\s*,\s*2/', $scraperSrc);
    }

    public function testStorefrontDoesNotTriggerMiningDuringGetEvenWhenCycleIsDue(): void
    {
        $catalogRepo = new PdoDropshipCatalogRepository($this->pdo);
        $catalogRepo->save(new DropshipProductDto(
            aliexpressId: '1005009998887771',
            title: 'Produto Vitrine Sem LazyCron',
            slug: 'produto-vitrine-sem-lazycron',
            costPriceUsd: 10.00,
            salePriceBrl: 99.90,
            mainImageUrl: 'https://ae-pic-a1.aliexpress-media.com/kf/sample.jpg',
            category: 'Eletrônicos & Gadget',
            status: 'published'
        ));

        $miningMock = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\ProductMiningServiceInterface::class);
        $miningMock->expects($this->once())
            ->method('getDailyCycleInfo')
            ->willReturn([
                'formatted_remaining' => '00:00:00',
                'seconds_remaining'   => 0,
                'is_due'              => true,
                'auto_sync_enabled'   => true,
            ]);
        $miningMock->expects($this->never())->method('runDailyAutomatedRotation');

        $controller = new \DomainSystem\Plugins\domain_drop\Controllers\DropshipFrontController(
            catalogRepo: $catalogRepo,
            miningService: $miningMock
        );

        $response = $controller->storefront(new \DomainSystem\Core\Http\Request([], [], ['REQUEST_METHOD' => 'GET']));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Produto Vitrine Sem LazyCron', $response->getContent());
    }

    public function testDailyAutomatedRotationPreventsConcurrentExecutionViaLock(): void
    {
        $tmpDir = sys_get_temp_dir() . '/drop_test_lock_' . uniqid();
        @mkdir($tmpDir . '/config/plugins', 0777, true);
        $tmpConfigFile = $tmpDir . '/config/plugins/domain_drop.json';
        $lockFile = $tmpConfigFile . '.rotation.lock';

        $apiClient = $this->createMock(AliExpressApiClientInterface::class);
        $apiClient->method('searchProducts')->willReturn([]);
        $converter = new CurrencyConverterService(defaultMarkupPercent: 100.0, minProfitBrl: 30.0);
        $enricher = new AiProductEnricherService();
        $repo = new PdoDropshipCatalogRepository($this->pdo);

        $mining = new ProductMiningService(
            apiClient: $apiClient,
            currencyConverter: $converter,
            aiEnricher: $enricher,
            repository: $repo,
            configFilePath: $tmpConfigFile
        );

        // Outro processo adquire o lock exclusivo antes da rotação
        $externalLock = fopen($lockFile, 'c+');
        $this->assertNotFalse($externalLock);
        $this->assertTrue(flock($externalLock, LOCK_EX | LOCK_NB));

        $blockedResult = $mining->runDailyAutomatedRotation(2);
        $this->assertFalse($blockedResult['success']);
        $this->assertTrue($blockedResult['skipped']);
        $this->assertSame('rotation_already_running', $blockedResult['reason']);
        $this->assertSame(0, $blockedResult['total_mined']);

        // Libera lock e confirma execução normal na sequência
        flock($externalLock, LOCK_UN);
        fclose($externalLock);

        $okResult = $mining->runDailyAutomatedRotation(1);
        $this->assertTrue($okResult['success']);
        $this->assertFalse($okResult['skipped']);
        $this->assertGreaterThan(0, $okResult['total_mined']);

        @unlink($lockFile);
        @unlink($tmpConfigFile);
        @rmdir($tmpDir . '/config/plugins');
        @rmdir($tmpDir . '/config');
        @rmdir($tmpDir);
    }

    public function testScraperExtractsRealSalesAndNeverInventsFixed1250(): void
    {
        $scraper = new \DomainSystem\Plugins\domain_drop\Services\AliExpressLinkScraperService();
        $htmlWithRealMetrics = '<html><head><meta property="og:title" content="Teclado Mecânico Compacto - AliExpress"><meta property="og:image" content="https://ae-pic-a1.aliexpress-media.com/kf/Steclado123.jpg"><link rel="canonical" href="https://pt.aliexpress.com/item/1005009998880001.html"></head><body><script>window.data={"tradeCount":342,"averageStar":"4.7"};</script></body></html>';

        $parsed = $scraper->parseRawHtml($htmlWithRealMetrics);
        $this->assertNotNull($parsed);
        $this->assertSame(342, $parsed->ordersCount);
        $this->assertSame(4.7, $parsed->rating);
        $this->assertSame('sim', $parsed->attributes['Vendas_Informadas'] ?? null);
    }

    public function testStorefrontResponsiveGridUsesOneColumnOnMobileAndTwoOnTablet(): void
    {
        $viewPath = dirname(__DIR__, 2) . '/src/Plugins/domain_drop/views/front/storefront.php';
        $css = (string)file_get_contents($viewPath);

        $this->assertMatchesRegularExpression('/@media\s*\(max-width:\s*900px\)\s*\{[^}]*\.store-grid\s*\{[^}]*grid-template-columns:\s*repeat\(2,\s*1fr\)/s', $css);
        $this->assertMatchesRegularExpression('/@media\s*\(max-width:\s*640px\)\s*\{[^}]*\.store-grid\s*\{[^}]*grid-template-columns:\s*1fr/s', $css);
    }

    public function testListUpdatedDescPrioritizesMostRecentlyUpdatedOlderIdProduct(): void
    {
        $repo = new PdoDropshipCatalogRepository($this->pdo);

        $older = new DropshipProductDto(
            aliexpressId: '9900001',
            title: 'Produto Antigo Atualizado Agora',
            slug: 'produto-antigo-atualizado-agora',
            costPriceUsd: 10.0,
            salePriceBrl: 120.0,
            mainImageUrl: 'https://ae-pic-a1.aliexpress-media.com/kf/older.jpg',
            category: 'Eletrônicos',
            status: 'published'
        );
        $newer = new DropshipProductDto(
            aliexpressId: '9900002',
            title: 'Produto Mais Novo Sem Atualizacao Recente',
            slug: 'produto-mais-novo-sem-atualizacao',
            costPriceUsd: 12.0,
            salePriceBrl: 150.0,
            mainImageUrl: 'https://ae-pic-a1.aliexpress-media.com/kf/newer.jpg',
            category: 'Eletrônicos',
            status: 'published'
        );

        $olderId = $repo->save($older);
        $newerId = $repo->save($newer);

        $this->pdo->prepare("UPDATE domain_drop_catalog SET updated_at = '2026-11-12 01:00:00' WHERE id = ?")->execute([$olderId]);
        $this->pdo->prepare("UPDATE domain_drop_catalog SET updated_at = '2026-11-11 01:00:00' WHERE id = ?")->execute([$newerId]);

        $ordered = $repo->list(['status' => 'published', 'sort' => 'updated_desc'], 10);

        $this->assertGreaterThanOrEqual(2, count($ordered));
        $this->assertSame($olderId, $ordered[0]->id);
        $this->assertSame($newerId, $ordered[1]->id);
    }

    public function testCurrencyConverterApplies12PercentVolatilityBuffer(): void
    {
        $converter = new CurrencyConverterService();
        $this->assertSame(12.0, $converter->getDefaultVolatilityPercent());

        // Custo R$ 50,00 com 12% de volatilidade -> R$ 56,00
        $bufferCost = $converter->applyVolatilityBuffer(50.00, 12.0);
        $this->assertSame(56.00, $bufferCost);

        // Preço de venda com 100% de markup sobre o custo corrigido (56.00 * 2 = 112.00)
        $salePrice = $converter->calculateSalePriceFromBrl(50.00, 100.0, 12.0);
        $this->assertSame(112.00, $salePrice);
    }

    public function testProductMiningServicePriceSyncSentinelEvery6Hours(): void
    {
        $repo = new PdoDropshipCatalogRepository($this->pdo);

        $product = new DropshipProductDto(
            aliexpressId: '1005089999999',
            title: 'Produto Teste Sentinela de Preco 6h',
            slug: 'produto-teste-sentinela-6h',
            costPriceUsd: 10.0,
            salePriceBrl: 116.0,
            mainImageUrl: 'https://ae-pic-a1.aliexpress-media.com/kf/watch.jpg',
            category: 'Eletrônicos & Gadget',
            status: 'published'
        );
        $pId = $repo->save($product);

        $tmpConfig = sys_get_temp_dir() . '/test_drop_config_' . uniqid() . '.json';
        file_put_contents($tmpConfig, json_encode([
            'enabled' => true,
            'auto_sync_enabled' => true,
            'price_sync_interval_seconds' => 21600,
            'volatility_index_percent' => 12.0,
            'last_price_sync_at' => 0
        ]));

        $mockApi = $this->createMock(AliExpressApiClientInterface::class);
        $converter = new CurrencyConverterService();
        $enricher = new AiProductEnricherService();
        $miningService = new ProductMiningService($mockApi, $converter, $enricher, $repo, configFilePath: $tmpConfig);

        $syncInfo = $miningService->getPriceSyncInfo();
        $this->assertSame(21600, $syncInfo['interval_seconds']);
        $this->assertTrue($syncInfo['is_due']);
        $this->assertSame(12.0, $syncInfo['volatility_percent']);

        // Executa varredura
        $res = $miningService->runPriceAndStockSync(10);
        $this->assertTrue($res['success']);
        $this->assertGreaterThanOrEqual(1, $res['products_checked']);
        $this->assertSame(12.0, $res['volatility_applied']);

        // Após execução, não deve estar vencido (is_due === false)
        $updatedInfo = $miningService->getPriceSyncInfo();
        $this->assertFalse($updatedInfo['is_due']);
        $this->assertGreaterThan(0, $updatedInfo['last_sync_at']);

        @unlink($tmpConfig);
    }

    public function testStorefrontPaginationAndSeoTags(): void
    {
        $repo = new PdoDropshipCatalogRepository($this->pdo);

        // Popula 50 produtos para vitrine (Página 1: 48 itens, Página 2: 2 itens)
        for ($i = 1; $i <= 50; $i++) {
            $repo->save(new DropshipProductDto(
                aliexpressId: 'ae_front_test_' . $i,
                title: 'Produto Vitrine Teste ' . $i,
                slug: 'produto-vitrine-teste-' . $i,
                costPriceUsd: 10.0,
                salePriceBrl: 99.90,
                mainImageUrl: 'https://ae-pic-a1.aliexpress-media.com/kf/img_' . $i . '.jpg',
                category: 'Eletrônicos & Gadget',
                status: 'published'
            ));
        }

        $mockApi = $this->createMock(AliExpressApiClientInterface::class);
        $converter = new CurrencyConverterService();
        $enricher = new AiProductEnricherService();
        $mining = new ProductMiningService($mockApi, $converter, $enricher, $repo);

        $front = new \DomainSystem\Plugins\domain_drop\Controllers\DropshipFrontController(
            catalogRepo: $repo,
            miningService: $mining
        );

        // Página 1: Exibe Página 1 de 2, 48 produtos e link para próxima página
        $reqP1 = new \DomainSystem\Core\Http\Request(['page' => '1']);
        $respP1 = $front->storefront($reqP1);
        $htmlP1 = $respP1->getContent();
        $this->assertSame(200, $respP1->getStatusCode());
        $this->assertStringNotContainsString('<link rel="canonical"', $htmlP1);
        $this->assertStringContainsString('page=2', $htmlP1);
        $this->assertStringContainsString('Página 1 de 3', $htmlP1);

        // Resposta AJAX do Palco
        $reqAjax = new \DomainSystem\Core\Http\Request(['ajax' => '1', 'page' => '2']);
        $respAjax = $front->storefront($reqAjax);
        $this->assertSame(200, $respAjax->getStatusCode());
        $json = json_decode($respAjax->getContent(), true);
        $this->assertTrue($json['success']);
        $this->assertSame(2, $json['page']);
        $this->assertSame(3, $json['totalPages']);
    }

    public function testDedicatedFashionAndSexShopPagesUseOfficialSdkCategories(): void
    {
        $repo = new PdoDropshipCatalogRepository($this->pdo);

        $repo->save(new DropshipProductDto(
            aliexpressId: 'AE_MODA_1',
            title: 'Espartilho Lingerie Renda Preta',
            slug: 'espartilho-lingerie-renda-preta',
            costPriceUsd: 12.0,
            salePriceBrl: 149.90,
            mainImageUrl: 'https://ae01.alicdn.com/kf/lingerie.jpg',
            images: ['https://ae01.alicdn.com/kf/lingerie.jpg'],
            category: 'Roupa Íntima & Pijamas',
            status: 'published'
        ));

        $repo->save(new DropshipProductDto(
            aliexpressId: 'AE_MODA_2',
            title: 'Pacote 10 Pares Meias Masculinas Algodão',
            slug: 'pacote-10-pares-meias',
            costPriceUsd: 8.0,
            salePriceBrl: 89.90,
            mainImageUrl: 'https://ae01.alicdn.com/kf/meias.jpg',
            images: ['https://ae01.alicdn.com/kf/meias.jpg'],
            category: 'Roupas, Bolsas & Calçados',
            status: 'published'
        ));

        $repo->save(new DropshipProductDto(
            aliexpressId: 'AE_MODA_3',
            title: 'Kit 5 Cuecas Boxer Masculina Microfibra',
            slug: 'kit-5-cuecas-boxer',
            costPriceUsd: 10.0,
            salePriceBrl: 119.90,
            mainImageUrl: 'https://ae01.alicdn.com/kf/cuecas.jpg',
            images: ['https://ae01.alicdn.com/kf/cuecas.jpg'],
            category: 'Roupa Íntima & Pijamas',
            status: 'published'
        ));

        $repo->save(new DropshipProductDto(
            aliexpressId: 'AE_ADULT_1',
            title: 'Massageador Íntimo Recarregável Uso Especial',
            slug: 'massageador-intimo-uso-especial',
            costPriceUsd: 15.0,
            salePriceBrl: 179.90,
            mainImageUrl: 'https://ae01.alicdn.com/kf/adult.jpg',
            images: ['https://ae01.alicdn.com/kf/adult.jpg'],
            category: 'Novidades & Uso Especial',
            status: 'published'
        ));

        $front = new \DomainSystem\Plugins\domain_drop\Controllers\DropshipFrontController(
            catalogRepo: $repo
        );

        // 1. Página dedicada /moda-intima (exibe roupas, meias, lingeries, espartilhos e cuecas; NÃO exibe +18)
        $resFashion = $front->fashionAndLingerie(new \DomainSystem\Core\Http\Request());
        $htmlFashion = $resFashion->getContent();
        $this->assertSame(200, $resFashion->getStatusCode());
        $this->assertStringContainsString('/moda-intima', $htmlFashion);
        $this->assertStringContainsString('Espartilho Lingerie Renda Preta', $htmlFashion);
        $this->assertStringContainsString('Pacote 10 Pares Meias', $htmlFashion);
        $this->assertStringContainsString('Kit 5 Cuecas Boxer', $htmlFashion);
        $this->assertStringNotContainsString('Massageador Íntimo', $htmlFashion);

        // 2. Sub-aba Íntima Masculina (?sub=masculina)
        $resMasc = $front->fashionAndLingerie(new \DomainSystem\Core\Http\Request(['sub' => 'masculina']));
        $htmlMasc = $resMasc->getContent();
        $this->assertSame(200, $resMasc->getStatusCode());
        $this->assertStringContainsString('Kit 5 Cuecas Boxer', $htmlMasc);
        $this->assertStringNotContainsString('Espartilho Lingerie', $htmlMasc);

        // 3. Página dedicada /sexshop (+18 com Age Gate)
        $resSex = $front->sexShop(new \DomainSystem\Core\Http\Request());
        $htmlSex = $resSex->getContent();
        $this->assertSame(200, $resSex->getStatusCode());
        $this->assertStringContainsString('/sexshop', $htmlSex);
        $this->assertStringContainsString('Massageador Íntimo', $htmlSex);
        $this->assertStringContainsString('id="ageGateModal"', $htmlSex);
        $this->assertStringNotContainsString('Kit 5 Cuecas Boxer', $htmlSex);
    }

    public function testScraperClassifyHtmlAvailabilityDetectsNotFoundVsUnknownVsAlive(): void
    {
        $scraper = new \DomainSystem\Plugins\domain_drop\Services\AliExpressLinkScraperService(
            new \DomainSystem\Plugins\domain_drop\Services\CategoryTaxonomyService()
        );

        $this->assertSame('not_found', $scraper->classifyHtmlAvailability('', 404));
        $this->assertSame('not_found', $scraper->classifyHtmlAvailability('', 410));
        $this->assertSame('not_found', $scraper->classifyHtmlAvailability('<html></html>', 200, 'https://www.aliexpress.com/p/error/notfound.html'));
        $this->assertSame('not_found', $scraper->classifyHtmlAvailability('<h1>Página não encontrada</h1>', 200));
        $this->assertSame('not_found', $scraper->classifyHtmlAvailability('<div>Sorry, this item is no longer available</div>', 200));

        // Captcha ou falha temporária de rede retorna 'unknown' (evita exclusão acidental)
        $this->assertSame('unknown', $scraper->classifyHtmlAvailability('', 0));
        $this->assertSame('unknown', $scraper->classifyHtmlAvailability('<div>Arraste o controle deslizante para verificar</div>', 200));

        // Página normal 200 retorna 'alive'
        $this->assertSame('alive', $scraper->classifyHtmlAvailability('<html><title>Produto Ativo</title></html>', 200));
    }

    public function testSentinelDeletesNotFoundProductEvenWithIndexedImageAndPreservesUnknown(): void
    {
        $deadProduct = new \DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto(
            aliexpressId: '10050999000111',
            title: 'Promoção Relâmpago Encerrada',
            slug: 'promo-encerrada',
            costPriceUsd: 10.0,
            salePriceBrl: 115.0,
            mainImageUrl: 'https://ae-pic-a1.aliexpress-media.com/kf/indexed-image.jpg',
            images: ['https://ae-pic-a1.aliexpress-media.com/kf/indexed-image.jpg'],
            category: 'Eletrônicos & Gadget',
            description: 'Desc',
            id: 101,
            status: 'published'
        );

        $captchaProduct = new \DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto(
            aliexpressId: '10050999000222',
            title: 'Produto Protegido por Captcha Temporário',
            slug: 'produto-captcha',
            costPriceUsd: 10.0,
            salePriceBrl: 115.0,
            mainImageUrl: 'https://ae-pic-a1.aliexpress-media.com/kf/valid-image.jpg',
            images: ['https://ae-pic-a1.aliexpress-media.com/kf/valid-image.jpg'],
            category: 'Eletrônicos & Gadget',
            description: 'Desc',
            id: 102,
            status: 'published'
        );

        $deletedIds = [];
        $repoMock = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface::class);
        $repoMock->method('list')->willReturn([$deadProduct, $captchaProduct]);
        $repoMock->method('delete')->willReturnCallback(function (int $id) use (&$deletedIds): bool {
            $deletedIds[] = $id;
            return true;
        });

        $scraperMock = $this->getMockBuilder(\DomainSystem\Plugins\domain_drop\Services\AliExpressLinkScraperService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['checkAvailability', 'scrape'])
            ->getMock();
        $scraperMock->method('checkAvailability')->willReturnCallback(fn(string $id): string => match ($id) {
            '10050999000111' => 'not_found',
            default => 'unknown',
        });

        $apiMock = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface::class);
        $currencyMock = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\CurrencyConverterInterface::class);
        $currencyMock->method('calculateSalePrice')->willReturn(115.0);
        $aiMock = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\AiProductEnricherInterface::class);

        $tmpConfig = sys_get_temp_dir() . '/drop_sentinel_test_' . uniqid() . '.json';
        @file_put_contents($tmpConfig, json_encode(['volatility_index_percent' => 12.0, 'default_markup_percent' => 100.0]));

        $service = new \DomainSystem\Plugins\domain_drop\Services\ProductMiningService(
            $apiMock,
            $currencyMock,
            $aiMock,
            $repoMock,
            $scraperMock,
            $tmpConfig
        );

        $result = $service->runPriceAndStockSync(50);
        @unlink($tmpConfig);
        @unlink($tmpConfig . '.price_sync.lock');

        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['deleted_not_found']);
        $this->assertSame([101], $deletedIds);

        // Valida também a limpeza dedicada do ciclo de 24h
        $deletedIds = [];
        $purged = $service->purgeNotFoundProducts(50);
        $this->assertSame(1, $purged);
        $this->assertSame([101], $deletedIds);
    }

    public function testCheckLiveProductAvailabilityDetectsNotFoundAndSdkStock(): void
    {
        $product = new \DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto(
            aliexpressId: '10050888777666',
            title: 'Produto Teste Compra',
            slug: 'produto-teste-compra',
            costPriceUsd: 10.0,
            salePriceBrl: 115.0,
            mainImageUrl: 'https://ae-pic-a1.aliexpress-media.com/kf/img.jpg',
            images: [],
            category: 'Eletrônicos & Gadget',
            description: 'Desc',
            id: 205,
            status: 'published'
        );

        $deleted = [];
        $repoMock = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface::class);
        $repoMock->method('delete')->willReturnCallback(function (int $id) use (&$deleted): bool {
            $deleted[] = $id;
            return true;
        });

        $scraperMock = $this->getMockBuilder(\DomainSystem\Plugins\domain_drop\Services\AliExpressLinkScraperService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['checkAvailability'])
            ->getMock();
        $scraperMock->method('checkAvailability')->willReturnOnConsecutiveCalls('alive', 'alive', 'not_found');

        $apiMock = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface::class);
        $apiMock->method('getProductDetails')->willReturnOnConsecutiveCalls(
            [
                'ae_item_sku_info_dtos' => [
                    'ae_item_sku_info_d_t_o' => [
                        ['sku_id' => 'SKU-1', 'sku_available_stock' => 18],
                    ],
                ],
            ],
            [
                'ae_item_sku_info_dtos' => [
                    'ae_item_sku_info_d_t_o' => [
                        ['sku_id' => 'SKU-1', 'sku_available_stock' => 0],
                    ],
                ],
            ]
        );

        $service = new \DomainSystem\Plugins\domain_drop\Services\ProductMiningService(
            $apiMock,
            $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\CurrencyConverterInterface::class),
            $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\AiProductEnricherInterface::class),
            $repoMock,
            $scraperMock
        );

        // 1. SDK reporta 18 unidades em estoque
        $resInStock = $service->checkLiveProductAvailability($product, 'SKU-1');
        $this->assertTrue($resInStock['available']);
        $this->assertSame(18, $resInStock['stock']);
        $this->assertSame('aliexpress_sdk', $resInStock['stock_source']);

        // 2. SDK reporta 0 unidades -> bloqueia compra
        $resOutStock = $service->checkLiveProductAvailability($product, 'SKU-1');
        $this->assertFalse($resOutStock['available']);
        $this->assertSame('out_of_stock', $resOutStock['reason']);
        $this->assertSame(0, $resOutStock['stock']);

        // 3. Página do fornecedor retorna not_found -> bloqueia compra e exclui card
        $resNotFound = $service->checkLiveProductAvailability($product, 'SKU-1');
        $this->assertFalse($resNotFound['available']);
        $this->assertSame('not_found', $resNotFound['reason']);
        $this->assertSame([205], $deleted);
    }

    public function testSdkFirstAvailabilityDetectionWithoutScraping(): void
    {
        $apiMock = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface::class);
        $apiMock->method('getProductDetails')->willReturnOnConsecutiveCalls(
            ['ae_item_base_info_dto' => ['product_id' => '100501', 'subject' => 'Produto Ativo', 'product_status_type' => 'onSelling']],
            ['ae_item_base_info_dto' => ['product_id' => '100502', 'subject' => 'Produto Offline', 'product_status_type' => 'offline']],
            $this->throwException(new \DomainSystem\Plugins\domain_drop\Exceptions\AliExpressApiException('isv.item-not-exist', 40, 'API_ERROR'))
        );

        $this->assertSame('alive', \DomainSystem\Plugins\domain_drop\Services\ProductMiningService::checkAvailabilityViaApiClient($apiMock, '100501'));
        $this->assertSame('not_found', \DomainSystem\Plugins\domain_drop\Services\ProductMiningService::checkAvailabilityViaApiClient($apiMock, '100502'));
        $this->assertSame('not_found', \DomainSystem\Plugins\domain_drop\Services\ProductMiningService::checkAvailabilityViaApiClient($apiMock, '100503'));
    }

    public function testAliExpressOAuthAuthorizeUrlGeneration(): void
    {
        $client = new \DomainSystem\Plugins\domain_drop\Services\AliExpressApiClient('560750', 'secret_test');
        $url = $client->getOAuthAuthorizeUrl('https://meusite.com/admin/dropship/oauth/callback', 'st_abc');

        $this->assertStringStartsWith('https://api-sg.aliexpress.com/oauth/authorize?', $url);
        $this->assertStringContainsString('client_id=560750', $url);
        $this->assertStringContainsString('response_type=code', $url);
        $this->assertStringContainsString('state=st_abc', $url);
        $this->assertStringContainsString(urlencode('https://meusite.com/admin/dropship/oauth/callback'), $url);
    }

    public function testOAuthCallbackRejectsMismatchedState(): void
    {
        $session = $this->createMock(\DomainSystem\Core\Contracts\SessionManagerInterface::class);
        $session->method('get')->with('dropship_oauth_state', '')->willReturn('expected_state_123');
        $session->method('has')->with('user_id')->willReturn(true);
        $session->expects($this->once())->method('remove')->with('dropship_oauth_state');
        $session->expects($this->once())->method('setFlash')->with('error', $this->stringContains('state inválido'));

        $tempDir = sys_get_temp_dir() . '/ds_oauth_test_' . uniqid();
        @mkdir($tempDir . '/config/plugins', 0777, true);
        file_put_contents($tempDir . '/config/plugins/domain_drop.json', json_encode([
            'app_key' => 'test_key',
            'app_secret' => 'test_sec'
        ]));

        $controller = new \DomainSystem\Plugins\domain_drop\Controllers\DropshipAdminController(
            catalogRepo: $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface::class),
            miningService: $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\ProductMiningServiceInterface::class),
            currencyConverter: $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\CurrencyConverterInterface::class),
            session: $session,
            basePath: $tempDir
        );

        $request = new \DomainSystem\Core\Http\Request(
            query: ['code' => 'valid_code', 'state' => 'wrong_state'],
            request: [],
            server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/dropship/callback']
        );

        $response = $controller->oauthCallback($request);
        $this->assertInstanceOf(\DomainSystem\Core\Http\Response::class, $response);
        $this->assertSame(302, $response->getStatusCode());
    }

    public function testOAuthCallbackExchangesCodeAndSavesTokenWhenSessionActive(): void
    {
        $session = $this->createMock(\DomainSystem\Core\Contracts\SessionManagerInterface::class);
        $session->method('get')->with('dropship_oauth_state', '')->willReturn('valid_state');
        $session->method('has')->with('user_id')->willReturn(true);
        $session->expects($this->once())->method('setFlash')->with('success', $this->stringContains('Access Token salvo com sucesso'));

        $tempDir = sys_get_temp_dir() . '/ds_oauth_test_' . uniqid();
        @mkdir($tempDir . '/config/plugins', 0777, true);
        $configFile = $tempDir . '/config/plugins/domain_drop.json';
        file_put_contents($configFile, json_encode([
            'app_key' => 'test_app_key',
            'app_secret' => 'test_app_sec'
        ]));

        $mockClient = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface::class);
        $mockClient->method('createAccessToken')->with('oauth_code_123')->willReturn([
            'access_token' => 'mocked_ae_access_token_xyz',
            'refresh_token' => 'mocked_ae_refresh_token_abc',
            'expires_in' => 2592000,
            'account' => 'contato@rachidd.com'
        ]);

        $controller = new \DomainSystem\Plugins\domain_drop\Controllers\DropshipAdminController(
            catalogRepo: $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface::class),
            miningService: $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\ProductMiningServiceInterface::class),
            currencyConverter: $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\CurrencyConverterInterface::class),
            session: $session,
            basePath: $tempDir,
            apiClient: $mockClient
        );

        $request = new \DomainSystem\Core\Http\Request(
            query: ['code' => 'oauth_code_123', 'state' => 'valid_state'],
            request: [],
            server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/dropship/callback']
        );

        $response = $controller->oauthCallback($request);
        $this->assertInstanceOf(\DomainSystem\Core\Http\Response::class, $response);
        $this->assertSame(302, $response->getStatusCode());

        // Verifica se o JSON foi devidamente atualizado com o token
        $saved = json_decode((string)file_get_contents($configFile), true);
        $this->assertSame('mocked_ae_access_token_xyz', $saved['access_token']);
        $this->assertSame('mocked_ae_refresh_token_abc', $saved['refresh_token']);
        $this->assertSame('contato@rachidd.com', $saved['oauth_account']);

        // Limpa arquivo temporário
        @unlink($configFile);
        @rmdir($tempDir . '/config/plugins');
        @rmdir($tempDir . '/config');
        @rmdir($tempDir);
    }

    public function testOAuthCallbackRendersStatusViewWhenAnonymousSession(): void
    {
        $session = $this->createMock(\DomainSystem\Core\Contracts\SessionManagerInterface::class);
        $session->method('get')->with('dropship_oauth_state', '')->willReturn('');
        $session->method('has')->with('user_id')->willReturn(false);

        $tempDir = sys_get_temp_dir() . '/ds_oauth_anon_' . uniqid();
        @mkdir($tempDir . '/config/plugins', 0777, true);
        $configFile = $tempDir . '/config/plugins/domain_drop.json';
        file_put_contents($configFile, json_encode([
            'app_key' => 'test_app_key',
            'app_secret' => 'test_app_sec'
        ]));

        $mockClient = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface::class);
        $mockClient->method('createAccessToken')->with('oauth_code_anon')->willReturn([
            'access_token' => 'anon_access_token_123',
            'refresh_token' => 'anon_refresh_token_456',
            'expires_in' => 2592000,
            'account' => 'seller@rachidd.com'
        ]);

        $controller = new \DomainSystem\Plugins\domain_drop\Controllers\DropshipAdminController(
            catalogRepo: $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface::class),
            miningService: $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\ProductMiningServiceInterface::class),
            currencyConverter: $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\CurrencyConverterInterface::class),
            session: $session,
            basePath: $tempDir,
            apiClient: $mockClient
        );

        $validSignedState = $controller->generateSignedState('test_app_sec');
        $request = new \DomainSystem\Core\Http\Request(
            query: ['code' => 'oauth_code_anon', 'state' => $validSignedState],
            request: [],
            server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/dropship/callback']
        );

        $response = $controller->oauthCallback($request);
        $this->assertInstanceOf(\DomainSystem\Core\Http\Responses\ViewResponse::class, $response);
        $this->assertStringContainsString('AliExpress Conectado!', (string)$response->getContent());
        $this->assertStringContainsString('seller@rachidd.com', (string)$response->getContent());

        // Limpa arquivo temporário
        @unlink($configFile);
        @rmdir($tempDir . '/config/plugins');
        @rmdir($tempDir . '/config');
        @rmdir($tempDir);
    }

    public function testBatchUpdateStatusAndBatchDeleteInRepository(): void
    {
        $repo = new PdoDropshipCatalogRepository($this->pdo);

        $p1 = new DropshipProductDto(
            aliexpressId: '90001001',
            title: 'Produto Quarentena 1',
            slug: 'produto-quarentena-1',
            costPriceUsd: 10.0,
            salePriceBrl: 100.0,
            mainImageUrl: 'https://images.unsplash.com/photo-1.jpg',
            status: 'draft'
        );
        $p2 = new DropshipProductDto(
            aliexpressId: '90001002',
            title: 'Produto Quarentena 2',
            slug: 'produto-quarentena-2',
            costPriceUsd: 15.0,
            salePriceBrl: 150.0,
            mainImageUrl: 'https://images.unsplash.com/photo-2.jpg',
            status: 'draft'
        );
        $p3 = new DropshipProductDto(
            aliexpressId: '90001003',
            title: 'Produto Quarentena 3',
            slug: 'produto-quarentena-3',
            costPriceUsd: 20.0,
            salePriceBrl: 200.0,
            mainImageUrl: 'https://images.unsplash.com/photo-3.jpg',
            status: 'draft'
        );

        $id1 = $repo->save($p1);
        $id2 = $repo->save($p2);
        $id3 = $repo->save($p3);

        // 1. Testa que iniciam em rascunho
        $this->assertSame('draft', $repo->findById($id1)->status);
        $this->assertSame('draft', $repo->findById($id2)->status);
        $this->assertSame('draft', $repo->findById($id3)->status);

        // 2. Publica em lote id1 e id2 (Carregar para Site)
        $updated = $repo->batchUpdateStatus([$id1, $id2], 'published');
        $this->assertSame(2, $updated);

        $this->assertSame('published', $repo->findById($id1)->status);
        $this->assertSame('published', $repo->findById($id2)->status);
        $this->assertSame('draft', $repo->findById($id3)->status);

        // 3. Testa filtro de contagem por status
        $publishedCount = $repo->count(['status' => 'published']);
        $draftCount = $repo->count(['status' => 'draft']);
        $this->assertGreaterThanOrEqual(2, $publishedCount);
        $this->assertGreaterThanOrEqual(1, $draftCount);

        // 4. Move id1 de volta para rascunho (Ocultar)
        $repo->updateStatus($id1, 'draft');
        $this->assertSame('draft', $repo->findById($id1)->status);

        // 5. Exclui em lote id1 e id3
        $deleted = $repo->batchDelete([$id1, $id3], preserveOrdered: true);
        $this->assertSame(2, $deleted);

        $this->assertNull($repo->findById($id1));
        $this->assertNotNull($repo->findById($id2));
        $this->assertNull($repo->findById($id3));
    }

    public function testAdminControllerStatusAndBatchEndpoints(): void
    {
        $repo = new PdoDropshipCatalogRepository($this->pdo);

        $prod = new DropshipProductDto(
            aliexpressId: '90002001',
            title: 'Produto Teste Controller Status',
            slug: 'produto-teste-controller-status',
            costPriceUsd: 12.0,
            salePriceBrl: 120.0,
            mainImageUrl: 'https://images.unsplash.com/photo-test.jpg',
            status: 'draft'
        );
        $id = $repo->save($prod);

        $session = $this->createMock(\DomainSystem\Core\Contracts\SessionManagerInterface::class);
        $session->method('getCsrfToken')->willReturn('valid_csrf_token');

        $controller = new \DomainSystem\Plugins\domain_drop\Controllers\DropshipAdminController(
            catalogRepo: $repo,
            miningService: $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\ProductMiningServiceInterface::class),
            currencyConverter: $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\CurrencyConverterInterface::class),
            session: $session
        );

        // Teste de 1-Click Status Update via AJAX
        $req = new \DomainSystem\Core\Http\Request(
            query: [],
            request: ['csrf_token' => 'valid_csrf_token', 'status' => 'published'],
            server: ['REQUEST_METHOD' => 'POST', 'HTTP_X_REQUESTED_WITH' => 'xmlhttprequest']
        );
        $res = $controller->updateStatus($req, (string)$id);
        $this->assertInstanceOf(\DomainSystem\Core\Http\Responses\JsonResponse::class, $res);
        $json = json_decode((string)$res->getContent(), true);
        $this->assertTrue($json['success']);
        $this->assertTrue($json['is_live']);
        $this->assertSame('published', $json['status']);

        // Verifica no banco
        $this->assertSame('published', $repo->findById($id)->status);

        // Teste de Batch Status (Ocultar)
        $reqBatch = new \DomainSystem\Core\Http\Request(
            query: [],
            request: ['csrf_token' => 'valid_csrf_token', 'action' => 'unpublish', 'ids' => [$id]],
            server: ['REQUEST_METHOD' => 'POST', 'HTTP_X_REQUESTED_WITH' => 'xmlhttprequest']
        );
        $resBatch = $controller->batchStatus($reqBatch);
        $this->assertInstanceOf(\DomainSystem\Core\Http\Responses\JsonResponse::class, $resBatch);
        $jsonBatch = json_decode((string)$resBatch->getContent(), true);
        $this->assertTrue($jsonBatch['success']);
        $this->assertFalse($jsonBatch['is_live']);
        $this->assertSame(1, $jsonBatch['updated_count']);

        // Verifica no banco
        $this->assertSame('draft', $repo->findById($id)->status);

        // Teste de Batch Delete
        $reqDel = new \DomainSystem\Core\Http\Request(
            query: [],
            request: ['csrf_token' => 'valid_csrf_token', 'ids' => [$id]],
            server: ['REQUEST_METHOD' => 'POST', 'HTTP_X_REQUESTED_WITH' => 'xmlhttprequest']
        );
        $resDel = $controller->batchDelete($reqDel);
        $this->assertInstanceOf(\DomainSystem\Core\Http\Responses\JsonResponse::class, $resDel);
        $jsonDel = json_decode((string)$resDel->getContent(), true);
        $this->assertTrue($jsonDel['success']);
        $this->assertSame(1, $jsonDel['deleted_count']);

        // Verifica no banco
        $this->assertNull($repo->findById($id));
    }
}
