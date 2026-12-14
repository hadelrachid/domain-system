<?php

declare(strict_types=1);

namespace DomainSystem\Core\Http;

use DomainSystem\Core\Contracts\ContainerInterface;
use DomainSystem\Core\Contracts\RouteBoundaryGuardInterface;
use DomainSystem\Core\Contracts\RouterInterface;
use DomainSystem\Core\Contracts\SessionManagerInterface;
use DomainSystem\Core\Contracts\SiteStateInterface;
use DomainSystem\Core\Error\CircuitBreaker;
use DomainSystem\Core\Exceptions\HttpResponseException;
use DomainSystem\Core\Http\Responses\JsonResponse;
use DomainSystem\Core\Http\Responses\ViewResponse;
use DomainSystem\Core\Monitoring\RequestMetricsRecorder;
use DomainSystem\Core\Workspace\WorkspaceManager;
use Throwable;

/**
 * Orquestrador HTTP do Kernel (SRP & Testabilidade E2E).
 * Centraliza o despacho da requisição, política de manutenção, normalização de Response,
 * isolamento de fronteiras via RouteBoundaryGuardInterface, CachePolicy e telemetria.
 */
class HttpKernel
{
    private RouterInterface $router;
    private ContainerInterface $container;
    private ?WorkspaceManager $workspaceManager;
    private CachePolicy $cachePolicy;
    private int $routeFailureThreshold;
    private RouteBoundaryGuardInterface $boundaryGuard;

    public function __construct(
        RouterInterface $router,
        ContainerInterface $container,
        ?WorkspaceManager $workspaceManager = null,
        ?CachePolicy $cachePolicy = null,
        int $routeFailureThreshold = 3,
        ?RouteBoundaryGuardInterface $boundaryGuard = null
    ) {
        $this->router = $router;
        $this->container = $container;
        $this->workspaceManager = $workspaceManager;
        $this->cachePolicy = $cachePolicy ?? new CachePolicy();
        $this->routeFailureThreshold = max(1, $routeFailureThreshold);
        $this->boundaryGuard = $boundaryGuard ?? new RouteBoundaryGuard();
    }

    public function handle(
        Request $request,
        bool $maintenanceFileExists = false,
        ?string $maintenancePagePath = null
    ): Response {
        $uri = strtok($request->uri(), '?') ?: '/';

        $siteState = null;
        $userRole = '';
        try {
            if ($this->container->has(SiteStateInterface::class)) {
                $siteState = $this->container->make(SiteStateInterface::class);
            }
        } catch (Throwable $e) {
            $siteState = null;
        }

        try {
            if ($this->container->has(SessionManagerInterface::class)) {
                $sessionForState = $this->container->make(SessionManagerInterface::class);
                $userRole = (string)$sessionForState->get('user_role', '');
            }
        } catch (Throwable $e) {
            $userRole = '';
        }

        if (MaintenancePolicy::shouldBlock($uri, $maintenanceFileExists, $siteState, $userRole)) {
            $maintHtml = ($maintenancePagePath !== null && file_exists($maintenancePagePath))
                ? (string)file_get_contents($maintenancePagePath)
                : "<h1 style='text-align:center; font-family:sans-serif; margin-top:50px;'>Manutenção do Sistema. Voltamos em breve.</h1>";
            $response = new Response($maintHtml, 503, ['Retry-After' => '3600']);
        } else {
            try {
                $response = $this->router->dispatch($request);
            } catch (HttpResponseException $e) {
                throw $e;
            } catch (Throwable $e) {
                try {
                    if ($this->container->has(CircuitBreaker::class)) {
                        /** @var CircuitBreaker $breaker */
                        $breaker = $this->container->make(CircuitBreaker::class);
                        $breaker->recordRouteException($e, $this->routeFailureThreshold);
                    }
                } catch (Throwable $inner) {
                    // Ignora erro interno do registrador de falhas
                }
                throw $e;
            }
        }

        if (!$response instanceof Response) {
            if (is_array($response) || is_object($response)) {
                $response = new JsonResponse($response);
            } else {
                $wrap = false;
                if (strpos($uri, '/admin') === 0 && !isset($request->query['raw']) && !str_starts_with($uri, '/admin/themes/preview')) {
                    $wrap = true;
                }
                $response = new ViewResponse((string)$response, $wrap);
            }
        }

        // GUARDA DE FRONTEIRA E SEGURANÇA (DIP / SOLID):
        // Nenhuma rota pública ou de aluno pode jamais ser envelopada pela casca do admin!
        if ($this->boundaryGuard->canWrapInAdminWorkspace($uri, $response) && $userRole !== '') {
            $workspaceManager = $this->workspaceManager;
            if ($workspaceManager === null) {
                try {
                    $workspaceManager = $this->container->make(WorkspaceManager::class);
                } catch (Throwable $e) {
                    $workspaceManager = null;
                }
            }

            if ($workspaceManager !== null) {
                try {
                    $workspace = $workspaceManager->getWorkspace($userRole);
                    $wrappedContent = $workspace->wrap($response->getContent());
                    $response->setContent($wrappedContent);
                } catch (Throwable $e) {
                    error_log('[HttpKernel] Falha isolada ao envolver workspace admin (anti-lockout): ' . $e->getMessage());
                }
            }
        } else {
            // FALLBACK VISUAL DO NÚCLEO (somente quando plugin SEO está desabilitado/desarmado):
            // Se o SeoMiddleware rodou normalmente, o HTML já contém <html> e este guarda não lê nenhum arquivo (0 impacto no PageSpeed).
            try {
                $baseRoot = defined('BASE_PATH') ? rtrim((string)BASE_PATH, '/\\') : dirname(__DIR__, 3);
                $session = $this->container->has(\DomainSystem\Core\Contracts\SessionManagerInterface::class)
                    ? $this->container->make(\DomainSystem\Core\Contracts\SessionManagerInterface::class)
                    : null;
                $events = $this->container->has(\DomainSystem\Core\Contracts\EventDispatcherInterface::class)
                    ? $this->container->make(\DomainSystem\Core\Contracts\EventDispatcherInterface::class)
                    : null;
                $notif = $this->container->has(\DomainSystem\Core\Contracts\NotificationManagerInterface::class)
                    ? $this->container->make(\DomainSystem\Core\Contracts\NotificationManagerInterface::class)
                    : null;
                $fallbackGuard = new \DomainSystem\Core\Theme\SeoFallbackLayoutGuard($baseRoot, $session, $events, $notif);
                $response = $fallbackGuard->wrapIfUnwrapped($request, $response);
            } catch (Throwable $e) {
                // Nunca derruba a resposta por falha no guarda de fallback
            }
        }

        $response = $this->cachePolicy->apply($request, $response);

        try {
            $statusCode = $response->getStatusCode();
            // Não grava métricas (LOCK_EX em disco) em respostas bloqueadas pelo No-Break Shield (403/429/503)
            if (!in_array($statusCode, [403, 429, 503], true) && $this->container->has(RequestMetricsRecorder::class)) {
                $metricsRecorder = $this->container->make(RequestMetricsRecorder::class);
                $metricsRecorder->record($uri, $request->method());
            }
        } catch (Throwable $e) {
            // Não interrompe a resposta caso a gravação de métricas falhe
        }

        return $response;
    }
}
