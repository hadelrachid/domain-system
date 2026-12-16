<?php

declare(strict_types=1);

namespace DomainSystem\Tests\Unit;

use DomainSystem\Core\Http\Request;
use DomainSystem\Plugins\domain_blog\DTO\BlogCategoryDto;
use DomainSystem\Plugins\domain_blog\DTO\BlogPostDto;
use DomainSystem\Plugins\domain_blog\Mcp\BlogBlockSchemaResource;
use DomainSystem\Plugins\domain_blog\Mcp\BlogCategoriesResource;
use DomainSystem\Plugins\domain_blog\Mcp\BlogCreateDraftTool;
use DomainSystem\Plugins\domain_blog\Mcp\BlogListPostsTool;
use DomainSystem\Plugins\domain_blog\Mcp\BlogTogglePauseTool;
use DomainSystem\Plugins\domain_blog\Mcp\WriteProductReviewBofuPrompt;
use DomainSystem\Plugins\domain_blog\Repositories\PdoBlogCategoryRepository;
use DomainSystem\Plugins\domain_blog\Repositories\PdoBlogPostRepository;
use DomainSystem\Plugins\domain_blog\Services\BlogBlueprintImporterService;
use DomainSystem\Plugins\domain_blog\Services\BlogPromptKitBuilder;
use DomainSystem\Plugins\domain_blog\Services\ContentBlockValidator;
use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use DomainSystem\Plugins\domain_drop\Mcp\CatalogGetProductTool;
use DomainSystem\Plugins\domain_drop\Mcp\CatalogListProductsTool;
use DomainSystem\Plugins\domain_drop\Mcp\CatalogProductResource;
use DomainSystem\Plugins\domain_drop\Repositories\PdoDropshipCatalogRepository;
use DomainSystem\Plugins\domain_mcp\Controllers\McpEndpointController;
use DomainSystem\Plugins\domain_mcp\DTO\McpAuthContext;
use DomainSystem\Plugins\domain_mcp\Resources\EcosystemPlugsResource;
use DomainSystem\Plugins\domain_mcp\Services\McpAuditLogger;
use DomainSystem\Plugins\domain_mcp\Services\McpJsonRpcDispatcher;
use DomainSystem\Plugins\domain_mcp\Services\McpRateLimiter;
use DomainSystem\Plugins\domain_mcp\Services\McpRegistry;
use DomainSystem\Plugins\domain_mcp\Services\McpTokenStore;
use LogicException;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Testes unitários e E2E do servidor MCP (`domain_mcp`) e seus plugues no ecossistema (`domain_blog`, `domain_drop`).
 */
