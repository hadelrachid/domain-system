<?php

declare(strict_types=1);

namespace DomainSystem\Plugins\nobreak_shield;

use DomainSystem\Core\Plugin\AbstractPlugin;
use DomainSystem\Core\Contracts\OsExtensionInterface;
use DomainSystem\Core\Contracts\OsConnectorInterface;
use DomainSystem\Core\Contracts\OsRuntimeInterface;
use DomainSystem\Core\Exceptions\HttpResponseException;
use DomainSystem\Plugins\nobreak_shield\Contracts\BotIdentityVerifierInterface;
use DomainSystem\Plugins\nobreak_shield\Contracts\TrafficGuardInterface;
use DomainSystem\Plugins\nobreak_shield\Services\BotIdentityVerifier;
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
        if (method_exists($os, 'optionalLink')) {
            $os->optionalLink('core.mailer');
        }
        $os->listenHook('router.before_dispatch');
    }

    // ==========================================
    // 2. FASE DE EXECUÇÃO (OS 2.0)
    // ==========================================
    public function osBoot(OsRuntimeInterface $runtime): void
    {
        $runtime->singleton(BotIdentityVerifierInterface::class, static fn () => new BotIdentityVerifier());

        $runtime->singleton(TrafficGuardInterface::class, function ($container) use ($runtime): TrafficGuardService {
            $alertCallback = function (string $eventKey, array $ctx) use ($runtime): void {
                $to = $this->resolveAlertEmail();
                if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
                    return;
                }

                $mailer = null;
                try {
                    $mailer = $runtime->getLink('core.mailer');
                } catch (\Throwable $e) {
                    return;
                }
                if ($mailer === null || !method_exists($mailer, 'send')) {
                    return;
                }

                $status = (int)($ctx['status'] ?? 429);
                $isGoodBot = !empty($ctx['is_good_bot']);
                $label = $status === 503
                    ? 'Sala de Espera / Pico de Concorrência (HTTP 503)'
                    : 'Limite de Requisições Atingido (HTTP 429)';
                $rawHost = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
                $appUrlHost = (string)(parse_url((string)($_ENV['APP_URL'] ?? getenv('APP_URL') ?: ''), PHP_URL_HOST) ?? '');
                $host = preg_replace('/[^a-zA-Z0-9.\-:]/', '', $appUrlHost !== '' ? $appUrlHost : $rawHost) ?: 'rachidd.com';
                $subject = "[No-Break Shield] {$label} em {$host}";

                $ip = htmlspecialchars((string)($ctx['ip'] ?? '0.0.0.0'), ENT_QUOTES, 'UTF-8');
                $uri = htmlspecialchars((string)($ctx['uri'] ?? '/'), ENT_QUOTES, 'UTF-8');
                $method = htmlspecialchars((string)($ctx['method'] ?? 'GET'), ENT_QUOTES, 'UTF-8');
                $ua = htmlspecialchars((string)($ctx['user_agent'] ?? '(vazio)'), ENT_QUOTES, 'UTF-8');
                $ts = htmlspecialchars((string)($ctx['timestamp'] ?? date('Y-m-d H:i:s')), ENT_QUOTES, 'UTF-8');
                $originType = $isGoodBot ? 'Bot de busca conhecido (ex.: Googlebot/Bingbot)' : 'Visitante anônimo / crawler desconhecido';

                $body = "<div style='font-family:system-ui,sans-serif;max-width:600px;margin:0 auto;padding:20px;background:#0b0f17;color:#f1f5f9;border-radius:10px;'>"
                    . "<h2 style='color:#F0D060;margin-top:0;'>🛡️ Alerta do No-Break Shield</h2>"
                    . "<p>O sistema de proteção contra rajadas de acesso foi acionado para preservar o MySQL e a estabilidade da loja.</p>"
                    . "<ul style='line-height:1.7;color:#cbd5e1;'>"
                    . "<li><strong>Evento:</strong> {$label}</li>"
                    . "<li><strong>Horário:</strong> {$ts}</li>"
                    . "<li><strong>Rota:</strong> {$method} {$uri}</li>"
                    . "<li><strong>IP:</strong> {$ip}</li>"
                    . "<li><strong>Origem:</strong> {$originType}</li>"
                    . "<li><strong>User-Agent:</strong> {$ua}</li>"
                    . "</ul>"
                    . "<p style='font-size:12px;color:#94a3b8;margin-bottom:0;'>Aviso consolidado (cooldown de 15 minutos por tipo de evento para evitar excesso de e-mails). Nenhuma ação manual é obrigatória — o bloqueio/fila é automático.</p>"
                    . "</div>";

                $mailer->send($to, $subject, $body);
            };

            $guard = new TrafficGuardService(
                null,
                25,
                60,
                15,
                8,
                16,
                $alertCallback,
                900,
                $container->make(BotIdentityVerifierInterface::class)
            );

            // Garante liberação do slot de concorrência (flock) em qualquer encerramento ou exceção fatal
            register_shutdown_function([$guard, 'releaseSlot']);

            return $guard;
        });

        // Executa em Ring 1 (prioridade -100), ANTES de qualquer middleware de banco ou controller
        $runtime->onHook('router.before_dispatch', function (string $uri) use ($runtime): void {
            if (PHP_SAPI === 'cli') {
                return;
            }

            $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
            $trustProxy = in_array(
                strtolower(trim((string)($_ENV['TRUST_PROXY_HEADERS'] ?? getenv('TRUST_PROXY_HEADERS') ?: '0'))),
                ['1', 'true', 'yes', 'on'],
                true
            );
            $ip = $trustProxy
                ? (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['HTTP_X_REAL_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0')
                : (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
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

    private function resolveAlertEmail(): string
    {
        $root = defined('DOMAIN_SYSTEM_ROOT') ? rtrim((string)DOMAIN_SYSTEM_ROOT, '/\\') : dirname(__DIR__, 3);

        $shieldCfgPath = $root . '/config/plugins/nobreak_shield.json';
        if (is_file($shieldCfgPath)) {
            $shieldCfg = json_decode((string)@file_get_contents($shieldCfgPath), true);
            if (is_array($shieldCfg) && !empty($shieldCfg['alert_email'])) {
                $email = trim((string)$shieldCfg['alert_email']);
                if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    return $email;
                }
            }
        }

        $commerceCfgPath = $root . '/config/plugins/commerce.json';
        if (is_file($commerceCfgPath)) {
            $commerceCfg = json_decode((string)@file_get_contents($commerceCfgPath), true);
            if (is_array($commerceCfg)) {
                foreach (['merchant_notification_email', 'merchant_smtp_from_email', 'merchant_smtp_user'] as $key) {
                    $candidate = trim((string)($commerceCfg[$key] ?? ''));
                    if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
                        return $candidate;
                    }
                }
            }
        }

        $envEmail = trim((string)($_ENV['ADMIN_ALERT_EMAIL'] ?? getenv('ADMIN_ALERT_EMAIL') ?: ''));
        if ($envEmail !== '' && filter_var($envEmail, FILTER_VALIDATE_EMAIL)) {
            return $envEmail;
        }

        return 'contato@rachidd.com';
    }
}
