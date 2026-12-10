<?php

declare(strict_types=1);

namespace DomainSystem\Core\Error;

use Throwable;

class ErrorRenderer
{
    public function render(Throwable $e, ?string $disarmedPlugin = null, bool $terminate = true): void
    {
        $appEnv = strtolower(trim((string)($_ENV['APP_ENV'] ?? (getenv('APP_ENV') ?: 'production'))));
        $appDebugRaw = strtolower(trim((string)($_ENV['APP_DEBUG'] ?? (getenv('APP_DEBUG') ?: 'false'))));
        $isDebug = in_array($appDebugRaw, ['1', 'true', 'yes', 'on'], true) || $appEnv === 'development';

        $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
            && strtolower((string)$_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

        if (!headers_sent()) {
            http_response_code(500);
            header($isAjax ? 'Content-Type: application/json; charset=UTF-8' : 'Content-Type: text/html; charset=UTF-8');
        }

        if ($isAjax) {
            $payload = [
                'error'    => true,
                'message'  => 'Erro interno.',
                'disarmed' => $disarmedPlugin,
            ];
            if ($isDebug) {
                $payload['details'] = $e->getMessage();
            }
            echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($terminate) {
                exit;
            }
            return;
        }

        $message = htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
        $file = htmlspecialchars($e->getFile(), ENT_QUOTES, 'UTF-8');
        $line = $e->getLine();

        // Limpa buffers abertos apenas em renderização terminal HTTP (evita fechar buffers do PHPUnit/shutdown)
        if ($terminate) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
        }

        $scriptName = (string)($_SERVER['SCRIPT_NAME'] ?? '');
        $baseUrl = defined('BASE_URL') ? (string)BASE_URL : ($scriptName === '/' ? '' : dirname($scriptName));
        $baseUrl = rtrim(str_replace('\\', '/', $baseUrl), '/');
        $adminUrl = htmlspecialchars(($baseUrl === '/' || $baseUrl === '') ? '/admin' : ($baseUrl . '/admin'), ENT_QUOTES, 'UTF-8');

        $disarmedHtml = '';
        if ($disarmedPlugin !== null && $disarmedPlugin !== '') {
            $safePlugin = htmlspecialchars($disarmedPlugin, ENT_QUOTES, 'UTF-8');
            $disarmedHtml = "<div style=\"background: #fff3cd; color: #856404; padding: 15px; border-radius: 6px; margin-bottom: 20px; border-left: 5px solid #ffeeba;\">
                <strong>⚡ DISJUNTOR ATIVADO:</strong> O plugin <code>{$safePlugin}</code> causou uma sobrecarga no sistema e foi <b>desconectado automaticamente</b> para salvar o núcleo. O sistema já pode ser reiniciado com segurança.
            </div>";
        }

        $detailsHtml = $isDebug
            ? "<div class=\"details\">
                    <div style=\"margin-bottom: 8px;\"><span class=\"highlight\">Ocorrência:</span> {$message}</div>
                    <div style=\"margin-bottom: 8px;\"><span class=\"highlight\">Arquivo:</span> {$file}</div>
                    <div><span class=\"highlight\">Linha:</span> {$line}</div>
                </div>"
            : "<div class=\"details\">
                    <div>Ocorreu uma falha interna inesperada. Os detalhes técnicos foram ocultados por segurança e registrados no Painel de Supervisão.</div>
                </div>";

        echo <<<HTML
        <!DOCTYPE html>
        <html lang="pt-BR">
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <title>Domain-System - Proteção de Núcleo</title>
            <style>
                body { font-family: -apple-system, system-ui, sans-serif; background: #1d2327; color: #f0f0f1; margin:0; padding: 40px 20px; display: flex; justify-content: center; }
                .container { max-width: 800px; width: 100%; background: #fff; color: #1d2327; padding: 40px; border-radius: 8px; box-shadow: 0 10px 30px rgba(0,0,0,0.5); border-top: 6px solid #d63638; }
                h1 { color: #d63638; margin-top: 0; font-size: 24px; display: flex; align-items: center; gap: 10px; }
                .description { font-size: 16px; color: #50575e; margin-bottom: 25px; line-height: 1.5; }
                .details { background: #f6f7f7; padding: 20px; border-radius: 6px; font-family: Consolas, monospace; overflow-x: auto; font-size: 14px; line-height: 1.6; border: 1px solid #dcdcde; margin-bottom: 20px;}
                .highlight { color: #2271b1; font-weight: 600; }
                .footer { margin-top:30px; font-size:13px; color:#8c8f94; border-top: 1px solid #dcdcde; padding-top: 20px; }
                .btn { display:inline-block; margin-top:10px; padding:12px 24px; background:#2271b1; color:#fff; text-decoration:none; border-radius:3px; font-weight: 600; transition: background 0.2s; font-size: 15px; }
                .btn:hover { background: #135e96; }
                .btn-success { background: #00a32a; }
                .btn-success:hover { background: #008a20; }
            </style>
        </head>
        <body>
            <div class="container">
                <h1>
                    <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>
                    Falha de Núcleo Interceptada
                </h1>

                {$disarmedHtml}

                <p class="description">O erro foi isolado e registrado no painel de Supervisão (Erros).</p>

                {$detailsHtml}

                <a href="{$adminUrl}" class="btn btn-success">🔄 Recarregar Sistema Seguro</a>

                <div class="footer">
                    Apenas desenvolvedores ou administradores podem visualizar o diagnóstico completo no Painel Admin.
                </div>
            </div>
        </body>
        </html>
        HTML;

        if ($terminate) {
            exit;
        }
    }
}
