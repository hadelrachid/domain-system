<?php

declare(strict_types=1);

namespace DomainSystem\Plugins\nobreak_shield\Services;

use DomainSystem\Core\Http\Response;
use DomainSystem\Plugins\nobreak_shield\Contracts\TrafficGuardInterface;

/**
 * No-Break Shield — Motor de Proteção contra Bots Abusivos, Rajadas e Pico de Concorrência.
 *
 * Camada 1: Bloqueio imediato de scrapers abusivos (HTTP 403) — nunca bloqueia Googlebot/Bingbot.
 * Camada 2: Rate Limiter de janela fixa em disco (HTTP 429 + Retry-After) — zero queries MySQL.
 * Camada 3: Semáforo de concorrência via flock não-bloqueante (HTTP 503 + Sala de Espera / Retry-After).
 */
class TrafficGuardService implements TrafficGuardInterface
{
    /** @var array<int, string> */
    private const GOOD_BOT_SIGNATURES = [
        'googlebot',
        'google-inspectiontool',
        'adsbot-google',
        'mediapartners-google',
        'storebot-google',
        'bingbot',
        'applebot',
        'duckduckbot',
        'facebookexternalhit',
        'whatsapp',
        'twitterbot',
        'linkedinbot',
        'telegrambot',
    ];

    /** @var array<int, string> */
    private const BAD_BOT_SIGNATURES = [
        'bytespider',
        'ahrefsbot',
        'semrushbot',
        'mj12bot',
        'dotbot',
        'blexbot',
        'dataforseobot',
        'petalbot',
        'ccbot',
        'scrapy',
        'httrack',
        'masscan',
        'sqlmap',
        'nikto',
        'nmap',
    ];

    /** @var resource|null */
    private $heldSlotHandle = null;

    private string $storageDir;
    private int $goodBotLimitPerMin;
    private int $anonLimitPerMin;
    private int $sensitiveLimitPerMin;
    private int $botMaxConcurrentSlots;
    private int $anonMaxConcurrentSlots;
    /** @var callable|null */
    private $alertCallback;
    private int $alertCooldownSeconds;

    public function __construct(
        ?string $storageDir = null,
        int $goodBotLimitPerMin = 25,
        int $anonLimitPerMin = 60,
        int $sensitiveLimitPerMin = 15,
        int $botMaxConcurrentSlots = 8,
        int $anonMaxConcurrentSlots = 16,
        ?callable $alertCallback = null,
        int $alertCooldownSeconds = 900
    ) {
        if ($storageDir !== null && $storageDir !== '') {
            $this->storageDir = rtrim($storageDir, '/\\');
        } elseif (defined('DOMAIN_SYSTEM_ROOT')) {
            $this->storageDir = rtrim((string)DOMAIN_SYSTEM_ROOT, '/\\') . '/temp/rate_limit';
        } else {
            $this->storageDir = sys_get_temp_dir() . '/ds_rate_limit';
        }

        $this->goodBotLimitPerMin = max(1, $goodBotLimitPerMin);
        $this->anonLimitPerMin = max(1, $anonLimitPerMin);
        $this->sensitiveLimitPerMin = max(1, $sensitiveLimitPerMin);
        $this->botMaxConcurrentSlots = max(1, $botMaxConcurrentSlots);
        $this->anonMaxConcurrentSlots = max(1, $anonMaxConcurrentSlots);
        $this->alertCallback = $alertCallback;
        $this->alertCooldownSeconds = max(60, $alertCooldownSeconds);
    }

    public function __destruct()
    {
        $this->releaseSlot();
    }

