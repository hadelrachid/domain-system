<?php

declare(strict_types=1);

namespace DomainSystem\Tests\Unit;

use DomainSystem\Core\Contracts\SessionManagerInterface;
use DomainSystem\Core\Http\Request;
use DomainSystem\Plugins\domain_drop\Contracts\CurrencyConverterInterface;
use DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface;
use DomainSystem\Plugins\domain_drop\Contracts\ProductMiningServiceInterface;
use DomainSystem\Plugins\domain_drop\Controllers\DropshipAdminController;
use DomainSystem\Plugins\domain_drop\Services\ApiUsageTracker;
use PHPUnit\Framework\TestCase;

class DomainDropSettingsTelemetryTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        if (!class_exists(ApiUsageTracker::class) || !class_exists(DropshipAdminController::class)) {
            $this->markTestSkipped('Plugin domain_drop não está presente neste ambiente (arquitetura desacoplada).');
        }

        $this->tempDir = sys_get_temp_dir() . '/ds_telemetry_test_' . uniqid('', true);
        mkdir($this->tempDir . '/config/plugins', 0755, true);
        mkdir($this->tempDir . '/storage/cache', 0755, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->tempDir) && is_dir($this->tempDir)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->tempDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $file) {
                $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
            @rmdir($this->tempDir);
        }
    }

    public function testApiUsageTrackerRecordsRequestsAtomicallyAndPreservesSmallPercentages(): void
    {
        $tracker = new ApiUsageTracker($this->tempDir, 1000000);

        $before = $tracker->getUsageStats();
        $this->assertSame(0, $before['requests_this_month']);
        $this->assertSame(0.0, $before['percentage_used']);
        $this->assertSame(100.0, $before['percentage_available']);
        $this->assertNull($before['last_request_at']);

        // Dispara 3 requisições consecutivas
        $tracker->recordRequest();
        $tracker->recordRequest();
        $tracker->recordRequest();

        $after = $tracker->getUsageStats();
        $this->assertSame(3, $after['requests_this_month']);
        $this->assertSame(3, $after['requests_total']);
        $this->assertGreaterThan(0.0, $after['percentage_used'], 'Percentual usado não pode arredondar para zero quando há requisições');
        $this->assertSame(0.0003, $after['percentage_used']);
        $this->assertSame(99.9997, $after['percentage_available']);
        $this->assertNotNull($after['last_request_at']);
    }

    public function testSettingsViewRendersQuotaTokenStatesAndOperationalCyclesAccurately(): void
    {
        $tracker = new ApiUsageTracker($this->tempDir, 1000000);
        for ($i = 0; $i < 5; $i++) {
            $tracker->recordRequest();
        }

        $now = time();

        // Caso 1: Token manual (sem expires_at) + Sentinela vencida + Ofertas 24h ativa
        file_put_contents($this->tempDir . '/config/plugins/domain_drop.json', json_encode([
            'app_key'                   => '560750',
            'access_token'              => 'MANUAL_TOKEN_XYZ',
            'access_token_expires_at'   => 0,
            'last_daily_cycle_at'       => $now - 3600,
            'last_price_sync_at'        => $now - 86400 * 3,
            'price_sync_interval_hours' => 6,
            'price_sync_enabled'        => true,
            'auto_sync_enabled'         => true,
        ]));

        $controller = $this->makeAdminController();
        $resManual = $controller->settings(new Request());
        $htmlManual = $resManual->getContent();

        $this->assertStringContainsString('0,0005% Usado', $htmlManual);
        $this->assertStringContainsString('99,9995% Livre', $htmlManual);
        $this->assertStringContainsString('Token configurado manualmente', $htmlManual);
        $this->assertStringNotContainsString('Token não detectado', $htmlManual);
        $this->assertStringContainsString('ddDailyCountdown', $htmlManual);
        $this->assertStringContainsString('Pronto p/ executar', $htmlManual);

        // Caso 2: Token OAuth2 expirado
        file_put_contents($this->tempDir . '/config/plugins/domain_drop.json', json_encode([
            'app_key'                 => '560750',
            'access_token'            => 'EXPIRED_TOKEN_XYZ',
            'access_token_expires_at' => $now - 7200,
        ]));

        $resExpired = $controller->settings(new Request());
        $htmlExpired = $resExpired->getContent();
        $this->assertStringContainsString('Token Expirado', $htmlExpired);

        // Caso 3: Token OAuth2 ativo com contagem regressiva
        file_put_contents($this->tempDir . '/config/plugins/domain_drop.json', json_encode([
            'app_key'                  => '560750',
            'access_token'             => 'VALID_OAUTH_TOKEN',
            'access_token_expires_at'  => $now + (86400 * 15),
            'refresh_token_expires_at' => $now + (86400 * 45),
        ]));

        $resActive = $controller->settings(new Request());
        $htmlActive = $resActive->getContent();
        $this->assertStringContainsString('ddTokenCountdown', $htmlActive);
        $this->assertStringContainsString('Renovação automática ativa', $htmlActive);
        $this->assertStringContainsString('Refresh:', $htmlActive);
    }

    public function testConfigOAuthTokenRepositoryLoadDoesNotFalselyExpireValidToken(): void
    {
        $now = time();
        $expiresAt = $now + (15 * 86400); // 15 dias restantes (menos de 30 dias)
        file_put_contents($this->tempDir . '/config/plugins/domain_drop.json', json_encode([
            'access_token'             => 'VALID_15D_TOKEN',
            'refresh_token'            => 'REFRESH_45D_TOKEN',
            'access_token_expires_at'  => $expiresAt,
            'refresh_token_expires_at' => $now + (45 * 86400),
            'oauth_account'            => 'seller@example.com',
        ]));

        $repo = new \DomainSystem\Plugins\domain_drop\Services\OAuth\ConfigOAuthTokenRepository($this->tempDir);
        $loaded = $repo->load();
        $this->assertNotNull($loaded);
        $this->assertFalse($loaded->isExpired(), 'Token com 15 dias restantes não pode ser classificado como expirado');
        $this->assertGreaterThan($now + (14 * 86400), $loaded->toArray()['access_token_expires_at']);
    }

    public function testAdminAndFrontViewWiringRegressions(): void
    {
        $pluginRoot = dirname(__DIR__, 2) . '/src/Plugins/domain_drop';

        $adminIndex = (string)file_get_contents($pluginRoot . '/views/admin/index.php');
        $this->assertStringNotContainsString('window.showDropToast', $adminIndex);
        $this->assertStringContainsString("'costBrl'", $adminIndex);
        $this->assertStringContainsString("'profitBrl'", $adminIndex);
        $this->assertStringContainsString('item.aliexpressUrl || item.directAeUrl', $adminIndex);

        $orderDetailView = (string)file_get_contents($pluginRoot . '/views/admin/order_detail.php');
        $this->assertStringContainsString('name="aliexpress_order_id"', $orderDetailView);
        $this->assertStringContainsString('name="expected_delivery_days"', $orderDetailView);

        $loginView = (string)file_get_contents($pluginRoot . '/views/front/customer_login.php');
        $this->assertStringContainsString('minlength="8"', $loginView);
        $this->assertStringNotContainsString('minlength="6"', $loginView);

        $trackView = (string)file_get_contents($pluginRoot . '/views/front/track_order.php');
        $this->assertStringNotContainsString('seu@email.com', $trackView);
    }

    private function makeAdminController(): DropshipAdminController
    {
        $catalogRepo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $miningService = $this->createMock(ProductMiningServiceInterface::class);
        $currencyConverter = $this->createMock(CurrencyConverterInterface::class);
        $currencyConverter->method('getExchangeRate')->willReturn(5.50);

        $session = $this->createMock(SessionManagerInterface::class);
        $session->method('getCsrfToken')->willReturn('csrf_test_123');
        $session->method('getFlash')->willReturn([]);

        return new DropshipAdminController(
            catalogRepo: $catalogRepo,
            miningService: $miningService,
            currencyConverter: $currencyConverter,
            session: $session,
            basePath: $this->tempDir
        );
    }
}
