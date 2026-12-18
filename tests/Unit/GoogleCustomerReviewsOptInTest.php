<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class GoogleCustomerReviewsOptInTest extends TestCase
{
    public function testSuccessViewRendersGoogleCustomerReviewsSnippetWhenMerchantIdIsConfigured(): void
    {
        $viewFile = dirname(__DIR__, 2) . '/src/Plugins/commerce/views/front/success.php';
        if (!is_file($viewFile)) {
            $this->markTestSkipped('Plugin commerce indisponível no modo Core OS Isolado.');
        }

        $baseUrl = 'https://rachidd.com';
        $order = [
            'order_ref'      => 'ORD_GCR_001',
            'status'         => 'paid',
            'total'          => 149.90,
            'customer_email' => 'cliente@example.com',
            'customer_name'  => 'Ana Teste',
        ];
        $item = ['title' => 'Mini PC', 'image' => '', 'price' => 149.90];
        $orderItems = [];
        $dropshipOrder = [
            'shipping_address' => ['country' => 'BR', 'street' => 'Rua A', 'city' => 'SJC', 'state' => 'SP', 'zip' => '12239-853'],
        ];
        $pendingPayment = null;
        $csrfToken = 'tok_123';
        $googleMerchantId = 5936638236;
        $googleReviewsDeliveryDays = 12;

        ob_start();
        require $viewFile;
        $html = (string)ob_get_clean();

        $this->assertStringContainsString('https://apis.google.com/js/platform.js?onload=renderOptIn', $html);
        $this->assertStringContainsString('"merchant_id":5936638236', $html);
        $this->assertStringContainsString('"order_id":"ORD_GCR_001"', $html);
        $this->assertStringContainsString('"email":"cliente@example.com"', $html);
        $this->assertStringContainsString('"delivery_country":"BR"', $html);
        $this->assertMatchesRegularExpression('/"estimated_delivery_date":"\d{4}-\d{2}-\d{2}"/', $html);
    }

    public function testSuccessViewOmitsGoogleCustomerReviewsSnippetWhenMerchantIdIsEmpty(): void
    {
        $viewFile = dirname(__DIR__, 2) . '/src/Plugins/commerce/views/front/success.php';
        if (!is_file($viewFile)) {
            $this->markTestSkipped('Plugin commerce indisponível no modo Core OS Isolado.');
        }

        $baseUrl = 'https://rachidd.com';
        $order = [
            'order_ref'      => 'ORD_GCR_002',
            'status'         => 'paid',
            'total'          => 99.90,
            'customer_email' => 'cliente@example.com',
        ];
        $item = ['title' => 'Produto Teste', 'image' => '', 'price' => 99.90];
        $orderItems = [];
        $dropshipOrder = null;
        $pendingPayment = null;
        $csrfToken = 'tok_123';
        $googleMerchantId = 0;
        $googleReviewsDeliveryDays = 12;

        ob_start();
        require $viewFile;
        $html = (string)ob_get_clean();

        $this->assertStringNotContainsString('surveyoptin', $html);
    }
}
