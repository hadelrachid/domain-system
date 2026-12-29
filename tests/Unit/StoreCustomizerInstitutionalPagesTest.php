<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class StoreCustomizerInstitutionalPagesTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(\DomainSystem\Plugins\store_customizer\Controllers\StoreCustomizerPageController::class)) {
            $this->markTestSkipped('Plugin store_customizer ausente no ambiente core-isolated.');
        }
    }

    public function testDefaultInstitutionalTextsAutoFillStoreIdentityAndLegalInfo(): void
    {
        $dto = \DomainSystem\Plugins\store_customizer\DTO\StoreBrandConfigDto::fromArray([
            'store_name'          => 'Minha Loja Demo',
            'tagline'             => 'Tecnologia & Praticidade',
            'support_email'       => 'suporte@minhalojademo.com.br',
            'footer_legal_notice' => 'Minha Loja MEI — CNPJ 12.345.678/0001-99',
            'business_hours'      => 'Seg a Sáb, 08h às 19h',
        ]);

        $this->assertStringContainsString('Minha Loja Demo', $dto->resolvedAboutContent());
        $this->assertStringContainsString('CNPJ 12.345.678/0001-99', $dto->resolvedAboutContent());
        $this->assertStringContainsString('LGPD', $dto->resolvedPrivacyContent());
        $this->assertStringContainsString('suporte@minhalojademo.com.br', $dto->resolvedPrivacyContent());
        $this->assertStringContainsString('Código de Defesa do Consumidor', $dto->resolvedTermsContent());
        $this->assertStringContainsString('Seg a Sáb, 08h às 19h', $dto->resolvedTermsContent());
        $this->assertStringContainsString('Minha Loja Demo', $dto->resolvedContactIntro());
    }

    public function testCustomInstitutionalTextsOverrideDefaultsCleanly(): void
    {
        $dto = \DomainSystem\Plugins\store_customizer\DTO\StoreBrandConfigDto::fromArray([
            'store_name'           => 'Loja Custom',
            'about_page_content'   => 'Nossa história personalizada.',
            'privacy_page_content' => 'Política personalizada.',
            'terms_page_content'   => 'Termos personalizados.',
            'contact_page_intro'   => 'Fale com a gente!',
        ]);

        $this->assertSame('Nossa história personalizada.', $dto->resolvedAboutContent());
        $this->assertSame('Política personalizada.', $dto->resolvedPrivacyContent());
        $this->assertSame('Termos personalizados.', $dto->resolvedTermsContent());
        $this->assertSame('Fale com a gente!', $dto->resolvedContactIntro());
    }

    public function testInstitutionalPagesRenderDropstoreTemplatesWithEscapedContent(): void
    {
        $tmpFile = sys_get_temp_dir() . '/sc_pages_' . uniqid() . '.json';
        $repo = new \DomainSystem\Plugins\store_customizer\Repositories\AtomicJsonStoreBrandRepository($tmpFile);
        $repo->save(\DomainSystem\Plugins\store_customizer\DTO\StoreBrandConfigDto::fromArray([
            'store_name'          => 'Boutique Teste <script>alert(1)</script>',
            'support_email'       => 'contato@boutiqueteste.com',
            'whatsapp_number'     => '5511988887777',
            'footer_legal_notice' => 'Boutique Teste Ltda',
        ]));

        try {
            $provider = new \DomainSystem\Plugins\store_customizer\Services\StoreBrandContextProvider($repo);
            $session = $this->createMock(\DomainSystem\Core\Contracts\SessionManagerInterface::class);
            $session->method('getCsrfToken')->willReturn('tok_123');
            $session->method('get')->willReturn(null);

            $ctrl = new \DomainSystem\Plugins\store_customizer\Controllers\StoreCustomizerPageController(
                brandProvider: $provider,
                session: $session
            );
            $req = new \DomainSystem\Core\Http\Request();

            foreach (['about', 'privacy', 'terms', 'contact'] as $method) {
                $resp = $ctrl->{$method}($req);
                $this->assertSame(200, $resp->getStatusCode(), "Página {$method} deve retornar 200.");
                $html = (string)$resp->getContent();
                $this->assertStringNotContainsString('<script>alert(1)</script>', $html, "XSS deve ser escapado em {$method}.");
                $this->assertStringContainsString('Boutique Teste', $html);
            }
        } finally {
            @unlink($tmpFile);
        }
    }

    public function testSubmitContactDispatchesEmailViaDomainMailAndValidatesCsrf(): void
    {
        $tmpFile = sys_get_temp_dir() . '/sc_contact_' . uniqid() . '.json';
        $repo = new \DomainSystem\Plugins\store_customizer\Repositories\AtomicJsonStoreBrandRepository($tmpFile);
        $repo->save(\DomainSystem\Plugins\store_customizer\DTO\StoreBrandConfigDto::fromArray([
            'store_name'    => 'Loja Contato',
            'support_email' => 'atendimento@lojacontato.com',
        ]));

        try {
            $provider = new \DomainSystem\Plugins\store_customizer\Services\StoreBrandContextProvider($repo);
            $flashes = [];
            $session = $this->createMock(\DomainSystem\Core\Contracts\SessionManagerInterface::class);
            $session->method('getCsrfToken')->willReturn('valid_csrf');
            $session->method('set')->willReturnCallback(static function (string $k, mixed $v) use (&$flashes): void {
                $flashes[$k] = $v;
            });

            $sentTo = '';
            $mailer = $this->createMock(\DomainSystem\SystemApps\auth\Contracts\EmailSenderInterface::class);
            $mailer->expects($this->once())
                ->method('send')
                ->willReturnCallback(static function (string $to, string $subject, string $body) use (&$sentTo): void {
                    $sentTo = $to;
                });

            $ctrl = new \DomainSystem\Plugins\store_customizer\Controllers\StoreCustomizerPageController(
                brandProvider: $provider,
                session: $session,
                emailSender: $mailer
            );

            $req = new \DomainSystem\Core\Http\Request(request: [
                'csrf_token' => 'valid_csrf',
                'name'       => 'Maria Silva',
                'email'      => 'maria@exemplo.com',
                'subject'    => 'Dúvida sobre tamanho',
                'message'    => 'Olá, gostaria de saber as medidas da jaqueta tamanho M.',
            ]);

            $resp = $ctrl->submitContact($req);
            $this->assertSame(302, $resp->getStatusCode());
            $this->assertSame('atendimento@lojacontato.com', $sentTo);
            $this->assertArrayHasKey('contact_flash_success', $flashes);
        } finally {
            @unlink($tmpFile);
        }
    }

    private function resolveDropstoreThemeDir(): ?string
    {
        foreach ([
            DOMAIN_SYSTEM_ROOT . '/themes/dropstore_theme',
            DOMAIN_SYSTEM_ROOT . '/src/Plugins/flextheme/themes/dropstore_theme',
        ] as $dir) {
            if (is_dir($dir)) {
                return $dir;
            }
        }
        return null;
    }

    public function testDropstoreMainLayoutRendersCleanlyWithRealSeoManager(): void
    {
        if (!class_exists(\DomainSystem\Plugins\seo\Services\SeoManager::class)) {
            $this->markTestSkipped('Plugin seo ausente no ambiente core-isolated.');
        }

        $themeDir = $this->resolveDropstoreThemeDir();
        if ($themeDir === null || !is_file($themeDir . '/layouts/main.php')) {
            $this->markTestSkipped('Tema dropstore_theme ausente neste ambiente.');
        }

        $layoutPath = $themeDir . '/layouts/main.php';
        $seo = new \DomainSystem\Plugins\seo\Services\SeoManager();
        $content = '<section><h1>Conteúdo Teste</h1></section>';
        $layoutData = [
            'brand' => \DomainSystem\Plugins\store_customizer\DTO\StoreBrandConfigDto::fromArray([
                'store_name' => 'Loja Teste Layout',
            ])->toArray(),
            'origin_url' => 'http://localhost/domain-system',
            'request_path' => '/',
        ];

        ob_start();
        try {
            require $layoutPath;
            $html = (string)ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }

        $this->assertStringContainsString('<!DOCTYPE html>', $html);
        $this->assertStringContainsString('Loja Teste Layout', $html);
        $this->assertStringContainsString('Conteúdo Teste', $html);
    }

    public function testInstitutionalContentRendererSupportsMarkdownTextAndSanitizedHtml(): void
    {
        $md = "## Título Teste\n\nTexto com **negrito**, *itálico* e [link](https://exemplo.com).\n\n- Item 1\n- Item 2";
        $mdHtml = \DomainSystem\Plugins\store_customizer\Services\InstitutionalContentRenderer::render($md, 'markdown');
        $this->assertStringContainsString('<h2>Título Teste</h2>', $mdHtml);
        $this->assertStringContainsString('<strong>negrito</strong>', $mdHtml);
        $this->assertStringContainsString('<em>itálico</em>', $mdHtml);
        $this->assertStringContainsString('<ul><li>Item 1</li><li>Item 2</li></ul>', $mdHtml);
        $this->assertStringContainsString('href="https://exemplo.com"', $mdHtml);

        $plainHtml = \DomainSystem\Plugins\store_customizer\Services\InstitutionalContentRenderer::render("**não vira negrito**\n<script>alert(1)</script>", 'text');
        $this->assertStringContainsString('**não vira negrito**', $plainHtml);
        $this->assertStringNotContainsString('<script>', $plainHtml);

        $dirtyHtml = '<h2>Olá</h2><p onclick="alert(1)" style="position:fixed">Seguro</p><script>evil()</script><a/onclick="alert(2)" href=javascript:alert(1)>X</a>';
        $safeHtml = \DomainSystem\Plugins\store_customizer\Services\InstitutionalContentRenderer::render($dirtyHtml, 'html');
        $this->assertStringContainsString('<h2>Olá</h2>', $safeHtml);
        $this->assertStringNotContainsString('<script>', $safeHtml);
        $this->assertStringNotContainsString('onclick=', $safeHtml);
        $this->assertStringNotContainsString('style=', $safeHtml);
        $this->assertStringNotContainsString('javascript:', $safeHtml);
    }

    public function testDynamicSocialNetworkRowsParseCleanlyAndRenderSvgIconsInFooter(): void
    {
        $dto = \DomainSystem\Plugins\store_customizer\DTO\StoreBrandConfigDto::fromArray([
            'store_name'     => 'Loja Social',
            'social_network' => ['youtube', 'instagram', 'x', 'invalid_net'],
            'social_url'     => [
                'https://youtube.com/@lojasocial',
                'https://instagram.com/lojasocial',
                'https://x.com/lojasocial',
                'javascript:alert(1)',
            ],
        ]);

        $this->assertSame([
            'youtube'   => 'https://youtube.com/@lojasocial',
            'instagram' => 'https://instagram.com/lojasocial',
            'x'         => 'https://x.com/lojasocial',
        ], $dto->socialLinks);

        $themeDir = $this->resolveDropstoreThemeDir();
        if ($themeDir === null || !is_file($themeDir . '/partials/footer.php')) {
            $this->markTestSkipped('Tema dropstore_theme ausente neste ambiente.');
        }

        $layoutData = ['brand' => $dto->toArray()];
        ob_start();
        try {
            require $themeDir . '/partials/footer.php';
            $footerHtml = (string)ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }

        $this->assertStringContainsString('ds-social-youtube', $footerHtml);
        $this->assertStringContainsString('ds-social-instagram', $footerHtml);
        $this->assertStringContainsString('<svg viewBox="0 0 24 24"', $footerHtml);
    }

    public function testManualModuleIsAutoDiscoveredByPluginManualScanner(): void
    {
        $scanner = new \DomainSystem\Core\Manual\PluginManualScanner(DOMAIN_SYSTEM_ROOT);
        $modules = $scanner->discover();

        $this->assertArrayHasKey('store_customizer', $modules);
        $module = $modules['store_customizer'];

        $this->assertSame('/admin/store-customizer', $module->getAdminUrl());
        $this->assertCount(6, $module->getChecklistItems());

        $html = $module->renderContent('/domain-system');
        $this->assertStringContainsString('/domain-system/admin/store-customizer', $html);
        $this->assertStringContainsString('Store Customizer', $html);
        $this->assertStringContainsString('DOMDocument', $html);
    }
}