    public function inspect(
        string $uri,
        string $method,
        string $ip,
        string $userAgent,
        bool $isAuthenticated = false
    ): ?Response {
        $cleanPath = '/' . ltrim((string)(strtok($uri, '?') ?: '/'), '/');

        // Rotas críticas de sistema, webhooks de pagamento e administradores autenticados nunca são bloqueados
        if ($isAuthenticated || $this->isExemptPath($cleanPath)) {
            return null;
        }

        $uaLower = strtolower(trim($userAgent));
        $isGoodBot = $this->matchesAny($uaLower, self::GOOD_BOT_SIGNATURES);

        // Camada 1: Bloqueio imediato de scrapers/bots abusivos (nunca afeta Googlebot/Bingbot)
        if (!$isGoodBot && $uaLower !== '' && $this->matchesAny($uaLower, self::BAD_BOT_SIGNATURES)) {
            return new Response('Access denied for automated scraper.', 403, [
                'Content-Type'  => 'text/plain; charset=UTF-8',
                'Cache-Control' => 'no-store',
                'X-Robots-Tag'  => 'noindex, nofollow',
            ]);
        }

        $safeIp = preg_replace('/[^a-fA-F0-9:\.]/', '', trim($ip)) ?: '0.0.0.0';

        // Camada 2: Rate Limiter em janela de 60s (zero MySQL)
        $isSensitive = $this->isSensitivePath($cleanPath);
        if ($isGoodBot) {
            $bucket = 'gbot_' . md5($safeIp);
            $limit = $this->goodBotLimitPerMin;
            $retryAfter = 30;
        } elseif ($isSensitive) {
            $bucket = 'sens_' . md5($safeIp);
            $limit = $this->sensitiveLimitPerMin;
            $retryAfter = 30;
        } else {
            $bucket = 'anon_' . md5($safeIp);
            $limit = $this->anonLimitPerMin;
            $retryAfter = 15;
        }

        if (!$this->consumeRateToken($bucket, $limit, 60)) {
            $this->notifyAlertWithCooldown('rate_limit_429', [
                'status'      => 429,
                'event'       => 'rate_limit_429',
                'ip'          => $safeIp,
                'uri'         => $cleanPath,
                'method'      => strtoupper($method),
                'user_agent'  => $userAgent,
                'is_good_bot' => $isGoodBot,
                'limit'       => $limit,
                'retry_after' => $retryAfter,
                'timestamp'   => date('Y-m-d H:i:s'),
            ]);
            return $this->buildRateLimitResponse($retryAfter, $isGoodBot);
        }

        // Camada 3: Semáforo de concorrência máxima via flock não-bloqueante
        $maxSlots = $isGoodBot ? $this->botMaxConcurrentSlots : $this->anonMaxConcurrentSlots;
        $slotPrefix = $isGoodBot ? 'bot_slot_' : 'anon_slot_';

        if (!$this->acquireSlot($slotPrefix, $maxSlots)) {
            $this->notifyAlertWithCooldown('concurrency_503', [
                'status'      => 503,
                'event'       => 'concurrency_503',
                'ip'          => $safeIp,
                'uri'         => $cleanPath,
                'method'      => strtoupper($method),
                'user_agent'  => $userAgent,
                'is_good_bot' => $isGoodBot,
                'max_slots'   => $maxSlots,
                'retry_after' => 5,
                'timestamp'   => date('Y-m-d H:i:s'),
            ]);
            return $this->buildWaitingRoomResponse($isGoodBot, 5);
        }

        return null;
    }

    public function releaseSlot(): void
    {
        if (is_resource($this->heldSlotHandle)) {
            @flock($this->heldSlotHandle, LOCK_UN);
            @fclose($this->heldSlotHandle);
        }
        $this->heldSlotHandle = null;
    }

    public function isGoodBot(string $userAgent): bool
    {
        return $this->matchesAny(strtolower(trim($userAgent)), self::GOOD_BOT_SIGNATURES);
    }

    public function isBadBot(string $userAgent): bool
    {
        $ua = strtolower(trim($userAgent));
        return $ua !== '' && !$this->matchesAny($ua, self::GOOD_BOT_SIGNATURES) && $this->matchesAny($ua, self::BAD_BOT_SIGNATURES);
    }

    private function isExemptPath(string $cleanPath): bool
    {
        if ($cleanPath === '/robots.txt' || $cleanPath === '/sitemap.xml' || $cleanPath === '/dropship/cron-tick') {
            return true;
        }
        foreach (['/webhook', '/admin', '/assets/', '/feed/'] as $prefix) {
            if ($cleanPath === $prefix || str_starts_with($cleanPath, $prefix . '/') || str_starts_with($cleanPath, $prefix)) {
                return true;
            }
        }
        return false;
    }

