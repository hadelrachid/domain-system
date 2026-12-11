<?php

declare(strict_types=1);

namespace DomainSystem\Core\Routing;

use DomainSystem\Core\Contracts\ContainerInterface;
use DomainSystem\Core\Contracts\EventDispatcherInterface;
use DomainSystem\Core\Contracts\RequestInterface;
use DomainSystem\Core\Contracts\RouterInterface;
use DomainSystem\Core\Exceptions\HttpResponseException;
use DomainSystem\Core\Exceptions\RouteAlreadyRegisteredException;
use DomainSystem\Core\Http\Request;
use Exception;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;

class Router implements RouterInterface
{
    private ContainerInterface $container;
    private array $routes = [];
    private ?EventDispatcherInterface $dispatcher;
    private array $globalMiddlewares = [];

    public function __construct(ContainerInterface $container, ?EventDispatcherInterface $dispatcher = null)
    {
        $this->container = $container;
        $this->dispatcher = $dispatcher;
    }

    public function addRoute(string $method, string $path, callable|array $handler, string $plugin = '', array $capabilities = []): void
    {
        $method = strtoupper($method);

        if (isset($this->routes[$method][$path])) {
            throw new RouteAlreadyRegisteredException($method, $path);
        }

        $this->routes[$method][$path] = [
            'handler'      => $handler,
            'plugin'       => $plugin,
            'capabilities' => $capabilities,
        ];
    }

    public function addGlobalMiddleware(string $middlewareClass): void
    {
        $this->globalMiddlewares[] = $middlewareClass;
    }

    public function dispatch(Request $request): mixed
    {
        $method = strtoupper($request->method());
        $uri = strtok($request->uri(), '?') ?: '/';
        if ($uri !== '/' && str_ends_with($uri, '/')) {
            $uri = rtrim($uri, '/') ?: '/';
        }

        try {
            if ($this->dispatcher !== null) {
                try {
                    $this->dispatcher->dispatch('router.before_dispatch', $uri, $request);
                } catch (HttpResponseException $redirectEx) {
                    throw $redirectEx;
                } catch (\Throwable $e) {
                    error_log("[Router] Falha isolada em listener 'router.before_dispatch': " . $e->getMessage());
                }
            }

            if (!isset($this->routes[$method])) {
                throw new Exception("Rota não encontrada: $uri", 404);
            }

            if (isset($this->routes[$method][$uri])) {
                return $this->runPipeline($request, $this->routes[$method][$uri], []);
            }

            foreach ($this->routes[$method] as $route => $config) {
                $pattern = $this->compileRoutePattern((string)$route);

                if (preg_match('#^' . $pattern . '$#', $uri, $matches)) {
                    array_shift($matches);
                    return $this->runPipeline($request, $config, $matches);
                }
            }

            throw new Exception("Rota não encontrada: $uri", 404);
        } catch (HttpResponseException $e) {
            return $e->getResponse();
        }
    }

    private function compileRoutePattern(string $route): string
    {
        $parts = preg_split('/(\{\*?[a-zA-Z_][a-zA-Z0-9_]*\})/', $route, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($parts)) {
            return preg_quote($route, '#');
        }

        $pattern = '';
        $catchAllUsed = false;
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            if (preg_match('/^\{\*[a-zA-Z_][a-zA-Z0-9_]*\}$/', $part)) {
                if ($catchAllUsed) {
                    $pattern .= '([^/]+)';
                } else {
                    $pattern .= '(.*)';
                    $catchAllUsed = true;
                }
            } elseif (preg_match('/^\{[a-zA-Z_][a-zA-Z0-9_]*\}$/', $part)) {
                $pattern .= '([^/]+)';
            } else {
                $pattern .= preg_quote($part, '#');
            }
        }

        return $pattern;
    }

    private function runPipeline(Request $request, array $routeConfig, array $matches): mixed
    {
        $pipeline = array_reverse($this->globalMiddlewares);

        $next = function ($req) use ($routeConfig, $matches) {
            return $this->executeHandler($routeConfig['handler'], $matches, $req);
        };

        foreach ($pipeline as $middlewareClass) {
            $middleware = $this->container->make($middlewareClass);
            $next = function ($req) use ($middleware, $next, $routeConfig) {
                return $middleware->handle($req, $next, $routeConfig);
            };
        }

        return $next($request);
    }

    private function executeHandler(callable|array $handler, array $params = [], ?Request $request = null): mixed
    {
        if (is_callable($handler)) {
            $reflection = new ReflectionFunction($handler);
            return $this->invokeReflection($reflection, $handler, null, $params, $request);
        }

        if (is_array($handler) && count($handler) === 2) {
            [$class, $method] = $handler;
            $instance = $this->container->make($class);
            $reflection = new ReflectionMethod($class, $method);
            return $this->invokeReflection($reflection, $method, $instance, $params, $request);
        }

        throw new Exception('Handler inválido.');
    }

    private function invokeReflection(ReflectionFunctionAbstract $reflection, string|callable $methodOrClosure, ?object $instance, array $params, ?Request $request)
    {
        $dependencies = [];
        $paramIndex = 0;
        foreach ($reflection->getParameters() as $param) {
            $type = $param->getType();

            if ($this->expectsRequestType($type)) {
                $dependencies[] = $request;
                continue;
            }

            if (array_key_exists($paramIndex, $params)) {
                $rawValue = $params[$paramIndex];
                $paramIndex++;
                $dependencies[] = $this->coerceRouteParameter($rawValue, $type);
            } elseif ($param->isDefaultValueAvailable()) {
                $dependencies[] = $param->getDefaultValue();
            } else {
                $dependencies[] = null;
            }
        }

        if ($instance !== null) {
            return $reflection->invokeArgs($instance, $dependencies);
        }
        return $reflection->invokeArgs($dependencies);
    }

    private function expectsRequestType(?ReflectionType $type): bool
    {
        if ($type instanceof ReflectionNamedType) {
            return in_array($type->getName(), [Request::class, RequestInterface::class], true);
        }
        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $subType) {
                if ($subType instanceof ReflectionNamedType && in_array($subType->getName(), [Request::class, RequestInterface::class], true)) {
                    return true;
                }
            }
        }
        return false;
    }

    private function coerceRouteParameter(mixed $rawValue, ?ReflectionType $type): mixed
    {
        if (!$type instanceof ReflectionNamedType || !$type->isBuiltin() || !is_string($rawValue)) {
            return $rawValue;
        }

        return match ($type->getName()) {
            'int'   => ctype_digit(ltrim($rawValue, '-')) && $rawValue !== '-'
                ? (int)$rawValue
                : throw new Exception('Parâmetro de rota inválido (inteiro esperado).', 404),
            'float' => is_numeric($rawValue)
                ? (float)$rawValue
                : throw new Exception('Parâmetro de rota inválido (numérico esperado).', 404),
            'bool'  => in_array(strtolower($rawValue), ['1', 'true', 'yes', 'on'], true),
            default => $rawValue,
        };
    }
}