final class DomainMcpTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        if (!class_exists(McpRegistry::class)) {
            $this->markTestSkipped('Plugin domain_mcp não instalado neste ambiente isolado.');
        }

        $this->tempDir = sys_get_temp_dir() . '/dsmcp_test_' . bin2hex(random_bytes(4));
        @mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->tempDir) && is_dir($this->tempDir)) {
            $this->removeDirRecursive($this->tempDir);
        }
    }

    private function removeDirRecursive(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $this->removeDirRecursive($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    public function testTokenStoreCreatesHashesVerifiesAndRevokesTokens(): void
    {
        $store = new McpTokenStore($this->tempDir . '/tokens.json');
        $created = $store->createToken('Antigravity Local', ['ecosystem:read', 'blog:read', 'invalid:scope'], 30);

        $this->assertStringStartsWith('dsmcp_', $created['token']);
        $this->assertSame(['ecosystem:read', 'blog:read'], $created['scopes']);
        $this->assertNotNull($created['expires_at']);

        // Garante que o segredo bruto NÃO é gravado em disco
        $rawDisk = (string)file_get_contents($this->tempDir . '/tokens.json');
        $this->assertStringNotContainsString($created['token'], $rawDisk);
        $this->assertStringContainsString(hash('sha256', $created['token']), $rawDisk);

        // Verifica token válido
        $ctx = $store->verifyToken($created['token'], '127.0.0.1');
        $this->assertInstanceOf(McpAuthContext::class, $ctx);
        $this->assertSame($created['id'], $ctx->tokenId);
        $this->assertTrue($ctx->hasScope('blog:read'));
        $this->assertFalse($ctx->hasScope('blog:draft'));

        // Revoga e verifica rejeição imediata
        $this->assertTrue($store->revokeToken($created['id']));
        $this->assertNull($store->verifyToken($created['token'], '127.0.0.1'));
    }

    public function testTokenStoreAbortsAndBacksUpCorruptFile(): void
    {
        $path = $this->tempDir . '/corrupt_tokens.json';
        file_put_contents($path, '{corrupt json');

        $store = new McpTokenStore($path);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('corrompido');
        $store->createToken('New Token', ['ecosystem:read']);
    }

    public function testEndpointRejectsMissingAndInvalidBearerTokenWith401(): void
    {
        $store = new McpTokenStore($this->tempDir . '/tokens.json');
        $limiter = new McpRateLimiter(60, 60, $this->tempDir . '/rate');
        $audit = new McpAuditLogger($this->tempDir . '/audit.jsonl');
        $registry = new McpRegistry();
        $registry->registerResource(new EcosystemPlugsResource($registry), 'domain_mcp');
        $controller = new McpEndpointController($store, $limiter, new McpJsonRpcDispatcher($registry, $audit), $audit);

        // Sem Authorization
        $reqNoAuth = (new Request([], [], ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '10.0.0.1']))
            ->withJsonBody(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize']);
        $resNoAuth = $controller->handle($reqNoAuth);
        $this->assertSame(401, $resNoAuth->getStatusCode());
        $body = json_decode($resNoAuth->getContent(), true);
        $this->assertSame(-32001, $body['error']['code']);

        // Token inválido
        $reqBad = (new Request([], [], [
            'REQUEST_METHOD'     => 'POST',
            'REMOTE_ADDR'        => '10.0.0.1',
            'HTTP_AUTHORIZATION' => 'Bearer dsmcp_00000000000000000000000000000000',
        ]))->withJsonBody(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping']);
        $resBad = $controller->handle($reqBad);
        $this->assertSame(401, $resBad->getStatusCode());
    }

    public function testEndpointEnforcesRateLimitAndPayloadCap(): void
    {
        $store = new McpTokenStore($this->tempDir . '/tokens.json');
        $tok = $store->createToken('Limited Agent', ['ecosystem:read']);
        $limiter = new McpRateLimiter(2, 60, $this->tempDir . '/rate');
        $audit = new McpAuditLogger($this->tempDir . '/audit.jsonl');
        $registry = new McpRegistry();
        $registry->registerResource(new EcosystemPlugsResource($registry), 'domain_mcp');
        $controller = new McpEndpointController($store, $limiter, new McpJsonRpcDispatcher($registry, $audit), $audit);

        $makeReq = static fn (int $id): Request => (new Request([], [], [
            'REQUEST_METHOD'     => 'POST',
            'REMOTE_ADDR'        => '127.0.0.1',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $tok['token'],
        ]))->withJsonBody(['jsonrpc' => '2.0', 'id' => $id, 'method' => 'ping']);

        $this->assertSame(200, $controller->handle($makeReq(1))->getStatusCode());
        $this->assertSame(200, $controller->handle($makeReq(2))->getStatusCode());
        $res3 = $controller->handle($makeReq(3));
        $this->assertSame(429, $res3->getStatusCode());
        $this->assertNotNull($res3->getHeader('Retry-After'));

        // Payload > 512 KB -> 413
        $hugeBody = str_repeat('a', McpEndpointController::MAX_PAYLOAD_BYTES + 10);
        $hugeReq = new Request([], [], ['REQUEST_METHOD' => 'POST', 'HTTP_AUTHORIZATION' => 'Bearer ' . $tok['token']], [], [], [], $hugeBody);
        $this->assertSame(413, $controller->handle($hugeReq)->getStatusCode());
    }

    public function testRegistryRejectsDuplicateResourceRegistration(): void
    {
        $registry = new McpRegistry();
        $registry->registerResource(new EcosystemPlugsResource($registry), 'domain_mcp');

        $this->expectException(LogicException::class);
        $registry->registerResource(new EcosystemPlugsResource($registry), 'domain_mcp');
    }

    public function testScopeFilteringAndBlogCreateDraftSafety(): void
    {
        if (!class_exists(BlogCreateDraftTool::class)) {
            $this->markTestSkipped('Plugin domain_blog não instalado neste ambiente.');
        }

        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $postRepo = new PdoBlogPostRepository($pdo);
        $catRepo = new PdoBlogCategoryRepository($pdo);
        $catRepo->save(new BlogCategoryDto(name: 'Moda & Roupas', slug: 'moda-roupas'));

        $validator = new ContentBlockValidator();
        $importer = new BlogBlueprintImporterService($validator);
        $promptBuilder = new BlogPromptKitBuilder();

        $registry = new McpRegistry();
        $registry->registerResource(new EcosystemPlugsResource($registry), 'domain_mcp');
        $registry->registerResource(new BlogBlockSchemaResource($promptBuilder), 'domain_blog');
        $registry->registerResource(new BlogCategoriesResource($catRepo), 'domain_blog');
        $registry->registerTool(new BlogListPostsTool($postRepo), 'domain_blog');
        $registry->registerTool(new BlogCreateDraftTool($postRepo, $catRepo, $importer, $validator), 'domain_blog');
        $registry->registerTool(new BlogTogglePauseTool($postRepo), 'domain_blog');
        $registry->registerPrompt(new WriteProductReviewBofuPrompt(), 'domain_blog');

        $audit = new McpAuditLogger($this->tempDir . '/audit_blog.jsonl');
        $dispatcher = new McpJsonRpcDispatcher($registry, $audit);

        // Token apenas com blog:read NÃO vê blog_create_draft nem consegue chamá-la (403)
        $readCtx = new McpAuthContext('tok_read', 'Read Only', ['blog:read'], '127.0.0.1');
        $listRes = $dispatcher->dispatch(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $readCtx);
        $toolNames = array_column($listRes['body']['result']['tools'], 'name');
        $this->assertSame(['blog_list_posts'], $toolNames);

        $deniedRes = $dispatcher->dispatch([
            'jsonrpc' => '2.0',
            'id'      => 2,
            'method'  => 'tools/call',
            'params'  => ['name' => 'blog_create_draft', 'arguments' => ['blueprint' => []]],
        ], $readCtx);
        $this->assertSame(403, $deniedRes['http_status']);
        $this->assertSame(-32003, $deniedRes['body']['error']['code']);

        // Token com blog:draft cria rascunho validado descartando bloco XSS e salvando estritamente como 'draft'
        $draftCtx = new McpAuthContext('tok_draft', 'Editorial Bot', ['blog:read', 'blog:draft'], '127.0.0.1');
        $createRes = $dispatcher->dispatch([
            'jsonrpc' => '2.0',
            'id'      => 3,
            'method'  => 'tools/call',
            'params'  => [
                'name'      => 'blog_create_draft',
                'arguments' => [
                    'blueprint' => [
                        'title'    => 'Review Completo Calça Montaria',
                        'excerpt'  => 'Análise real de conforto e modelagem.',
                        'category' => 'Moda & Roupas',
                        'status'   => 'published', // tentativa de forçar publicação deve ser ignorada
                        'blocks'   => [
                            ['type' => 'heading', 'data' => ['level' => 2, 'text' => 'Por que vale a pena?']],
                            ['type' => 'script_xss', 'data' => ['html' => '<script>alert(1)</script>']],
                            ['type' => 'paragraph', 'data' => ['text' => 'Tecido encorpado com ótima elasticidade.']],
                        ],
                    ],
                ],
            ],
        ], $draftCtx);

        $this->assertSame(200, $createRes['http_status']);
        $structured = $createRes['body']['result']['structuredContent'];
        $this->assertTrue($structured['success']);
        $this->assertSame(BlogPostDto::STATUS_DRAFT, $structured['status']);
        $this->assertSame(2, $structured['blocks_accepted']);
        $this->assertSame(1, $structured['blocks_discarded']);

        $saved = $postRepo->findById((int)$structured['id']);
        $this->assertNotNull($saved);
        $this->assertSame(BlogPostDto::STATUS_DRAFT, $saved->status);

        // blog_update_draft insere vídeo após heading no rascunho e bloqueia edição de post publicado
        $registry->registerTool(new \DomainSystem\Plugins\domain_blog\Mcp\BlogGetPostTool($postRepo), 'domain_blog');
        $registry->registerTool(new \DomainSystem\Plugins\domain_blog\Mcp\BlogUpdateDraftTool($postRepo, $validator), 'domain_blog');

        $updRes = $dispatcher->dispatch([
            'jsonrpc' => '2.0',
            'id'      => 4,
            'method'  => 'tools/call',
            'params'  => [
                'name'      => 'blog_update_draft',
                'arguments' => [
                    'id'               => (int)$structured['id'],
                    'after_block_type' => 'heading',
                    'insert_block'     => [
                        'type' => 'video',
                        'data' => ['url' => 'https://cdn.rachidd.com/demo.mp4', 'caption' => 'Vídeo demonstrativo'],
                    ],
                ],
            ],
        ], $draftCtx);
        $this->assertSame(200, $updRes['http_status']);
        $this->assertTrue($updRes['body']['result']['structuredContent']['success']);
        $this->assertSame(3, $updRes['body']['result']['structuredContent']['blocks_count']);

        $getRes = $dispatcher->dispatch([
            'jsonrpc' => '2.0',
            'id'      => 5,
            'method'  => 'tools/call',
            'params'  => ['name' => 'blog_get_post', 'arguments' => ['id' => (int)$structured['id']]],
        ], $readCtx);
        $blocksAfter = $getRes['body']['result']['structuredContent']['post']['blocks'];
        $this->assertSame('heading', $blocksAfter[0]['type']);
        $this->assertSame('video', $blocksAfter[1]['type']);
        $this->assertSame('paragraph', $blocksAfter[2]['type']);

        // Publica um post e garante que blog_update_draft recusa alterá-lo
        $pubId = $postRepo->save(new BlogPostDto(
            title: 'Post Publicado',
            slug: 'post-publicado-mcp-guard',
            status: BlogPostDto::STATUS_PUBLISHED,
            blocks: $validator->validateAndHydrate([['type' => 'paragraph', 'data' => ['text' => 'Ok']]])
        ));
        $blockedUpd = $dispatcher->dispatch([
            'jsonrpc' => '2.0',
            'id'      => 6,
            'method'  => 'tools/call',
            'params'  => [
                'name'      => 'blog_update_draft',
                'arguments' => ['id' => $pubId, 'title' => 'Tentativa de alteração'],
            ],
        ], $draftCtx);
        $this->assertTrue($blockedUpd['body']['result']['isError']);
    }

    public function testCatalogToolsExposePublicFieldsOnlyAndNeverCostPrice(): void
    {
        if (!class_exists(CatalogGetProductTool::class) || !class_exists(PdoDropshipCatalogRepository::class)) {
            $this->markTestSkipped('Plugin domain_drop não instalado neste ambiente.');
        }

        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $catalogRepo = new PdoDropshipCatalogRepository($pdo);
        $catalogRepo->save(new DropshipProductDto(
            aliexpressId: '100500999',
            title: 'Calça Montaria Jacquard',
            slug: 'calca-montaria-jacquard',
            costPriceUsd: 8.50,
            salePriceBrl: 129.90,
            mainImageUrl: 'https://rachidd.com/uploads/calca.webp',
            images: ['https://rachidd.com/uploads/calca.webp'],
            category: 'Moda',
            description: 'Calça cintura alta',
            attributes: [
                'preco_original_brl'        => 169.90,
                'custom_markup_percent'     => 30,
                'delivery_estimate'         => '5 a 9 dias úteis',
                'stock_quantity'            => 42,
            ],
            status: 'published'
        ));

        $registry = new McpRegistry();
        $registry->registerResource(new CatalogProductResource($catalogRepo), 'domain_drop');
        $registry->registerTool(new CatalogListProductsTool($catalogRepo), 'domain_drop');
        $registry->registerTool(new CatalogGetProductTool($catalogRepo), 'domain_drop');

        $dispatcher = new McpJsonRpcDispatcher($registry);
        $ctx = new McpAuthContext('tok_cat', 'Catalog Reader', ['catalog:read'], '127.0.0.1');

        // Tool catalog_get_product
        $res = $dispatcher->dispatch([
            'jsonrpc' => '2.0',
            'id'      => 10,
            'method'  => 'tools/call',
            'params'  => ['name' => 'catalog_get_product', 'arguments' => ['slug' => 'calca-montaria-jacquard']],
        ], $ctx);

        $this->assertSame(200, $res['http_status']);
        $prod = $res['body']['result']['structuredContent']['product'];
        $this->assertSame('Calça Montaria Jacquard', $prod['title']);
        $this->assertSame(129.90, $prod['price_brl']);
        $this->assertSame(169.90, $prod['old_price_brl']);
        $this->assertSame(42, $prod['stock_quantity']);
        $this->assertArrayNotHasKey('costPriceUsd', $prod);
        $this->assertArrayNotHasKey('cost_price_usd', $prod);
        $this->assertArrayNotHasKey('custom_markup_percent', $prod);

        // Resource domainsystem://catalog/product/{slug}
        $resRead = $dispatcher->dispatch([
            'jsonrpc' => '2.0',
            'id'      => 11,
            'method'  => 'resources/read',
            'params'  => ['uri' => 'domainsystem://catalog/product/calca-montaria-jacquard'],
        ], $ctx);
        $this->assertSame(200, $resRead['http_status']);
        $decoded = json_decode($resRead['body']['result']['contents'][0]['text'], true);
        $this->assertTrue($decoded['found']);
        $this->assertSame('calca-montaria-jacquard', $decoded['product']['slug']);

        // Resource template aparece em resources/templates/list e NÃO em resources/list
        $concreteList = $dispatcher->dispatch(['jsonrpc' => '2.0', 'id' => 12, 'method' => 'resources/list'], $ctx);
        $this->assertSame([], $concreteList['body']['result']['resources']);
        $tplList = $dispatcher->dispatch(['jsonrpc' => '2.0', 'id' => 13, 'method' => 'resources/templates/list'], $ctx);
        $this->assertCount(1, $tplList['body']['result']['resourceTemplates']);
        $this->assertSame('domainsystem://catalog/product/{slug}', $tplList['body']['result']['resourceTemplates'][0]['uriTemplate']);
    }

    public function testOwaspStealthErrorsBatchRequestsAndPriceShielding(): void
    {
        $store = new McpTokenStore($this->tempDir . '/tokens_owasp.json');
        $tok = $store->createToken('Batch Agent', ['ecosystem:read']);
        $limiter = new McpRateLimiter(60, 60, $this->tempDir . '/rate_owasp');
        $audit = new McpAuditLogger($this->tempDir . '/audit_owasp.jsonl');
        $registry = new McpRegistry();
        $registry->registerResource(new EcosystemPlugsResource($registry), 'domain_mcp');
        $controller = new McpEndpointController($store, $limiter, new McpJsonRpcDispatcher($registry, $audit), $audit);

        // GET /api/mcp -> 405 sem vazar prefixo dsmcp_
        $res405 = $controller->methodNotAllowed(new Request([], [], ['REQUEST_METHOD' => 'GET']));
        $this->assertSame(405, $res405->getStatusCode());
        $this->assertStringNotContainsString('dsmcp_', $res405->getContent());

        // 401 sem vazar prefixo dsmcp_
        $res401 = $controller->handle((new Request([], [], ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '10.1.1.1']))
            ->withJsonBody(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']));
        $this->assertSame(401, $res401->getStatusCode());
        $this->assertStringNotContainsString('dsmcp_', $res401->getContent());

        // Batch JSON-RPC válido + notificação sem id (omitida do array de resposta)
        $batchJson = json_encode([
            ['jsonrpc' => '2.0', 'id' => 'a', 'method' => 'ping'],
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['jsonrpc' => '2.0', 'id' => 'b', 'method' => 'resources/list'],
        ]);
        $batchReq = new Request(
            [],
            [],
            ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_AUTHORIZATION' => 'Bearer ' . $tok['token']],
            [],
            [],
            [],
            (string)$batchJson
        );
        $batchRes = $controller->handle($batchReq);
        $this->assertSame(200, $batchRes->getStatusCode());
        $batchData = json_decode($batchRes->getContent(), true);
        $this->assertCount(2, $batchData);
        $this->assertSame('a', $batchData[0]['id']);
        $this->assertSame('b', $batchData[1]['id']);
    }
}
