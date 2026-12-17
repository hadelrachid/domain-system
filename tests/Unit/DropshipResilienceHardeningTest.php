<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DropshipResilienceHardeningTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/ds_resilience_' . bin2hex(random_bytes(4));
        @mkdir($this->tempDir, 0750, true);
    }

    protected function tearDown(): void
    {
        if ($this->tempDir !== '' && is_dir($this->tempDir)) {
            foreach (glob($this->tempDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->tempDir);
        }
    }

    public function testCartCheckoutValidatorFailsClosedWhenStockGuardThrows(): void
    {
        if (
            !class_exists(\DomainSystem\Plugins\commerce\Services\CartCheckoutValidator::class)
            || !interface_exists(\DomainSystem\Plugins\commerce\Contracts\PurchasableItemResolverInterface::class)
            || !interface_exists(\DomainSystem\Plugins\commerce\Contracts\StockAvailabilityGuardInterface::class)
            || !interface_exists(\DomainSystem\Plugins\commerce\Contracts\PurchasableItemInterface::class)
        ) {
            $this->markTestSkipped('Plugin commerce indisponível no modo Core OS Isolado.');
        }

        $item = $this->createMock(\DomainSystem\Plugins\commerce\Contracts\PurchasableItemInterface::class);
        $item->method('getId')->willReturn(77);
        $item->method('getItemType')->willReturn('dropship_product');
        $item->method('getTitle')->willReturn('Smartwatch Pro');
        $item->method('getPrice')->willReturn(199.90);
        $item->method('isAvailable')->willReturn(true);

        $resolver = $this->createMock(\DomainSystem\Plugins\commerce\Contracts\PurchasableItemResolverInterface::class);
        $resolver->method('resolve')->willReturn($item);

        $guard = $this->createMock(\DomainSystem\Plugins\commerce\Contracts\StockAvailabilityGuardInterface::class);
        $guard->method('supports')->willReturn(true);
        $guard->method('checkAvailability')->willThrowException(new RuntimeException('AliExpress 502'));

        $validator = new \DomainSystem\Plugins\commerce\Services\CartCheckoutValidator($resolver, [$guard]);
        $result = $validator->validate([
            'currency' => 'BRL',
            'items'    => [
                [
                    'item_type'  => 'dropship_product',
                    'item_id'    => 77,
                    'sku'        => 'SKU-77',
                    'quantity'   => 1,
                    'unit_price' => 199.90,
                ],
            ],
        ]);

        $this->assertFalse($result['valid']);
        $this->assertNotEmpty($result['divergences']);
        $this->assertSame('stock_check_unavailable', $result['divergences'][0]['code'] ?? '');
    }

    public function testDispatchServiceMarksStockConflictWhenAliExpressRejectsOutOfStock(): void
    {
        if (
            !class_exists(\DomainSystem\Plugins\domain_drop\Services\AliExpressOrderDispatchService::class)
            || !interface_exists(\DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface::class)
            || !interface_exists(\DomainSystem\Plugins\domain_drop\Contracts\DropshipOrderRepositoryInterface::class)
        ) {
            $this->markTestSkipped('Plugin domain_drop indisponível no modo Core OS Isolado.');
        }

        $order = [
            'order_ref'             => 'ORD_STOCK_RACE_01',
            'status'                => 'paid',
            'aliexpress_product_id' => '100500999111',
            'selected_sku'          => 'SKU-LAST-UNIT',
            'quantity'              => 1,
            'customer_name'         => 'Maria Silva',
            'customer_email'        => 'maria@example.com',
            'customer_phone'        => '12999998888',
            'customer_document'     => '12345678909',
            'shipping_address'      => [
                'street'  => 'Rua das Flores',
                'number'  => '100',
                'city'    => 'São José dos Campos',
                'state'   => 'SP',
                'zip'     => '12239853',
                'country' => 'BR',
            ],
        ];

        $orderRepo = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\DropshipOrderRepositoryInterface::class);
        $orderRepo->method('findByOrderRef')->with('ORD_STOCK_RACE_01')->willReturn($order);
        $orderRepo->method('claimForDispatch')->with('ORD_STOCK_RACE_01')->willReturn(true);
        $orderRepo->expects($this->once())
            ->method('releaseDispatchClaim')
            ->with('ORD_STOCK_RACE_01', 'stock_conflict')
            ->willReturn(true);

        $apiClient = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface::class);
        $apiClient->method('execute')->willReturn([
            'aliexpress_ds_order_create_response' => [
                'result' => [
                    'is_success' => false,
                    'error_code' => 'INVENTORY_HOLD_ERROR',
                    'error_msg'  => 'Product out of stock for SKU-LAST-UNIT',
                ],
            ],
        ]);

        $svc = new \DomainSystem\Plugins\domain_drop\Services\AliExpressOrderDispatchService($apiClient, $orderRepo);
        $res = $svc->dispatchOrder('ORD_STOCK_RACE_01', true);

        $this->assertFalse($res['success']);
        $this->assertTrue($res['stock_conflict'] ?? false);
        $this->assertTrue($res['requires_manual_intervention'] ?? false);
        $this->assertSame('INVENTORY_HOLD_ERROR', $res['error_code'] ?? '');
    }

    public function testCustomerNotificationOutboxRetriesFailedSmtpAndPreventsDuplicates(): void
    {
        if (
            !class_exists(\DomainSystem\Plugins\domain_drop\Services\CustomerNotificationOutboxService::class)
            || !class_exists(\DomainSystem\Plugins\domain_drop\Services\DropshipCustomerNotificationService::class)
            || !interface_exists(\DomainSystem\SystemApps\auth\Contracts\EmailSenderInterface::class)
        ) {
            $this->markTestSkipped('Plugin domain_drop indisponível no modo Core OS Isolado.');
        }

        $outboxPath = $this->tempDir . '/notif_outbox.json';
        $outbox = new \DomainSystem\Plugins\domain_drop\Services\CustomerNotificationOutboxService($outboxPath);

        $failingMailer = $this->createMock(\DomainSystem\SystemApps\auth\Contracts\EmailSenderInterface::class);
        $failingMailer->expects($this->once())
            ->method('send')
            ->willThrowException(new RuntimeException('SMTP temporary timeout'));

        $order = [
            'order_ref'      => 'ORD_MAIL_RETRY_1',
            'customer_name'  => 'João Cliente',
            'customer_email' => 'joao@example.com',
            'product_title'  => 'Fone ANC',
            'total_paid_brl' => 149.90,
        ];

        $notifierFail = new \DomainSystem\Plugins\domain_drop\Services\DropshipCustomerNotificationService(
            mailer: $failingMailer,
            outbox: $outbox
        );
        $this->assertFalse($notifierFail->notifyOrderPaid($order), 'Falha SMTP deve retornar false e enfileirar na outbox');

        $snap1 = $outbox->getSnapshot();
        $this->assertSame('pending', $snap1['ord_mail_retry_1:paid']['status'] ?? '');

        // SMTP volta ao ar -> processPending envia exatamente 1 vez e marca `sent`
        $okMailer = $this->createMock(\DomainSystem\SystemApps\auth\Contracts\EmailSenderInterface::class);
        $okMailer->expects($this->once())->method('send');

        $drain = $outbox->processPending($okMailer, 10, 5, time() + 600);
        $this->assertSame(1, $drain['sent']);
        $this->assertSame(0, $drain['remaining']);

        // Chamada repetida (ex.: webhook duplicado) NÃO dispara segundo e-mail (idempotência!)
        $notifierOk = new \DomainSystem\Plugins\domain_drop\Services\DropshipCustomerNotificationService(
            mailer: $okMailer,
            outbox: $outbox
        );
        $this->assertTrue($notifierOk->notifyOrderPaid($order));
    }
}
