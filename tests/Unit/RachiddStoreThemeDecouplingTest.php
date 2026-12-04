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
}
