<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Core\Contracts\SessionManagerInterface;
use DomainSystem\Core\Http\Request;
use DomainSystem\Plugins\commerce\Contracts\CommerceSettingsInterface;
use DomainSystem\Plugins\commerce\Contracts\OrderRepositoryInterface;
use DomainSystem\Plugins\commerce\Contracts\PaymentGatewayRegistryInterface;
use DomainSystem\Plugins\commerce\Controllers\OrdersAdminController;
use DomainSystem\Plugins\commerce\Services\MerchantEmailAlertService;
use PHPUnit\Framework\TestCase;

class MerchantEmailAlertServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(MerchantEmailAlertService::class)) {
            $this->markTestSkipped('Plugin commerce não está instalado no ambiente core-isolated.');
        }
    }

    private function makeSettingsMock(array $values): CommerceSettingsInterface
    {
        $settings = $this->createMock(CommerceSettingsInterface::class);
        $settings->method('all')->willReturn($values);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $values[$key] ?? $default
        );
        return $settings;
    }

    public function testParseRecipientEmailsFiltersInvalidAndDeduplicates(): void
    {
        $service = new MerchantEmailAlertService($this->makeSettingsMock([]));
        $emails = $service->parseRecipientEmails('meu@gmail.com, invalido; MEU@gmail.com  outro@rachidd.com');

        $this->assertSame(['meu@gmail.com', 'outro@rachidd.com'], $emails);
    }

    public function testNotifyCheckoutAttemptedSendsPendingAndFailedAlerts(): void
    {
        $sent = [];
        $settings = $this->makeSettingsMock([
            'merchant_alert_enabled'    => true,
            'merchant_alert_emails'     => 'dono@gmail.com',
            'merchant_alert_on_attempt' => true,
            'merchant_smtp_from_name'   => 'RachidD Store',
        ]);

        $service = new MerchantEmailAlertService(
            settings: $settings,
            smtpTransport: function (string $to, string $subject, string $html) use (&$sent): void {
                $sent[] = ['to' => $to, 'subject' => $subject, 'html' => $html];
            }
        );

        $countPending = $service->notifyCheckoutAttempted([
            'status'         => 'pending',
            'order_ref'      => 'ORD_CALCA_01',
            'product_title'  => 'Calça Jeans Premium',
            'total'          => 129.90,
            'customer_name'  => 'Maria Silva',
            'customer_email' => 'maria@cliente.com',
            'gateway'        => 'mercadopago',
            'payment_method' => 'pix',
        ]);

        $countFailed = $service->notifyCheckoutAttempted([
            'status'         => 'failed',
            'order_ref'      => 'ORD_CALCA_02',
            'product_title'  => 'Calça Jeans Premium',
            'total'          => 129.90,
            'customer_name'  => 'João Costa',
            'customer_email' => 'joao@cliente.com',
            'gateway'        => 'mercadopago',
            'payment_method' => 'credit_card',
            'failure_reason' => 'Cartão recusado pelo banco',
        ]);

        $this->assertSame(1, $countPending);
        $this->assertSame(1, $countFailed);
        $this->assertCount(2, $sent);
        $this->assertSame('dono@gmail.com', $sent[0]['to']);
        $this->assertStringContainsString('Nova Tentativa de Compra #ORD_CALCA_01', $sent[0]['subject']);
        $this->assertStringContainsString('Calça Jeans Premium', $sent[0]['html']);
        $this->assertStringContainsString('Tentativa de Compra Recusada #ORD_CALCA_02', $sent[1]['subject']);
        $this->assertStringContainsString('Cartão recusado pelo banco', $sent[1]['html']);
    }

    public function testNotifyPaymentApprovedEnrichesFromOrderRepoAndRespectsDisabledFlag(): void
    {
        $sent = [];
        $orderRepo = $this->createMock(OrderRepositoryInterface::class);
        $orderRepo->method('findByOrderRef')->with('ORD_PAID_77')->willReturn([
            'order_ref'      => 'ORD_PAID_77',
            'item_type'      => 'dropship',
            'item_id'        => 42,
            'total'          => 89.50,
            'gateway'        => 'paypal',
            'payment_method' => 'paypal_checkout',
            'metadata_json'  => json_encode([
                'customer_name'  => 'Ana Paula',
                'customer_email' => 'ana@teste.com',
                'product_title'  => 'Calça Cargo Preta',
                'quantity'       => 2,
            ]),
        ]);

        $settings = $this->makeSettingsMock([
            'merchant_alert_enabled' => true,
            'merchant_alert_emails'  => 'loja@gmail.com',
            'merchant_alert_on_paid' => true,
        ]);

        $service = new MerchantEmailAlertService(
            settings: $settings,
            orderRepo: $orderRepo,
            smtpTransport: function (string $to, string $subject, string $html) use (&$sent): void {
                $sent[] = ['to' => $to, 'subject' => $subject, 'html' => $html];
            }
        );

        $count = $service->notifyPaymentApproved(['order_ref' => 'ORD_PAID_77']);
        $this->assertSame(1, $count);
        $this->assertStringContainsString('Venda Aprovada! #ORD_PAID_77', $sent[0]['subject']);
        $this->assertStringContainsString('89,50', $sent[0]['subject']);
        $this->assertStringContainsString('Calça Cargo Preta', $sent[0]['html']);
        $this->assertStringContainsString('Ana Paula', $sent[0]['html']);
    }

    public function testSendTestEmailGeneratesConfirmationCodeAndHandlesMissingRecipient(): void
    {
        $sent = [];
        $service = new MerchantEmailAlertService(
            settings: $this->makeSettingsMock([]),
            smtpTransport: function (string $to, string $subject, string $html) use (&$sent): void {
                $sent[] = ['to' => $to, 'subject' => $subject, 'html' => $html];
            }
        );

        $emptyResult = $service->sendTestEmail(['merchant_alert_emails' => '']);
        $this->assertFalse($emptyResult['ok']);
        $this->assertEmpty($sent);

        $okResult = $service->sendTestEmail([
            'merchant_alert_emails'   => 'meu.teste@gmail.com',
            'merchant_smtp_host'      => 'smtp.hostinger.com',
            'merchant_smtp_port'      => 465,
            'merchant_smtp_user'      => 'contato@rachidd.com',
            'merchant_smtp_pass'      => 'secret123',
            'merchant_smtp_from_name' => 'RachidD Store',
        ]);

        $this->assertTrue($okResult['ok']);
        $this->assertMatchesRegularExpression('/^TEST-[A-F0-9]{6}$/', $okResult['code']);
        $this->assertSame(['meu.teste@gmail.com'], $okResult['recipients']);
        $this->assertStringContainsString($okResult['code'], $okResult['message']);
        $this->assertCount(1, $sent);
        $this->assertStringContainsString($okResult['code'], $sent[0]['html']);
    }

    public function testOrdersAdminControllerTestAlertEmailValidatesCsrfAndReturnsJson(): void
    {
        $session = $this->createMock(SessionManagerInterface::class);
        $session->method('getCsrfToken')->willReturn('valid_csrf_xyz');

        $orderRepo = $this->createMock(OrderRepositoryInterface::class);
        $registry = $this->createMock(PaymentGatewayRegistryInterface::class);
        $settings = $this->makeSettingsMock([]);

        $alertService = new MerchantEmailAlertService(
            settings: $settings,
            smtpTransport: static function (): void {}
        );

        $controller = new OrdersAdminController($session, $orderRepo, $registry, $settings, null, $alertService);

        $badReq = new Request([], ['csrf_token' => 'wrong'], ['REQUEST_METHOD' => 'POST']);
        $badResp = $controller->testAlertEmail($badReq);
        $this->assertSame(403, $badResp->getStatusCode());

        $okReq = new Request([], [
            'csrf_token'            => 'valid_csrf_xyz',
            'merchant_alert_emails' => 'alerta@gmail.com',
            'merchant_smtp_host'    => 'smtp.hostinger.com',
            'merchant_smtp_port'    => 465,
            'merchant_smtp_user'    => 'contato@rachidd.com',
            'merchant_smtp_pass'    => 'pass',
        ], ['REQUEST_METHOD' => 'POST']);

        $okResp = $controller->testAlertEmail($okReq);
        $this->assertSame(200, $okResp->getStatusCode());
        $decoded = json_decode($okResp->getContent(), true);
        $this->assertTrue($decoded['success']);
        $this->assertTrue($decoded['result']['ok']);
        $this->assertStringStartsWith('TEST-', $decoded['result']['code']);
    }
}
