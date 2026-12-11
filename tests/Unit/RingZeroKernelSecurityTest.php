<?php

declare(strict_types=1);

namespace DomainSystem\Tests\Unit;

use DomainSystem\Core\Container\Container;
use DomainSystem\Core\Contracts\EventDispatcherInterface;
use DomainSystem\Core\Contracts\RequestInterface;
use DomainSystem\Core\Contracts\SessionManagerInterface;
use DomainSystem\Core\Error\CircuitBreaker;
use DomainSystem\Core\Error\ErrorRenderer;
use DomainSystem\Core\Http\Request;
use DomainSystem\Core\Plugin\LinkRegistry;
use DomainSystem\Core\Plugin\OsConnector;
use DomainSystem\Core\Plugin\OsRuntime;
use DomainSystem\Core\Routing\Middlewares\CsrfMiddleware;
use DomainSystem\Core\Routing\Router;
use Exception;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RingZeroKernelSecurityTest extends TestCase
{
    public function testErrorRendererHidesSensitiveDetailsInProductionAndEscapesPluginName(): void
    {
        $prevEnv = $_ENV['APP_ENV'] ?? null;
        $prevDebug = $_ENV['APP_DEBUG'] ?? null;
        $prevXhr = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? null;

        try {
            $_ENV['APP_ENV'] = 'production';
            $_ENV['APP_DEBUG'] = 'false';
            unset($_SERVER['HTTP_X_REQUESTED_WITH']);

            $renderer = new ErrorRenderer();
            ob_start();
            $renderer->render(new RuntimeException('DB_SECRET_PASSWORD_LEAK'), '<script>alert(1)</script>', false);
            $html = (string)ob_get_clean();

            $this->assertStringNotContainsString('DB_SECRET_PASSWORD_LEAK', $html);
            $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
            $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
            $this->assertStringContainsString('detalhes técnicos foram ocultados', $html);
        } finally {
            if ($prevEnv === null) {
                unset($_ENV['APP_ENV']);
            } else {
                $_ENV['APP_ENV'] = $prevEnv;
            }
            if ($prevDebug === null) {
                unset($_ENV['APP_DEBUG']);
            } else {
                $_ENV['APP_DEBUG'] = $prevDebug;
            }
            if ($prevXhr !== null) {
                $_SERVER['HTTP_X_REQUESTED_WITH'] = $prevXhr;
            }
        }
    }

    public function testCsrfMiddlewareRejectsQueryStringTokenAndArrayPayloadWithoutTypeError(): void
    {
        $session = $this->createMock(SessionManagerInterface::class);
        $session->method('validateCsrfToken')->willReturnCallback(static fn (?string $t): bool => $t === 'valid_tok');

        $mw = new CsrfMiddleware($session);
        $next = static fn (Request $req): string => 'OK';

        // 1. Token na query string ($_GET) NÃO deve ser aceito em POST
        $getTokReq = new Request(
            query: ['csrf_token' => 'valid_tok'],
            request: [],
            server: ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/save']
        );
        $res1 = $mw->handle($getTokReq, $next, []);
        $this->assertSame(403, $res1->getStatusCode());

        // 2. Payload array csrf_token[]=x deve retornar 403 (nunca TypeError 500)
        $arrReq = new Request(
            query: [],
            request: ['csrf_token' => ['injected']],
            server: ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/save']
        );
        $res2 = $mw->handle($arrReq, $next, []);
        $this->assertSame(403, $res2->getStatusCode());

        // 3. Token válido no corpo POST passa
        $okReq = new Request(
            query: [],
            request: ['csrf_token' => 'valid_tok'],
            server: ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/save']
        );
        $this->assertSame('OK', $mw->handle($okReq, $next, []));

        // 4. Flag explícita csrf_exempt libera webhook
        $exemptReq = new Request(
            query: [],
            request: [],
            server: ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/custom-hook']
        );
        $this->assertSame('OK', $mw->handle($exemptReq, $next, ['csrf_exempt' => true]));
    }

    public function testRouterCoercesTypedParamsHandlesUnionTypesAndEscapesLiteralDots(): void
    {
        $router = new Router(new Container());
        $router->addRoute('GET', '/items/{id}', static function (RequestInterface $req, int $id, string $tab = 'info'): array {
            return ['id' => $id, 'tab' => $tab, 'uri' => $req->uri()];
        });
        $router->addRoute('GET', '/v1.0/ping', static fn (): string => 'PONG');

        $out = $router->dispatch(new Request(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/items/42']));
        $this->assertSame(['id' => 42, 'tab' => 'info', 'uri' => '/items/42'], $out);

        // Ponto literal em /v1.0/ping funciona
        $this->assertSame('PONG', $router->dispatch(new Request(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/v1.0/ping'])));

        // Ponto literal NÃO deve casar /v1X0/ping
        $this->expectException(Exception::class);
        $this->expectExceptionCode(404);
        $router->dispatch(new Request(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/v1X0/ping']));
    }

    public function testCircuitBreakerDoesNotDisarmPluginFromExceptionMessageInjection(): void
    {
        $cb = new CircuitBreaker(
            sys_get_temp_dir() . '/cb_cfg_' . bin2hex(random_bytes(4)) . '.json',
            sys_get_temp_dir() . '/cb_dis_' . bin2hex(random_bytes(4)) . '.json'
        );

        // Mensagem ecoando input malicioso contendo src/Plugins/commerce não pode apontar culpa ao plugin
        $e = new RuntimeException('Invalid input: src/Plugins/commerce/Plugin.php');
        $this->assertNull($cb->detectCulpritPlugin($e));
    }

    public function testOsRuntimeBlocksCaseInsensitiveCoreAndCrossPluginBindSingletonAndMake(): void
    {
        $container = new Container();
        $events = $this->createMock(EventDispatcherInterface::class);
        $runtime = new OsRuntime(
            $container,
            new OsConnector('sample_plugin'),
            new LinkRegistry($container),
            $events,
            'DomainSystem\\Plugins\\sample_plugin\\'
        );

        // 1. bind() em Core (case-insensitive) bloqueado
        $blockedBind = false;
        try {
            $runtime->bind('domainsystem\\core\\routing\\middlewares\\csrfmiddleware', static fn () => null);
        } catch (Exception $e) {
            $blockedBind = str_contains($e->getMessage(), 'Auditoria de Seguranca');
        }
        $this->assertTrue($blockedBind);

        // 1b. Plugin Core Ring 2 ('pages') PODE registrar contratos em DomainSystem\Core\Contracts\*
        $pagesRuntime = new OsRuntime(
            $container,
            new OsConnector('pages'),
            new LinkRegistry($container),
            $events,
            'DomainSystem\\Plugins\\pages\\'
        );
        $pagesRuntime->bind(\DomainSystem\Core\Contracts\PageLookupInterface::class, static fn () => new \stdClass());
        $this->assertTrue($container->has(\DomainSystem\Core\Contracts\PageLookupInterface::class));

        // 1c. Plugin Core Ring 2 ('pages') continua bloqueado de mexer em classes concretas do Core
        $blockedCoreConcrete = false;
        try {
            $pagesRuntime->bind('DomainSystem\\Core\\Routing\\Router', static fn () => null);
        } catch (Exception $e) {
            $blockedCoreConcrete = str_contains($e->getMessage(), 'Auditoria de Seguranca');
        }
        $this->assertTrue($blockedCoreConcrete);

        // 1d. Plugin de plataforma ('flextheme') PODE registrar contratos de Tema/Parts, mas NÃO SessionManagerInterface
        $flexRuntime = new OsRuntime(
            $container,
            new OsConnector('flextheme'),
            new LinkRegistry($container),
            $events,
            'DomainSystem\\Plugins\\flextheme\\'
        );
        $flexRuntime->singleton(\DomainSystem\Core\Theme\Parts\Contracts\PublicUrlResolverInterface::class, static fn () => new \stdClass());
        $this->assertTrue($container->has(\DomainSystem\Core\Theme\Parts\Contracts\PublicUrlResolverInterface::class));

        $blockedProtectedContract = false;
        try {
            $flexRuntime->singleton(\DomainSystem\Core\Contracts\SessionManagerInterface::class, static fn () => new \stdClass());
        } catch (Exception $e) {
            $blockedProtectedContract = str_contains($e->getMessage(), 'Auditoria de Seguranca');
        }
        $this->assertTrue($blockedProtectedContract);

        // 2. singleton() em outro plugin bloqueado
        $blockedSingleton = false;
        try {
            $runtime->singleton('DomainSystem\\Plugins\\commerce\\Plugin', static fn () => null);
        } catch (Exception $e) {
            $blockedSingleton = str_contains($e->getMessage(), 'Auditoria de Seguranca');
        }
        $this->assertTrue($blockedSingleton);

        // 3. make() case-insensitive em Core bloqueado
        $blockedMake = false;
        try {
            $runtime->make('DOMAINSYSTEM\\CORE\\CONTAINER\\CONTAINER');
        } catch (Exception $e) {
            $blockedMake = str_contains($e->getMessage(), 'Auditoria de Seguranca');
        }
        $this->assertTrue($blockedMake);

        // 4. Prefixo colidente sem barra final (ex.: 'seo' tentando acessar 'seo_pro') bloqueado
        $seoRuntime = new OsRuntime(
            $container,
            new OsConnector('seo'),
            new LinkRegistry($container),
            $events,
            'DomainSystem\\Plugins\\seo'
        );
        $blockedCollision = false;
        try {
            $seoRuntime->singleton('DomainSystem\\Plugins\\seo_pro\\Service', static fn () => null);
        } catch (Exception $e) {
            $blockedCollision = str_contains($e->getMessage(), 'Auditoria de Seguranca');
        }
        $this->assertTrue($blockedCollision);
    }

    public function testContainerDetectsCircularDependenciesAndClearsSingletonCacheOnRebind(): void
    {
        $container = new Container();
        $container->singleton('svc_a', static fn (Container $c) => $c->make('svc_b'));
        $container->singleton('svc_b', static fn (Container $c) => $c->make('svc_a'));

        $cycleDetected = false;
        try {
            $container->make('svc_a');
        } catch (Exception $e) {
            $cycleDetected = str_contains($e->getMessage(), 'Circular dependency');
        }
        $this->assertTrue($cycleDetected);

        // Re-bind limpa cache anterior de singleton
        $container->singleton('counter', static fn () => 'v1');
        $this->assertSame('v1', $container->make('counter'));
        $container->singleton('counter', static fn () => 'v2');
        $this->assertSame('v2', $container->make('counter'));
    }

    public function testEventDispatcherGuardsInfiniteRecursionAndRouterIsolatesBeforeDispatchCrash(): void
    {
        $dispatcher = new \DomainSystem\Core\Events\EventDispatcher();
        $calls = 0;
        $dispatcher->addListener('loop.event', static function () use ($dispatcher, &$calls): void {
            $calls++;
            $dispatcher->dispatch('loop.event');
        });
        $dispatcher->dispatch('loop.event');
        $this->assertSame(16, $calls);

        // Router isola falha em router.before_dispatch sem derrubar a rota
        $dispatcher->addListener('router.before_dispatch', static function (): void {
            throw new RuntimeException('Broken Ring 3 before_dispatch listener');
        });
        $router = new Router(new Container(), $dispatcher);
        $router->addRoute('GET', '/admin/health', static fn (): string => 'ALIVE');
        $this->assertSame('ALIVE', $router->dispatch(new Request(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/health'])));
    }
}
