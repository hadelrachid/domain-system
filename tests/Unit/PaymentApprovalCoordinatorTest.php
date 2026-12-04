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
}
