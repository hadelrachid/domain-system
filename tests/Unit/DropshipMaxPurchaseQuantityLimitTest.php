<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Core\Contracts\EventDispatcherInterface;
use DomainSystem\Core\Contracts\SessionManagerInterface;
use DomainSystem\Core\Http\Request;
use DomainSystem\Plugins\commerce\Contracts\CartCheckoutValidatorInterface;
use DomainSystem\Plugins\commerce\Contracts\OrderRepositoryInterface;
use DomainSystem\Plugins\commerce\Contracts\PaymentGatewayRegistryInterface;
use DomainSystem\Plugins\commerce\Contracts\PurchasableItemInterface;
use DomainSystem\Plugins\commerce\Contracts\PurchasableItemResolverInterface;
use DomainSystem\Plugins\commerce\Contracts\ShoppingCartServiceInterface;
use DomainSystem\Plugins\commerce\Controllers\CartController;
use DomainSystem\Plugins\commerce\Controllers\CheckoutController;
use DomainSystem\Plugins\commerce\Services\PaymentApprovalCoordinator;
use PHPUnit\Framework\TestCase;

final class DropshipMaxPurchaseQuantityLimitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (
            !class_exists(CartController::class)
            || !class_exists(CheckoutController::class)
        ) {
            $this->markTestSkipped('Plugin commerce não está instalado no ambiente core-isolated.');
        }
    }

    public function testCartAddItemRejectsDropshipQuantityAboveThree(): void
    {
        $session = $this->createMock(SessionManagerInterface::class);
        $session->method('validateCsrfToken')->willReturn(true);
        $session->method('getCsrfToken')->willReturn('ok');
        $session->method('get')->willReturn('sess_test_1');

        $item = $this->createDropshipItemMock(1344);
        $resolver = $this->createMock(PurchasableItemResolverInterface::class);
        $resolver->method('resolve')->willReturn($item);

        $cartService = $this->createMock(ShoppingCartServiceInterface::class);
        $cartService->method('getOrCreateCart')->willReturn([
            'id'    => 'cart_1',
            'items' => [],
        ]);
        $cartService->expects($this->never())->method('addItem');

        $orderRepo = $this->createMock(OrderRepositoryInterface::class);
        $controller = new CartController(
            $session,
            $cartService,
            $this->createMock(CartCheckoutValidatorInterface::class),
            $resolver,
            $orderRepo,
            $this->createMock(PaymentGatewayRegistryInterface::class),
            new PaymentApprovalCoordinator($orderRepo, $this->createMock(EventDispatcherInterface::class))
        );

        $request = new Request(
            request: [
                'csrf_token' => 'ok',
                'item_type'  => 'dropship_product',
                'item_id'    => 1344,
                'quantity'   => 4,
            ]
        );

        $response = $controller->addItem($request);
        $this->assertSame(422, $response->getStatusCode());
        $payload = json_decode($response->getContent(), true);
        $this->assertFalse($payload['success']);
        $this->assertSame('max_quantity_exceeded', $payload['code']);
    }

    public function testCartAddItemRejectsCumulativeDropshipQuantityAboveThree(): void
    {
        $session = $this->createMock(SessionManagerInterface::class);
        $session->method('validateCsrfToken')->willReturn(true);
        $session->method('getCsrfToken')->willReturn('ok');
        $session->method('get')->willReturn('sess_test_2');

        $item = $this->createDropshipItemMock(1344);
        $resolver = $this->createMock(PurchasableItemResolverInterface::class);
        $resolver->method('resolve')->willReturn($item);

        $cartService = $this->createMock(ShoppingCartServiceInterface::class);
        $cartService->method('getOrCreateCart')->willReturn([
            'id'    => 'cart_2',
            'items' => [
                [
                    'item_type' => 'dropship_product',
                    'item_id'   => 1344,
                    'sku'       => 'SKU-1',
                    'quantity'  => 2,
                ],
            ],
        ]);
        $cartService->expects($this->never())->method('addItem');

        $orderRepo = $this->createMock(OrderRepositoryInterface::class);
        $controller = new CartController(
            $session,
            $cartService,
            $this->createMock(CartCheckoutValidatorInterface::class),
            $resolver,
            $orderRepo,
            $this->createMock(PaymentGatewayRegistryInterface::class),
            new PaymentApprovalCoordinator($orderRepo, $this->createMock(EventDispatcherInterface::class))
        );

        $request = new Request(
            request: [
                'csrf_token' => 'ok',
                'item_type'  => 'dropship_product',
                'item_id'    => 1344,
                'sku'        => 'SKU-1',
                'quantity'   => 2,
            ]
        );

        $response = $controller->addItem($request);
        $this->assertSame(422, $response->getStatusCode());
    }

    public function testCartUpdateItemRejectsDropshipQuantityAboveThree(): void
    {
        $session = $this->createMock(SessionManagerInterface::class);
        $session->method('validateCsrfToken')->willReturn(true);
        $session->method('getCsrfToken')->willReturn('ok');

        $cartService = $this->createMock(ShoppingCartServiceInterface::class);
        $cartService->expects($this->never())->method('updateQuantity');

        $orderRepo = $this->createMock(OrderRepositoryInterface::class);
        $controller = new CartController(
            $session,
            $cartService,
            $this->createMock(CartCheckoutValidatorInterface::class),
            $this->createMock(PurchasableItemResolverInterface::class),
            $orderRepo,
            $this->createMock(PaymentGatewayRegistryInterface::class),
            new PaymentApprovalCoordinator($orderRepo, $this->createMock(EventDispatcherInterface::class))
        );

        $request = new Request(
            request: [
                'csrf_token' => 'ok',
                'item_type'  => 'dropship_product',
                'item_id'    => 1344,
                'quantity'   => 4,
            ]
        );

        $response = $controller->updateItem($request);
        $this->assertSame(422, $response->getStatusCode());
    }

    public function testCheckoutProcessRejectsDropshipQuantityAboveThree(): void
    {
        $session = $this->createMock(SessionManagerInterface::class);
        $session->method('validateCsrfToken')->willReturn(true);
        $session->method('getCsrfToken')->willReturn('ok');
        $session->method('get')->willReturnCallback(static function (string $key, mixed $default = null): mixed {
            return match ($key) {
                'customer_id' => 42,
                default       => $default,
            };
        });

        $item = $this->createDropshipItemMock(1344);
        $resolver = $this->createMock(PurchasableItemResolverInterface::class);
        $resolver->method('resolve')->willReturn($item);

        $controller = new CheckoutController(
            $session,
            $this->createMock(OrderRepositoryInterface::class),
            $this->createMock(PaymentGatewayRegistryInterface::class),
            null,
            null,
            $resolver
        );

        $request = new Request(
            request: [
                'csrf_token' => 'ok',
                'course_id'  => 1344,
                'item_type'  => 'dropship_product',
                'gateway'    => 'mercadopago',
                'quantity'   => 4,
            ]
        );

        $response = $controller->process($request);
        $this->assertSame(422, $response->getStatusCode());
        $payload = json_decode($response->getContent(), true);
        $this->assertFalse($payload['success']);
        $this->assertStringContainsString('3 unidades', (string)($payload['message'] ?? ''));
    }

    public function testDomainDropProductViewCapsNonOwnInventoryAtThreeUnits(): void
    {
        $viewPath = dirname(__DIR__, 2) . '/src/Plugins/domain_drop/views/front/product.php';
        if (!is_file($viewPath)) {
            $this->markTestSkipped('Plugin domain_drop não está instalado no ambiente core-isolated.');
        }

        $source = (string)file_get_contents($viewPath);
        $this->assertStringContainsString('$maxPurchaseLimit = $isOwnInventoryProduct ? 50 : 3;', $source);
        $this->assertStringContainsString("input.getAttribute('max') || '3'", $source);
    }

    private function createDropshipItemMock(int $id): PurchasableItemInterface
    {
        $item = $this->createMock(PurchasableItemInterface::class);
        $item->method('getId')->willReturn($id);
        $item->method('getItemType')->willReturn('dropship_product');
        $item->method('getTitle')->willReturn('Microfone USB');
        $item->method('getPrice')->willReturn(47.61);
        $item->method('getDescription')->willReturn('Microfone');
        $item->method('getThumbnailUrl')->willReturn('https://example.com/img.jpg');
        $item->method('isAvailable')->willReturn(true);
        return $item;
    }
}
