<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Core\Http\Request;
use DomainSystem\Plugins\commerce\Controllers\WebhookController;
use DomainSystem\Plugins\commerce\Services\CommerceCurrencyResolver;
use DomainSystem\Plugins\commerce\Services\Gateways\PayPalGateway;
use DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface;
use DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface;
use DomainSystem\Plugins\domain_drop\Contracts\DropshipOrderRepositoryInterface;
use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use DomainSystem\Plugins\domain_drop\Services\AliExpressApiClient;
use DomainSystem\Plugins\domain_drop\Services\AliExpressOrderDispatchService;
use DomainSystem\Plugins\domain_drop\Services\Assembly\ProductAssemblyContext;
use DomainSystem\Plugins\domain_drop\Services\Assembly\Stations\FinancialPricingStation;
use DomainSystem\Plugins\domain_drop\Services\CurrencyConverterService;
use DomainSystem\Plugins\domain_drop\Services\ProductPriceSyncService;
use DomainSystem\Plugins\domain_drop\Services\Validation\Guards\RegionalLogisticsGuard;
use DomainSystem\Plugins\multilang\Services\MultilangConfigStore;
use DomainSystem\Plugins\multilang\Services\VisitorLocaleDetector;
use PHPUnit\Framework\TestCase;

final class InternationalEcommerceCycle4Test extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (
            !class_exists(VisitorLocaleDetector::class)
            || !class_exists(AliExpressOrderDispatchService::class)
            || !class_exists(CommerceCurrencyResolver::class)
        ) {
            $this->markTestSkipped('Plugins Ring 3 (multilang/domain_drop/commerce) não carregados no modo core-isolated.');
        }
    }

    public function testVisitorLocaleDetectorDiscardsQZeroAndSupportsEnGb(): void
    {
        $tmpFile = sys_get_temp_dir() . '/ml_c4_' . uniqid() . '.json';
        try {
            $store = new MultilangConfigStore($tmpFile);
            $cfg = $store->applyPreset('GLOBAL');
            $this->assertContains('GBP', $cfg->enabledCurrencies);

            $detector = new VisitorLocaleDetector($store);

            // RFC 9110 §12.4.2: q=0 deve ser descartado (cai no fallback default da loja)
            $reqRejected = new Request(server: ['HTTP_ACCEPT_LANGUAGE' => 'fr-FR, en-US;q=0']);
            $resRejected = $detector->detect($reqRejected);
            $this->assertSame('default', $resRejected->source);

            // en-GB deve resolver país GB e moeda GBP
            $reqGb = new Request(server: ['HTTP_ACCEPT_LANGUAGE' => 'en-GB,en;q=0.9']);
            $resGb = $detector->detect($reqGb);
            $this->assertSame('GB', $resGb->countryCode);
            $this->assertSame('GBP', $resGb->currency);
        } finally {
            @unlink($tmpFile);
        }
    }

    public function testFinancialPricingStationDoesNotInflateEurInSpainStore(): void
    {
        $converter = new CurrencyConverterService(sys_get_temp_dir() . '/fx_c4_' . uniqid() . '.json', 100.0, 30.0, 5.80);
        $station = new FinancialPricingStation($converter);

        $ctx = new ProductAssemblyContext([
            'id'        => '100500999',
            'raw_price' => 20.00,
            'currency'  => 'EUR',
        ], [
            'store_currency' => 'EUR',
            'markup_percent' => 100.0,
        ]);

        $out = $station->process($ctx);
        $this->assertFalse($out->isAborted());
        // €20.00 * 2.0 (100% markup) = €40.00 (jamais multiplicado por 5.80 USD->BRL!)
        $this->assertSame(20.0, $out->get('cost_brl'));
        $this->assertSame(40.0, $out->get('sale_price_brl'));
        $this->assertSame('EUR', $out->get('store_currency'));
    }

    public function testProductPriceSyncRespectsStoreCurrencyInSpainAndUsa(): void
    {
        $saved = null;
        $repo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $prod = new DropshipProductDto(
            aliexpressId: '100500123456',
            title: 'Chaqueta Madrid',
            slug: 'chaqueta-madrid',
            costPriceUsd: 15.0,
            salePriceBrl: 30.0,
            mainImageUrl: 'https://img.example.com/a.jpg',
            images: [],
            category: 'Moda',
            description: 'Desc',
            rating: 4.9,
            ordersCount: 50,
            attributes: [],
            status: 'published',
            id: 77
        );
        $repo->method('findById')->with(77)->willReturn($prod);
        $repo->method('save')->willReturnCallback(static function (DropshipProductDto $dto) use (&$saved): int {
            $saved = $dto;
            return 77;
        });

        $api = new class ('k', 's', 'https://api-sg.aliexpress.com/sync', 5, 'tok', 'ES', 'EUR', 'es', 'es_ES') extends AliExpressApiClient {
            public function getProductDetails(string|int $productId, ?string $targetLanguage = null, ?string $targetCurrency = null): array
            {
                return [
                    'aliexpress_ds_product_get_response' => [
                        'result' => [
                            'target_sale_price_currency' => 'EUR',
                            'ae_item_base_info_dto' => ['product_status_type' => 'onSelling', 'currency_code' => 'EUR'],
                            'ae_item_sku_info_dtos' => [
                                'ae_item_sku_info_d_t_o' => [
                                    ['sku_available_stock' => 12, 'offer_sale_price' => '25.00', 'currency_code' => 'EUR'],
                                ],
                            ],
                        ],
                    ],
                ];
            }
        };

        $sync = new ProductPriceSyncService($repo, $api);
        $res = $sync->syncSingleProduct(77, ['default_markup_percent' => 100.0]);
        $this->assertTrue($res['success']);
        $this->assertSame('updated', $res['action']);
        $this->assertSame(50.0, $res['new_price_brl']);
        $this->assertSame(25.0, $res['cost_brl']);
        $this->assertStringContainsString('€', $res['message']);
        $this->assertInstanceOf(DropshipProductDto::class, $saved);
        $this->assertSame('EUR', $saved->attributes['store_currency'] ?? '');
    }

    public function testPriceSyncPreservesCustomProductMarkupAndPromoDiscountPercent(): void
    {
        $repo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $saved = null;
        // Produto editado pelo lojista com 30% de margem (custo R$ 100 -> venda R$ 130) e 20% de desconto promocional
        $prod = new DropshipProductDto(
            aliexpressId: '100500888999',
            title: 'Calça Jacquard Premium',
            slug: 'calca-jacquard-premium',
            costPriceUsd: 17.24,
            salePriceBrl: 130.00,
            mainImageUrl: 'https://cdn.example.com/calca.jpg',
            images: ['https://cdn.example.com/calca.jpg'],
            category: 'Moda & Roupas',
            description: 'Desc congelada',
            rating: 4.9,
            ordersCount: 120,
            attributes: [
                'cost_price_brl'         => 100.00,
                'promo_discount_percent' => 20,
                'preco_original_brl'     => 162.50,
                'subtitle'               => 'Subtítulo congelado',
                'stock_quantity'         => 5,
            ],
            status: 'published',
            id: 88
        );
        $repo->method('findById')->with(88)->willReturn($prod);
        $repo->method('save')->willReturnCallback(static function (DropshipProductDto $dto) use (&$saved): int {
            $saved = $dto;
            return 88;
        });

        // Fornecedor AliExpress subiu o custo de R$ 100,00 para R$ 110,00, estoque foi para 42 e prazo 15 dias
        $api = new class ('k', 's', 'https://api-sg.aliexpress.com/sync', 5, 'tok', 'BR', 'BRL', 'pt', 'pt_BR') extends AliExpressApiClient {
            public function getProductDetails(string|int $productId, ?string $targetLanguage = null, ?string $targetCurrency = null): array
            {
                return [
                    'aliexpress_ds_product_get_response' => [
                        'result' => [
                            'target_sale_price_currency' => 'BRL',
                            'ae_item_base_info_dto' => ['product_status_type' => 'onSelling', 'currency_code' => 'BRL'],
                            'ae_item_logistics_info_dto' => ['delivery_time' => 15],
                            'ae_item_sku_info_dtos' => [
                                'ae_item_sku_info_d_t_o' => [
                                    ['sku_id' => 'SKU_M', 'sku_available_stock' => 42, 'offer_sale_price' => '110.00', 'currency_code' => 'BRL'],
                                ],
                            ],
                        ],
                    ],
                ];
            }
        };

        // Mesmo com markup global de 100% e margem mínima de R$ 80, deve manter os 30% individuais!
        $sync = new ProductPriceSyncService($repo, $api);
        $res = $sync->syncSingleProduct(88, ['default_markup_percent' => 100.0, 'min_profit_margin_brl' => 80.0]);

        $this->assertTrue($res['success']);
        $this->assertSame('updated', $res['action']);
        // R$ 110,00 * 1.30 = R$ 143,00 (NÃO R$ 220,00!)
        $this->assertSame(143.00, $res['new_price_brl']);
        $this->assertSame(110.00, $res['cost_brl']);
        $this->assertSame(42, $res['stock']);
        $this->assertInstanceOf(DropshipProductDto::class, $saved);
        $this->assertSame(143.00, $saved->salePriceBrl);
        $this->assertSame(30.0, (float)($saved->attributes['custom_markup_percent'] ?? 0.0));
        // Desconto promocional de 20% preservado: 143 / 0.80 = 178.75
        $this->assertSame(20, (int)($saved->attributes['promo_discount_percent'] ?? 0));
        $this->assertSame(178.75, (float)($saved->attributes['preco_original_brl'] ?? 0.0));
        // Estoque e prazo atualizados; demais campos congelados
        $this->assertSame(42, (int)($saved->attributes['stock_quantity'] ?? 0));
        $this->assertSame('Entrega estimada em até 15 dias', (string)($saved->attributes['delivery_estimate'] ?? ''));
        $this->assertSame('Subtítulo congelado', (string)($saved->attributes['subtitle'] ?? ''));
        $this->assertSame('Desc congelada', $saved->description);
    }

    public function testLiveStockGuardBlocksRemovedSkuEvenWhenOtherSkusHaveStock(): void
    {
        $repo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $prod = new DropshipProductDto(
            aliexpressId: '100500777888',
            title: 'Jaqueta Inverno',
            slug: 'jaqueta-inverno',
            costPriceUsd: 20.0,
            salePriceBrl: 199.0,
            mainImageUrl: 'https://cdn.example.com/j.jpg',
            images: [],
            category: 'Moda',
            description: 'Desc',
            rating: 4.8,
            ordersCount: 30,
            attributes: [],
            status: 'published',
            id: 91
        );
        $repo->method('findById')->with(91)->willReturn($prod);

        $api = $this->createMock(AliExpressApiClientInterface::class);
        $api->method('getProductDetails')->willReturn([
            'aliexpress_ds_product_get_response' => [
                'result' => [
                    'ae_item_base_info_dto' => ['product_status_type' => 'onSelling'],
                    'ae_item_sku_info_dtos' => [
                        'ae_item_sku_info_d_t_o' => [
                            ['sku_id' => 'SKU_PRETO_M', 'sku_available_stock' => 25],
                        ],
                    ],
                ],
            ],
        ]);

        $guard = new \DomainSystem\Plugins\domain_drop\Services\LiveStockGuardService($repo, $api);
        // Cliente pede SKU_VERMELHO_G que foi removido do anúncio; deve bloquear em vez de aprovar via totalStock=25
        $res = $guard->checkAvailability(91, 'SKU_VERMELHO_G', 1);
        $this->assertFalse($res['available']);
        $this->assertSame(0, $res['available_stock']);
    }

    public function testAliExpressDispatchDetectsRiskControlAndPersistsPayUrlInDossier(): void
    {
        $orderRepo = $this->createMock(DropshipOrderRepositoryInterface::class);
        $orderRepo->method('findByOrderRef')->with('ORD_RISK_1')->willReturn([
            'order_ref'             => 'ORD_RISK_1',
            'status'                => 'paid',
            'customer_name'         => 'Maria Silva',
            'customer_email'        => 'maria@example.com',
            'customer_document'     => '12345678909',
            'aliexpress_product_id' => '100500123456',
            'quantity'              => 1,
            'shipping_type'         => 'CAINIAO_STANDARD',
            'shipping_address'      => json_encode([
                'country' => 'BR',
                'street'  => 'Av Paulista',
                'number'  => '100',
                'city'    => 'Sao Paulo',
                'state'   => 'SP',
                'zip'     => '01310100',
                'dossier' => ['customer' => ['phone' => '11999998888']],
            ]),
        ]);
        $orderRepo->method('claimForDispatch')->with('ORD_RISK_1')->willReturn(true);
        $orderRepo->method('markDispatched')->willReturn(true);

        $captured = new \stdClass();
        $captured->payload = null;
        $api = new class ($captured) extends AliExpressApiClient {
            public function __construct(private \stdClass $box)
            {
                parent::__construct('k', 's', 'https://api-sg.aliexpress.com/sync', 5, 'tok', 'BR', 'BRL', 'pt', 'pt_BR');
            }
            public function createDropshipOrder(array $logisticsAddress, array $productItems, bool $tryToPay = true, ?string $payCurrency = null): array
            {
                $this->box->payload = ['logistics' => $logisticsAddress, 'items' => $productItems, 'tryToPay' => $tryToPay];
                return [
                    'result' => [
                        'is_success'   => true,
                        'order_list'   => ['819988776655'],
                        'order_status' => 'RISK_CONTROL',
                    ],
                ];
            }
        };

        $svc = new AliExpressOrderDispatchService($api, $orderRepo);
        $res = $svc->dispatchOrder('ORD_RISK_1', true);

        $this->assertTrue($res['success']);
        $this->assertSame('supplier_payment_pending', $res['supplier_status']);
        $this->assertStringContainsString('819988776655', $res['aliexpress_pay_url']);
        // Confirma que telefone foi recuperado do dossiê e logistics_service_name foi enviado
        $this->assertSame('11999998888', $captured->payload['logistics']['mobile_no'] ?? '');
        $this->assertSame('CAINIAO_STANDARD', $captured->payload['items'][0]['logistics_service_name'] ?? '');
    }

    public function testRegionalLogisticsGuardAcceptsSpainWhenConfiguredForEs(): void
    {
        $guard = new RegionalLogisticsGuard('ES');
        $res = $guard->validate('1005001', ['ship_to_country' => 'ES']);
        $this->assertTrue($res->isValid());
    }

    public function testAliExpressOrderDispatchSupportsSpainAndUkWithoutCpf(): void
    {
        $orderRepo = $this->createMock(DropshipOrderRepositoryInterface::class);
        $api = $this->createMock(AliExpressApiClientInterface::class);
        $service = new AliExpressOrderDispatchService($api, $orderRepo);

        // Espanha: 5 dígitos de código postal, província Madrid, DDI +34, sem CPF
        $esAddr = $service->buildLogisticsAddress(
            ['customer_name' => 'Elena Garcia', 'customer_phone' => '612345678'],
            ['country' => 'ES', 'street' => 'Calle Gran Via', 'number' => '10', 'city' => 'Madrid', 'state' => 'Madrid', 'zip' => '28013']
        );
        $this->assertSame('ES', $esAddr['country']);
        $this->assertSame('+34', $esAddr['phone_country']);
        $this->assertSame('Madrid', $esAddr['province']);
        $this->assertSame('28013', $esAddr['zip']);
        $this->assertArrayNotHasKey('cpf', $esAddr);

        // Reino Unido: postcode alfanumérico preservado, DDI +44, sem CPF
        $gbAddr = $service->buildLogisticsAddress(
            ['customer_name' => 'Oliver Smith', 'customer_phone' => '7700900077'],
            ['country' => 'GB', 'street' => '10 Downing Street', 'city' => 'London', 'state' => '', 'zip' => 'SW1A 1AA']
        );
        $this->assertSame('GB', $gbAddr['country']);
        $this->assertSame('+44', $gbAddr['phone_country']);
        $this->assertSame('SW1A 1AA', $gbAddr['zip']);
        $this->assertSame('London', $gbAddr['province']);
        $this->assertArrayNotHasKey('cpf', $gbAddr);
    }

    public function testCommerceAddressFieldProfilesMatchRegionalRules(): void
    {
        $br = CommerceCurrencyResolver::getAddressFieldProfile('BR');
        $this->assertTrue($br['is_br']);
        $this->assertTrue($br['cpf_required']);
        $this->assertSame(2, $br['state_maxlength']);

        $es = CommerceCurrencyResolver::getAddressFieldProfile('ES');
        $this->assertFalse($es['is_br']);
        $this->assertFalse($es['cpf_required']);
        $this->assertSame('Código Postal', $es['zip_label']);
        $this->assertSame('Província', $es['state_label']);
        $this->assertGreaterThan(2, $es['state_maxlength']);

        $gb = CommerceCurrencyResolver::getAddressFieldProfile('GB');
        $this->assertSame('Postcode', $gb['zip_label']);
        $this->assertFalse($gb['state_required']);
    }

    public function testPayPalWebhookRejectsOrderApprovedBeforeCapture(): void
    {
        $gw = new PayPalGateway('client_id_test', 'client_secret_test', null, true);
        $req = new Request(
            server: ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/webhooks/paypal'],
            jsonBody: ['event_type' => 'CHECKOUT.ORDER.APPROVED', 'resource' => ['id' => 'ORD123']]
        );

        $this->assertNull($gw->handleWebhook($req));
    }

    public function testWebhookControllerRejectsCurrencyMismatch(): void
    {
        $orderRepo = $this->createMock(\DomainSystem\Plugins\commerce\Contracts\OrderRepositoryInterface::class);
        $orderRepo->method('findByOrderRef')->with('ORD_EUR_1')->willReturn([
            'id'       => 1,
            'order_ref' => 'ORD_EUR_1',
            'status'   => 'pending',
            'total'    => 100.00,
            'metadata' => ['currency' => 'EUR'],
        ]);

        $fakeGateway = $this->createMock(\DomainSystem\Plugins\commerce\Contracts\PaymentGatewayInterface::class);
        $fakeGateway->method('getId')->willReturn('stripe');
        $fakeGateway->method('handleWebhook')->willReturn([
            'order_ref'      => 'ORD_EUR_1',
            'status'         => 'approved',
            'transaction_id' => 'cs_fake_brl',
            'total'          => 100.00,
            'currency'       => 'BRL',
            'gateway'        => 'stripe',
        ]);

        $registry = $this->createMock(\DomainSystem\Plugins\commerce\Contracts\PaymentGatewayRegistryInterface::class);
        $registry->method('get')->with('stripe')->willReturn($fakeGateway);

        $controller = new WebhookController($orderRepo, $registry);
        $req = new Request([], [], [], [], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/webhooks/stripe']);
        $resp = $controller->handle($req, 'stripe');
        $decoded = json_decode($resp->getContent(), true);

        $this->assertSame('currency_mismatch', $decoded['action'] ?? null);
    }

    public function testCommercePluginHasZeroDirectDomainDropClassReferences(): void
    {
        $pluginSrc = (string)file_get_contents(dirname(__DIR__, 2) . '/src/Plugins/commerce/Plugin.php');
        $this->assertStringNotContainsString('DomainSystem\\Plugins\\domain_drop\\', $pluginSrc);
        $this->assertStringContainsString('ExternalOrderContextInterface', $pluginSrc);

        $orderRepo = $this->createMock(DropshipOrderRepositoryInterface::class);
        $orderRepo->method('findByOrderRef')->with('ORD_REF_99')->willReturn(['order_ref' => 'ORD_REF_99', 'status' => 'paid']);

        $adapter = new \DomainSystem\Plugins\domain_drop\Adapters\DropshipExternalOrderContextAdapter($orderRepo, null);
        $this->assertInstanceOf(\DomainSystem\Plugins\commerce\Contracts\ExternalOrderContextInterface::class, $adapter);
        $this->assertSame('paid', $adapter->findOrder('ORD_REF_99')['status'] ?? null);
    }

    public function testAliExpressApiClientPropagatesPreferredShipFrom(): void
    {
        $client = new AliExpressApiClient(
            appKey: 'k',
            appSecret: 's',
            defaultShipToCountry: 'ES',
            defaultTargetCurrency: 'EUR',
            defaultTargetLanguage: 'es',
            defaultLocale: 'es_ES',
            preferredShipFrom: ['ES', 'CN']
        );
        $this->assertSame(['ES', 'CN'], $client->getPreferredShipFrom());
        $this->assertSame(['ES', 'CN'], $client->getRegionContext()['preferred_ship_from']);
    }

    public function testLocalizedProductPresenterTranslatesWithoutMutatingOriginalDto(): void
    {
        $original = new DropshipProductDto(
            aliexpressId: '100500555',
            title: 'Calça Montaria Cintura Alta',
            slug: 'calca-montaria',
            costPriceUsd: 10.0,
            salePriceBrl: 99.90,
            mainImageUrl: 'https://img.example.com/calca.jpg',
            images: [],
            category: 'Moda',
            description: 'Descrição original em português.',
            rating: 4.9,
            ordersCount: 100,
            attributes: [],
            status: 'published',
            id: 42
        );

        $fakeRepo = new class () {
            public function find(string $entityType, string $entityId, string $locale): ?array
            {
                if ($entityType === 'product' && $entityId === '42' && $locale === 'es-ES') {
                    return [
                        'id'          => 1,
                        'entity_type' => 'product',
                        'entity_id'   => '42',
                        'locale'      => 'es-ES',
                        'title'       => 'Pantalón de Montar Cintura Alta',
                        'subtitle'    => 'Efecto moldeador',
                        'description' => 'Descripción en español.',
                        'updated_at'  => '2026-12-11',
                    ];
                }
                return null;
            }
        };

        $presenter = new \DomainSystem\Plugins\domain_drop\Services\LocalizedProductPresenter($fakeRepo);

        // Traduzido para es-ES sem mutar o DTO original
        $localized = $presenter->presentDto($original, 'es-ES');
        $this->assertSame('Pantalón de Montar Cintura Alta', $localized->title);
        $this->assertSame('Descripción en español.', $localized->description);
        $this->assertSame('Calça Montaria Cintura Alta', $original->title);

        // Fallback seguro para en-US (sem tradução cadastrada)
        $fallback = $presenter->presentDto($original, 'en-US');
        $this->assertSame('Calça Montaria Cintura Alta', $fallback->title);
    }

    public function testCartCheckoutValidatorBlocksCurrencyMismatchAndApprovalPayloadPreservesCurrency(): void
    {
        $resolver = $this->createMock(\DomainSystem\Plugins\commerce\Contracts\PurchasableItemResolverInterface::class);
        $validator = new \DomainSystem\Plugins\commerce\Services\CartCheckoutValidator($resolver);

        $res = $validator->validate([
            'id'       => 'cart_es_1',
            'currency' => 'EUR',
            'items'    => [
                [
                    'item_type'  => 'dropship_product',
                    'item_id'    => 10,
                    'sku'        => 'SKU1',
                    'quantity'   => 1,
                    'unit_price' => 45.00,
                    'currency'   => 'USD',
                ],
            ],
        ]);
        $this->assertFalse($res['valid']);
        $this->assertSame('currency_mismatch', $res['divergences'][0]['code'] ?? null);

        $payload = \DomainSystem\Plugins\commerce\Services\OrderApprovalPayloadBuilder::fromOrder([
            'user_id'       => 7,
            'item_id'       => 10,
            'item_type'     => 'dropship_product',
            'order_ref'     => 'ORD_ES_99',
            'total'         => 45.00,
            'metadata_json' => json_encode(['currency' => 'EUR', 'quantity' => 1, 'unit_price' => 45.00]),
        ]);
        $this->assertSame('EUR', $payload['currency']);
        $this->assertSame('EUR', $payload['items'][0]['currency']);
    }

    public function testAliExpressTextSearchRetriesWithoutTokenOnlyOnAuthErrors(): void
    {
        // Caso 1: Timeout de rede NÃO deve tentar novamente sem token
        $timeoutClient = new class ('k', 's', 'https://api-sg.aliexpress.com/sync', 5, 'tok_live') extends AliExpressApiClient {
            public int $calls = 0;
            public function execute(string $apiMethod, array $params = [], ?string $accessToken = null): array
            {
                $this->calls++;
                throw new \RuntimeException('cURL error 28: Operation timed out');
            }
        };
        $this->assertSame([], $timeoutClient->textSearch(['keyword' => 'jacket']));
        $this->assertSame(1, $timeoutClient->calls);
        $this->assertStringContainsString('timed out', (string)$timeoutClient->getLastError());

        // Caso 2: Erro de token inválido DEVE tentar 1x sem token e recuperar
        $authClient = new class ('k', 's', 'https://api-sg.aliexpress.com/sync', 5, 'tok_expired') extends AliExpressApiClient {
            public int $calls = 0;
            public function execute(string $apiMethod, array $params = [], ?string $accessToken = null): array
            {
                $this->calls++;
                if ($accessToken !== null) {
                    throw new \RuntimeException('IllegalAccessToken: session expired');
                }
                return ['result' => ['products' => [['itemId' => '1005001']]]];
            }
        };
        $res = $authClient->textSearch(['keyword' => 'jacket']);
        $this->assertSame(2, $authClient->calls);
        $this->assertNull($authClient->getLastError());
        $this->assertSame('1005001', $res['result']['products'][0]['itemId'] ?? null);
    }

    public function testLocalizedProductPresenterWorksWithRealPdoContentTranslationRepository(): void
    {
        if (!class_exists(\DomainSystem\Plugins\multilang\Repositories\PdoContentTranslationRepository::class)) {
            $this->markTestSkipped('PdoContentTranslationRepository indisponível.');
        }

        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $repo = new \DomainSystem\Plugins\multilang\Repositories\PdoContentTranslationRepository($pdo);
        $repo->save('product', '88', 'es-ES', 'Zapatillas Deportivas Madrid', 'Edición Ligera', 'Descripción real en SQLite.');

        $presenter = new \DomainSystem\Plugins\domain_drop\Services\LocalizedProductPresenter($repo);
        $dto = new DropshipProductDto(
            aliexpressId: '10050088',
            title: 'Tênis Esportivo Brasil',
            slug: 'tenis-esportivo',
            costPriceUsd: 20.0,
            salePriceBrl: 199.90,
            mainImageUrl: 'https://img.example.com/t.jpg',
            images: [],
            category: 'Calçados',
            description: 'Descrição original PT.',
            rating: 4.8,
            ordersCount: 40,
            attributes: [],
            status: 'published',
            id: 88
        );

        $presented = $presenter->presentDto($dto, 'es-ES');
        $this->assertSame('Zapatillas Deportivas Madrid', $presented->title);
        $this->assertSame('Descripción real en SQLite.', $presented->description);
        $this->assertSame('Edición Ligera', $presented->attributes['subtitle'] ?? '');
        $this->assertSame('Tênis Esportivo Brasil', $dto->title);
    }

    public function testCommerceCurrencyResolverHasZeroMultilangCouplingAndUsesContextAdapter(): void
    {
        $resolverSrc = (string)file_get_contents(dirname(__DIR__, 2) . '/src/Plugins/commerce/Services/CommerceCurrencyResolver.php');
        $this->assertStringNotContainsString('DomainSystem\\Plugins\\multilang\\', $resolverSrc);
        $this->assertStringNotContainsString("\$GLOBALS['app']", $resolverSrc);

        $tmpFile = sys_get_temp_dir() . '/ml_adapter_' . uniqid() . '.json';
        try {
            $store = new MultilangConfigStore($tmpFile);
            $store->applyPreset('ES');
            $formatter = new \DomainSystem\Plugins\multilang\Services\CurrencyFormatterService($store);
            $translator = new \DomainSystem\Plugins\multilang\Services\FileDictionaryTranslator(dirname(__DIR__, 2) . '/src/Plugins/multilang/lang');
            $ml = new \DomainSystem\Plugins\multilang\Services\MultilangManager($store, $formatter, $translator);

            // Visitante visualizando em USD em uma loja cuja moeda-base é EUR (Espanha)
            $ml->setCurrentLocale(new \DomainSystem\Plugins\multilang\DTO\VisitorLocaleDto('en-US', 'en', 'US', 'USD', 'cookie'));

            $adapter = new \DomainSystem\Plugins\multilang\Adapters\CommerceCurrencyContextAdapter($ml);
            $this->assertSame('EUR', $adapter->getBaseCurrency());
            $this->assertSame('USD', $adapter->getDisplayCurrency());
            $this->assertSame('ES', $adapter->getStoreCountry());

            CommerceCurrencyResolver::setContext($adapter);
            // Cobrança usa sempre a moeda-base da loja (EUR), jamais a moeda de exibição do visitante (USD)
            $this->assertSame('EUR', CommerceCurrencyResolver::resolveActiveCurrency());
            $this->assertSame('ES', CommerceCurrencyResolver::resolveActiveCountry());
            $this->assertFalse(CommerceCurrencyResolver::isPixAllowed(CommerceCurrencyResolver::resolveActiveCurrency()));

            // Contexto genérico do MultiLang traduzido para AliExpress dentro do DomainDrop
            $generic = $ml->getStoreRegionContext();
            $this->assertSame('ES', $generic['country']);
            $this->assertSame('EUR', $generic['base_currency']);
            $this->assertSame('USD', $generic['display_currency']);

            $aeParams = \DomainSystem\Plugins\domain_drop\Helpers\StoreRegionResolver::fromGenericStoreContext($generic);
            $this->assertSame('ES', $aeParams['ship_to_country']);
            $this->assertSame('EUR', $aeParams['target_currency']);
            $this->assertSame('es', $aeParams['target_language']);
            $this->assertSame('es_ES', $aeParams['local']);
            $this->assertSame(['ES', 'PL', 'FR', 'CN'], $aeParams['preferred_ship_from']);
        } finally {
            CommerceCurrencyResolver::setContext(null);
            @unlink($tmpFile);
        }
    }

    public function testAliExpressDispatchMarksDispatchUnknownOnTimeoutToPreventDuplicateAutoPay(): void
    {
        $releasedStatus = null;
        $orderRepo = $this->createMock(DropshipOrderRepositoryInterface::class);
        $orderRepo->method('findByOrderRef')->with('ORD_AUTOPAY_1')->willReturn([
            'order_ref'             => 'ORD_AUTOPAY_1',
            'status'                => 'paid',
            'aliexpress_product_id' => '100500999888',
            'quantity'              => 1,
            'customer_name'         => 'Elena Garcia',
            'customer_phone'        => '612345678',
            'shipping_address'      => [
                'country' => 'ES',
                'street'  => 'Calle Gran Via',
                'number'  => '10',
                'city'    => 'Madrid',
                'state'   => 'Madrid',
                'zip'     => '28013',
            ],
        ]);
        $orderRepo->method('claimForDispatch')->with('ORD_AUTOPAY_1')->willReturn(true);
        $orderRepo->method('releaseDispatchClaim')->willReturnCallback(static function (string $ref, string $status) use (&$releasedStatus): bool {
            $releasedStatus = $status;
            return true;
        });

        // Simula timeout de rede durante createDropshipOrder (Auto Pay pode já ter sido cobrado)
        $timeoutApi = new class ('k', 's', 'https://api-sg.aliexpress.com/sync', 5, 'tok') extends AliExpressApiClient {
            public function execute(string $apiMethod, array $params = [], ?string $accessToken = null): array
            {
                throw new \RuntimeException('cURL error 28: Operation timed out');
            }
        };

        $service = new AliExpressOrderDispatchService($timeoutApi, $orderRepo);
        $res = $service->dispatchOrder('ORD_AUTOPAY_1', true, 'EUR');

        $this->assertFalse($res['success']);
        $this->assertSame('dispatch_unknown', $releasedStatus);
        $this->assertStringContainsString('dispatch_unknown', $res['message']);
    }

    public function testWebhookControllerDetectsCurrencyMismatchFromMetadataJsonColumn(): void
    {
        $orderRepo = $this->createMock(\DomainSystem\Plugins\commerce\Contracts\OrderRepositoryInterface::class);
        $orderRepo->method('findByOrderRef')->with('ORD_METAJSON_1')->willReturn([
            'id'            => 5,
            'order_ref'     => 'ORD_METAJSON_1',
            'status'        => 'pending',
            'total'         => 89.90,
            'metadata_json' => json_encode(['currency' => 'EUR']),
        ]);

        $fakeGateway = $this->createMock(\DomainSystem\Plugins\commerce\Contracts\PaymentGatewayInterface::class);
        $fakeGateway->method('getId')->willReturn('stripe');
        $fakeGateway->method('handleWebhook')->willReturn([
            'order_ref'      => 'ORD_METAJSON_1',
            'status'         => 'approved',
            'transaction_id' => 'cs_fake_brl_2',
            'total'          => 89.90,
            'currency'       => 'BRL',
            'gateway'        => 'stripe',
        ]);

        $registry = $this->createMock(\DomainSystem\Plugins\commerce\Contracts\PaymentGatewayRegistryInterface::class);
        $registry->method('get')->with('stripe')->willReturn($fakeGateway);

        $controller = new WebhookController($orderRepo, $registry);
        $req = new Request(server: ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/webhooks/stripe']);
        $resp = $controller->handle($req, 'stripe');
        $decoded = json_decode($resp->getContent(), true);

        $this->assertSame('currency_mismatch', $decoded['action'] ?? null);
    }

    public function testAliExpressAutoPayDetectsWaitBuyerPayAndReturnsManualPayLink(): void
    {
        $orderRepo = $this->createMock(DropshipOrderRepositoryInterface::class);
        $orderRepo->method('findByOrderRef')->with('ORD_AP_WAIT')->willReturn([
            'order_ref'             => 'ORD_AP_WAIT',
            'status'                => 'paid',
            'aliexpress_product_id' => '100500111222',
            'quantity'              => 1,
            'customer_name'         => 'Carlos Ruiz',
            'customer_phone'        => '612345678',
            'fulfillment_dossier'   => json_encode(['selected_sku_attr' => '14:200000182;5:100014064']),
            'shipping_address'      => [
                'country' => 'ES',
                'street'  => 'Calle Alcalá',
                'number'  => '50',
                'city'    => 'Madrid',
                'state'   => 'Madrid',
                'zip'     => '28014',
            ],
        ]);
        $orderRepo->method('claimForDispatch')->willReturn(true);
        $orderRepo->expects($this->once())->method('markDispatched')->with('ORD_AP_WAIT', '819900112233', null)->willReturn(true);

        $api = new class ('k', 's', 'https://api-sg.aliexpress.com/sync', 5, 'tok', 'ES', 'EUR', 'es', 'es_ES') extends AliExpressApiClient {
            public array $lastCreateParams = [];
            public function execute(string $apiMethod, array $params = [], ?string $accessToken = null): array
            {
                if ($apiMethod === 'aliexpress.ds.order.create') {
                    $this->lastCreateParams = $params;
                    return [
                        'aliexpress_ds_order_create_response' => [
                            'result' => [
                                'is_success' => true,
                                'order_list' => ['number' => ['819900112233']],
                            ],
                        ],
                    ];
                }
                if ($apiMethod === 'aliexpress.ds.order.get') {
                    return [
                        'aliexpress_ds_order_get_response' => [
                            'result' => [
                                'order_status' => 'WAIT_BUYER_PAY',
                            ],
                        ],
                    ];
                }
                return [];
            }
        };

        $service = new AliExpressOrderDispatchService($api, $orderRepo);
        $res = $service->dispatchOrder('ORD_AP_WAIT', true, 'EUR');

        $this->assertTrue($res['success']);
        $this->assertSame('awaiting_payment', $res['payment_status'] ?? null);
        $this->assertSame('WAIT_BUYER_PAY', $res['remote_order_status'] ?? null);
        $this->assertStringContainsString('819900112233', $res['aliexpress_pay_url'] ?? '');
        $this->assertStringContainsString('Auto Pay não foi concluído', $res['message']);
        // Confirma que fulfillment_dossier em JSON foi decodificado para resolver sku_attr
        $this->assertStringContainsString('14:200000182;5:100014064', (string)($api->lastCreateParams['param_place_order_request4_open_api_d_t_o'] ?? ''));
    }

    public function testAliExpressDispatchReleasesPaidOnAuthErrorAndReconcilesUnknownDispatch(): void
    {
        $releasedStatus = null;
        $orderRepo = $this->createMock(DropshipOrderRepositoryInterface::class);
        $orderRepo->method('findByOrderRef')->willReturn([
            'order_ref'             => 'ORD_AP_AUTH',
            'status'                => 'paid',
            'aliexpress_product_id' => '100500111222',
            'quantity'              => 1,
            'customer_name'         => 'Ana',
            'customer_phone'        => '612345678',
            'shipping_address'      => ['country' => 'ES', 'street' => 'Gran Via', 'city' => 'Madrid', 'state' => 'Madrid', 'zip' => '28013'],
        ]);
        $orderRepo->method('claimForDispatch')->willReturn(true);
        $orderRepo->method('markDispatched')->willReturn(true);
        $orderRepo->method('releaseDispatchClaim')->willReturnCallback(static function (string $ref, string $st) use (&$releasedStatus): bool {
            $releasedStatus = $st;
            return true;
        });

        // Erro formal de token (pré-criação) deve liberar para 'paid', NÃO 'dispatch_unknown'
        $authErrApi = new class ('k', 's', 'https://api-sg.aliexpress.com/sync', 5, 'tok') extends AliExpressApiClient {
            public function execute(string $apiMethod, array $params = [], ?string $accessToken = null): array
            {
                if ($apiMethod === 'aliexpress.ds.order.create') {
                    throw new \RuntimeException('IllegalAccessToken: token expired');
                }
                if ($apiMethod === 'aliexpress.ds.order.get') {
                    return ['aliexpress_ds_order_get_response' => ['result' => ['order_status' => 'WAIT_SELLER_SEND_GOODS']]];
                }
                return [];
            }
        };

        $service = new AliExpressOrderDispatchService($authErrApi, $orderRepo);
        $res = $service->dispatchOrder('ORD_AP_AUTH', true, 'EUR');
        $this->assertFalse($res['success']);
        $this->assertSame('paid', $releasedStatus);

        // Reconciliação manual vinculando ID encontrado no AliExpress
        $rec = $service->reconcileUnknownDispatch('ORD_AP_AUTH', '819900777888', false);
        $this->assertTrue($rec['success']);
        $this->assertSame('819900777888', $rec['aliexpress_order_id'] ?? null);
        $this->assertSame('WAIT_SELLER_SEND_GOODS', $rec['remote_order_status'] ?? null);

        // Quando tryToPay=false, ds_extend_request deve ser '{}' (sem bloco payment)
        $manualApi = new class ('k', 's', 'https://api-sg.aliexpress.com/sync', 5, 'tok') extends AliExpressApiClient {
            public string $capturedExtend = '';
            public function execute(string $apiMethod, array $params = [], ?string $accessToken = null): array
            {
                $this->capturedExtend = (string)($params['ds_extend_request'] ?? '');
                return ['aliexpress_ds_order_create_response' => ['result' => ['is_success' => true, 'order_list' => ['number' => ['819900999']]]]];
            }
        };
        $manualApi->createDropshipOrder(['country' => 'ES'], [['product_id' => 1]], false, 'EUR');
        $this->assertSame('{}', $manualApi->capturedExtend);
    }

    public function testFordAssemblyLineE2eReconciliationTrackingDiscoveryUpdateTrackingAndPhoneDdi(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec("
            CREATE TABLE domain_drop_orders (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                order_ref VARCHAR(120) UNIQUE NOT NULL,
                commerce_order_id INTEGER NULL,
                product_id INTEGER NULL,
                aliexpress_product_id VARCHAR(120) NULL,
                product_title VARCHAR(255) NULL,
                customer_name VARCHAR(255) NULL,
                customer_email VARCHAR(255) NULL,
                customer_document VARCHAR(40) NULL,
                customer_phone VARCHAR(40) NULL,
                shipping_address TEXT NULL,
                selected_sku VARCHAR(120) NULL,
                selected_color VARCHAR(120) NULL,
                selected_size VARCHAR(120) NULL,
                quantity INTEGER DEFAULT 1,
                total_paid_brl REAL DEFAULT 0,
                cost_usd REAL DEFAULT 0,
                status VARCHAR(50) DEFAULT 'paid',
                aliexpress_order_id VARCHAR(120) NULL,
                tracking_code VARCHAR(120) NULL,
                seller_name VARCHAR(255) NULL,
                seller_email VARCHAR(255) NULL,
                ship_from_country VARCHAR(20) NULL,
                expected_delivery_days INTEGER NULL,
                fulfillment_dossier TEXT NULL,
                sdk_last_checked_at DATETIME NULL,
                sdk_tracking_summary TEXT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");

        $orderRepo = new \DomainSystem\Plugins\domain_drop\Repositories\PdoDropshipOrderRepository($pdo);
        $shipmentRepo = new \DomainSystem\Plugins\domain_drop\Repositories\PdoShipmentRepository($pdo);

        $pdo->prepare("
            INSERT INTO domain_drop_orders (
                order_ref, aliexpress_product_id, product_title, customer_name, customer_email,
                customer_phone, shipping_address, quantity, total_paid_brl, status
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            'ORD_FORD_E2E_1',
            '100500333444',
            'Jaqueta Madrid',
            'Elena',
            'elena@example.com',
            '+34 612 345 678',
            json_encode(['country' => 'ES', 'street' => 'Gran Via', 'city' => 'Madrid', 'state' => 'Madrid', 'zip' => '28013']),
            1,
            49.90,
            'paid',
        ]);

        // 1. DDI não é duplicado no telefone
        $fakeApi = new class ('k', 's', 'https://api-sg.aliexpress.com/sync', 5, 'tok', 'ES', 'EUR', 'es', 'es_ES') extends AliExpressApiClient {
            public function execute(string $apiMethod, array $params = [], ?string $accessToken = null): array
            {
                if ($apiMethod === 'aliexpress.ds.order.get') {
                    return [
                        'aliexpress_ds_order_get_response' => [
                            'result' => [
                                'order_status' => 'WAIT_BUYER_ACCEPT_GOODS',
                                'logistics_info_list' => [
                                    'ae_order_logistics_info' => [
                                        ['logistics_no' => 'CN998877665ES', 'logistics_service' => 'CAINIAO_STANDARD'],
                                    ],
                                ],
                            ],
                        ],
                    ];
                }
                if ($apiMethod === 'aliexpress.logistics.ds.trackinginfo.query') {
                    return [
                        'result' => [
                            'official_website' => 'https://global.cainiao.com/',
                            'details' => [
                                ['event_desc' => 'Departed from sorting center', 'event_date' => '2026-12-13 10:00:00'],
                            ],
                        ],
                    ];
                }
                return [];
            }
        };

        $trackingService = new \DomainSystem\Plugins\domain_drop\Services\DropshipTrackingService($shipmentRepo);
        $trackingService->registerProvider(new \DomainSystem\Plugins\domain_drop\Services\Tracking\AliExpressTrackingProvider($fakeApi));

        $dispatchService = new AliExpressOrderDispatchService($fakeApi, $orderRepo, null, $trackingService);
        $addrBr = $dispatchService->buildLogisticsAddress(
            ['customer_name' => 'João', 'customer_phone' => '+55 (11) 98888-7777', 'customer_document' => '12345678909'],
            ['country' => 'BR', 'street' => 'Av Paulista', 'city' => 'São Paulo', 'state' => 'SP', 'zip' => '01310-100']
        );
        $this->assertSame('+55', $addrBr['phone_country']);
        $this->assertSame('11988887777', $addrBr['mobile_no']);

        // 2. Simula queda em dispatch_unknown -> reconciliação com liberação real no SQLite
        $this->assertTrue($orderRepo->claimForDispatch('ORD_FORD_E2E_1'));
        $this->assertTrue($orderRepo->releaseDispatchClaim('ORD_FORD_E2E_1', 'dispatch_unknown'));
        $this->assertSame('dispatch_unknown', $orderRepo->findByOrderRef('ORD_FORD_E2E_1')['status']);

        $rel = $dispatchService->reconcileUnknownDispatch('ORD_FORD_E2E_1', null, true);
        $this->assertTrue($rel['success']);
        $this->assertSame('paid', $orderRepo->findByOrderRef('ORD_FORD_E2E_1')['status']);

        // 3. Simula nova queda em dispatch_unknown -> vinculação de ID AliExpress persiste e enfileira rastreio
        $this->assertTrue($orderRepo->claimForDispatch('ORD_FORD_E2E_1'));
        $this->assertTrue($orderRepo->releaseDispatchClaim('ORD_FORD_E2E_1', 'dispatch_unknown'));
        $rec = $dispatchService->reconcileUnknownDispatch('ORD_FORD_E2E_1', '819900555111', false);
        $this->assertTrue($rec['success']);
        $this->assertSame('819900555111', $orderRepo->findByOrderRef('ORD_FORD_E2E_1')['aliexpress_order_id']);

        // 4. Descoberta automática de tracking_code a partir de envio sem código (provider_order_id preenchido)
        $shipmentRepo->upsertShipment([
            'order_ref'         => 'ORD_FORD_E2E_1',
            'customer_email'    => 'elena@example.com',
            'provider'          => 'aliexpress_cainiao',
            'provider_order_id' => '819900555111',
            'tracking_code'     => '',
            'status'            => 'awaiting_code',
        ]);
        $pending = $shipmentRepo->findActiveForSync(10);
        $this->assertCount(1, $pending);

        $synced = $trackingService->syncShipment('ORD_FORD_E2E_1');
        $this->assertSame('CN998877665ES', $synced['tracking_code']);

        // 5. updateTracking() existe e persiste tracking_code + status em domain_drop_orders
        $this->assertTrue($orderRepo->updateTracking('ORD_FORD_E2E_1', 'CN998877665ES', 'shipped'));
        $finalOrder = $orderRepo->findByOrderRef('ORD_FORD_E2E_1');
        $this->assertSame('CN998877665ES', $finalOrder['tracking_code']);
        $this->assertSame('shipped', $finalOrder['status']);
    }
}
