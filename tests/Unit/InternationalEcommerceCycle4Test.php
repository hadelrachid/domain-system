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
}
