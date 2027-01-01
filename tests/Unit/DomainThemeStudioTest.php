<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_mcp\DTO\McpAuthContext;
use DomainSystem\Plugins\domain_theme_studio\Mcp\ThemeBuildFromBlueprintTool;
use DomainSystem\Plugins\domain_theme_studio\Mcp\ThemeGetArchitectureSpecTool;
use DomainSystem\Plugins\domain_theme_studio\Mcp\ThemeListInstalledTool;
use DomainSystem\Plugins\domain_theme_studio\Mcp\ThemeValidateAndPreviewTool;
use DomainSystem\Plugins\domain_theme_studio\Mcp\ThemeWriteFileTool;
use DomainSystem\Plugins\domain_theme_studio\Services\ThemeArchitectureSpecProvider;
use DomainSystem\Plugins\domain_theme_studio\Services\ThemeBlueprintCompilerService;
use DomainSystem\Plugins\domain_theme_studio\Services\ThemeCodeSecurityGuard;
use DomainSystem\Plugins\domain_theme_studio\Services\ThemeDraftWorkspaceService;
use DomainSystem\Plugins\domain_theme_studio\Services\ThemeSmokeValidatorService;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DomainThemeStudioTest extends TestCase
{
    private string $tmpRoot = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(ThemeCodeSecurityGuard::class) || !class_exists(McpAuthContext::class)) {
            $this->markTestSkipped('Plugin domain_theme_studio ou domain_mcp ausente no ambiente core-isolated.');
        }

        $this->tmpRoot = sys_get_temp_dir() . '/ds_theme_studio_test_' . bin2hex(random_bytes(4));
        mkdir($this->tmpRoot . '/themes', 0775, true);
    }

    protected function tearDown(): void
    {
        if ($this->tmpRoot !== '' && is_dir($this->tmpRoot)) {
            $this->removeDir($this->tmpRoot);
        }
        parent::tearDown();
    }

    public function testSecurityGuardBlocksRcePathTraversalActiveThemeAndSvgXss(): void
    {
        $guard = new ThemeCodeSecurityGuard();

        $dangerousPayloads = [
            'templates/evil.php' => '<?php exec("whoami"); ?>',
            'templates/ev2.php'  => '<?php eval("echo 1;"); ?>',
            'templates/ev3.php'  => '<?php $db = new \PDO("sqlite::memory:"); ?>',
            'templates/ev4.php'  => '<?php echo $_GET["cmd"]; ?>',
            'templates/ev5.php'  => '<?php $x = `ls -la`; ?>',
            'templates/ev6.php'  => '<?php file_put_contents("a.php", "x"); ?>',
            '../.env'            => 'ACTIVE_THEME=evil',
            '.htaccess'          => 'RewriteEngine On',
            'payload.phar'       => 'binary',
            'assets/icon.svg'    => '<svg onload="alert(1)"><script>alert(1)</script></svg>',
        ];

        foreach ($dangerousPayloads as $path => $content) {
            $blocked = false;
            try {
                $guard->validateFile($path, $content);
            } catch (InvalidArgumentException) {
                $blocked = true;
            }
            $this->assertTrue($blocked, "Payload perigoso deveria ter sido bloqueado: {$path}");
        }

        // Bloqueia slugs reservados
        $this->expectException(InvalidArgumentException::class);
        $guard->assertValidSlug('admin');
    }

    public function testWorkspaceBlocksEditingActiveProductionTheme(): void
    {
        $guard = new ThemeCodeSecurityGuard();
        $workspace = new ThemeDraftWorkspaceService(
            guard: $guard,
            rootDir: $this->tmpRoot,
            activeThemeResolver: static fn (): string => 'dropstore_theme'
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ATIVO em produção');
        $workspace->writeFile('dropstore_theme', 'assets/css/theme.css', 'body{color:red;}');
    }

    public function testLegoBlueprintCompilesPizzeriaThemeAndPassesSmokeValidator(): void
    {
        $guard = new ThemeCodeSecurityGuard();
        $workspace = new ThemeDraftWorkspaceService(
            guard: $guard,
            rootDir: $this->tmpRoot,
            activeThemeResolver: static fn (): string => 'dropstore_theme'
        );
        $compiler = new ThemeBlueprintCompilerService($workspace, $guard);
        $validator = new ThemeSmokeValidatorService($workspace, $guard);
        $specProvider = new ThemeArchitectureSpecProvider($this->tmpRoot);

        $ctx = new McpAuthContext(
            tokenId: 'tok_studio_test',
            label: 'Gemini Studio',
            scopes: ['themes:read', 'themes:write']
        );

        $spec = (new ThemeGetArchitectureSpecTool($specProvider))->execute([], $ctx);
        $this->assertSame('domain_theme.blueprint.v1', $spec['schema']);
        $this->assertArrayHasKey('menu_cardapio', $spec['lego_catalog']['sections']);

        $buildRes = (new ThemeBuildFromBlueprintTool($compiler))->execute([
            'blueprint' => [
                'slug'        => 'pizzaria-bella-napoli',
                'title'       => 'Pizzaria Bella Napoli',
                'description' => 'Pizzas artesanais no forno a lenha com entrega rápida.',
                'niche'       => 'delivery',
                'tokens'      => ['mode' => 'light', 'primary' => '#d9381e', 'accent' => '#f59e0b'],
                'header'      => [
                    'variant'   => 'delivery',
                    'cta_label' => 'Pedir Agora',
                    'cta_url'   => '#cardapio',
                    'menu'      => [
                        ['label' => 'Cardápio', 'url' => '#cardapio'],
                        ['label' => 'Contato', 'url' => '#contato'],
                    ],
                ],
                'sections'    => [
                    [
                        'type'      => 'hero_banner',
                        'badge'     => 'Forno a Lenha',
                        'title'     => 'A Melhor Pizza Artesanal da Cidade',
                        'subtitle'  => 'Massa de fermentação natural 48h e ingredientes italianos.',
                        'cta_label' => 'Ver Cardápio',
                        'cta_url'   => '#cardapio',
                    ],
                    [
                        'type'            => 'menu_cardapio',
                        'title'           => 'Cardápio Delivery',
                        'whatsapp_number' => '5511999998888',
                        'categories'      => [
                            [
                                'name'  => 'Tradicionais',
                                'items' => [
                                    ['name' => 'Margherita', 'description' => 'Molho pelati, mozzarella e manjericão.', 'price' => 'R$ 54,90', 'badge' => 'Mais Pedida'],
                                ],
                            ],
                        ],
                    ],
                    [
                        'type'  => 'custom_html',
                        'title' => 'Aviso Especial',
                        'html'  => '<p onclick="evil()">Frete grátis acima de R$ 90!</p><script>alert(1)</script>',
                    ],
                    [
                        'type'    => 'contact_info',
                        'address' => 'Rua das Palmeiras, 120',
                        'hours'   => 'Ter a Dom • 18h às 23h',
                    ],
                ],
            ],
        ], $ctx);

        $this->assertTrue($buildRes['success']);
        $this->assertSame('draft', $buildRes['status']);
        $this->assertFalse($buildRes['is_active']);
        $this->assertContains('partials/header.php', $buildRes['files_written']);
        $this->assertContains('partials/footer.php', $buildRes['files_written']);
        $this->assertContains('templates/home.php', $buildRes['files_written']);

        // Garante que custom_html foi sanitizado (sem <script> e sem onclick)
        $homeCode = (string)file_get_contents($this->tmpRoot . '/themes/pizzaria-bella-napoli/templates/home.php');
        $this->assertStringNotContainsString('<script>', $homeCode);
        $this->assertStringNotContainsString('onclick=', $homeCode);
        $this->assertStringContainsString('Frete grátis acima de R$ 90!', $homeCode);

        // Valida via Smoke Validator Tool
        $valRes = (new ThemeValidateAndPreviewTool($validator))->execute(['slug' => 'pizzaria-bella-napoli'], $ctx);
        $this->assertTrue($valRes['valid'], 'Erros: ' . implode('; ', $valRes['errors'] ?? []));
        $this->assertSame('pass', $valRes['checks']['smoke_render']);
        $this->assertSame('pass', $valRes['checks']['responsive_css']);
        $this->assertStringContainsString('/admin/themes/preview?theme=pizzaria-bella-napoli', $valRes['preview_url']);

        // Lista instalados confirma que rascunho aparece como editável e inativo
        $listRes = (new ThemeListInstalledTool($workspace))->execute([], $ctx);
        $this->assertSame(1, $listRes['count']);
        $this->assertTrue($listRes['themes'][0]['is_editable_draft']);

        // Escrita pontual segura em CSS via ThemeWriteFileTool
        $writeRes = (new ThemeWriteFileTool($workspace))->execute([
            'slug'    => 'pizzaria-bella-napoli',
            'path'    => 'assets/css/extra.css',
            'content' => '.pizza-highlight { color: #d9381e; }',
        ], $ctx);
        $this->assertTrue($writeRes['ok']);
        $this->assertSame(64, strlen($writeRes['sha256']));
    }

    private function removeDir(string $dir): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
