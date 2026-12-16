<?php

declare(strict_types=1);

namespace DomainSystem\Tests\Unit;

use DomainSystem\Plugins\domain_drop\Adapters\DropshipProductPurchasableAdapter;
use DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface;
use DomainSystem\Plugins\domain_drop\Contracts\AliExpressOrderDispatchServiceInterface;
use DomainSystem\Plugins\domain_drop\Contracts\DropshipOrderRepositoryInterface;
use DomainSystem\Plugins\domain_drop\Contracts\SupplierOrderStatus;
use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use DomainSystem\Plugins\domain_drop\DTO\OwnProductInputDto;
use DomainSystem\Plugins\domain_drop\Repositories\PdoDropshipCatalogRepository;
use DomainSystem\Plugins\domain_drop\Services\AliExpressOrderDispatchService;
use DomainSystem\Plugins\domain_drop\Services\OwnInventoryProductService;
use DomainSystem\Plugins\domain_drop\Services\ProductFulfillmentPolicy;
use DomainSystem\Plugins\domain_drop\Services\SupplierDispatchQueueService;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Testes de regressão dos P1 operacionais do DomainDrop (Etapa 1 — auditoria ChatGPT):
 * 1. Baixa de estoque próprio (OWN_*) idempotente por order_ref;
 * 2. Transição explícita para dispatch_unknown quando markDispatched() falha após sucesso remoto;
 * 3. Garantia contratual canConfirmPurchase() exigindo SKU válida em produtos com variantes;
 * 4. Fila persistente SupplierDispatchQueueService (idempotência, drenagem, alerta em dispatch_unknown).
 */
