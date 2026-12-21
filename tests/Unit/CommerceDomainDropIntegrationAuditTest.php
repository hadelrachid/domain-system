<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Core\Contracts\EventDispatcherInterface;
use DomainSystem\Core\Http\Request;
use DomainSystem\Core\Security\SessionManager;
use DomainSystem\Plugins\commerce\Contracts\OrderRepositoryInterface;
use DomainSystem\Plugins\commerce\Contracts\PaymentGatewayInterface;
use DomainSystem\Plugins\commerce\Contracts\PurchasableItemInterface;
use DomainSystem\Plugins\commerce\Contracts\PurchasableItemResolverInterface;
use DomainSystem\Plugins\commerce\Controllers\CheckoutController;
use DomainSystem\Plugins\commerce\DTO\PaymentResult;
use DomainSystem\Plugins\commerce\Repositories\PdoOrderRepository;
use DomainSystem\Plugins\commerce\Services\OrderApprovalPayloadBuilder;
use DomainSystem\Plugins\commerce\Services\PaymentGatewayRegistry;
use DomainSystem\Plugins\domain_drop\Adapters\DropshipProductPurchasableAdapter;
use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Testes de integração cirúrgicos derivados da auditoria cruzada (ChatGPT + Claude)
 * sobre Commerce + DomainDrop + RachidD Store.
 */
final class CommerceDomainDropIntegrationAuditTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (
            !class_exists(OrderApprovalPayloadBuilder::class)
            || !class_exists(DropshipProductPurchasableAdapter::class)
            || !class_exists(PdoOrderRepository::class)
        ) {
            $this->markTestSkipped('Plugins commerce e/ou domain_drop não estão presentes neste ambiente isolado.');
        }
    }

    public function testOrderApprovalPayloadBuilderRehydratesAllMetadataAndPreservesTriStateOrigin(): void
    {
        $orderRow = [
            'id'            => 42,
            'user_id'       => 7,
            'item_id'       => 101,
            'item_type'     => 'dropship_product',
            'order_ref'     => 'ORD_AUDIT_001',
            'total'         => 189.80,
            'metadata_json' => json_encode([
                'sku'               => 'SKU-AZUL-M',
                'quantity'          => 2,
                'unit_price'        => 84.95,
                'origin_snapshot'   => 'BR',
                'seller_info'       => ['store_name' => 'Loja SP', 'is_brazil' => true],
                'customer_name'     => 'Maria Silva',
                'customer_email'    => 'maria@exemplo.com',
                'customer_phone'    => '11999990000',
                'customer_document' => '12345678901',
                'shipping_address'  => [
                    'zip'             => '01310-100',
                    'street'          => 'Av Paulista',
                    'number'          => '1000',
                    'shipping_method' => 'express',
                    'shipping_price'  => 19.90,
                ],
            ], JSON_UNESCAPED_UNICODE),
        ];

        $payload = OrderApprovalPayloadBuilder::fromOrder($orderRow);

        $this->assertSame(7, $payload['user_id']);
        $this->assertSame(101, $payload['item_id']);
        $this->assertSame(101, $payload['course_id']);
        $this->assertSame('dropship_product', $payload['item_type']);
        $this->assertSame('ORD_AUDIT_001', $payload['order_ref']);
        $this->assertSame('SKU-AZUL-M', $payload['sku']);
        $this->assertSame(2, $payload['quantity']);
        $this->assertSame(84.95, $payload['unit_price']);
        $this->assertSame(189.80, $payload['total']);
        $this->assertSame('BR', $payload['origin_snapshot']);
        $this->assertSame('Maria Silva', $payload['customer_name']);
        $this->assertSame('maria@exemplo.com', $payload['customer_email']);
        $this->assertSame('01310-100', $payload['shipping_address']['zip']);

        // Sem origin_snapshot no metadata, deve retornar UNKNOWN (nunca falsificar CN)
        $emptyOriginPayload = OrderApprovalPayloadBuilder::fromOrder([
            'order_ref' => 'ORD_NO_ORIGIN',
            'total'     => 50.00,
        ]);
        $this->assertSame('UNKNOWN', $emptyOriginPayload['origin_snapshot']);
    }

    public function testMarkPaidIfPendingIsAtomicAndPreventsDoubleFulfillment(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE commerce_orders (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            item_type TEXT NOT NULL,
            item_id INTEGER NOT NULL,
            total REAL NOT NULL,
            status TEXT NOT NULL,
            gateway TEXT NOT NULL,
            payment_method TEXT NOT NULL,
            transaction_id TEXT NULL,
            order_ref TEXT NOT NULL,
            metadata_json TEXT NULL,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP
        )');

        $repo = new PdoOrderRepository($pdo);
        $orderId = $repo->createOrder([
            'user_id'        => 10,
            'item_type'      => 'dropship_product',
            'item_id'        => 55,
            'total'          => 120.00,
            'status'         => 'pending',
            'gateway'        => 'mercadopago',
            'payment_method' => 'pix',
            'order_ref'      => 'ORD_ATOMIC_1',
            'metadata'       => ['origin_snapshot' => 'BR', 'sku' => 'SKU-1'],
        ]);

        // Primeira transição atômica pending -> paid vence
        $this->assertTrue($repo->markPaidIfPending($orderId, 'TX-MP-999'));
        // Segunda chamada concorrente (ex: webhook + polling PIX simultâneos) falha atomicamente
        $this->assertFalse($repo->markPaidIfPending($orderId, 'TX-MP-999'));

        $saved = $repo->findByOrderRef('ORD_ATOMIC_1');
        $this->assertIsArray($saved);
        $this->assertSame('paid', $saved['status']);
        $this->assertSame('TX-MP-999', $saved['transaction_id']);
    }

    public function testDropshipAdapterRejectsInvalidSkuAndExposesStockAndTriStateOrigin(): void
    {
        $productWithVariants = $this->makeSampleProduct([
            'origem_brasil' => true,
            'variants'      => [
                ['sku_id' => 'SKU-BLUE', 'price_brl' => 79.90, 'stock' => 3, 'options' => ['Cor' => 'Azul']],
                ['sku_id' => 'SKU-RED',  'price_brl' => 79.90, 'stock' => 0, 'options' => ['Cor' => 'Vermelho']],
            ],
        ]);

        // SKU inexistente -> bloqueada
        $invalidAdapter = new DropshipProductPurchasableAdapter($productWithVariants, 'SKU-FAKE-999');
        $this->assertTrue($invalidAdapter->hasInvalidSku());
        $this->assertFalse($invalidAdapter->isAvailable());
        $this->assertTrue($invalidAdapter->requiresVariantSelection());

        // SKU sem estoque -> bloqueada
        $oosAdapter = new DropshipProductPurchasableAdapter($productWithVariants, 'SKU-RED');
        $this->assertFalse($oosAdapter->hasInvalidSku());
        $this->assertFalse($oosAdapter->isAvailable());
        $this->assertSame(0, $oosAdapter->getAvailableStock());

        // SKU válida com estoque -> disponível + origem BR
        $validAdapter = new DropshipProductPurchasableAdapter($productWithVariants, 'SKU-BLUE');
        $this->assertFalse($validAdapter->hasInvalidSku());
        $this->assertTrue($validAdapter->isAvailable());
        $this->assertSame(3, $validAdapter->getAvailableStock());
        $this->assertSame('BR', $validAdapter->getOriginSnapshot());

        // Origem CN explícita
        $cnProduct = $this->makeSampleProduct(['ship_from' => 'CN']);
        $this->assertSame('CN', (new DropshipProductPurchasableAdapter($cnProduct))->getOriginSnapshot());

        // Sem origem definida -> UNKNOWN (nunca falsifica CN)
        $unknownProduct = $this->makeSampleProduct([]);
        $this->assertSame('UNKNOWN', (new DropshipProductPurchasableAdapter($unknownProduct))->getOriginSnapshot());
    }

    public function testCheckoutProcessValidatesSkuAndStockAndIsolatesImmediateCardDispatchErrors(): void
    {
        $product = $this->makeSampleProduct([
            'origem_brasil' => true,
            'variants'      => [
                ['sku_id' => 'SKU-BLUE', 'price_brl' => 50.00, 'stock' => 2, 'options' => ['Cor' => 'Azul']],
            ],
        ]);

        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE commerce_orders (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            item_type TEXT NOT NULL,
            item_id INTEGER NOT NULL,
            total REAL NOT NULL,
            status TEXT NOT NULL,
            gateway TEXT NOT NULL,
            payment_method TEXT NOT NULL,
            transaction_id TEXT NULL,
            order_ref TEXT NOT NULL,
            metadata_json TEXT NULL,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP
        )');
        $orderRepo = new PdoOrderRepository($pdo);

        $resolver = new class ($product) implements PurchasableItemResolverInterface {
            public function __construct(private DropshipProductDto $product) {}
            public function registerResolver(string $itemType, callable $resolver): void {}
            public function resolve(string $itemType, int $itemId, array $context = []): ?PurchasableItemInterface
            {
                if ($itemType === 'dropship_product' && $itemId === 10) {
                    return new DropshipProductPurchasableAdapter($this->product, (string)($context['sku'] ?? ''));
                }
                return null;
            }
        };

        $registry = new PaymentGatewayRegistry();
        $registry->register(new class () implements PaymentGatewayInterface {
            public function getId(): string { return 'mercadopago'; }
            public function getTitle(): string { return 'Mercado Pago'; }
            public function getName(): string { return 'Mercado Pago'; }
            public function getSupportedMethods(): array { return ['credit_card']; }
            public function isConfigured(): bool { return true; }
            public function processPayment(array $orderData, array $paymentInput): PaymentResult
            {
                return new PaymentResult(
                    success: true,
                    orderRef: (string)($orderData['order_ref'] ?? 'ORD_TEST'),
                    status: 'approved',
                    transactionId: 'MP-CARD-OK-1',
                    paymentMethod: 'credit_card',
                    message: 'Aprovado'
                );
            }
            public function handleWebhook(\DomainSystem\Core\Contracts\RequestInterface $request): ?array { return null; }
        });

        $dispatched = [];
        $failingDispatcher = $this->createMock(EventDispatcherInterface::class);
        $failingDispatcher->method('dispatch')->willReturnCallback(
            function (string $eventName, ...$args) use (&$dispatched): void {
                $dispatched[] = ['event' => $eventName, 'payload' => $args[0] ?? null];
                if ($eventName === 'payment.approved') {
                    throw new \RuntimeException('Simulated DomainDrop DB hiccup');
                }
            }
        );

        $session = new class () extends SessionManager {
            private array $store = ['customer_id' => 99, 'customer_name' => 'João', 'customer_email' => 'joao@teste.com'];
            public function __construct() {}
            public function getCsrfToken(): string { return 'valid_csrf_token'; }
            public function get(string $key, mixed $default = null): mixed { return $this->store[$key] ?? $default; }
            public function set(string $key, mixed $value): void { $this->store[$key] = $value; }
        };

        $controller = new CheckoutController(
            orderRepo: $orderRepo,
            gatewayRegistry: $registry,
            session: $session,
            dispatcher: $failingDispatcher,
            itemResolver: $resolver
        );

        // 1. SKU inexistente -> 422
        $resInvalidSku = $controller->process(new Request([], [
            'csrf_token'     => 'valid_csrf_token',
            'item_type'      => 'dropship_product',
            'item_id'        => '10',
            'sku'            => 'SKU-INEXISTENTE',
            'quantity'       => '1',
            'gateway'        => 'mercadopago',
            'payment_method' => 'credit_card',
        ]));
        $this->assertSame(422, $resInvalidSku->getStatusCode());

        // 2. Produto com variantes mas sem SKU selecionada -> 422
        $resMissingSku = $controller->process(new Request([], [
            'csrf_token'     => 'valid_csrf_token',
            'item_type'      => 'dropship_product',
            'item_id'        => '10',
            'sku'            => '',
            'quantity'       => '1',
            'gateway'        => 'mercadopago',
            'payment_method' => 'credit_card',
        ]));
        $this->assertSame(422, $resMissingSku->getStatusCode());

        // 3. Quantidade acima do estoque (5 > 2) -> 422
        $resOverStock = $controller->process(new Request([], [
            'csrf_token'     => 'valid_csrf_token',
            'item_type'      => 'dropship_product',
            'item_id'        => '10',
            'sku'            => 'SKU-BLUE',
            'quantity'       => '5',
            'gateway'        => 'mercadopago',
            'payment_method' => 'credit_card',
        ]));
        $this->assertSame(422, $resOverStock->getStatusCode());

        // 4. Compra válida com cartão aprovado imediatamente + listener falhando -> NÃO devolve HTTP 500 ao cliente cobrado!
        $resApproved = $controller->process(new Request([], [
            'csrf_token'            => 'valid_csrf_token',
            'item_type'             => 'dropship_product',
            'item_id'               => '10',
            'sku'                   => 'SKU-BLUE',
            'quantity'              => '2',
            'gateway'               => 'mercadopago',
            'payment_method'        => 'credit_card',
            'payer_cpf'             => '12345678901',
            'payer_phone'           => '11999998888',
            'shipping_zip'          => '01310100',
            'shipping_street'       => 'Av Paulista',
            'shipping_number'       => '1000',
            'shipping_neighborhood' => 'Bela Vista',
            'shipping_city'         => 'São Paulo',
            'shipping_state'        => 'SP',
        ]));
        $this->assertSame(200, $resApproved->getStatusCode());
        $body = json_decode($resApproved->getContent(), true);
        $this->assertTrue($body['success']);
        $this->assertSame('approved', $body['status']);

        // Confirma que payment.approved foi disparado com origin_snapshot = 'BR'
        $approvedEvents = array_values(array_filter($dispatched, fn ($e) => $e['event'] === 'payment.approved'));
        $this->assertCount(1, $approvedEvents);
        $this->assertSame('BR', $approvedEvents[0]['payload']['origin_snapshot']);
        $this->assertSame('SKU-BLUE', $approvedEvents[0]['payload']['sku']);
        $this->assertSame(2, $approvedEvents[0]['payload']['quantity']);
    }

    public function testPublicHomeTemplateDoesNotTriggerSynchronousMining(): void
    {
        $homeTemplate = dirname(__DIR__, 2) . '/src/Plugins/flextheme/themes/rachidd_store/templates/home.php';
        if (!is_file($homeTemplate)) {
            $this->markTestSkipped('Template rachidd_store/templates/home.php não encontrado.');
        }

        $content = (string)file_get_contents($homeTemplate);
        $this->assertStringNotContainsString(
            'mineTrendingProducts',
            $content,
            'A home pública nunca deve disparar mineração síncrona durante a visita de um cliente.'
        );
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function makeSampleProduct(array $attributes): DropshipProductDto
    {
        return new DropshipProductDto(
            aliexpressId: '1005001234567890',
            title: 'Produto Teste Auditoria',
            slug: 'produto-teste-auditoria',
            costPriceUsd: 6.00,
            salePriceBrl: 79.90,
            mainImageUrl: 'https://example.com/img.jpg',
            images: [],
            category: 'eletronicos',
            description: 'Descrição teste',
            attributes: $attributes,
            status: 'published',
            id: 10
        );
    }
}
