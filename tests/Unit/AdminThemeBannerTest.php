<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Core\Contracts\EventDispatcherInterface;
use DomainSystem\Core\Contracts\SessionManagerInterface;
use DomainSystem\Core\Contracts\ThemeManagerInterface;
use DomainSystem\Core\Http\Request;
use DomainSystem\Core\Plugin\PluginManager;
use DomainSystem\Core\Theme\ShortcodeManager;
use DomainSystem\SystemApps\SystemAdmin\Controllers\AdminController;
use PHPUnit\Framework\TestCase;

final class AdminThemeBannerTest extends TestCase
{
    private function makeController(): AdminController
    {
        return new AdminController(
            manager: $this->createMock(PluginManager::class),
            theme: $this->createMock(ThemeManagerInterface::class),
            shortcodes: new ShortcodeManager(),
            dispatcher: $this->createMock(EventDispatcherInterface::class),
            session: $this->createMock(SessionManagerInterface::class)
        );
    }

    public function testRejectsInvalidThemeSlugsAndPathTraversal(): void
    {
        $ctrl = $this->makeController();

        $resp1 = $ctrl->themeBanner(new Request(['theme' => '../etc/passwd']));
        $this->assertSame(400, $resp1->getStatusCode());

        $resp2 = $ctrl->themeBanner(new Request(['theme' => '']));
        $this->assertSame(400, $resp2->getStatusCode());

        $resp3 = $ctrl->themeBanner(new Request(['theme' => 'tema_inexistente_xyz']));
        $this->assertSame(404, $resp3->getStatusCode());
    }

    public function testServesPngBannerForDropstoreAndRachiddThemesWhenPresent(): void
    {
        $hasDropstore = is_file(DOMAIN_SYSTEM_ROOT . '/themes/dropstore_theme/assets/banner.png')
            || is_file(DOMAIN_SYSTEM_ROOT . '/src/Plugins/flextheme/themes/dropstore_theme/assets/banner.png');
        if (!$hasDropstore) {
            $this->markTestSkipped('Tema dropstore_theme ausente no ambiente core-isolated.');
        }

        $ctrl = $this->makeController();
        $resp = $ctrl->themeBanner(new Request(['theme' => 'dropstore_theme']));
        $this->assertSame(200, $resp->getStatusCode());
        $this->assertSame('image/png', $resp->getHeader('Content-Type'));
        $this->assertNotEmpty($resp->getContent());
    }

    public function testDeleteThemeBlocksActiveLiveThemeAndVitalCoreThemes(): void
    {
        $activator = $this->createMock(\DomainSystem\Core\Contracts\ThemeActivatorInterface::class);
        $activator->method('getActiveTheme')->willReturn('rachidd_store');

        $flashes = [];
        $session = $this->createMock(SessionManagerInterface::class);
        $session->method('setFlash')->willReturnCallback(function (string $type, string $msg) use (&$flashes): void {
            $flashes[] = [$type, $msg];
        });

        $ctrl = new AdminController(
            manager: $this->createMock(PluginManager::class),
            theme: $this->createMock(ThemeManagerInterface::class),
            shortcodes: new ShortcodeManager(),
            dispatcher: $this->createMock(EventDispatcherInterface::class),
            session: $session,
            themeActivator: $activator
        );

        // 1. Não pode excluir tema ativo no ar
        $respActive = $ctrl->deleteTheme(new Request([], ['theme_folder' => 'rachidd_store']));
        $this->assertSame(302, $respActive->getStatusCode());
        $this->assertSame('error', $flashes[0][0]);
        $this->assertStringContainsString('ativo no ar', $flashes[0][1]);

        // 2. Não pode excluir tema vital do sistema
        $respVital = $ctrl->deleteTheme(new Request([], ['theme_folder' => 'default']));
        $this->assertSame(302, $respVital->getStatusCode());
        $this->assertSame('error', $flashes[1][0]);
        $this->assertStringContainsString('vitais', $flashes[1][1]);
    }
}
