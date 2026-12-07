<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Core\Contracts\EventDispatcherInterface;
use DomainSystem\Core\Contracts\SessionManagerInterface;
use DomainSystem\Core\Http\Request;
use DomainSystem\Plugins\commerce\Contracts\PaymentGatewayRegistryInterface;
use DomainSystem\Plugins\commerce\Controllers\OrdersAdminController;
use DomainSystem\Plugins\commerce\Repositories\PdoOrderRepository;
use DomainSystem\Plugins\commerce\Services\FulfillmentReconciler;
use DomainSystem\Plugins\commerce\Services\PaymentApprovalCoordinator;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Testes do Coordenador de Aprovação Financeira + Reconciliador de Fulfillment (F1 / P0).
 */
final class PaymentApprovalCoordinatorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(PaymentApprovalCoordinator::class)) {
            $this->markTestSkipped('Plugin commerce não está presente neste ambiente core-isolated.');
        }
    }

    private function makeRepo(): PdoOrderRepository
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return new PdoOrderRepository($pdo, true);
    }

    public function testFailedListenerKeepsOrderPaidAndReconcilerRecoversItIdempotently(): void
    {
        $repo = $this->makeRepo();
        $orderId = $repo->createOrder([
            'user_id'        => 7,
            'item_type'      => 'dropship_product',
            'item_id'        => 42,
            'total'          => 119.90,
            'status'         => 'pending',
            'gateway'        => 'mercadopago',
            'payment_method' => 'credit_card',
            'order_ref'      => 'ORD_F1_RECOVER_01',
            'metadata'       => [
                'sku'            => 'SKU-PRETO-G',
                'quantity'       => 1,
                'customer_name'  => 'Lucas Mendes',
                'customer_email' => 'lucas@teste.com',
            ],
        ]);
        $order = $repo->findById($orderId);

        // 1. Listener falha durante aprovação imediata de cartão (ex.: banco do DomainDrop oscilou)
        $failingDispatcher = $this->createMock(EventDispatcherInterface::class);
        $failingDispatcher->expects($this->once())
            ->method('dispatch')
            ->with('payment.approved', $this->isType('array'))
            ->willThrowException(new RuntimeException('DomainDrop DB temporarily unavailable'));

        $coordinator = new PaymentApprovalCoordinator($repo, $failingDispatcher);
        $firstResult = $coordinator->approve($order, 'TX_CARD_123');

        $this->assertSame('fulfillment_pending', $firstResult['outcome']);
        $this->assertStringContainsString('temporarily unavailable', (string)$firstResult['error']);

        $afterFail = $repo->findById($orderId);
        $this->assertSame('paid', $afterFail['status'], 'Status financeiro deve permanecer paid.');
        $this->assertSame('failed', $afterFail['fulfillment_status']);
        $this->assertSame(1, (int)$afterFail['fulfillment_attempts']);
        $this->assertStringContainsString('temporarily unavailable', (string)$afterFail['fulfillment_error']);

        // 2. Reconciliador roda após o serviço se recuperar
        $deliveredRefs = [];
        $healthyDispatcher = $this->createMock(EventDispatcherInterface::class);
        $healthyDispatcher->expects($this->once())
            ->method('dispatch')
            ->with('payment.approved', $this->isType('array'))
            ->willReturnCallback(function (string $event, array $payload) use (&$deliveredRefs): void {
                $deliveredRefs[] = $payload['order_ref'] ?? '';
            });

        $reconciler = new FulfillmentReconciler($repo, $healthyDispatcher);
        $summary = $reconciler->run(50, 10);

        $this->assertSame(['processed' => 1, 'fixed' => 1, 'failed' => 0], $summary);
        $this->assertSame(['ORD_F1_RECOVER_01'], $deliveredRefs);

        $afterRecover = $repo->findById($orderId);
        $this->assertSame('done', $afterRecover['fulfillment_status']);
        $this->assertNull($afterRecover['fulfillment_error']);

        // 3. Reexecução do coordenador e do reconciliador é 100% idempotente (zero disparos extras)
        $neverDispatcher = $this->createMock(EventDispatcherInterface::class);
        $neverDispatcher->expects($this->never())->method('dispatch');

        $coordAgain = new PaymentApprovalCoordinator($repo, $neverDispatcher);
        $againRes = $coordAgain->approve($afterRecover, 'TX_CARD_123');
        $this->assertSame('already_paid', $againRes['outcome']);

        $reconcileAgain = (new FulfillmentReconciler($repo, $neverDispatcher))->run(50, 10);
        $this->assertSame(['processed' => 0, 'fixed' => 0, 'failed' => 0], $reconcileAgain);
    }

    public function testOrdersAdminControllerReconcileEndpointChecksCsrfAndRunsReconciler(): void
    {
        $repo = $this->makeRepo();
        $session = $this->createMock(SessionManagerInterface::class);
        $session->method('getCsrfToken')->willReturn('csrf_ok_99');

        $registry = $this->createMock(PaymentGatewayRegistryInterface::class);
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $reconciler = new FulfillmentReconciler($repo, $dispatcher);

        $controller = new OrdersAdminController($session, $repo, $registry, null, $dispatcher, null, $reconciler);

        $badReq = new Request([], ['csrf_token' => 'invalid'], ['REQUEST_METHOD' => 'POST', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $this->assertSame(403, $controller->reconcileFulfillment($badReq)->getStatusCode());

        $okReq = new Request([], ['csrf_token' => 'csrf_ok_99'], ['REQUEST_METHOD' => 'POST', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $okResp = $controller->reconcileFulfillment($okReq);
        $this->assertSame(200, $okResp->getStatusCode());
        $data = json_decode($okResp->getContent(), true);
        $this->assertTrue($data['success']);
        $this->assertSame(0, $data['summary']['processed']);
    }

    public function testCoordinatorNeverDispatchesApprovedEventForCancelledOrRefundedOrders(): void
    {
        $repo = $this->makeRepo();
        $orderId = $repo->createOrder([
            'user_id'        => 9,
            'item_type'      => 'dropship_product',
            'item_id'        => 15,
            'total'          => 79.90,
            'status'         => 'cancelled',
            'gateway'        => 'mercadopago',
            'payment_method' => 'pix',
            'order_ref'      => 'ORD_CANCELLED_GUARD',
        ]);
        $order = $repo->findById($orderId);

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->never())->method('dispatch');

        $coordinator = new PaymentApprovalCoordinator($repo, $dispatcher);
        $res = $coordinator->approve($order, 'TX_IGNORED');

        $this->assertSame('already_paid', $res['outcome']);
        $fresh = $repo->findById($orderId);
        $this->assertSame('cancelled', $fresh['status']);
        $this->assertSame('pending', $fresh['fulfillment_status']);
    }

    public function testCheckoutProcessInvokesStockGuardUsingGetItemTypeAndReturns409WithSimilars(): void
    {
        $repo = $this->makeRepo();
        $session = $this->createMock(SessionManagerInterface::class);
        $session->method('getCsrfToken')->willReturn('csrf_guard_1');
        $session->method('get')->willReturnCallback(static fn (string $k, mixed $d = null): mixed => match ($k) {
            'user_id'    => 10,
            'user_name'  => 'Maria',
            'user_email' => 'maria@teste.com',
            default      => $d,
        });

        $item = $this->createMock(\DomainSystem\Plugins\commerce\Contracts\PurchasableItemInterface::class);
        $item->method('getId')->willReturn(42);
        $item->method('getItemType')->willReturn('dropship_product');
        $item->method('getTitle')->willReturn('Calça Cargo Preta');
        $item->method('getPrice')->willReturn(99.90);
        $item->method('isAvailable')->willReturn(true);

        $resolver = $this->createMock(\DomainSystem\Plugins\commerce\Contracts\PurchasableItemResolverInterface::class);
        $resolver->method('resolve')->willReturn($item);

        $registry = $this->createMock(PaymentGatewayRegistryInterface::class);
        $guard = $this->createMock(\DomainSystem\Plugins\commerce\Contracts\StockAvailabilityGuardInterface::class);
        $guard->method('supports')->with('dropship_product')->willReturn(true);
        $guard->expects($this->once())->method('checkAvailability')->with(42, null, 1)->willReturn([
            'available'        => false,
            'available_stock'  => 0,
            'message'          => 'Produto esgotado no fornecedor.',
            'similar_products' => [
                ['id' => 43, 'title' => 'Calça Cargo Azul', 'slug' => 'calca-azul', 'price' => 95.0, 'image' => '', 'url' => '/produto/calca-azul'],
            ],
        ]);

        $controller = new \DomainSystem\Plugins\commerce\Controllers\CheckoutController(
            session: $session,
            orderRepo: $repo,
            gatewayRegistry: $registry,
            itemResolver: $resolver,
            stockGuards: [$guard]
        );

        $req = new Request([], [
            'csrf_token'     => 'csrf_guard_1',
            'item_type'      => 'dropship_product',
            'course_id'      => 42,
            'quantity'       => 1,
            'gateway'        => 'mercadopago',
            'payment_method' => 'pix',
            'customer_name'  => 'Maria',
            'customer_email' => 'maria@teste.com',
            'customer_cpf'   => '12345678901',
            'shipping_zip'   => '01310100',
            'shipping_street'=> 'Av Paulista',
            'shipping_city'  => 'São Paulo',
            'shipping_state' => 'SP',
        ], ['REQUEST_METHOD' => 'POST']);

        $resp = $controller->process($req);
        $this->assertSame(409, $resp->getStatusCode());
        $body = json_decode($resp->getContent(), true);
        $this->assertTrue($body['out_of_stock']);
        $this->assertCount(1, $body['similar_products']);
    }

    public function testMigrationMarksHistoricalPaidOrdersAsDoneSoReconcilerNeverRedeliversThem(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // Tabela legada sem colunas de fulfillment (simulando produção antes da migração)
        $pdo->exec("
            CREATE TABLE commerce_orders (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                item_type VARCHAR(32) NOT NULL DEFAULT 'course',
                item_id INTEGER NOT NULL,
                total DECIMAL(10,2) NOT NULL,
                status VARCHAR(32) NOT NULL DEFAULT 'pending',
                gateway VARCHAR(32) NOT NULL,
                payment_method VARCHAR(32) NOT NULL,
                order_ref VARCHAR(64) NOT NULL,
                transaction_id VARCHAR(128) NULL,
                metadata_json TEXT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");

        $ins = $pdo->prepare("
            INSERT INTO commerce_orders (user_id, item_type, item_id, total, status, gateway, payment_method, order_ref, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, 'mercadopago', 'pix', ?, '2026-01-01 10:00:00', '2026-01-01 10:00:00')
        ");
        $ins->execute([1, 'course', 10, 199.00, 'paid', 'ORD_LEGACY_1']);
        $ins->execute([2, 'course', 11, 299.00, 'paid', 'ORD_LEGACY_2']);
        $ins->execute([3, 'dropship_product', 20, 149.90, 'paid', 'ORD_LEGACY_3']);

        $migration = require dirname(__DIR__, 2) . '/src/Plugins/commerce/migrations/2026_12_07_000001_add_fulfillment_columns_to_commerce_orders.php';
        $migration['up']($pdo);

        $repo = new PdoOrderRepository($pdo, false);
        $neverDispatcher = $this->createMock(EventDispatcherInterface::class);
        $neverDispatcher->expects($this->never())->method('dispatch');

        $reconciler = new FulfillmentReconciler($repo, $neverDispatcher);
        $summary = $reconciler->run(50, 10, 0, false);

        $this->assertSame(['processed' => 0, 'fixed' => 0, 'failed' => 0], $summary);

        foreach (['ORD_LEGACY_1', 'ORD_LEGACY_2', 'ORD_LEGACY_3'] as $ref) {
            $row = $repo->findByOrderRef($ref);
            $this->assertSame('done', $row['fulfillment_status']);
        }
    }

    public function testOrdersAdminControllerFailsLoudlyWhenEventDispatcherIsMissing(): void
    {
        $repo = $this->makeRepo();
        $session = $this->createMock(SessionManagerInterface::class);
        $session->method('getCsrfToken')->willReturn('csrf_n2_test');

        $registry = $this->createMock(PaymentGatewayRegistryInterface::class);
        $controller = new OrdersAdminController($session, $repo, $registry, null, null, null, null);

        $req = new Request([], ['csrf_token' => 'csrf_n2_test'], ['REQUEST_METHOD' => 'POST', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $resp = $controller->reconcileFulfillment($req);

        $this->assertSame(500, $resp->getStatusCode());
        $data = json_decode($resp->getContent(), true);
        $this->assertFalse($data['success']);
        $this->assertStringContainsString('eventos indisponível', (string)$data['message']);
    }

    public function testConcurrentReconcilersOnTwoPdoConnectionsDispatchOrderOnlyOnce(): void
    {
        $tmpFile = sys_get_temp_dir() . '/commerce_n3_lease_' . bin2hex(random_bytes(6)) . '.sqlite';
        try {
            $pdoA = new PDO('sqlite:' . $tmpFile);
            $pdoA->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdoA->exec('PRAGMA busy_timeout = 5000');

            $pdoB = new PDO('sqlite:' . $tmpFile);
            $pdoB->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdoB->exec('PRAGMA busy_timeout = 5000');

            $repoA = new PdoOrderRepository($pdoA, true);
            $repoB = new PdoOrderRepository($pdoB, false);

            $orderId = $repoA->createOrder([
                'user_id'        => 11,
                'item_type'      => 'dropship_product',
                'item_id'        => 55,
                'total'          => 89.90,
                'status'         => 'paid',
                'gateway'        => 'mercadopago',
                'payment_method' => 'pix',
                'order_ref'      => 'ORD_N3_CONCURRENT_1',
            ]);
            // Simula pedido que falhou anteriormente e está elegível para reconciliação
            $repoA->incrementFulfillmentAttempt($orderId, 'Transient timeout', 10, 0);

            $dispatchCount = 0;
            $dispatcherB = $this->createMock(EventDispatcherInterface::class);
            $dispatcherB->method('dispatch')->willReturnCallback(static function () use (&$dispatchCount): void {
                $dispatchCount++;
            });
            $reconcilerB = new FulfillmentReconciler($repoB, $dispatcherB, 120);

            $summaryB = null;
            $dispatcherA = $this->createMock(EventDispatcherInterface::class);
            $dispatcherA->method('dispatch')->willReturnCallback(static function () use (&$dispatchCount, $reconcilerB, &$summaryB): void {
                $dispatchCount++;
                // Enquanto A ainda está despachando (com lease ativo), B roda simultaneamente em outra conexão PDO
                $summaryB = $reconcilerB->run(50, 10, 0, false);
            });

            $reconcilerA = new FulfillmentReconciler($repoA, $dispatcherA, 120);
            $summaryA = $reconcilerA->run(50, 10, 0, false);

            $this->assertSame(1, $dispatchCount, 'Dois reconciliadores simultâneos devem despachar o pedido exatamente 1 vez.');
            $this->assertSame(['processed' => 1, 'fixed' => 1, 'failed' => 0], $summaryA);
            $this->assertSame(['processed' => 0, 'fixed' => 0, 'failed' => 0], $summaryB);

            $final = $repoA->findById($orderId);
            $this->assertSame('done', $final['fulfillment_status']);
            $this->assertNull($final['fulfillment_locked_until']);
        } finally {
            $pdoA = null;
            $pdoB = null;
            $repoA = null;
            $repoB = null;
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    public function testReconcilerSkipsFreshPendingOrdersAndTriggersDeadLetterAlertAtMaxAttempts(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $repo = new PdoOrderRepository($pdo, true);

        // Pedido pago recém-criado (< 2 min) com status pending: não deve competir com aprovação em andamento
        $freshId = $repo->createOrder([
            'user_id'        => 12,
            'item_type'      => 'course',
            'item_id'        => 3,
            'total'          => 50.00,
            'status'         => 'paid',
            'gateway'        => 'mercadopago',
            'payment_method' => 'pix',
            'order_ref'      => 'ORD_N3_FRESH_PENDING',
        ]);

        // Pedido pago antigo (> 2 min) que vai falhar até atingir dead-letter (maxAttempts = 2)
        $oldId = $repo->createOrder([
            'user_id'        => 13,
            'item_type'      => 'dropship_product',
            'item_id'        => 99,
            'total'          => 150.00,
            'status'         => 'paid',
            'gateway'        => 'mercadopago',
            'payment_method' => 'credit_card',
            'order_ref'      => 'ORD_N3_DEAD_LETTER',
        ]);
        $oldTs = date('Y-m-d H:i:s', time() - 300);
        $pdo->prepare('UPDATE commerce_orders SET updated_at = ? WHERE id = ?')->execute([$oldTs, $oldId]);

        $deadLetters = [];
        $failingDispatcher = $this->createMock(EventDispatcherInterface::class);
        $failingDispatcher->method('dispatch')->willThrowException(new RuntimeException('Downstream permanently down'));

        $reconciler = new FulfillmentReconciler(
            $repo,
            $failingDispatcher,
            120,
            static function (array $order, string $error, int $attempts) use (&$deadLetters): void {
                $deadLetters[] = ['order_ref' => $order['order_ref'], 'attempts' => $attempts, 'error' => $error];
            }
        );

        // Tentativa 1: fresh pending é ignorado (carência de 120s); old falha e entra em backoff
        $run1 = $reconciler->run(50, 2, 120, true);
        $this->assertSame(['processed' => 1, 'fixed' => 0, 'failed' => 1], $run1);
        $this->assertCount(0, $deadLetters);

        // Respeitando backoff, execução imediata não tenta novamente o pedido em espera
        $runBackoff = $reconciler->run(50, 2, 120, true);
        $this->assertSame(['processed' => 0, 'fixed' => 0, 'failed' => 0], $runBackoff);

        // Tentativa 2 (ignorando backoff, ex.: painel manual): atinge maxAttempts=2 -> vira `dead` e dispara alerta
        $run2 = $reconciler->run(50, 2, 120, false);
        $this->assertSame(['processed' => 1, 'fixed' => 0, 'failed' => 1], $run2);
        $this->assertCount(1, $deadLetters);
        $this->assertSame('ORD_N3_DEAD_LETTER', $deadLetters[0]['order_ref']);
        $this->assertSame(2, $deadLetters[0]['attempts']);

        $deadRow = $repo->findById($oldId);
        $this->assertSame('dead', $deadRow['fulfillment_status']);
        $this->assertNull($deadRow['fulfillment_locked_until']);

        $freshRow = $repo->findById($freshId);
        $this->assertSame('pending', $freshRow['fulfillment_status']);
    }
}
