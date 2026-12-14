<?php

declare(strict_types=1);

namespace DomainSystem\Plugins\nobreak_shield;

use DomainSystem\Core\Plugin\AbstractPlugin;
use DomainSystem\Core\Contracts\OsExtensionInterface;
use DomainSystem\Core\Contracts\OsConnectorInterface;
use DomainSystem\Core\Contracts\OsRuntimeInterface;
use DomainSystem\Core\Exceptions\HttpResponseException;
use DomainSystem\Plugins\nobreak_shield\Contracts\TrafficGuardInterface;
use DomainSystem\Plugins\nobreak_shield\Services\TrafficGuardService;

class Plugin extends AbstractPlugin implements OsExtensionInterface
{
    public function register(): void {}

    // ==========================================
    // 1. FASE DE NEGOCIAÇÃO (OS 2.0)
    // ==========================================
    public function osRegister(OsConnectorInterface $os): void
    {
        $os->provideLink('core.traffic_guard', TrafficGuardInterface::class);
        $os->listenHook('router.before_dispatch');
    }

    // ==========================================
    // 2. FASE DE EXECUÇÃO (OS 2.0)
    // ==========================================
    public function osBoot(OsRuntimeInterface $runtime): void
    {
        $runtime->singleton(TrafficGuardInterface::class, static fn () => new TrafficGuardService());

        // Executa em Ring 1 (prioridade -100), ANTES de qualquer middleware de banco ou controller
        $runtime->onHook('router.before_dispatch', function (string $uri) use ($runtime): void {
            if (PHP_SAPI === 'cli') {
                return;
            }

            $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
            $ip = (string)($_SERVER['HTTP_CF_CONNECTING_IP']
                ?? $_SERVER['HTTP_X_REAL_IP']
                ?? $_SERVER['REMOTE_ADDR']
                ?? '0.0.0.0');
            if (str_contains($ip, ',')) {
                $ip = trim(explode(',', $ip)[0]);
            }
            $userAgent = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');

            $isAuthenticated = false;
            try {
                if (isset($_SESSION) && is_array($_SESSION)) {
                    $role = strtolower((string)($_SESSION['user_role'] ?? ''));
                    $isAuthenticated = in_array($role, ['admin', 'superadmin', 'super_admin'], true)
                        || !empty($_SESSION['is_admin'])
                        || (int)($_SESSION['admin_id'] ?? 0) > 0;
                }
            } catch (\Throwable $e) {
                $isAuthenticated = false;
            }

            /** @var TrafficGuardInterface $guard */
            $guard = $runtime->make(TrafficGuardInterface::class);
            $blockedResponse = $guard->inspect($uri, $method, $ip, $userAgent, $isAuthenticated);
            if ($blockedResponse !== null) {
                throw new HttpResponseException($blockedResponse);
            }
        }, -100);
    }

    public function activate(\DomainSystem\Core\Contracts\OsRuntimeInterface $runtime): void
    {
    }

    public function deactivate(\DomainSystem\Core\Contracts\OsRuntimeInterface $runtime): void
    {
    }
}
