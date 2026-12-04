<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Regressão: garante que o tema `rachidd_store` renderiza sem erros fatais
 * mesmo em instalações limpas do Domain-System onde plugins opcionais Ring 3
 * (como `domain_drop`) ainda não foram instalados.
 */
final class RachiddStoreThemeDecouplingTest extends TestCase
{
    private string $themeDir;

    protected function setUp(): void
    {
        $this->themeDir = dirname(__DIR__, 2) . '/src/Plugins/flextheme/themes/rachidd_store';
        if (!is_dir($this->themeDir)) {
            $this->markTestSkipped('Tema rachidd_store não instalado localmente.');
        }
    }

    /**
     * Executa um script PHP em processo isolado (sem autoloader de plugins)
     * para garantir 100% de desacoplamento em instalações limpas.
     *
     * @return array{exitCode: int, output: string}
     */
    private function runIsolatedPhp(string $phpBody, string $targetFile): array
    {
        $tmpScript = tempnam(sys_get_temp_dir(), 'ds_theme_test_');
        $this->assertNotFalse($tmpScript);
        $scriptPath = $tmpScript . '.php';
        @unlink($tmpScript);
        file_put_contents($scriptPath, "<?php\n" . $phpBody);

        try {
            $cmd = sprintf(
                '%s %s %s 2>&1',
                escapeshellarg(PHP_BINARY),
                escapeshellarg($scriptPath),
                escapeshellarg($targetFile)
            );
            $output = [];
            $exitCode = 0;
            exec($cmd, $output, $exitCode);

            return [
                'exitCode' => $exitCode,
                'output'   => trim(implode("\n", $output)),
            ];
        } finally {
            @unlink($scriptPath);
        }
    }

    public function testHeaderRendersWithoutDomainDropLoaded(): void
    {
        $headerFile = $this->themeDir . '/partials/header.php';
        $this->assertFileExists($headerFile);

        $result = $this->runIsolatedPhp(<<<'PHP'
$_SERVER['REQUEST_URI'] = '/?cat=Eletronicos';
$_GET['cat'] = 'Eletronicos';
define('BASE_URL', 'https://example.test');
ob_start();
require $argv[1];
$html = ob_get_clean();
if (strpos($html, 'Rastrear') === false) {
    fwrite(STDERR, "Header HTML incompleto\n");
    exit(2);
}
echo 'OK';
PHP, $headerFile);

        $this->assertSame(0, $result['exitCode'], 'header.php falhou sem domain_drop: ' . $result['output']);
        $this->assertSame('OK', $result['output']);
    }

    public function testHomeTemplateRendersWithInlineBrazilFlagWithoutDomainDropLoaded(): void
    {
        $homeFile = $this->themeDir . '/templates/home.php';
        $this->assertFileExists($homeFile);

        $result = $this->runIsolatedPhp(<<<'PHP'
$_SERVER['REQUEST_URI'] = '/';
define('BASE_URL', 'https://example.test');
ob_start();
require $argv[1];
$html = ob_get_clean();
if (strpos($html, 'aria-label="Bandeira do Brasil"') === false) {
    fwrite(STDERR, "Bandeira SVG fallback ausente no home.php\n");
    exit(2);
}
if (strpos($html, 'Curadoria Especializada') === false || strpos($html, 'Brasil &amp; Global') === false) {
    fwrite(STDERR, "Conteudo esperado ausente no home.php\n");
    exit(3);
}
echo 'OK';
PHP, $homeFile);

        $this->assertSame(0, $result['exitCode'], 'home.php falhou sem domain_drop: ' . $result['output']);
        $this->assertSame('OK', $result['output']);
    }

    public function testHomeTemplateOmitsInventedClaimsForMinimalCardAndRendersErrorState(): void
    {
        $homeFile = $this->themeDir . '/templates/home.php';
        $this->assertFileExists($homeFile);

        $result = $this->runIsolatedPhp(<<<'PHP'
$_SERVER['REQUEST_URI'] = '/';
define('BASE_URL', 'https://example.test');
$homeData = [
    'storefront' => [
        'state' => 'ok',
        'cycle' => ['seconds_remaining' => 120, 'formatted_remaining' => '00:02:00'],
        'cards' => [[
            'id'           => 55,
            'title'        => 'Item Neutro Sem Metadados',
            'url'          => 'https://example.test/produto/item-neutro',
            'checkout_url' => 'https://example.test/checkout/produto/55',
            'image'        => 'https://cdn.example.test/item.jpg',
            'category'     => null,
            'price_brl'    => 19.90,
            'origin'       => 'UNKNOWN',
        ]],
    ],
];
ob_start();
require $argv[1];
$html = ob_get_clean();

if (preg_match('/<article class="store-card">.*?<\/article>/s', $html, $m) !== 1) {
    fwrite(STDERR, "Card nao encontrado no HTML\n");
    exit(2);
}
$cardHtml = $m[0];
foreach (['-26%', '<s ', '⭐', 'Destaque', 'Grátis', 'Brasil', 'Internacional'] as $forbidden) {
    if (stripos($cardHtml, $forbidden) !== false) {
        fwrite(STDERR, "Texto presumido indevido encontrado no card: {$forbidden}\n");
        exit(3);
    }
}
if (strpos($cardHtml, 'Origem e frete informados no checkout') === false) {
    fwrite(STDERR, "Fallback neutro de origem UNKNOWN ausente no card\n");
    exit(4);
}

$homeData = ['storefront' => ['state' => 'error', 'cards' => [], 'cycle' => []]];
ob_start();
require $argv[1];
$errorHtml = ob_get_clean();
if (strpos($errorHtml, 'Vitrine temporariamente indisponível') === false) {
    fwrite(STDERR, "Estado de erro da vitrine nao renderizado\n");
    exit(5);
}
echo 'OK';
PHP, $homeFile);

        $this->assertSame(0, $result['exitCode'], 'home.php falhou na validacao T1/T5: ' . $result['output']);
        $this->assertSame('OK', $result['output']);
    }

