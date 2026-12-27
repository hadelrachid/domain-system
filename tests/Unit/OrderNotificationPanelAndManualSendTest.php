<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_drop\Services\CustomerNotificationOutboxService;
use DomainSystem\Plugins\domain_drop\Services\DropshipCustomerNotificationService;
use DomainSystem\SystemApps\auth\Contracts\EmailSenderInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class OrderNotificationPanelAndManualSendTest extends TestCase
{
    private string $tempOutbox;

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(DropshipCustomerNotificationService::class) || !class_exists(CustomerNotificationOutboxService::class)) {
            $this->markTestSkipped('Plugin domain_drop não está instalado no ambiente core-isolated.');
        }
        $this->tempOutbox = sys_get_temp_dir() . '/test_drop_outbox_' . bin2hex(random_bytes(4)) . '.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->tempOutbox);
        @unlink($this->tempOutbox . '.lock');
        parent::tearDown();
    }

    public function testManualSendShippedIncludesInTransitProgressBarAndRecordsSentStatus(): void
    {
        $captured = [];
        $mailer = new class($captured) implements EmailSenderInterface {
            /** @var array<int, array{to: string, subject: string, body: string}> */
            public array $sent;
            public function __construct(array &$ref)
            {
                $this->sent = &$ref;
            }
            public function send(string $to, string $subject, string $body): void
            {
                $this->sent[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
            }
        };

        $outbox = new CustomerNotificationOutboxService($this->tempOutbox);
        $svc = new DropshipCustomerNotificationService($mailer, 'RachidD Store', 'contato@rachidd.com', $outbox);

        $order = [
            'order_ref'              => 'ORD_20261222160717_2a0027',
            'customer_name'          => 'Rachid Teste',
            'customer_email'         => 'cliente@rachidd.com',
            'product_title'          => 'Microfone USB Condensador',
            'tracking_code'          => 'NN502357195BR',
            'seller_origin'          => 'CN',
            'expected_delivery_days' => 20,
            'created_at'             => date('Y-m-d H:i:s'),
        ];

        $res = $svc->sendStageManual($order, 'shipped', 'NN502357195BR');

        $this->assertTrue($res['ok']);
        $this->assertNull($res['error']);
        $this->assertCount(1, $captured);
        $this->assertStringContainsString('NN502357195BR', $captured[0]['subject']);
        $this->assertStringContainsString('Em Trânsito', $captured[0]['body']);
        $this->assertStringContainsString('Seu pedido está a caminho!', $captured[0]['body']);

        $log = $svc->getOrderNotificationStatus('ORD_20261222160717_2a0027');
        $this->assertSame('sent', $log['shipped']['status']);
        $this->assertSame('not_sent', $log['delivered']['status']);
        $this->assertNotEmpty($log['shipped']['sent_at']);
    }

    public function testManualSendCapturesSmtpFailureInOrderNotificationLog(): void
    {
        $failingMailer = new class implements EmailSenderInterface {
            public function send(string $to, string $subject, string $body): void
            {
                throw new RuntimeException('SMTP 535 Authentication failed');
            }
        };

        $outbox = new CustomerNotificationOutboxService($this->tempOutbox);
        $svc = new DropshipCustomerNotificationService($failingMailer, 'RachidD Store', 'contato@rachidd.com', $outbox);

        $order = [
            'order_ref'      => 'ORD_FAIL_TEST_01',
            'customer_name'  => 'Cliente Teste',
            'customer_email' => 'cliente@rachidd.com',
            'product_title'  => 'Produto Teste',
            'tracking_code'  => 'NN502357195BR',
        ];

        $res = $svc->sendStageManual($order, 'shipped', 'NN502357195BR');

        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('SMTP 535 Authentication failed', (string)$res['error']);

        $log = $svc->getOrderNotificationStatus('ORD_FAIL_TEST_01');
        $this->assertSame('failed', $log['shipped']['status']);
        $this->assertStringContainsString('SMTP 535 Authentication failed', (string)$log['shipped']['last_error']);
    }
}
