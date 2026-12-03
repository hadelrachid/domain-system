<?php

declare(strict_types=1);

namespace DomainSystem\Tests\Unit;

use DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface;
use DomainSystem\Plugins\domain_drop\Contracts\DropshipOrderRepositoryInterface;
use DomainSystem\Plugins\domain_drop\Services\AliExpressOrderDispatchService;
use PHPUnit\Framework\TestCase;

/**
 * Testes unitários do despacho controlado de pedidos via API AliExpress (`aliexpress.ds.order.create` + Auto Pay).
 */
final class AliExpressOrderDispatchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (!class_exists(AliExpressOrderDispatchService::class)) {
            $this->markTestSkipped('Plugin domain_drop não está presente neste ambiente isolado.');
        }
    }

    public function testDispatchesPaidOrderWithAutoPayAndSavesAliExpressOrderId(): void
    {
        $orderRepo = $this->createMock(DropshipOrderRepositoryInterface::class);
        $orderRepo->method('findByOrderRef')->with('ORD_AE_001')->willReturn([
            'order_ref'             => 'ORD_AE_001',
            'status'                => 'paid',
            'aliexpress_order_id'   => '',
            'aliexpress_product_id' => '1005009876543210',
            'selected_sku'          => '14:193#Black',
            'quantity'              => 2,
            'customer_name'         => 'Maria Souza',
            'customer_document'     => '123.456.789-01',
            'shipping_address'      => [
                'street'       => 'Av Paulista',
                'number'       => '1000',
                'neighborhood' => 'Bela Vista',
                'city'         => 'São Paulo',
                'state'        => 'SP',
                'zip'          => '01310-100',
                'phone'        => '11988887777',
            ],
        ]);

        $orderRepo->expects($this->once())
            ->method('updateFulfillment')
            ->with('ORD_AE_001', 'paid', '8189000111222333', null);

        $capturedMethod = null;
        $capturedParams = null;

        $apiClient = $this->createMock(AliExpressApiClientInterface::class);
        $apiClient->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (string $method, array $params) use (&$capturedMethod, &$capturedParams): array {
                $capturedMethod = $method;
                $capturedParams = $params;
                return [
                    'aliexpress_ds_order_create_response' => [
                        'result' => [
                            'is_success' => true,
                            'order_list' => ['number' => ['8189000111222333']],
                        ],
                    ],
                ];
            });

        $service = new AliExpressOrderDispatchService($apiClient, $orderRepo);
        $res = $service->dispatchOrder('ORD_AE_001', true, 'BRL');

        $this->assertTrue($res['success']);
        $this->assertSame('8189000111222333', $res['aliexpress_order_id']);
        $this->assertSame('aliexpress.ds.order.create', $capturedMethod);

        $dto = json_decode((string)$capturedParams['param_place_order_request4_open_api_d_t_o'], true);
        $ext = json_decode((string)$capturedParams['ds_extend_request'], true);

        $this->assertSame('Sao Paulo', $dto['logistics_address']['province']);
        $this->assertSame('12345678901', $dto['logistics_address']['cpf']);
        $this->assertSame('01310100', $dto['logistics_address']['zip']);
        $this->assertSame(1005009876543210, $dto['product_items'][0]['product_id']);
        $this->assertSame(2, $dto['product_items'][0]['product_count']);
        $this->assertSame('14:193#Black', $dto['product_items'][0]['sku_attr']);
        $this->assertSame('true', $ext['payment']['try_to_pay']);
        $this->assertSame('BRL', $ext['payment']['pay_currency']);
    }

    public function testBlocksDuplicateDispatchWhenAliExpressOrderIdAlreadyExists(): void
    {
        $orderRepo = $this->createMock(DropshipOrderRepositoryInterface::class);
        $orderRepo->method('findByOrderRef')->willReturn([
            'order_ref'           => 'ORD_AE_DUP',
            'status'              => 'paid',
            'aliexpress_order_id' => '8189000999888777',
        ]);

        $apiClient = $this->createMock(AliExpressApiClientInterface::class);
        $apiClient->expects($this->never())->method('execute');

        $service = new AliExpressOrderDispatchService($apiClient, $orderRepo);
        $res = $service->dispatchOrder('ORD_AE_DUP', true);

        $this->assertFalse($res['success']);
        $this->assertStringContainsString('duplicado', strtolower($res['message']));
    }

    public function testBlocksDispatchForNonPaidOrderOrMissingCpf(): void
    {
        $apiClient = $this->createMock(AliExpressApiClientInterface::class);
        $apiClient->expects($this->never())->method('execute');

        // 1. Pedido pendente
        $repoPending = $this->createMock(DropshipOrderRepositoryInterface::class);
        $repoPending->method('findByOrderRef')->willReturn([
            'order_ref'             => 'ORD_PEND',
            'status'                => 'pending',
            'aliexpress_product_id' => '100500111',
        ]);
        $resPending = (new AliExpressOrderDispatchService($apiClient, $repoPending))->dispatchOrder('ORD_PEND');
        $this->assertFalse($resPending['success']);

        // 2. Pedido pago sem CPF
        $repoNoCpf = $this->createMock(DropshipOrderRepositoryInterface::class);
        $repoNoCpf->method('findByOrderRef')->willReturn([
            'order_ref'             => 'ORD_NOCPF',
            'status'                => 'paid',
            'aliexpress_product_id' => '100500111',
            'customer_document'     => '',
            'shipping_address'      => [
                'street' => 'Rua A',
                'city'   => 'Curitiba',
                'state'  => 'PR',
                'zip'    => '80000000',
            ],
        ]);
        $resNoCpf = (new AliExpressOrderDispatchService($apiClient, $repoNoCpf))->dispatchOrder('ORD_NOCPF');
        $this->assertFalse($resNoCpf['success']);
        $this->assertStringContainsString('CPF', $resNoCpf['message']);
    }

    public function testReturnsClearErrorWhenAliExpressRejectsOrder(): void
    {
        $orderRepo = $this->createMock(DropshipOrderRepositoryInterface::class);
        $orderRepo->method('findByOrderRef')->willReturn([
            'order_ref'             => 'ORD_ERR',
            'status'                => 'paid',
            'aliexpress_product_id' => '100500111',
            'customer_name'         => 'João',
            'customer_document'     => '12345678901',
            'shipping_address'      => [
                'street' => 'Rua B',
                'city'   => 'Rio de Janeiro',
                'state'  => 'RJ',
                'zip'    => '20040002',
            ],
        ]);
        $orderRepo->expects($this->never())->method('updateFulfillment');

        $apiClient = $this->createMock(AliExpressApiClientInterface::class);
        $apiClient->method('execute')->willReturn([
            'aliexpress_ds_order_create_response' => [
                'result' => [
                    'is_success' => false,
                    'error_code' => 'INVENTORY_HOLD_ERROR',
                    'error_msg'  => 'SKU out of stock',
                ],
            ],
        ]);

        $res = (new AliExpressOrderDispatchService($apiClient, $orderRepo))->dispatchOrder('ORD_ERR');
        $this->assertFalse($res['success']);
        $this->assertSame('INVENTORY_HOLD_ERROR', $res['error_code']);
        $this->assertStringContainsString('SKU out of stock', $res['message']);
    }
}