final class DomainDropOperationalP1Test extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(OwnInventoryProductService::class) || !class_exists(SupplierDispatchQueueService::class)) {
            $this->markTestSkipped('Plugin domain_drop não instalado neste ambiente isolado.');
        }
    }

    public function testOwnStockDecrementIsIdempotentPerOrderRef(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $catalogRepo = new PdoDropshipCatalogRepository($pdo);
        $service = new OwnInventoryProductService($catalogRepo, new ProductFulfillmentPolicy());

        $created = $service->createOwnProduct(new OwnProductInputDto(
            title: 'Camiseta Estoque Próprio',
            category: 'Moda',
            salePriceBrl: 89.90,
            costPriceBrl: 35.00,
            stockQuantity: 10,
            status: 'published'
        ));
        $id = (int)$created->id;

        // Primeira entrega de payment.approved: 10 -> 7
        $first = $service->decrementStockOnPayment($id, 3, null, 'ORD_IDEMP_001');
        $this->assertTrue($first->adjusted);
        $this->assertSame(10, $first->previousStock);
        $this->assertSame(7, $first->newStock);

        // Reentrega duplicada do mesmo order_ref: mantém 7 (não decrementa duas vezes)
        $replay = $service->decrementStockOnPayment($id, 3, null, 'ORD_IDEMP_001');
        $this->assertTrue($replay->adjusted);
        $this->assertSame(7, $replay->previousStock);
        $this->assertSame(7, $replay->newStock);
        $this->assertStringContainsString('idempotente', $replay->message);

        // Novo pedido distinto: 7 -> 5
        $second = $service->decrementStockOnPayment($id, 2, null, 'ORD_IDEMP_002');
        $this->assertTrue($second->adjusted);
        $this->assertSame(5, $second->newStock);
    }

    public function testPurchasableAdapterCanConfirmPurchaseEnforcesValidSkuWhenVariantsExist(): void
    {
        $product = new DropshipProductDto(
            aliexpressId: '100500111',
            title: 'Tênis Runner',
            slug: 'tenis-runner',
            costPriceUsd: 15.0,
            salePriceBrl: 199.90,
            mainImageUrl: 'https://example.com/tenis.jpg',
            attributes: [
                'variants' => [
                    ['sku_id' => 'SKU-40', 'sku' => 'SKU-40', 'options' => ['Tamanho' => '40'], 'price_brl' => 199.90, 'stock' => 5],
                    ['sku_id' => 'SKU-41', 'sku' => 'SKU-41', 'options' => ['Tamanho' => '41'], 'price_brl' => 199.90, 'stock' => 0],
                ],
            ],
            status: 'published',
            id: 77
        );

        $noSku = new DropshipProductPurchasableAdapter($product, null);
        $this->assertTrue($noSku->requiresVariantSelection());
        $this->assertFalse($noSku->canConfirmPurchase());

        $badSku = new DropshipProductPurchasableAdapter($product, 'SKU-INEXISTENTE');
        $this->assertFalse($badSku->canConfirmPurchase());

        $oosSku = new DropshipProductPurchasableAdapter($product, 'SKU-41');
        $this->assertFalse($oosSku->canConfirmPurchase());

        $validSku = new DropshipProductPurchasableAdapter($product, 'SKU-40');
        $this->assertTrue($validSku->canConfirmPurchase());
    }

    public function testDispatchOrderTransitionsToDispatchUnknownWhenMarkDispatchedFails(): void
    {
        $orderRepo = $this->createMock(DropshipOrderRepositoryInterface::class);
        $apiClient = $this->createMock(AliExpressApiClientInterface::class);

        $orderRepo->method('findByOrderRef')->willReturn([
            'order_ref'             => 'ORD_MARK_FAIL_P1',
            'status'                => 'paid',
            'aliexpress_product_id' => '100500888',
            'quantity'              => 1,
            'customer_name'         => 'Maria Silva',
            'customer_email'        => 'maria@example.com',
            'customer_document'     => '12345678909',
            'shipping_address'      => json_encode([
                'street'   => 'Rua Teste, 10',
                'city'     => 'São Paulo',
                'state'    => 'SP',
                'zip'      => '01001-000',
                'country'  => 'BR',
                'phone'    => '11999990000',
            ]),
        ]);
        $orderRepo->method('claimForDispatch')->with('ORD_MARK_FAIL_P1')->willReturn(true);
        $orderRepo->method('markDispatched')->willReturn(false);

        // Expectativa crítica: deve transitar explicitamente de 'dispatching' para 'dispatch_unknown'
        $orderRepo->expects($this->once())
            ->method('releaseDispatchClaim')
            ->with('ORD_MARK_FAIL_P1', 'dispatch_unknown')
            ->willReturn(true);

        $apiClient->method('execute')->willReturn([
            'aliexpress_ds_order_create_response' => [
                'result' => [
                    'is_success' => true,
                    'order_list' => ['number' => ['819900777']],
                ],
            ],
        ]);

        $svc = new AliExpressOrderDispatchService($apiClient, $orderRepo);
        $res = $svc->dispatchOrder('ORD_MARK_FAIL_P1', false);

        $this->assertFalse($res['success']);
        $this->assertSame('819900777', $res['aliexpress_order_id']);
        $this->assertSame(SupplierOrderStatus::DISPATCH_UNKNOWN->value, $res['supplier_status']);
        $this->assertTrue($res['requires_manual_reconciliation']);
    }

    public function testSupplierDispatchQueueIsIdempotentAndNeverRetriesDispatchUnknown(): void
    {
        $queueFile = sys_get_temp_dir() . '/ds_dispatch_q_' . bin2hex(random_bytes(4)) . '.json';
        $queue = new SupplierDispatchQueueService($queueFile);

        // Enfileiramento idempotente
        $this->assertTrue($queue->enqueue('ORD_Q_1', true));
        $this->assertTrue($queue->enqueue('ORD_Q_1', true));
        $this->assertTrue($queue->enqueue('ORD_Q_2', true));
        $this->assertCount(2, $queue->listPending());

        $dispatcher = $this->createMock(AliExpressOrderDispatchServiceInterface::class);
        $dispatcher->method('dispatchOrder')->willReturnMap([
            ['ORD_Q_1', true, ['success' => true, 'supplier_status' => 'dispatched']],
            ['ORD_Q_2', true, ['success' => false, 'supplier_status' => 'dispatch_unknown', 'message' => 'Timeout']],
        ]);

        $alerts = [];
        $stats = $queue->processPending($dispatcher, 5, static function (string $ref, array $res) use (&$alerts): void {
            $alerts[] = $ref . ':' . ($res['supplier_status'] ?? '');
        });

        $this->assertSame(2, $stats['processed']);
        $this->assertSame(1, $stats['dispatched']);
        $this->assertSame(1, $stats['failed']);
        $this->assertSame(0, $stats['remaining']); // dispatch_unknown NÃO é reenfileirado
        $this->assertSame(['ORD_Q_2:dispatch_unknown'], $alerts);

        @unlink($queueFile);
        @unlink($queueFile . '.lock');
    }
}
