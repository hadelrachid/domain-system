<?php

declare(strict_types=1);

namespace DomainSystem\Tests\Unit;

use DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface;
use DomainSystem\Plugins\domain_drop\Contracts\AliExpressOrderCreatorInterface;
use DomainSystem\Plugins\domain_drop\Contracts\DropshipOrderRepositoryInterface;
use DomainSystem\Plugins\domain_drop\Repositories\PdoDropshipOrderRepository;
use DomainSystem\Plugins\domain_drop\Services\AliExpressOrderDispatchService;
use DomainSystem\SystemApps\Database\Connection;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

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
            ->method('claimForDispatch')
            ->with('ORD_AE_001')
            ->willReturn(true);

        $orderRepo->expects($this->once())
            ->method('markDispatched')
            ->with('ORD_AE_001', '8189000111222333', null)
            ->willReturn(true);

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
            'customer_phone'        => '21988887777',
            'customer_document'     => '12345678901',
            'shipping_address'      => [
                'street' => 'Rua B',
                'city'   => 'Rio de Janeiro',
                'state'  => 'RJ',
                'zip'    => '20040002',
            ],
        ]);
        $orderRepo->expects($this->once())
            ->method('claimForDispatch')
            ->with('ORD_ERR')
            ->willReturn(true);
        $orderRepo->expects($this->once())
            ->method('releaseDispatchClaim')
            ->with('ORD_ERR', 'stock_conflict')
            ->willReturn(true);
        $orderRepo->expects($this->never())->method('markDispatched');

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
        $this->assertTrue($res['stock_conflict'] ?? false);
        $this->assertSame('INVENTORY_HOLD_ERROR', $res['error_code']);
        $this->assertStringContainsString('SKU out of stock', $res['message']);
    }

    public function testConcurrentDispatchWithTwoPdoConnectionsCallsApiOnlyOnce(): void
    {
        $dbFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dd_race_' . bin2hex(random_bytes(4)) . '.sqlite';
        try {
            $pdo1 = new PDO('sqlite:' . $dbFile);
            $pdo1->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->createOrdersTable($pdo1);

            $pdo2 = new PDO('sqlite:' . $dbFile);
            $pdo2->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

            $conn1 = $this->createMock(Connection::class);
            $conn1->method('getPdo')->willReturn($pdo1);
            $conn2 = $this->createMock(Connection::class);
            $conn2->method('getPdo')->willReturn($pdo2);

            $repo1 = new PdoDropshipOrderRepository($conn1);
            $repo2 = new PdoDropshipOrderRepository($conn2);

            $repo1->create([
                'order_ref'             => 'ORD_RACE_01',
                'status'                => 'paid',
                'aliexpress_product_id' => '100500999888777',
                'customer_name'         => 'Carlos Lima',
                'customer_email'        => 'carlos@teste.com',
                'customer_phone'        => '11988887777',
                'customer_document'     => '12345678901',
                'shipping_address'      => [
                    'street' => 'Av Brasil',
                    'number' => '500',
                    'city'   => 'São Paulo',
                    'state'  => 'SP',
                    'zip'    => '01310100',
                    'phone'  => '11988887777',
                ],
            ]);

            $apiCalls = 0;
            $apiClient = $this->createMockForIntersectionOfInterfaces([
                AliExpressApiClientInterface::class,
                AliExpressOrderCreatorInterface::class,
            ]);

            $secondResult = null;
            $service2 = new AliExpressOrderDispatchService($apiClient, $repo2);

            $apiClient->method('createDropshipOrder')->willReturnCallback(
                function () use (&$apiCalls, &$secondResult, $service2): array {
                    $apiCalls++;
                    // Enquanto a 1ª requisição está em voo na API, uma 2ª aba tenta despachar o mesmo pedido!
                    $secondResult = $service2->dispatchOrder('ORD_RACE_01', true, 'BRL');
                    return [
                        'result' => [
                            'is_success' => true,
                            'order_list' => ['number' => ['81990000000001']],
                        ],
                    ];
                }
            );

            $service1 = new AliExpressOrderDispatchService($apiClient, $repo1);
            $firstResult = $service1->dispatchOrder('ORD_RACE_01', true, 'BRL');

            $this->assertTrue($firstResult['success']);
            $this->assertSame('81990000000001', $firstResult['aliexpress_order_id']);
            $this->assertIsArray($secondResult);
            $this->assertFalse($secondResult['success']);
            $this->assertSame(1, $apiCalls, 'API createDropshipOrder deve ser chamada uma única vez sob corrida.');

            $saved = $repo1->findByOrderRef('ORD_RACE_01');
            $this->assertSame('81990000000001', $saved['aliexpress_order_id']);
            $this->assertSame('paid', $saved['status']);
        } finally {
            @unlink($dbFile);
        }
    }

    public function testNetworkExceptionMarksOrderAsDispatchUnknownAndBlocksAutoRetry(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->createOrdersTable($pdo);

        $conn = $this->createMock(Connection::class);
        $conn->method('getPdo')->willReturn($pdo);
        $repo = new PdoDropshipOrderRepository($conn);

        $repo->create([
            'order_ref'             => 'ORD_NET_ERR',
            'status'                => 'paid',
            'aliexpress_product_id' => '100500111222333',
            'customer_name'         => 'Paula Dias',
            'customer_email'        => 'paula@teste.com',
            'customer_phone'        => '19988887777',
            'customer_document'     => '12345678901',
            'shipping_address'      => [
                'street' => 'Rua Central',
                'city'   => 'Campinas',
                'state'  => 'SP',
                'zip'    => '13010000',
                'phone'  => '19988887777',
            ],
        ]);

        $apiClient = $this->createMockForIntersectionOfInterfaces([
            AliExpressApiClientInterface::class,
            AliExpressOrderCreatorInterface::class,
        ]);
        $apiClient->expects($this->once())
            ->method('createDropshipOrder')
            ->willThrowException(new RuntimeException('cURL timeout after 15000ms'));

        $service = new AliExpressOrderDispatchService($apiClient, $repo);
        $first = $service->dispatchOrder('ORD_NET_ERR', true, 'BRL');

        $this->assertFalse($first['success']);
        $this->assertStringContainsString('dispatch_unknown', $first['message']);

        $row = $repo->findByOrderRef('ORD_NET_ERR');
        $this->assertSame('dispatch_unknown', $row['status']);

        // Segunda chamada automática NÃO deve bater na API novamente
        $second = $service->dispatchOrder('ORD_NET_ERR', true, 'BRL');
        $this->assertFalse($second['success']);
    }

    private function createOrdersTable(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE domain_drop_orders (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                order_ref VARCHAR(120) UNIQUE,
                product_id INTEGER DEFAULT 0,
                aliexpress_product_id VARCHAR(64) DEFAULT '',
                product_title VARCHAR(255) DEFAULT '',
                selected_sku VARCHAR(128) DEFAULT '',
                quantity INTEGER DEFAULT 1,
                unit_price_brl REAL DEFAULT 0,
                total_paid_brl REAL DEFAULT 0,
                supplier_cost_brl REAL DEFAULT 0,
                estimated_profit_brl REAL DEFAULT 0,
                shipping_type VARCHAR(64) DEFAULT 'free',
                shipping_cost_brl REAL DEFAULT 0,
                customer_name VARCHAR(255) DEFAULT '',
                customer_email VARCHAR(255) DEFAULT '',
                customer_phone VARCHAR(64) DEFAULT '',
                customer_document VARCHAR(64) DEFAULT '',
                shipping_address TEXT DEFAULT '{}',
                supplier_store VARCHAR(255) DEFAULT '',
                supplier_url TEXT DEFAULT '',
                fulfillment_dossier TEXT DEFAULT '{}',
                status VARCHAR(40) DEFAULT 'paid',
                aliexpress_order_id VARCHAR(120) DEFAULT NULL,
                tracking_code VARCHAR(120) DEFAULT NULL,
                seller_origin VARCHAR(16) DEFAULT 'UNKNOWN',
                seller_name VARCHAR(255) DEFAULT NULL,
                seller_email VARCHAR(255) DEFAULT NULL,
                expected_delivery_days INTEGER DEFAULT NULL,
                sdk_delivered_at DATETIME DEFAULT NULL,
                sdk_tracking_summary TEXT DEFAULT NULL,
                created_at DATETIME,
                updated_at DATETIME
            )
        ");
    }
}
