<?php

declare(strict_types=1);

namespace DomainSystem\Core\Routing\Middlewares;

use Closure;
use DomainSystem\Core\Contracts\MiddlewareInterface;
use DomainSystem\Core\Contracts\SessionManagerInterface;
use DomainSystem\Core\Http\Request;
use DomainSystem\Core\Http\Response;
use DomainSystem\Core\Http\Responses\JsonResponse;

/**
 * ────────────────────────────────────────────────────────────────────────────
 * CLASSE: CsrfMiddleware
 * ────────────────────────────────────────────────────────────────────────────
 * SRP: Sua ÚNICA responsabilidade é evitar ataques de formulários cruzados (CSRF).
 */
class CsrfMiddleware implements MiddlewareInterface
{
    private SessionManagerInterface $session;

    public function __construct(SessionManagerInterface $session)
    {
        $this->session = $session;
    }

    public function handle(Request $request, Closure $next, array $routeConfig = []): mixed
    {
        // Apenas aplica validação CSRF para requisições de mutação
        if (!in_array(strtoupper($request->method()), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $next($request); // Deixa passar GET, HEAD, OPTIONS
        }

        // Isenção explícita configurada na rota (ex.: webhooks assinados por HMAC)
        if (!empty($routeConfig['csrf_exempt'])) {
            return $next($request);
        }

        // API Routing e CSRF: O Escudo Anti-CSRF
        $uri = (string)strtok($request->uri(), '?');
        if (str_starts_with($uri, '/api/') || str_starts_with($uri, '/webhook/')) {
            $authRequirements = $routeConfig['capabilities'] ?? $routeConfig['roles'] ?? [];
            if (empty($authRequirements) && empty($routeConfig['csrf_required'])) {
                return $next($request);
            }
        }

        // Recupera token EXCLUSIVAMENTE do corpo POST/JSON ou cabeçalho X-CSRF-Token (nunca de $_GET / query string)
        $rawToken = $request->request['csrf_token'] ?? ($request->request['_csrf'] ?? null);
        if (!is_string($rawToken) || trim($rawToken) === '') {
            $headerToken = $request->header('X-CSRF-Token');
            if (is_string($headerToken) && trim($headerToken) !== '') {
                $rawToken = $headerToken;
            } elseif (isset($_SERVER['HTTP_X_CSRF_TOKEN']) && is_string($_SERVER['HTTP_X_CSRF_TOKEN'])) {
                $rawToken = $_SERVER['HTTP_X_CSRF_TOKEN'];
            }
        }

        $token = is_string($rawToken) ? $rawToken : '';

        if (!$this->session->validateCsrfToken($token)) {
            $sanitizeLog = static fn (string $v): string => preg_replace('/[\r\n\t\0]+/', ' ', $v) ?: '';
            $ip = $sanitizeLog((string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
            $safeUri = $sanitizeLog($request->uri());
            $safeMethod = $sanitizeLog($request->method());
            $tokenPresent = $token === '' ? 'no' : 'yes';

            if (defined('DOMAIN_SYSTEM_ROOT')) {
                $logDir = DOMAIN_SYSTEM_ROOT . '/temp';
                if (!is_dir($logDir)) {
                    @mkdir($logDir, 0755, true);
                }
                $logFile = $logDir . '/csrf_debug.log';
                if (is_file($logFile) && (@filesize($logFile) ?: 0) > 2 * 1024 * 1024) {
                    @rename($logFile, $logFile . '.old');
                }
                @file_put_contents(
                    $logFile,
                    date('Y-m-d H:i:s') . " - CSRF Failed. route={$safeUri} method={$safeMethod} IP={$ip} token_present={$tokenPresent}\n",
                    FILE_APPEND | LOCK_EX
                );
            }

            $accept = strtolower((string)($request->header('Accept') ?? ($_SERVER['HTTP_ACCEPT'] ?? '')));
            $contentType = strtolower((string)($request->header('Content-Type') ?? ($_SERVER['CONTENT_TYPE'] ?? '')));
            $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string)$_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
                || str_starts_with($uri, '/api/')
                || str_starts_with($uri, '/checkout/')
                || str_contains($accept, 'application/json')
                || str_contains($contentType, 'application/json');

            if ($isAjax) {
                return new JsonResponse([
                    'success' => false,
                    'error'   => 'csrf',
                    'message' => 'Sessão de segurança expirada. Recarregue a tela.',
                ], 403);
            }

            $html = "<div style='font-family: sans-serif; padding: 40px; max-width: 600px; margin: 0 auto; text-align: center;'>"
                . "<h2 style='color: #d63638;'><i class='fas fa-shield-alt'></i> Acesso Negado 🛑 (CSRF)</h2>"
                . "<p style='font-size: 16px; color: #3c434a;'>Sua requisição foi bloqueada por motivos de segurança (Token Inválido ou Expirado).</p>"
                . "<div style='background: #f0f6fc; border-left: 4px solid #72aee6; padding: 15px; margin: 20px 0; text-align: left;'>"
                . "<strong>Por que isso aconteceu?</strong><br>Sua sessão pode ter expirado por inatividade ou você fez login em outra aba. O formulário que você tentou enviar continha uma credencial de segurança desatualizada."
                . "</div>"
                . "<p style='font-weight: bold; color: #d63638;'>⚠️ IMPORTANTE: Após clicar em voltar, você DEVE recarregar a página (F5) para obter um novo token de segurança antes de tentar novamente!</p>"
                . "<button onclick='window.history.back()' style='background: #2271b1; color: white; border: none; padding: 10px 20px; font-size: 16px; border-radius: 4px; cursor: pointer; margin-top: 15px;'>⬅️ Voltar</button>"
                . "</div>";

            return new Response($html, 403);
        }

        return $next($request);
    }
}
