<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\commerce\Contracts\OrderRepositoryInterface;
use DomainSystem\Plugins\commerce\Mcp\CommerceGetOrderStatusTool;
use DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface;
use DomainSystem\Plugins\domain_drop\Contracts\DropshipOrderRepositoryInterface;
use DomainSystem\Plugins\domain_drop\Contracts\TrackingContainerInterface;
use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use DomainSystem\Plugins\domain_drop\Mcp\CatalogGetProductTool;
use DomainSystem\Plugins\domain_drop\Mcp\CatalogProductResource;
use DomainSystem\Plugins\domain_drop\Mcp\DomainDropGetDispatchStatusTool;
use DomainSystem\Plugins\domain_drop\Mcp\DomainDropGetTrackingTool;
use DomainSystem\Plugins\domain_drop\Services\SupplierDispatchQueueService;
use DomainSystem\Plugins\domain_mcp\DTO\McpAuthContext;
use DomainSystem\Plugins\domain_mcp\Services\McpJsonRpcDispatcher;
use DomainSystem\Plugins\domain_mcp\Services\McpRegistry;
use DomainSystem\Plugins\domain_mcp\Services\McpTokenStore;
use PHPUnit\Framework\TestCase;

final class DomainMcpOperationalReadOnlyTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        if (
            !class_exists(McpTokenStore::class)
            || !class_exists(CommerceGetOrderStatusTool::class)
            || !class_exists(DomainDropGetTrackingTool::class)
            || !class_exists(DomainDropGetDispatchStatusTool::class)
        ) {
            $this->markTestSkipped('Plugins domain_mcp, commerce e domain_drop indisponíveis no modo Core Isolado.');
        }

        $this->tempDir = sys_get_temp_dir() . '/ds_mcp_op_ro_' . bin2hex(random_bytes(4));
        @mkdir($this->tempDir, 0750, true);
    }

    protected function tearDown(): void
    {
        if ($this->tempDir !== '' && is_dir($this->tempDir)) {
            $files = glob($this->tempDir . '/*');
            if (is_array($files)) {
                foreach ($files as $f) {
                    if (is_file($f)) {
                        @unlink($f);
                    }
                }
            }
            @rmdir($this->tempDir);
        }
    }

    public function testTokenStoreSupportsOperationalReadOnlyScopes(): void
    {
        $store = new McpTokenStore($this->tempDir . '/tokens.json');
        $scopes = $store->getAvailableScopes();

        $this->assertArrayHasKey('orders:read', $scopes);
        $this->assertArrayHasKey('fulfillment:read', $scopes);

        $created = $store->createToken('Agente Operacional', ['orders:read', 'fulfillment:read']);
        $ctx = $store->verifyToken((string)$created['token'], '127.0.0.1');

        $this->assertNotNull($ctx);
        $this->assertTrue($ctx->hasScope('orders:read'));
        $this->assertTrue($ctx->hasScope('fulfillment:read'));
        $this->assertFalse($ctx->hasScope('blog:draft'));
    }

    public function testCatalogToolsHideDraftProductsAndExposePublishedOnes(): void
    {
        $draft = new DropshipProductDto(
            aliexpressId: 'AE_DRAFT',
            title: 'Produto Rascunho Interno',
            slug: 'produto-rascunho',
            costPriceUsd: 5.0,
            salePriceBrl: 99.90,
            mainImageUrl: 'https://cdn.example.com/draft.jpg',
            category: 'Geral',
            description: 'Não publicar ainda',
            status: 'draft',
            id: 10
        );
        $published = new DropshipProductDto(
            aliexpressId: 'AE_PUB',
            title: 'Produto Publicado Oficial',
            slug: 'produto-publicado',
            costPriceUsd: 8.0,
            salePriceBrl: 149.90,
            mainImageUrl: 'https://cdn.example.com/pub.jpg',
            category: 'Moda',
            description: 'Disponível na loja',
            status: 'published',
            id: 11
        );

        $catalogRepo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $catalogRepo->method('findBySlug')->willReturnMap([
            ['produto-rascunho', $draft],
            ['produto-publicado', $published],
        ]);
        $catalogRepo->method('findById')->willReturnMap([
            [10, $draft],
            [11, $published],
        ]);

        $ctx = new McpAuthContext('tok_1', 'Test', ['catalog:read'], '127.0.0.1');
        $tool = new CatalogGetProductTool($catalogRepo);
        $resource = new CatalogProductResource($catalogRepo);

        // Draft bloqueado tanto na tool quanto no resource
        $draftToolRes = $tool->execute(['slug' => 'produto-rascunho'], $ctx);
        $this->assertTrue((bool)($draftToolRes['isError'] ?? false));

        $draftByIdRes = $tool->execute(['id' => 10], $ctx);
        $this->assertTrue((bool)($draftByIdRes['isError'] ?? false));

        $draftResourceJson = json_decode($resource->read('domainsystem://catalog/product/produto-rascunho', $ctx), true);
        $this->assertIsArray($draftResourceJson);
        $this->assertFalse((bool)($draftResourceJson['found'] ?? true));

        // Publicado permitido (sem custos internos)
        $pubToolRes = $tool->execute(['slug' => 'produto-publicado'], $ctx);
        $this->assertTrue((bool)($pubToolRes['found'] ?? false));
        $this->assertArrayNotHasKey('cost_brl', $pubToolRes['product']);
        $this->assertArrayNotHasKey('cost_usd', $pubToolRes['product']);

        $pubResourceJson = json_decode($resource->read('domainsystem://catalog/product/produto-publicado', $ctx), true);
        $this->assertTrue((bool)($pubResourceJson['found'] ?? false));
    }

    public function testCommerceGetOrderStatusReturnsOperationalDataWithoutPii(): void
    {
        $orderRepo = $this->createMock(OrderRepositoryInterface::class);
        $orderRepo->method('findByOrderRef')->with('ORD_2026_SAFE01')->willReturn([
            'id'                   => 42,
            'order_ref'            => 'ORD_2026_SAFE01',
            'status'               => 'paid',
            'fulfillment_status'   => 'done',
            'fulfillment_attempts' => 1,
            'fulfillment_error'    => '',
            'gateway'              => 'mercadopago',
            'payment_method'       => 'pix',
            'currency'             => 'BRL',
            'amount'               => 129.90,
            'item_type'            => 'dropship_product',
            'customer_name'        => 'Maria Secreta',
            'customer_email'       => 'maria@sigilo.com',
            'customer_document'    => '123.456.789-00',
            'shipping_address'     => '{"street":"Rua Privada, 99"}',
            'metadata_json'        => '{"pix_token":"SECRET_TOKEN_XYZ"}',
            'created_at'           => '2026-12-16 10:00:00',
            'paid_at'              => '2026-12-16 10:02:00',
            'updated_at'           => '2026-12-16 10:05:00',
        ]);
        $orderRepo->method('findOrderItems')->with(42)->willReturn([
            [
                'line_no'    => 1,
                'item_type'  => 'dropship_product',
                'item_id'    => 77,
                'title'      => 'Calça Montaria Feminina',
                'sku'        => 'SKU-M-PRETO',
                'quantity'   => 2,
                'unit_price' => 64.95,
                'subtotal'   => 129.90,
            ],
        ]);

        $tool = new CommerceGetOrderStatusTool($orderRepo);
        $ctx = new McpAuthContext('tok_ord', 'Ops', ['orders:read'], '127.0.0.1');
        $res = $tool->execute(['order_ref' => 'ORD_2026_SAFE01'], $ctx);

        $this->assertTrue((bool)($res['found'] ?? false));
        $this->assertSame('paid', $res['order']['status']);
        $this->assertSame('done', $res['order']['fulfillment_status']);
        $this->assertSame(1, $res['order']['items_count']);

        $serialized = (string)json_encode($res);
        $this->assertStringNotContainsString('maria@sigilo.com', $serialized);
        $this->assertStringNotContainsString('123.456.789-00', $serialized);
        $this->assertStringNotContainsString('Rua Privada', $serialized);
        $this->assertStringNotContainsString('SECRET_TOKEN_XYZ', $serialized);
    }

    public function testDomainDropTrackingAndDispatchStatusToolsEnforcePrivacyAndOutboxVisibility(): void
    {
        $trackingContainer = $this->createMock(TrackingContainerInterface::class);
        $trackingContainer->method('getTrackingListForOrder')->with('ORD_2026_DROP99')->willReturn([
            [
                'order_ref'      => 'ORD_2026_DROP99-L1',
                'product_title'  => 'Jaqueta Couro Fake',
                'tracking_code'  => 'BR9988776655CN',
                'carrier'        => 'J&T Express',
                'provider'       => 'aliexpress_cainiao',
                'status'         => 'in_transit',
                'customer_email' => 'cliente@privado.com',
                'events'         => [
                    ['date' => '2026-12-16', 'status' => 'in_transit', 'description' => 'Objeto em trânsito', 'location' => 'Curitiba/PR'],
                ],
            ],
        ]);

        $orderRepo = $this->createMock(DropshipOrderRepositoryInterface::class);
        $orderRepo->method('findByParentOrderRef')->with('ORD_2026_DROP99')->willReturn([
            [
                'order_ref'              => 'ORD_2026_DROP99-L1',
                'product_title'          => 'Jaqueta Couro Fake',
                'selected_sku'           => 'SKU-G-PRETO',
                'quantity'               => 1,
                'status'                 => 'dispatch_unknown',
                'aliexpress_order_id'    => '',
                'tracking_code'          => 'BR9988776655CN',
                'seller_origin'          => 'BR',
                'expected_delivery_days' => 7,
                'customer_document'      => '999.888.777-66',
                'customer_email'         => 'cliente@privado.com',
                'cost_brl'               => 22.50,
            ],
        ]);

        $queue = new SupplierDispatchQueueService($this->tempDir . '/dispatch_queue.json');
        $queue->enqueue('ORD_2026_QUEUE01', true);

        $ctx = new McpAuthContext('tok_ful', 'Ops', ['fulfillment:read'], '127.0.0.1');

        // 1. Tracking tool
        $trackingTool = new DomainDropGetTrackingTool($trackingContainer, $orderRepo);
        $trackRes = $trackingTool->execute(['order_ref' => 'ORD_2026_DROP99'], $ctx);
        $this->assertTrue((bool)($trackRes['found'] ?? false));
        $this->assertSame('BR9988776655CN', $trackRes['shipments'][0]['tracking_code']);
        $this->assertStringNotContainsString('cliente@privado.com', (string)json_encode($trackRes));
        $this->assertStringNotContainsString('999.888.777-66', (string)json_encode($trackRes));

        // 2. Dispatch status tool — consulta por order_ref (detecta dispatch_unknown)
        $dispatchTool = new DomainDropGetDispatchStatusTool($orderRepo, $queue);
        $dispRes = $dispatchTool->execute(['order_ref' => 'ORD_2026_DROP99'], $ctx);
        $this->assertTrue((bool)($dispRes['found'] ?? false));
        $this->assertSame('dispatch_unknown', $dispRes['lines'][0]['dispatch_status']);
        $this->assertTrue((bool)$dispRes['lines'][0]['requires_manual_check']);
        $this->assertStringNotContainsString('999.888.777-66', (string)json_encode($dispRes));
        $this->assertStringNotContainsString('22.5', (string)json_encode($dispRes));

        // 3. Dispatch status tool — resumo global da fila Outbox
        $summaryRes = $dispatchTool->execute([], $ctx);
        $this->assertSame('queue_summary', $summaryRes['mode']);
        $this->assertSame(1, $summaryRes['pending_queue_count']);
        $this->assertSame('ORD_2026_QUEUE01', $summaryRes['pending_queue_items'][0]['order_ref']);

        // 4. Enforcement de escopo via Dispatcher (token só com catalog:read deve receber 403)
        $registry = new McpRegistry();
        $registry->registerTool($dispatchTool, 'domain_drop');
        $dispatcher = new McpJsonRpcDispatcher($registry);
        $limitedCtx = new McpAuthContext('tok_low', 'CatalogOnly', ['catalog:read'], '127.0.0.1');

        $denied = $dispatcher->dispatch([
            'jsonrpc' => '2.0',
            'id'      => 99,
            'method'  => 'tools/call',
            'params'  => [
                'name'      => 'domain_drop_get_dispatch_status',
                'arguments' => [],
            ],
        ], $limitedCtx);

        $this->assertSame(403, $denied['http_status']);
    }
}
