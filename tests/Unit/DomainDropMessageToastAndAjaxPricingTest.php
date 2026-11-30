<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Core\Http\Request;
use DomainSystem\Core\Http\Responses\JsonResponse;
use DomainSystem\Core\Contracts\SessionManagerInterface;
use DomainSystem\Plugins\domain_drop\Contracts\CurrencyConverterInterface;
use DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface;
use DomainSystem\Plugins\domain_drop\Contracts\ProductMiningServiceInterface;
use DomainSystem\Plugins\domain_drop\Controllers\DropshipAdminController;
use DomainSystem\Plugins\domain_drop\Services\PricingConfigUpdater;
use PHPUnit\Framework\TestCase;

/**
 * Suíte de Testes Unitários para a Unificação de Notificações MessageToast,
 * Diálogos de Confirmação Modernos (Zero confirm/alert nativos) e AJAX no Save Pricing.
 */
class DomainDropMessageToastAndAjaxPricingTest extends TestCase
{
    private string $viewsPath;
    private string $tempConfigFile;

    protected function setUp(): void
    {
        $this->viewsPath = dirname(__DIR__, 2) . '/src/Plugins/domain_drop/views/admin/index.php';
        if (!file_exists($this->viewsPath)) {
            $this->markTestSkipped('View de administração do domain_drop não localizada.');
        }

        $this->tempConfigFile = sys_get_temp_dir() . '/domain_drop_test_pricing_' . uniqid() . '.json';
        file_put_contents($this->tempConfigFile, json_encode([
            'default_markup_percent' => 100.0,
            'min_profit_margin_brl' => 30.0,
            'volatility_index_percent' => 12.0,
            'price_sync_interval_hours' => 6,
        ]));

        parent::setUp();
    }

    protected function tearDown(): void
    {
        if (file_exists($this->tempConfigFile)) {
            @unlink($this->tempConfigFile);
        }
        parent::tearDown();
    }

    public function testAdminViewHasZeroNativeAlertOrConfirmCalls(): void
    {
        $content = file_get_contents($this->viewsPath);
        $this->assertIsString($content);

        // Remove comentários do código JS para evitar falsos positivos
        $cleanContent = preg_replace('/\/\*[\s\S]*?\*\/|\/\/.*/', '', $content);

        // Regex para detectar chamadas a alert(...)
        preg_match_all('/\balert\s*\(/i', $cleanContent, $alertMatches);
        $this->assertCount(
            0,
            $alertMatches[0],
            'Nenhuma chamada a alert() nativo é permitida no código de administração (deve-se usar MessageToast).'
        );

        // Regex para detectar confirm(...) nativos (excluindo a definição e chamadas de MessageToast.confirm)
        $cleanWithoutMessageToastConfirm = preg_replace('/MessageToast\.confirm|static\s+confirm|confirm\s*\(\s*message\s*,\s*options/i', '', $cleanContent);
        preg_match_all('/\bconfirm\s*\(/i', $cleanWithoutMessageToastConfirm, $confirmMatches);
        $this->assertCount(
            0,
            $confirmMatches[0],
            'Nenhuma chamada a confirm() nativo bloqueante é permitida (deve-se usar MessageToast.confirm).'
        );
    }

    public function testAdminViewUsesMessageToastConfirmInCriticalActions(): void
    {
        $content = file_get_contents($this->viewsPath);

        // 1. Definição da API de confirmação no MessageToast
        $this->assertStringContainsString('confirm(message, options = {})', $content);
        $this->assertStringContainsString('static confirm(message, options)', $content);

        // 2. Uso assíncrono moderno nas 3 operações administrativas
        $this->assertStringContainsString('await MessageToast.confirm(\'A sincronização está em andamento', $content);
        $this->assertStringContainsString('await MessageToast.confirm(\'Tem certeza que deseja excluir os \'', $content);
        $this->assertStringContainsString('await MessageToast.confirm(`Deseja realmente excluir todos os ${auditDeadProductIds.length}', $content);
    }

