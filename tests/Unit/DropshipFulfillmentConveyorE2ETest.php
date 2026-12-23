<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Core\Events\EventDispatcher;
use DomainSystem\Plugins\commerce\Repositories\PdoOrderRepository;
use DomainSystem\Plugins\commerce\Services\PaymentApprovalCoordinator;
use DomainSystem\Plugins\domain_drop\Contracts\SupplierOrderStatus;
use DomainSystem\Plugins\domain_drop\Repositories\PdoDropshipOrderRepository;
use DomainSystem\Plugins\domain_drop\Repositories\PdoShipmentRepository;
use DomainSystem\Plugins\domain_drop\Services\AliExpressApiClient;
use DomainSystem\Plugins\domain_drop\Services\AliExpressOrderDispatchService;
use DomainSystem\Plugins\domain_drop\Services\DropshipCustomerNotificationService;
use DomainSystem\Plugins\domain_drop\Services\DropshipTrackingService;
use DomainSystem\Plugins\domain_drop\Services\Tracking\AliExpressTrackingProvider;
use DomainSystem\SystemApps\auth\Contracts\EmailSenderInterface;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Teste E2E Integral da Esteira de Produção (Ford Assembly Line):
 * Aprovação (commerce) -> payment.approved -> domain_drop_orders + E-mail 1 ->
 * Despacho + Auto Pay confirmado (evidência positiva) -> Descoberta de Rastreio + E-mail 2 ->
 * Entrega confirmada + E-mail 3 + Cenários Negativos.
 */