    private function isSensitivePath(string $cleanPath): bool
    {
        foreach (['/entrar', '/login', '/cadastro', '/checkout', '/api'] as $prefix) {
            if ($cleanPath === $prefix || str_starts_with($cleanPath, $prefix . '/')) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<int, string> $signatures
     */
    private function matchesAny(string $haystack, array $signatures): bool
    {
        if ($haystack === '') {
            return false;
        }
        foreach ($signatures as $sig) {
            if (str_contains($haystack, $sig)) {
                return true;
            }
        }
        return false;
    }

    private function ensureStorageDir(): bool
    {
        if (is_dir($this->storageDir)) {
            return true;
        }
        return @mkdir($this->storageDir, 0775, true) || is_dir($this->storageDir);
    }

    private function consumeRateToken(string $bucket, int $limit, int $windowSeconds): bool
    {
        if (!$this->ensureStorageDir()) {
            return true;
        }

        $file = $this->storageDir . '/rl_' . $bucket . '.dat';
        $fp = @fopen($file, 'c+');
        if ($fp === false) {
            return true;
        }

        $allowed = true;
        if (@flock($fp, LOCK_EX)) {
            $now = time();
            $raw = stream_get_contents($fp);
            $parts = is_string($raw) ? explode(':', trim($raw)) : [];
            $windowStart = isset($parts[0]) && is_numeric($parts[0]) ? (int)$parts[0] : $now;
            $count = isset($parts[1]) && is_numeric($parts[1]) ? (int)$parts[1] : 0;

            if (($now - $windowStart) >= $windowSeconds) {
                $windowStart = $now;
                $count = 1;
            } else {
                $count++;
                if ($count > $limit) {
                    $allowed = false;
                }
            }

            rewind($fp);
            ftruncate($fp, 0);
            fwrite($fp, $windowStart . ':' . $count);
            fflush($fp);
            @flock($fp, LOCK_UN);
        }

        @fclose($fp);
        return $allowed;
    }

    private function acquireSlot(string $prefix, int $maxSlots): bool
    {
        if (!$this->ensureStorageDir()) {
            return true;
        }

        $this->releaseSlot();

        for ($i = 0; $i < $maxSlots; $i++) {
            $slotFile = $this->storageDir . '/' . $prefix . $i . '.lock';
            $fp = @fopen($slotFile, 'c+');
            if ($fp === false) {
                continue;
            }
            if (@flock($fp, LOCK_EX | LOCK_NB)) {
                $this->heldSlotHandle = $fp;
                return true;
            }
            @fclose($fp);
        }

        return false;
    }

    private function buildRateLimitResponse(int $retryAfter, bool $isGoodBot): Response
    {
        $headers = [
            'Retry-After'   => (string)$retryAfter,
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'X-Robots-Tag'  => 'noindex',
        ];

        if ($isGoodBot) {
            $headers['Content-Type'] = 'text/plain; charset=UTF-8';
            return new Response("Too Many Requests. Please slow down and retry after {$retryAfter} seconds.", 429, $headers);
        }

        $headers['Content-Type'] = 'text/html; charset=UTF-8';
        $html = '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta http-equiv="refresh" content="' . $retryAfter . '"><title>Aguarde um instante</title></head>'
            . '<body style="margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#0b0f17;color:#f1f5f9;font-family:system-ui,sans-serif;text-align:center;padding:24px;">'
            . '<div style="max-width:440px;background:#141a24;border:1px solid rgba(212,175,55,0.35);border-radius:14px;padding:32px;">'
            . '<h1 style="margin:0 0 12px;font-size:20px;color:#F0D060;">⏳ Muitas requisições em sequência</h1>'
            . '<p style="margin:0;font-size:14px;line-height:1.6;color:#cbd5e1;">Para manter a loja rápida e estável, aguarde <strong>' . $retryAfter . ' segundos</strong>. A página será recarregada automaticamente.</p>'
            . '</div></body></html>';

        return new Response($html, 429, $headers);
    }

    private function buildWaitingRoomResponse(bool $isGoodBot, int $retryAfter): Response
    {
        $headers = [
            'Retry-After'   => (string)$retryAfter,
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'X-Robots-Tag'  => 'noindex',
        ];

        if ($isGoodBot) {
            $headers['Content-Type'] = 'text/plain; charset=UTF-8';
            return new Response("Server busy. Please retry after {$retryAfter} seconds.", 503, $headers);
        }

        $headers['Content-Type'] = 'text/html; charset=UTF-8';
        $html = '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta http-equiv="refresh" content="' . $retryAfter . '"><title>Sala de Espera — Alta Demanda</title></head>'
            . '<body style="margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#0b0f17;color:#f1f5f9;font-family:system-ui,sans-serif;text-align:center;padding:24px;">'
            . '<div style="max-width:440px;background:#141a24;border:1px solid rgba(212,175,55,0.4);border-radius:14px;padding:32px;">'
            . '<h1 style="margin:0 0 12px;font-size:20px;color:#F0D060;">🛡️ Alta demanda no momento</h1>'
            . '<p style="margin:0;font-size:14px;line-height:1.6;color:#cbd5e1;">Você está na fila automática. Redirecionando para a loja em <strong>' . $retryAfter . ' segundos</strong>...</p>'
            . '</div></body></html>';

        return new Response($html, 503, $headers);
    }

    /**
     * Dispara alerta (ex.: e-mail ao lojista) respeitando cooldown em disco para evitar flood SMTP em rajadas.
     *
     * @param array<string, mixed> $context
     */
    private function notifyAlertWithCooldown(string $eventKey, array $context): void
    {
        if ($this->alertCallback === null) {
            return;
        }

        if ($this->ensureStorageDir()) {
            $safeKey = preg_replace('/[^a-z0-9_]/i', '', $eventKey) ?: 'alert';
            $cdFile = $this->storageDir . '/alert_cd_' . $safeKey . '.dat';
            $fp = @fopen($cdFile, 'c+');
            if ($fp !== false) {
                $shouldSend = false;
                if (@flock($fp, LOCK_EX)) {
                    $now = time();
                    $lastSent = (int)trim((string)stream_get_contents($fp));
                    if ($lastSent <= 0 || ($now - $lastSent) >= $this->alertCooldownSeconds) {
                        $shouldSend = true;
                        rewind($fp);
                        ftruncate($fp, 0);
                        fwrite($fp, (string)$now);
                        fflush($fp);
                    }
                    @flock($fp, LOCK_UN);
                }
                @fclose($fp);

                if (!$shouldSend) {
                    return;
                }
            }
        }

        try {
            ($this->alertCallback)($eventKey, $context);
        } catch (\Throwable $e) {
            // Nunca derruba a resposta 429/503 se o envio de e-mail falhar
        }
    }
}