    public function testAdminViewEliminatedObsoleteToastFeedbackDomAndDuplicateExports(): void
    {
        $content = file_get_contents($this->viewsPath);

        // Não deve mais existir o elemento arcaico #dsToastFeedback no HTML
        $this->assertStringNotContainsString('id="dsToastFeedback"', $content);
        $this->assertStringNotContainsString('id="dsToastIcon"', $content);
        $this->assertStringNotContainsString('id="dsToastMsg"', $content);

        // Formulário de precificação da barra superior agora possui id e handler AJAX
        $this->assertStringContainsString('id="formSavePricing"', $content);
        $this->assertStringContainsString('onsubmit="handleSavePricing(event)"', $content);
        $this->assertStringContainsString('function handleSavePricing(e)', $content);
    }

    public function testSavePricingReturnsJsonOnAjaxRequest(): void
    {
        $catalogRepo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $miningService = $this->createMock(ProductMiningServiceInterface::class);
        $currencyConverter = $this->createMock(CurrencyConverterInterface::class);

        $session = $this->createMock(SessionManagerInterface::class);
        $session->method('getCsrfToken')->willReturn('valid_csrf_token_123');

        $controller = new DropshipAdminController(
            catalogRepo: $catalogRepo,
            miningService: $miningService,
            currencyConverter: $currencyConverter,
            session: $session,
            basePath: dirname($this->tempConfigFile),
            pricingUpdater: new PricingConfigUpdater()
        );

        // Define a propriedade privada configFile para usar o arquivo temporário
        $prop = new \ReflectionProperty($controller, 'configFile');
        $prop->setAccessible(true);
        $prop->setValue($controller, $this->tempConfigFile);

        // Requisição AJAX válida
        $request = new Request(
            query: [],
            request: [
                'csrf_token'                 => 'valid_csrf_token_123',
                'default_markup_percent'     => '120',
                'min_profit_margin_brl'      => '45.00',
                'volatility_index_percent'   => '15',
                'price_sync_interval_hours'  => '4',
                'mining_warehouse_origin'    => 'BR',
            ],
            server: [
                'REQUEST_METHOD'        => 'POST',
                'HTTP_X_REQUESTED_WITH' => 'xmlhttprequest',
                'HTTP_ACCEPT'           => 'application/json',
            ]
        );

        $response = $controller->savePricing($request);

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(200, $response->getStatusCode());

        $payload = json_decode($response->getContent(), true);
        $this->assertTrue($payload['success']);
        $this->assertStringContainsString('precificação', $payload['message']);
        $this->assertSame(120.0, (float)$payload['config']['default_markup_percent']);
        $this->assertSame(45.0, (float)$payload['config']['min_profit_margin_brl']);
        $this->assertSame('BR', $payload['config']['mining_warehouse_origin']);
    }

    public function testSavePricingRejectsInvalidCsrfOnAjaxWithHttp403(): void
    {
        $catalogRepo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $miningService = $this->createMock(ProductMiningServiceInterface::class);
        $currencyConverter = $this->createMock(CurrencyConverterInterface::class);

        $session = $this->createMock(SessionManagerInterface::class);
        $session->method('getCsrfToken')->willReturn('valid_token');

        $controller = new DropshipAdminController(
            catalogRepo: $catalogRepo,
            miningService: $miningService,
            currencyConverter: $currencyConverter,
            session: $session,
            basePath: dirname($this->tempConfigFile)
        );

        $request = new Request(
            query: [],
            request: [
                'csrf_token' => 'invalid_or_expired_token',
            ],
            server: [
                'REQUEST_METHOD'        => 'POST',
                'HTTP_X_REQUESTED_WITH' => 'xmlhttprequest',
                'HTTP_ACCEPT'           => 'application/json',
            ]
        );

        $response = $controller->savePricing($request);

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(403, $response->getStatusCode());

        $payload = json_decode($response->getContent(), true);
        $this->assertFalse($payload['success']);
        $this->assertStringContainsString('expirado', $payload['message']);
    }
}
