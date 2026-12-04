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
}