final class DropshipFulfillmentConveyorE2ETest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (
            !class_exists(PaymentApprovalCoordinator::class)
            || !class_exists(AliExpressOrderDispatchService::class)
            || !class_exists(DropshipCustomerNotificationService::class)
        ) {
            $this->markTestSkipped('Plugins Ring 3 (commerce/domain_drop) indisponíveis no modo core-isolated.');
        }
    }

    public function testFullConveyorFromPaymentApprovalToDispatchAutoPayTrackingAndAll3CustomerEmails(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->createDropshipOrdersTable($pdo);

        $commerceOrderRepo = new PdoOrderRepository($pdo);
        $dropOrderRepo = new PdoDropshipOrderRepository($pdo);
        $shipmentRepo = new PdoShipmentRepository($pdo);
        $dispatcher = new EventDispatcher();

        // Capturador real de e-mails enviados ao cliente (sem SMTP externo)
        $sentEmails = [];
        $mailer = new class ($sentEmails) implements EmailSenderInterface {
            /** @var array<int, array{to: string, subject: string, body: string}> */
            public array $inbox;
            public function __construct(array &$ref)
            {
                $this->inbox = &$ref;
            }
            public function send(string $to, string $subject, string $message): void
            {
                $this->inbox[] = ['to' => $to, 'subject' => $subject, 'body' => $message];
            }
        };
        $notifier = new DropshipCustomerNotificationService($mailer, 'RachidD Spain', 'soporte@rachidd.com');

        // API AliExpress simulada com evolução de estado (criado/pago -> postado com tracking -> entregue)
        $stage = ['step' => 'paid'];
        $fakeApi = new class ($stage) extends AliExpressApiClient {
            /** @var array{step: string} */
            public array $stage;
            public function __construct(array &$stageRef)
            {
                parent::__construct('k', 's', 'https://api-sg.aliexpress.com/sync', 5, 'tok', 'ES', 'EUR', 'es', 'es_ES');
                $this->stage = &$stageRef;
            }
            public function execute(string $apiMethod, array $params = [], ?string $accessToken = null): array
            {
                if ($apiMethod === 'aliexpress.ds.order.create') {
                    return [
                        'aliexpress_ds_order_create_response' => [
                            'result' => [
                                'is_success' => true,
                                'order_list' => ['number' => ['819900444555']],
                            ],
                        ],
                    ];
                }
                if ($apiMethod === 'aliexpress.ds.order.get') {
                    if ($this->stage['step'] === 'paid') {
                        return [
                            'aliexpress_ds_order_get_response' => [
                                'result' => ['order_status' => 'WAIT_SELLER_SEND_GOODS'],
                            ],
                        ];
                    }
                    return [
                        'aliexpress_ds_order_get_response' => [
                            'result' => [
                                'order_status' => 'WAIT_BUYER_ACCEPT_GOODS',
                                'logistics_info_list' => [
                                    'ae_order_logistics_info' => [
                                        ['logistics_no' => 'CN887766554ES', 'logistics_service' => 'CAINIAO_STANDARD'],
                                    ],
                                ],
                            ],
                        ],
                    ];
                }
                if ($apiMethod === 'aliexpress.logistics.ds.trackinginfo.query') {
                    $eventDesc = $this->stage['step'] === 'delivered'
                        ? 'Package delivered to recipient'
                        : 'Departed from sorting center';
                    return [
                        'result' => [
                            'official_website' => 'https://global.cainiao.com/',
                            'details' => [
                                ['event_desc' => $eventDesc, 'event_date' => '2026-12-13 15:00:00'],
                            ],
                        ],
                    ];
                }
                return [];
            }
        };

        $trackingService = new DropshipTrackingService($shipmentRepo, [], $dispatcher);
        $trackingService->registerProvider(new AliExpressTrackingProvider($fakeApi));
        $dispatchService = new AliExpressOrderDispatchService($fakeApi, $dropOrderRepo, null, $trackingService);

        // Listener 1: payment.approved -> grava pedido DomainDrop + envia E-mail #1 + aciona Auto Dispatch
        $dispatcher->addListener('payment.approved', static function (array $payload) use ($dropOrderRepo, $notifier, $dispatchService): void {
            $dropOrderRepo->create([
                'order_ref'             => $payload['order_ref'],
                'aliexpress_product_id' => '100500777888',
                'product_title'         => 'Chaqueta Invierno Madrid',
                'customer_name'         => $payload['customer_name'],
                'customer_email'        => $payload['customer_email'],
                'customer_phone'        => $payload['customer_phone'],
                'shipping_address'      => $payload['shipping_address'],
                'quantity'              => $payload['quantity'],
                'total_paid_brl'        => $payload['total'],
                'status'                => 'paid',
            ]);
            $created = $dropOrderRepo->findByOrderRef($payload['order_ref']);
            if (is_array($created)) {
                $notifier->notifyOrderPaid($created);
            }
            $dispatchService->dispatchOrder($payload['order_ref'], true, $payload['currency'] ?? 'EUR');
        });

        // Listener 2: domain_drop.tracking.updated -> atualiza domain_drop_orders + envia E-mail #2 e E-mail #3
        $dispatcher->addListener('domain_drop.tracking.updated', static function (array $payload) use ($dropOrderRepo, $notifier): void {
            $ref = (string)($payload['order_ref'] ?? '');
            $code = (string)($payload['tracking_code'] ?? '');
            $st = (string)($payload['status'] ?? '');
            $prev = (string)($payload['previous_status'] ?? '');
            $ord = $dropOrderRepo->findByOrderRef($ref);
            if (!is_array($ord)) {
                return;
            }
            $mapped = $st === 'delivered' ? 'delivered' : 'shipped';
            $dropOrderRepo->updateTracking($ref, $code, $mapped);
            if ($code !== '' && ($prev === 'awaiting_code' || $prev === '')) {
                $notifier->notifyOrderShipped($ord, $code);
            }
            if ($st === 'delivered' && $prev !== 'delivered') {
                $notifier->notifyOrderDelivered($ord, $code);
            }
        });

        // ETAPA 1 & 2: Pedido criado no Commerce e aprovado pelo PaymentApprovalCoordinator
        $commerceOrderRepo->createOrder([
            'user_id'        => 10,
            'item_type'      => 'dropship_product',
            'item_id'        => 55,
            'total'          => 59.90,
            'status'         => 'pending',
            'gateway'        => 'stripe',
            'payment_method' => 'credit_card',
            'order_ref'      => 'ORD_CONVEYOR_ES_1',
            'metadata'       => [
                'currency'          => 'EUR',
                'country'           => 'ES',
                'quantity'          => 1,
                'unit_price'        => 59.90,
                'customer_name'     => 'Elena Garcia',
                'customer_email'    => 'elena@example.com',
                'customer_phone'    => '+34 612 345 678',
                'shipping_address'  => [
                    'country' => 'ES',
                    'street'  => 'Calle Gran Via',
                    'number'  => '22',
                    'city'    => 'Madrid',
                    'state'   => 'Madrid',
                    'zip'     => '28013',
                    'phone'   => '+34 612 345 678',
                ],
            ],
        ]);
        $orderRow = $commerceOrderRepo->findByOrderRef('ORD_CONVEYOR_ES_1');
        $coordinator = new PaymentApprovalCoordinator($commerceOrderRepo, $dispatcher);
        $approval = $coordinator->approve($orderRow, 'pi_stripe_es_001');

        $this->assertSame('approved', $approval['outcome']);
        // Confirma E-mail #1 (pagamento confirmado com texto honesto)
        $this->assertCount(1, $sentEmails);
        $this->assertSame('elena@example.com', $sentEmails[0]['to']);
        $this->assertStringContainsString('ETAPA 1 DE 4', $sentEmails[0]['body']);
        $this->assertStringContainsString('aprovado com sucesso', $sentEmails[0]['body']);
        $this->assertStringNotContainsString('nosso fornecedor já foi notificado', $sentEmails[0]['body']);

        // Confirma ID AliExpress persistido após Auto Dispatch + Auto Pay confirmado
        $dropOrder = $dropOrderRepo->findByOrderRef('ORD_CONVEYOR_ES_1');
        $this->assertSame('819900444555', $dropOrder['aliexpress_order_id']);

        // ETAPA 3: Vendedor posta no AliExpress -> polling descobre tracking_code e dispara E-mail #2
        $stage['step'] = 'shipped';
        $sync1 = $trackingService->syncPendingShipments(10);
        $this->assertSame(1, $sync1['updated']);
        $this->assertSame('CN887766554ES', $dropOrderRepo->findByOrderRef('ORD_CONVEYOR_ES_1')['tracking_code']);
        $this->assertSame('shipped', $dropOrderRepo->findByOrderRef('ORD_CONVEYOR_ES_1')['status']);
        $this->assertCount(2, $sentEmails);
        $this->assertStringContainsString('CN887766554ES', $sentEmails[1]['body']);

        // ETAPA 4: Encomenda entregue -> polling detecta entrega e dispara E-mail #3
        $stage['step'] = 'delivered';
        $sync2 = $trackingService->syncPendingShipments(10);
        $this->assertSame(1, $sync2['updated']);
        $this->assertSame('delivered', $dropOrderRepo->findByOrderRef('ORD_CONVEYOR_ES_1')['status']);
        $this->assertCount(3, $sentEmails);
        $this->assertStringContainsString('entregue', strtolower($sentEmails[2]['subject'] . ' ' . $sentEmails[2]['body']));
    }

    public function testConveyorNegativeScenariosPhoneMissingMarkDispatchedFailureAndUnconfirmedAutoPay(): void
    {
        $orderRepo = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\DropshipOrderRepositoryInterface::class);
        $api = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface::class);

        // 1. Telefone ausente deve BLOQUEAR despacho (sem inventar 11999999999 / 000000000)
        $orderRepo->method('findByOrderRef')->willReturn([
            'order_ref'             => 'ORD_NO_PHONE',
            'status'                => 'paid',
            'aliexpress_product_id' => '100500111222',
            'quantity'              => 1,
            'customer_name'         => 'Sem Fone',
            'customer_phone'        => '',
            'shipping_address'      => ['country' => 'ES', 'street' => 'Gran Via', 'city' => 'Madrid', 'state' => 'Madrid', 'zip' => '28013'],
        ]);
        $svc = new AliExpressOrderDispatchService($api, $orderRepo);
        $resNoPhone = $svc->dispatchOrder('ORD_NO_PHONE', true, 'EUR');
        $this->assertFalse($resNoPhone['success']);
        $this->assertStringContainsString('Telefone', $resNoPhone['message']);

        // 2. Falha em markDispatched() jamais declara sucesso
        $repoFailMark = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\DropshipOrderRepositoryInterface::class);
        $repoFailMark->method('findByOrderRef')->willReturn([
            'order_ref'             => 'ORD_MARK_FAIL',
            'status'                => 'paid',
            'aliexpress_product_id' => '100500111222',
            'quantity'              => 1,
            'customer_name'         => 'Elena',
            'customer_phone'        => '612345678',
            'shipping_address'      => ['country' => 'ES', 'street' => 'Gran Via', 'city' => 'Madrid', 'state' => 'Madrid', 'zip' => '28013'],
        ]);
        $repoFailMark->method('claimForDispatch')->willReturn(true);
        $repoFailMark->method('markDispatched')->willReturn(false);

        $okApi = new class ('k', 's', 'https://api-sg.aliexpress.com/sync', 5, 'tok', 'ES', 'EUR', 'es', 'es_ES') extends AliExpressApiClient {
            public function execute(string $apiMethod, array $params = [], ?string $accessToken = null): array
            {
                if ($apiMethod === 'aliexpress.ds.order.create') {
                    return ['aliexpress_ds_order_create_response' => ['result' => ['is_success' => true, 'order_list' => ['number' => ['819900001']]]]];
                }
                return [];
            }
        };

        $svcMarkFail = new AliExpressOrderDispatchService($okApi, $repoFailMark);
        $resMarkFail = $svcMarkFail->dispatchOrder('ORD_MARK_FAIL', true, 'EUR');
        $this->assertFalse($resMarkFail['success']);
        $this->assertTrue($resMarkFail['requires_manual_reconciliation'] ?? false);
        $this->assertSame(SupplierOrderStatus::DISPATCH_UNKNOWN->value, $resMarkFail['supplier_status'] ?? null);

        // 3. Sem confirmação positiva de getDropshipOrder(), retorna CREATED (não PAYMENT_CONFIRMED)
        $repoOk = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\DropshipOrderRepositoryInterface::class);
        $repoOk->method('findByOrderRef')->willReturn([
            'order_ref'             => 'ORD_UNCONFIRMED_AP',
            'status'                => 'paid',
            'aliexpress_product_id' => '100500111222',
            'quantity'              => 1,
            'customer_name'         => 'Elena',
            'customer_phone'        => '612345678',
            'shipping_address'      => ['country' => 'ES', 'street' => 'Gran Via', 'city' => 'Madrid', 'state' => 'Madrid', 'zip' => '28013'],
        ]);
        $repoOk->method('claimForDispatch')->willReturn(true);
        $repoOk->method('markDispatched')->willReturn(true);

        $svcUnconfirmed = new AliExpressOrderDispatchService($okApi, $repoOk);
        $resUnconfirmed = $svcUnconfirmed->dispatchOrder('ORD_UNCONFIRMED_AP', true, 'EUR');
        $this->assertTrue($resUnconfirmed['success']);
        $this->assertSame(SupplierOrderStatus::CREATED->value, $resUnconfirmed['supplier_status'] ?? null);
        $this->assertSame('auto_pay_pending_verification', $resUnconfirmed['payment_status'] ?? null);
    }

    private function createDropshipOrdersTable(PDO $pdo): void
    {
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
    }
}
