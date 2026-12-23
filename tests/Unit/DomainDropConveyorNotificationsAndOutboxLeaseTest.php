<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_drop\Services\CustomerNotificationOutboxService;
use DomainSystem\Plugins\domain_drop\Services\DropshipCustomerNotificationService;
use DomainSystem\SystemApps\auth\Contracts\EmailSenderInterface;
use PHPUnit\Framework\TestCase;

final class DomainDropConveyorNotificationsAndOutboxLeaseTest extends TestCase
{
    private string $tmpOutboxFile = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (
            !class_exists(CustomerNotificationOutboxService::class)
            || !class_exists(DropshipCustomerNotificationService::class)
        ) {
            $this->markTestSkipped('Plugin domain_drop não está instalado no ambiente core-isolated.');
        }

        $this->tmpOutboxFile = sys_get_temp_dir() . '/ds_outbox_lease_test_' . bin2hex(random_bytes(6)) . '.json';
    }

    protected function tearDown(): void
    {
        foreach ([$this->tmpOutboxFile, $this->tmpOutboxFile . '.lock'] as $f) {
            if ($f !== '' && is_file($f)) {
                @unlink($f);
            }
        }
        parent::tearDown();
    }

    public function testFourIndependentTransactionalEmailsIncludeProgressBarAndDistinctKeys(): void
    {
        $sentLog = [];
        $mailer = new class($sentLog) implements EmailSenderInterface {
            /** @var list<array{to: string, subject: string, html: string}> */
            public array $log;
            public function __construct(array &$log)
            {
                $this->log = &$log;
            }
            public function send(string $to, string $subject, string $message): void
            {
                $this->log[] = ['to' => $to, 'subject' => $subject, 'html' => $message];
            }
        };

        $outbox = new CustomerNotificationOutboxService($this->tmpOutboxFile);
        $notifier = new DropshipCustomerNotificationService($mailer, 'RachidD Store', 'contato@rachidd.com', $outbox);

        $order = [
            'order_ref'              => 'ORD_4STAGES_01',
            'customer_name'          => 'Maria Teste',
            'customer_email'         => 'maria@example.com',
            'product_title'          => 'Microfone USB',
            'total_paid_brl'         => 47.61,
            'expected_delivery_days' => 20,
        ];

        $this->assertTrue($notifier->notifyOrderPaid($order));
        $this->assertTrue($notifier->notifyOrderConfirmedBySupplier($order));
        $this->assertTrue($notifier->notifyOrderShipped($order, 'NM123456789BR'));
        $this->assertTrue($notifier->notifyOrderDelivered($order, 'NM123456789BR'));

        // Reenvios idempotentes não podem duplicar nenhum dos 4 e-mails
        $this->assertTrue($notifier->notifyOrderPaid($order));
        $this->assertTrue($notifier->notifyOrderConfirmedBySupplier($order));
        $this->assertTrue($notifier->notifyOrderShipped($order, 'NM123456789BR'));
        $this->assertTrue($notifier->notifyOrderDelivered($order, 'NM123456789BR'));

        $this->assertCount(4, $sentLog);
        $this->assertStringContainsString('ETAPA 1 DE 4', $sentLog[0]['html']);
        $this->assertStringContainsString('Separação e postagem:', $sentLog[0]['html']);
        $this->assertStringContainsString('1 a 3 dias úteis', $sentLog[0]['html']);
        $this->assertStringContainsString('Previsão de entrega:', $sentLog[0]['html']);

        $this->assertStringContainsString('ETAPA 2 DE 4', $sentLog[1]['html']);
        $this->assertStringContainsString('Separação e postagem:', $sentLog[1]['html']);
        $this->assertStringContainsString('Previsão de entrega:', $sentLog[1]['html']);

        $this->assertStringContainsString('ETAPA 3 DE 4', $sentLog[2]['html']);
        $this->assertStringNotContainsString('Separação e postagem:', $sentLog[2]['html']);
        $this->assertStringContainsString('Previsão de entrega:', $sentLog[2]['html']);

        $this->assertStringContainsString('ETAPA 4 DE 4', $sentLog[3]['html']);

        $snapshot = $outbox->getSnapshot();
        $this->assertArrayHasKey('ord_4stages_01:paid', $snapshot);
        $this->assertArrayHasKey('ord_4stages_01:supplier_confirmed', $snapshot);
        $this->assertArrayHasKey('ord_4stages_01:shipped:nm123456789br', $snapshot);
        $this->assertArrayHasKey('ord_4stages_01:delivered', $snapshot);
    }

    public function testOutboxAtomicLeaseBlocksInFlightDuplicateAndRecoversAbandonedJobAfterExpiry(): void
    {
        $now = 1766000000;
        $abandonedState = [
            'ord_crash_01:paid' => [
                'key'           => 'ord_crash_01:paid',
                'to'            => 'cliente@example.com',
                'subject'       => 'Pagamento Confirmado',
                'html'          => '<p>Teste</p>',
                'status'        => 'processing',
                'attempts'      => 1,
                'last_error'    => null,
                'next_retry_at' => 0,
                'lease_until'   => $now + 60,
                'sent_at'       => null,
                'updated_at'    => gmdate('c', $now),
            ],
        ];
        file_put_contents($this->tmpOutboxFile, json_encode($abandonedState));

        $sendCount = 0;
        $mailer = new class($sendCount) implements EmailSenderInterface {
            public int $count;
            public function __construct(int &$count)
            {
                $this->count = &$count;
            }
            public function send(string $to, string $subject, string $message): void
            {
                $this->count++;
            }
        };

        $outbox = new CustomerNotificationOutboxService($this->tmpOutboxFile);

        // Enquanto o lease está ativo ($now < $now + 60), nem sendOrQueue nem processPending duplicam o envio
        $this->assertTrue($outbox->sendOrQueue('ord_crash_01:paid', 'cliente@example.com', 'Pagamento Confirmado', '<p>Teste</p>', $mailer, $now));
        $resActive = $outbox->processPending($mailer, 10, 5, $now + 30);
        $this->assertSame(0, $resActive['processed']);
        $this->assertSame(0, $sendCount);

        // Após expiração do lease ($now + 121), processPending recupera automaticamente o job abandonado e envia 1 única vez
        $resRecovered = $outbox->processPending($mailer, 10, 5, $now + 121);
        $this->assertSame(1, $resRecovered['processed']);
        $this->assertSame(1, $resRecovered['sent']);
        $this->assertSame(1, $sendCount);
    }

    public function testCronScriptsAreUnifiedWithoutDuplicateLockOrCronTypo(): void
    {
        $root = dirname(__DIR__, 2);
        $canonical = (string)file_get_contents($root . '/bin/sync_tracking.php');
        $pluginWrapper = (string)file_get_contents($root . '/src/Plugins/domain_drop/bin/sync_tracking.php');

        $this->assertStringContainsString('0 */6 * * *', $canonical);
        $this->assertStringContainsString('drainPendingOutbox', $canonical);
        $this->assertStringNotContainsString('0 * /2', $pluginWrapper);
        $this->assertStringContainsString("'/bin/sync_tracking.php'", $pluginWrapper);
        $this->assertStringNotContainsString('domain_drop_sync_tracking.lock', $pluginWrapper);
    }
}
