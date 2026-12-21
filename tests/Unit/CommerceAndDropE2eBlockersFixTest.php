<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Core\Http\Request;
use DomainSystem\Plugins\commerce\Services\Gateways\MercadoPagoGateway;
use PHPUnit\Framework\TestCase;

final class CommerceAndDropE2eBlockersFixTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(MercadoPagoGateway::class)) {
            $this->markTestSkipped('Plugin commerce não está presente no ambiente core-isolated.');
        }
    }

    public function testMercadoPagoCartFailureBackUrlNeverHasDoubleQuestionMark(): void
    {
        $capturedPayload = [];

        $gateway = new class($capturedPayload) extends MercadoPagoGateway {
            private array $captured;

            public function __construct(array &$captured)
            {
                parent::__construct('APP_USR_TEST_TOKEN');
                $this->captured = &$captured;
            }

            protected function sendHttpRequest(string $method, string $url, array $data = []): array
            {
                $this->captured = $data;
                return [
                    'init_point'         => 'https://www.mercadopago.com.br/checkout/v1/redirect?pref_id=123',
                    'sandbox_init_point' => 'https://sandbox.mercadopago.com.br/checkout/v1/redirect?pref_id=123',
                ];
            }
        };

        $res = $gateway->processPayment([
            'order_ref'     => 'ORD_CART_TEST_1',
            'total'         => 150.00,
            'item_type'     => 'dropship_product',
            'item_id'       => 10,
            'is_cart'       => true,
            'student_name'  => 'Maria Silva',
            'student_email' => 'maria@example.com',
        ], [
            'method'    => 'checkout_pro',
            'payer_cpf' => '12345678901',
        ]);

        $this->assertSame('pending', $res->status);
        $this->assertNotEmpty($res->redirectUrl);
        $failureUrl = (string)($capturedPayload['back_urls']['failure'] ?? '');
        $this->assertStringContainsString('/checkout/carrinho?cancelled=1&payment_status=failure&order_ref=ORD_CART_TEST_1', $failureUrl);
        $this->assertSame(1, substr_count($failureUrl, '?'), 'URL de falha nunca deve conter dois sinais de interrogação.');
    }

    public function testMercadoPagoWebhookHandlesMerchantOrderAndReturnsCurrency(): void
    {
        $calledUrls = [];

        $gateway = new class($calledUrls) extends MercadoPagoGateway {
            private array $urls;

            public function __construct(array &$urls)
            {
                parent::__construct('APP_USR_TEST_TOKEN');
                $this->urls = &$urls;
            }

            protected function sendHttpRequest(string $method, string $url, array $data = []): array
            {
                $this->urls[] = $url;
                if (str_contains($url, '/merchant_orders/998877')) {
                    return [
                        'id'                 => 998877,
                        'external_reference' => 'ORD_MO_2026',
                        'total_amount'       => 199.90,
                        'paid_amount'        => 199.90,
                        'order_status'       => 'paid',
                        'payments'           => [
                            [
                                'id'                 => 55443322,
                                'status'             => 'approved',
                                'transaction_amount' => 199.90,
                                'currency_id'        => 'BRL',
                            ],
                        ],
                    ];
                }
                return [
                    'id'                 => 776655,
                    'external_reference' => 'ORD_PAY_2026',
                    'status'             => 'approved',
                    'transaction_amount' => 89.90,
                    'currency_id'        => 'BRL',
                ];
            }
        };

        $moReq = new Request(['topic' => 'merchant_order', 'id' => '998877'], [], [], [], ['REQUEST_METHOD' => 'POST']);
        $moResult = $gateway->handleWebhook($moReq);

        $this->assertIsArray($moResult);
        $this->assertSame('ORD_MO_2026', $moResult['order_ref']);
        $this->assertSame('approved', $moResult['status']);
        $this->assertSame('55443322', $moResult['transaction_id']);
        $this->assertEqualsWithDelta(199.90, (float)$moResult['total'], 0.01);
        $this->assertSame('BRL', $moResult['currency']);
        $this->assertStringContainsString('/merchant_orders/998877', $calledUrls[0] ?? '');

        $payReq = new Request(['type' => 'payment', 'data_id' => '776655'], [], [], [], ['REQUEST_METHOD' => 'POST']);
        $payResult = $gateway->handleWebhook($payReq);

        $this->assertIsArray($payResult);
        $this->assertSame('ORD_PAY_2026', $payResult['order_ref']);
        $this->assertSame('approved', $payResult['status']);
        $this->assertSame('BRL', $payResult['currency']);
    }
}
