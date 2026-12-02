<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Core\Contracts\SessionManagerInterface;
use DomainSystem\Core\Http\Request;
use DomainSystem\Core\Http\Response;
use DomainSystem\Plugins\seo\Controllers\SeoRedirectAdminController;
use DomainSystem\Plugins\seo\Middlewares\RedirectMiddleware;
use DomainSystem\Plugins\seo\Repositories\PdoRedirectRepository;
use DomainSystem\Plugins\seo\Services\RedirectResolver;
use PDO;
use PHPUnit\Framework\TestCase;

final class SeoRedirectsTest extends TestCase
{
    private PdoRedirectRepository $repo;
    private RedirectResolver $resolver;

    protected function setUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->repo = new PdoRedirectRepository($pdo);
        $this->resolver = new RedirectResolver($this->repo);
    }

    private function createFakeSession(string $csrf = 'redirect_csrf_ok'): SessionManagerInterface
    {
        return new class ($csrf) implements SessionManagerInterface {
            public array $flash = [];
            public array $data = [];
            public function __construct(private string $csrf) {}
            public function start(): void {}
            public function get(string $key, $default = null) { return $this->data[$key] ?? $default; }
            public function set(string $key, $value): void { $this->data[$key] = $value; }
            public function has(string $key): bool { return array_key_exists($key, $this->data); }
            public function remove(string $key): void { unset($this->data[$key]); }
            public function destroy(): void { $this->data = []; }
            public function regenerate(): void {}
            public function getCsrfToken(): string { return $this->csrf; }
            public function validateCsrfToken(?string $token): bool { return $token !== null && hash_equals($this->csrf, $token); }
            public function setFlash(string $type, string $msg): void { $this->flash = ['type' => $type, 'msg' => $msg]; }
            public function getFlash(): array { $f = $this->flash; $this->flash = []; return $f; }
        };
    }

    public function testRedirectMiddlewareExecutes301AndIncrementsHits(): void
    {
        $this->repo->save('/produto-antigo', '/produto/novo-modelo', 301);
        $middleware = new RedirectMiddleware($this->resolver, $this->repo);

        $req = new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/produto-antigo?ref=google']);
        $nextCalled = false;

        $resp = $middleware->handle($req, function () use (&$nextCalled) {
            $nextCalled = true;
            return new Response('OK', 200);
        });

        $this->assertFalse($nextCalled);
        $this->assertSame(301, $resp->getStatusCode());
        $this->assertStringEndsWith('/produto/novo-modelo', (string)$resp->getHeader('Location'));

        $updated = $this->repo->findBySourcePath('/produto-antigo');
        $this->assertSame(1, $updated['hits']);
    }

    public function testRedirectResolverPreventsDirectAndCircularLoops(): void
    {
        // Loop direto: A -> A
        $this->assertFalse($this->resolver->validateNoLoop('/pagina-a', '/pagina-a'));

        // Loop indireto: A -> B já existe, tentar salvar B -> A deve falhar
        $this->repo->save('/pagina-a', '/pagina-b', 301);
        $this->assertFalse($this->resolver->validateNoLoop('/pagina-b', '/pagina-a'));

        // Cadeia de 3 nós circular: A -> B, B -> C, tentar C -> A deve falhar
        $this->repo->save('/pagina-b', '/pagina-c', 301);
        $this->assertFalse($this->resolver->validateNoLoop('/pagina-c', '/pagina-a'));

        // Destino válido sem loop: C -> D
        $this->assertTrue($this->resolver->validateNoLoop('/pagina-c', '/pagina-d'));
    }

    public function testRedirectResolverBlocksDangerousSchemesAndProtocolRelativeUrls(): void
    {
        $this->assertTrue($this->resolver->isSafeTarget('/loja'));
        $this->assertTrue($this->resolver->isSafeTarget('https://rachidd.xyz/loja'));
        $this->assertFalse($this->resolver->isSafeTarget('javascript:alert(1)'));
        $this->assertFalse($this->resolver->isSafeTarget('data:text/html,<script>alert(1)</script>'));
        $this->assertFalse($this->resolver->isSafeTarget('//evil.com/phishing'));
        $this->assertFalse($this->resolver->isSafeTarget("/ok\r\nSet-Cookie: evil=1"));
    }

    public function testAdminControllerEnforcesCsrfValidationAndCrud(): void
    {
        $controller = new SeoRedirectAdminController(
            $this->repo,
            $this->resolver,
            $this->createFakeSession('csrf_secret_999')
        );

        // 1. CSRF inválido -> 403
        $badCsrf = new Request(
            [],
            ['source_path' => '/old', 'target_url' => '/new', 'csrf_token' => 'wrong'],
            ['REQUEST_METHOD' => 'POST', 'HTTP_ACCEPT' => 'application/json']
        );
        $this->assertSame(403, $controller->save($badCsrf)->getStatusCode());

        // 2. Esquema perigoso -> 422
        $badTarget = new Request(
            [],
            ['source_path' => '/old', 'target_url' => 'javascript:alert(1)', 'csrf_token' => 'csrf_secret_999'],
            ['REQUEST_METHOD' => 'POST', 'HTTP_ACCEPT' => 'application/json']
        );
        $this->assertSame(422, $controller->save($badTarget)->getStatusCode());

        // 3. Salvar regra válida -> 200
        $okSave = new Request(
            [],
            ['source_path' => '/old-promo', 'target_url' => '/loja', 'status_code' => 302, 'csrf_token' => 'csrf_secret_999'],
            ['REQUEST_METHOD' => 'POST', 'HTTP_ACCEPT' => 'application/json']
        );
        $saveResp = $controller->save($okSave);
        $this->assertSame(200, $saveResp->getStatusCode());
        $savedData = json_decode($saveResp->getContent(), true);
        $this->assertTrue($savedData['success']);
        $this->assertCount(1, $savedData['redirects']);

        $id = $savedData['redirects'][0]['id'];

        // 4. Deletar regra válida -> 200
        $okDel = new Request(
            [],
            ['id' => $id, 'csrf_token' => 'csrf_secret_999'],
            ['REQUEST_METHOD' => 'POST', 'HTTP_ACCEPT' => 'application/json']
        );
        $delResp = $controller->delete($okDel);
        $this->assertSame(200, $delResp->getStatusCode());
        $this->assertCount(0, $this->repo->listAll());
    }
}