    public function testHeaderDrawerStartsInertWithDialogSemantics(): void
    {
        $headerFile = $this->themeDir . '/partials/header.php';
        $this->assertFileExists($headerFile);

        $result = $this->runIsolatedPhp(<<<'PHP'
$_SERVER['REQUEST_URI'] = '/';
define('BASE_URL', 'https://example.test');
ob_start();
require $argv[1];
$html = ob_get_clean();
foreach (['id="catDrawerPanel"', 'role="dialog"', 'aria-modal="true"', 'inert', 'aria-controls="catDrawerPanel"'] as $attr) {
    if (strpos($html, $attr) === false) {
        fwrite(STDERR, "Atributo de acessibilidade ausente no header: {$attr}\n");
        exit(2);
    }
}
echo 'OK';
PHP, $headerFile);

        $this->assertSame(0, $result['exitCode'], 'header.php falhou na validacao T2: ' . $result['output']);
        $this->assertSame('OK', $result['output']);
    }

    public function testFooterAndHomeHaveZeroInlineEventHandlersAndAccessibleLabels(): void
    {
        $footerFile = $this->themeDir . '/partials/footer.php';
        $homeFile = $this->themeDir . '/templates/home.php';
        $this->assertFileExists($footerFile);
        $this->assertFileExists($homeFile);

        $footerRes = $this->runIsolatedPhp(<<<'PHP'
define('BASE_URL', 'https://example.test');
ob_start();
require $argv[1];
$html = ob_get_clean();
if (preg_match('/on(?:mouse|click|input)=|javascript:void/i', $html)) {
    fwrite(STDERR, "Inline handler encontrado no footer.php\n");
    exit(2);
}
if (strpos($html, 'data-cookie-settings') === false) {
    fwrite(STDERR, "Botao data-cookie-settings ausente no footer.php\n");
    exit(3);
}
echo 'OK';
PHP, $footerFile);

        $this->assertSame(0, $footerRes['exitCode'], 'footer.php falhou na validacao T7: ' . $footerRes['output']);
        $this->assertSame('OK', $footerRes['output']);

        $homeRes = $this->runIsolatedPhp(<<<'PHP'
$_SERVER['REQUEST_URI'] = '/';
define('BASE_URL', 'https://example.test');
$homeData = [
    'storefront' => [
        'cards' => [],
        'cycle' => [
            'seconds_remaining'   => 3600,
            'formatted_remaining' => '01:00:00',
            'is_due'              => false,
            'last_cycle_date'     => '',
        ],
        'state' => 'empty',
    ],
];
ob_start();
require $argv[1];
$html = ob_get_clean();
if (preg_match('/on(?:mouse|click|input)=|javascript:void/i', $html)) {
    fwrite(STDERR, "Inline handler encontrado no home.php\n");
    exit(2);
}
foreach (['data-countdown-seconds', 'data-mask="cpf"', 'data-mask="phone"', 'data-toggle-password="home-reg-pass"', 'for="home-reg-name"', 'autocomplete="new-password"'] as $needle) {
    if (strpos($html, $needle) === false) {
        fwrite(STDERR, "Atributo esperado ausente no home.php: {$needle}\n");
        exit(3);
    }
}
$homeData['storefront']['cycle']['seconds_remaining'] = 0;
ob_start();
require $argv[1];
$htmlNoCycle = ob_get_clean();
if (strpos($htmlNoCycle, 'data-countdown-seconds') !== false) {
    fwrite(STDERR, "Countdown nao deveria ser renderizado quando ciclo 24h esta inativo (seconds_remaining=0)\n");
    exit(4);
}
echo 'OK';
PHP, $homeFile);

        $this->assertSame(0, $homeRes['exitCode'], 'home.php falhou na validacao T7/T8/T9: ' . $homeRes['output']);
        $this->assertSame('OK', $homeRes['output']);
    }

    public function testHeaderHidesSellerForGuestsAndUsesPostLogoutWithCsrf(): void
    {
        $headerFile = $this->themeDir . '/partials/header.php';
        $this->assertFileExists($headerFile);

        $result = $this->runIsolatedPhp(<<<'PHP'
$_SERVER['REQUEST_URI'] = '/';
define('BASE_URL', 'https://example.test');
$layoutData = [
    'customer_id'   => 10,
    'customer_name' => 'Maria Silva',
    'csrf_token'    => 'tok_csrf_123',
    'is_admin'      => false,
];
ob_start();
require $argv[1];
$html = ob_get_clean();

if (strpos($html, '/admin/dropship') !== false) {
    fwrite(STDERR, "Link Seller nao deveria aparecer para visitante comum\n");
    exit(2);
}
if (strpos($html, '<form method="POST" action="https://example.test/sair"') === false || strpos($html, 'value="tok_csrf_123"') === false) {
    fwrite(STDERR, "Logout POST com CSRF ausente no header.php\n");
    exit(3);
}
echo 'OK';
PHP, $headerFile);

        $this->assertSame(0, $result['exitCode'], 'header.php falhou na validacao T10: ' . $result['output']);
        $this->assertSame('OK', $result['output']);
    }
}
