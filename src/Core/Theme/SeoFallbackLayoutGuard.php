<?php

declare(strict_types=1);

namespace DomainSystem\Core\Theme;

use DomainSystem\Core\Contracts\EventDispatcherInterface;
use DomainSystem\Core\Contracts\NotificationManagerInterface;
use DomainSystem\Core\Contracts\SessionManagerInterface;
use DomainSystem\Core\Http\Request;
use DomainSystem\Core\Http\Response;
use DomainSystem\Core\Http\Responses\JsonResponse;
use Throwable;

/**
 * Guarda de Fallback Visual do Núcleo (ativado APENAS quando o plugin `seo` está desabilitado ou desarmado).
 *
 * - Se o plugin `seo` estiver ativo, `SeoMiddleware` já terá envelopado a resposta com `<html>` e
 *   este guarda retorna imediatamente sem tocar em nenhum arquivo estático (0 impacto no PageSpeed).
 * - Se o plugin `seo` falhar/desabilitar, envelopa o fragmento HTML no layout do tema ativo usando
 *   `FallbackSeoAssetContainer` (arquivos temporários em `public/assets/cache/fallback/`) e registra
 *   um alerta deduplicado no sininho de notificações do Admin.
 */
final class SeoFallbackLayoutGuard
{
    public function __construct(
        private readonly string $baseRoot,
        private readonly ?SessionManagerInterface $session = null,
        private readonly ?EventDispatcherInterface $events = null,
        private readonly ?NotificationManagerInterface $notifications = null
    ) {
    }

    public function wrapIfUnwrapped(Request $request, Response $response): Response
    {
        if ($this->shouldSkip($request, $response)) {
            return $response;
        }

        $content = $response->getContent();
        // Se já possui <html (ex.: SeoMiddleware rodou normalmente ou é página completa), sai imediatamente!
        if (trim($content) === '' || stripos($content, '<html') !== false) {
            return $response;
        }

        $siteState = new EnvSiteState();
        $themeName = $siteState->getActiveTheme();
        $resolver = new SafeThemeResolver([
            $this->baseRoot . '/themes',
            $this->baseRoot . '/src/Plugins/flextheme/themes',
        ]);
        $themeDir = $resolver->resolveThemePath($themeName);

        $mainLayout = file_exists($themeDir . '/layouts/main.php')
            ? $themeDir . '/layouts/main.php'
            : ($this->baseRoot . '/src/Plugins/flextheme/themes/default/layouts/main.php');

        if (!is_file($mainLayout)) {
            return $response;
        }

        $baseUrl = defined('BASE_URL') ? rtrim((string)BASE_URL, '/') : '';
        $seo = new FallbackSeoAssetContainer(
            fallbackCacheDir: $this->baseRoot . '/public/assets/cache/fallback',
            fallbackPublicUrl: $baseUrl . '/assets/cache/fallback'
        );

        $uri = strtok($request->uri(), '?') ?: '/';
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
        $originUrl = preg_match('#^https?://#i', $baseUrl)
            ? $baseUrl
            : ($host !== '' ? $scheme . '://' . $host . $baseUrl : $baseUrl);

        $isAdmin = false;
        if ($this->session !== null) {
            $role = strtolower((string)$this->session->get('user_role', ''));
            $isAdmin = in_array($role, ['admin', 'superadmin', 'super_admin'], true)
                || (bool)$this->session->get('is_admin', false)
                || (int)$this->session->get('admin_id', 0) > 0;
        }

        $layoutData = [
            'origin_url'        => $originUrl,
            'customer_id'       => $this->session !== null ? (int)$this->session->get('customer_id', 0) : 0,
            'customer_name'     => $this->session !== null ? (string)$this->session->get('customer_name', '') : '',
            'is_admin'          => $isAdmin,
            'csrf_token'        => $this->session !== null ? (string)$this->session->getCsrfToken() : '',
            'request_path'      => $uri,
            'current_cat'       => trim((string)$request->input('cat', '')),
            'current_q'         => trim((string)$request->input('q', '')),
            'current_sort'      => trim((string)$request->input('sort', '')),
            'current_dept_code' => '',
        ];

        if ($this->events !== null) {
            try {
                $filtered = $this->events->applyFilters('theme.layout.data', $layoutData, $themeName, $request);
                if (is_array($filtered)) {
                    $layoutData = $filtered;
                }
            } catch (Throwable $ignored) {
            }
        }

        $obLevel = ob_get_level();
        ob_start();
        try {
            include $mainLayout;
            $wrappedHtml = (string)ob_get_clean();
        } catch (Throwable $e) {
            while (ob_get_level() > $obLevel) {
                ob_end_clean();
            }
            error_log('[SeoFallbackLayoutGuard] Falha ao renderizar layout fallback: ' . $e->getMessage());
            return $response;
        }

        $this->notifyAdminBellOnce();

        $response->setContent($wrappedHtml);
        return $response;
    }

    private function shouldSkip(Request $request, Response $response): bool
    {
        if ($response instanceof JsonResponse) {
            return true;
        }

        $statusCode = $response->getStatusCode();
        if ($statusCode >= 300 && $statusCode < 400) {
            return true;
        }

        $uri = strtok($request->uri(), '?') ?: '/';
        foreach (['/admin', '/api', '/webhook', '/checkout/process', '/feed/', '/media/'] as $prefix) {
            if (str_starts_with($uri, $prefix)) {
                return true;
            }
        }
        if ($uri === '/sitemap.xml' || $uri === '/robots.txt') {
            return true;
        }

        $contentType = strtolower((string)$response->getHeader('Content-Type'));
        if ($contentType !== '' && !str_contains($contentType, 'text/html')) {
            return true;
        }
        foreach (['application/json', 'application/xml', 'text/xml', 'text/plain'] as $nonHtml) {
            if (str_contains($contentType, $nonHtml)) {
                return true;
            }
        }

        return false;
    }

    private function notifyAdminBellOnce(): void
    {
        if ($this->notifications === null) {
            return;
        }

        try {
            foreach ($this->notifications->getUnread() as $n) {
                if (($n['context']['code'] ?? '') === 'seo_fallback_active') {
                    return;
                }
            }

            $isDisarmed = $this->isSeoDisarmed();
            $message = $isDisarmed
                ? '⚠️ Plugin SEO foi desarmado pelo Disjuntor! O site entrou em modo de fallback visual temporário (CSS/JS) para não ficar sem layout. Rearme o plugin SEO no Painel de Supervisão.'
                : '⚠️ Plugin SEO está desabilitado. O site está operando em modo de fallback visual temporário (CSS/JS) — ative o plugin SEO para restaurar minificação e otimização PageSpeed.';

            $this->notifications->push(
                message: $message,
                type: 'warning',
                source: 'Disjuntor / Fallback Visual',
                context: [
                    'code'     => 'seo_fallback_active',
                    'plugin'   => 'seo',
                    'disarmed' => $isDisarmed,
                    'url'      => '/admin/plugins',
                ]
            );
        } catch (Throwable $ignored) {
        }
    }

    private function isSeoDisarmed(): bool
    {
        foreach ([
            $this->baseRoot . '/config/disarmed.json',
            $this->baseRoot . '/temp/disarmed.json',
        ] as $path) {
            if (!is_file($path)) {
                continue;
            }
            $data = json_decode((string)@file_get_contents($path), true);
            if (is_array($data) && isset($data['seo'])) {
                return true;
            }
        }
        return false;
    }
}
