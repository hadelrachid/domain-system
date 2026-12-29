<?php

declare(strict_types=1);

namespace DomainSystem\Core\Navigation;

/**
 * Organiza os itens do hook `admin.menu` em grupos semânticos limpos para a Sidebar do Cockpit.
 * 100% retrocompatível: plugins podem declarar `'group'` explicitamente ou são classificados por rota.
 */
final class AdminMenuGrouper
{
    /**
     * @return array<string, array{key: string, label: string, icon: string}>
     */
    public static function definitions(): array
    {
        return [
            'commerce'   => ['key' => 'commerce',   'label' => 'Loja & Vendas',          'icon' => '🛒'],
            'content'    => ['key' => 'content',    'label' => 'Conteúdo & Crescimento', 'icon' => '✍️'],
            'appearance' => ['key' => 'appearance', 'label' => 'Aparência & Extensões',  'icon' => '🧩'],
            'system'     => ['key' => 'system',     'label' => 'Sistema & Suporte',      'icon' => '⚙️'],
        ];
    }

    /**
     * Agrupa os itens de menu e oculta automaticamente o `/admin/manual` legado
     * quando o plugin `DomainManual` (`/admin/manuals`) estiver presente.
     *
     * @param array<int, array<string, mixed>> $menus
     * @return array<string, array{key: string, label: string, icon: string, items: array<int, array<string, mixed>>}>
     */
    public static function group(array $menus): array
    {
        $hasDomainManual = self::hasRoute($menus, '/admin/manuals');

        $groups = [];
        foreach (self::definitions() as $key => $meta) {
            $groups[$key] = [
                'key'   => $meta['key'],
                'label' => $meta['label'],
                'icon'  => $meta['icon'],
                'items' => [],
            ];
        }

        foreach ($menus as $menu) {
            if (!is_array($menu)) {
                continue;
            }

            $url = self::normalizeRoute((string)($menu['url'] ?? ''));
            if ($hasDomainManual && $url === '/admin/manual') {
                continue;
            }

            $groupKey = self::resolveGroupKey($menu);
            $groups[$groupKey]['items'][] = $menu;
        }

        // Remove grupos vazios (ex.: perfis restritos como manager/receptionist)
        return array_filter(
            $groups,
            static fn (array $g): bool => !empty($g['items'])
        );
    }

    /**
     * @param array<string, mixed> $menu
     */
    public static function resolveGroupKey(array $menu): string
    {
        $explicit = strtolower(trim((string)($menu['group'] ?? '')));
        if (isset(self::definitions()[$explicit])) {
            return $explicit;
        }

        $urls = [];
        if (!empty($menu['url'])) {
            $urls[] = self::normalizeRoute((string)$menu['url']);
        }
        if (!empty($menu['submenu']) && is_array($menu['submenu'])) {
            foreach ($menu['submenu'] as $sub) {
                if (is_array($sub) && !empty($sub['url'])) {
                    $urls[] = self::normalizeRoute((string)$sub['url']);
                }
            }
        }

        $haystack = strtolower(implode(' ', $urls) . ' ' . (string)($menu['title'] ?? ''));

        foreach (['/admin/dropship', '/admin/commerce', '/admin/store-customizer', '/admin/sandbox', 'dropship', 'commerce', 'identidade da loja'] as $needle) {
            if (str_contains($haystack, $needle)) {
                return 'commerce';
            }
        }

        foreach (['/admin/blog', '/admin/pages', '/admin/media', '/admin/academy', '/admin/seo', '/admin/multilang', '/admin/analytics', '/admin/cookies', 'páginas', 'idiomas', 'academy'] as $needle) {
            if (str_contains($haystack, $needle)) {
                return 'content';
            }
        }

        foreach (['/admin/themes', '/admin/menus', '/admin/plugins', '/admin/marketplace', 'temas', 'módulos (plugins)', 'loja de plugins', 'loja de temas'] as $needle) {
            if (str_contains($haystack, $needle)) {
                return 'appearance';
            }
        }

        return 'system';
    }

    /**
     * @param array<int, array<string, mixed>> $menus
     */
    private static function hasRoute(array $menus, string $target): bool
    {
        foreach ($menus as $menu) {
            if (!is_array($menu)) {
                continue;
            }
            if (self::normalizeRoute((string)($menu['url'] ?? '')) === $target) {
                return true;
            }
            if (!empty($menu['submenu']) && is_array($menu['submenu'])) {
                foreach ($menu['submenu'] as $sub) {
                    if (is_array($sub) && self::normalizeRoute((string)($sub['url'] ?? '')) === $target) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    private static function normalizeRoute(string $url): string
    {
        $path = parse_url(trim($url), PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            return '';
        }
        return '/' . trim(strtolower($path), '/');
    }
}
