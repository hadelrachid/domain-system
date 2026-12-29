<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Core\Navigation\AdminMenuGrouper;
use PHPUnit\Framework\TestCase;

final class AdminMenuGrouperTest extends TestCase
{
    public function testGroupsMenusBySemanticCategoryAndRespectsExplicitGroup(): void
    {
        $menus = [
            ['title' => 'DomainDrop', 'url' => '/admin/dropship'],
            ['title' => 'DomainCommerce', 'submenu' => [['title' => 'Pedidos', 'url' => '/admin/commerce']]],
            ['title' => 'Identidade da Loja', 'url' => '/admin/store-customizer'],
            ['title' => 'Blog', 'url' => '/admin/blog'],
            ['title' => 'SEO & Metadados', 'url' => '/admin/seo'],
            ['title' => 'Temas', 'submenu' => [['title' => 'Gerenciar Temas', 'url' => '/admin/themes']]],
            ['title' => 'Módulos (Plugins)', 'url' => '/admin/plugins'],
            ['title' => 'DomainMail (SMTP)', 'url' => '/admin/mail'],
            ['title' => 'Controle de Acessos', 'url' => '/admin/acl'],
            ['title' => 'Plugin Custom', 'url' => '/admin/custom', 'group' => 'commerce'],
        ];

        $grouped = AdminMenuGrouper::group($menus);

        $this->assertSame(['commerce', 'content', 'appearance', 'system'], array_keys($grouped));
        $this->assertCount(4, $grouped['commerce']['items']);
        $this->assertCount(2, $grouped['content']['items']);
        $this->assertCount(2, $grouped['appearance']['items']);
        $this->assertCount(2, $grouped['system']['items']);
    }

    public function testHidesLegacyManualWhenDomainManualIsPresent(): void
    {
        $menusWithDomainManual = [
            ['title' => 'Manual de Instruções', 'url' => '/admin/manual'],
            ['title' => 'Central de Manuais', 'url' => '/admin/manuals'],
        ];

        $grouped = AdminMenuGrouper::group($menusWithDomainManual);
        $this->assertArrayHasKey('system', $grouped);
        $this->assertCount(1, $grouped['system']['items']);
        $this->assertSame('/admin/manuals', $grouped['system']['items'][0]['url']);

        // Sem DomainManual, o manual legado permanece visível
        $menusWithoutDomainManual = [
            ['title' => 'Manual de Instruções', 'url' => '/admin/manual'],
        ];
        $groupedLegacy = AdminMenuGrouper::group($menusWithoutDomainManual);
        $this->assertCount(1, $groupedLegacy['system']['items']);
        $this->assertSame('/admin/manual', $groupedLegacy['system']['items'][0]['url']);
    }

    public function testOmitsEmptyGroupsForRestrictedRoles(): void
    {
        $menus = [
            ['title' => 'Configurações', 'url' => '/admin/settings'],
        ];

        $grouped = AdminMenuGrouper::group($menus);
        $this->assertSame(['system'], array_keys($grouped));
    }
}
