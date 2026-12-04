<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_drop\DTO\PaymentApprovedPayload;
use DomainSystem\Plugins\domain_drop\Repositories\PdoDropshipOrderRepository;
use DomainSystem\Plugins\domain_drop\Services\DropshipCustomerNotificationService;
use DomainSystem\SystemApps\auth\Contracts\EmailSenderInterface;
use DomainSystem\SystemApps\Database\Connection;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Testes de validação de F3 (prazo honesto UNKNOWN) e F4 (DTO explícito PaymentApprovedPayload).
 */
final class DomainDropF3F4HardeningTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(PaymentApprovedPayload::class) || !class_exists(PdoDropshipOrderRepository::class)) {
            $this->markTestSkipped('Plugin domain_drop não está presente neste ambiente core-isolated.');
        }
    }

    public function testUnknownOriginDoesNotDefaultToSevenDays(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec("
            CREATE TABLE domain_drop_orders (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                order_ref VARCHAR(120) UNIQUE,
                product_id INTEGER DEFAULT 0,
                customer_name VARCHAR(255) DEFAULT '',
                customer_email VARCHAR(255) DEFAULT '',
                customer_document VARCHAR(64) DEFAULT NULL,
                shipping_address TEXT DEFAULT NULL,
                aliexpress_order_id VARCHAR(120) DEFAULT NULL,
                tracking_code VARCHAR(120) DEFAULT NULL,
                status VARCHAR(40) DEFAULT 'paid',
                total_paid_brl REAL DEFAULT 0,
                seller_origin VARCHAR(16) DEFAULT 'UNKNOWN',
                seller_name VARCHAR(255) DEFAULT NULL,
                seller_email VARCHAR(255) DEFAULT NULL,
                expected_delivery_days INTEGER DEFAULT NULL,
                created_at DATETIME,
                updated_at DATETIME
            )
        ");

        $conn = $this->createMock(Connection::class);
        $conn->method('getPdo')->willReturn($pdo);
        $repo = new PdoDropshipOrderRepository($conn);

        $repo->create(['order_ref' => 'ORD_UNK', 'seller_origin' => 'UNKNOWN']);
        $repo->create(['order_ref' => 'ORD_OMIT']);
        $repo->create(['order_ref' => 'ORD_BR', 'seller_origin' => 'BR']);
        $repo->create(['order_ref' => 'ORD_CN', 'seller_origin' => 'CN']);

        $unk = $repo->findByOrderRef('ORD_UNK');
        $omit = $repo->findByOrderRef('ORD_OMIT');
        $br = $repo->findByOrderRef('ORD_BR');
        $cn = $repo->findByOrderRef('ORD_CN');

        $this->assertSame('UNKNOWN', $unk['seller_origin']);
        $this->assertSame(0, (int)$unk['expected_delivery_days'], 'Origem UNKNOWN não deve inventar prazo de 7 dias.');
        $this->assertSame('UNKNOWN', $omit['seller_origin']);
        $this->assertSame(0, (int)$omit['expected_delivery_days']);
        $this->assertSame(7, (int)$br['expected_delivery_days']);
        $this->assertSame(25, (int)$cn['expected_delivery_days']);
    }

    public function testNotificationEmailShowsHonestTextWhenDeliveryDaysIsNull(): void
    {
        $capturedHtml = '';
        $mailer = $this->createMock(EmailSenderInterface::class);
        $mailer->expects($this->once())
            ->method('send')
            ->willReturnCallback(function (string $to, string $subject, string $html) use (&$capturedHtml): void {
                $capturedHtml = $html;
            });

        $notif = new DropshipCustomerNotificationService($mailer, 'RachidD Store', 'contato@rachidd.com');
        $sent = $notif->notifyOrderPaid([
            'order_ref'              => 'ORD_HONEST_01',
            'customer_name'          => 'Marina',
            'customer_email'         => 'marina@teste.com',
            'product_title'          => 'Calça Alfaiataria',
            'total_paid_brl'         => 149.90,
            'expected_delivery_days' => null,
        ]);

        $this->assertTrue($sent);
        $this->assertStringContainsString('A confirmar pelo fornecedor', $capturedHtml);
        $this->assertStringNotContainsString('15 dias úteis', $capturedHtml);
    }

    public function testPaymentApprovedPayloadIgnoresOtherDomainsAndFailsLoudOnMissingOrderRef(): void
    {
        $this->assertNull(PaymentApprovedPayload::fromArray([
            'item_type' => 'course',
            'item_id'   => 10,
            'order_ref' => 'ORD_ACADEMY_1',
        ]));

        $dto = PaymentApprovedPayload::fromArray([
            'item_type'       => 'dropship_product',
            'item_id'         => 55,
            'order_ref'       => 'ORD_DROP_55',
            'origin_snapshot' => 'INVALID_CODE',
            'sku'             => 'SKU-AZUL-M',
            'quantity'        => 3,
            'total'           => 299.70,
            'customer_name'   => 'Pedro',
            'customer_email'  => 'PEDRO@TESTE.COM',
        ]);

        $this->assertNotNull($dto);
        $this->assertSame('ORD_DROP_55', $dto->orderRef);
        $this->assertSame('UNKNOWN', $dto->originSnapshot);
        $this->assertSame('SKU-AZUL-M', $dto->sku);
        $this->assertSame(3, $dto->quantity);
        $this->assertSame('pedro@teste.com', $dto->customerEmail);
        $this->assertNull($dto->sessionId);

        $this->expectException(InvalidArgumentException::class);
        PaymentApprovedPayload::fromArray([
            'item_type' => 'dropship_product',
            'item_id'   => 55,
            'order_ref' => '',
        ]);
    }

    public function testAdminUpdateProductConfigPersistsShipFromAndCustomDeliveryEstimate(): void
    {
        $savedDto = null;
        $product = new \DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto(
            aliexpressId: '100500777777',
            title: 'Jaqueta Inverno',
            slug: 'jaqueta-inverno',
            costPriceUsd: 20.0,
            salePriceBrl: 189.90,
            mainImageUrl: 'https://cdn.example.com/jaq.jpg',
            category: 'moda',
            attributes: [],
            status: 'published',
            id: 77
        );

        $catalogRepo = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface::class);
        $catalogRepo->method('findById')->with(77)->willReturn($product);
        $catalogRepo->expects($this->once())->method('save')->willReturnCallback(
            function (\DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto $dto) use (&$savedDto): int {
                $savedDto = $dto;
                return 77;
            }
        );

        $mining = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\ProductMiningServiceInterface::class);
        $currency = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\CurrencyConverterInterface::class);
        $session = $this->createMock(\DomainSystem\Core\Contracts\SessionManagerInterface::class);
        $session->method('getCsrfToken')->willReturn('csrf_ok_77');

        $controller = new \DomainSystem\Plugins\domain_drop\Controllers\DropshipAdminController(
            catalogRepo: $catalogRepo,
            miningService: $mining,
            currencyConverter: $currency,
            session: $session
        );

        $req = new \DomainSystem\Core\Http\Request([], [
            'csrf_token'        => 'csrf_ok_77',
            'ship_from'         => 'CN',
            'delivery_estimate' => '17 de Dez até 29 de Dez',
            'frete_tipo'        => 'gratis',
            'frete_gratis'      => '1',
        ], [
            'REQUEST_METHOD'        => 'POST',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ]);

        $resp = $controller->updateProductConfig($req, '77');
        $this->assertSame(200, $resp->getStatusCode());
        $data = json_decode($resp->getContent(), true);
        $this->assertTrue($data['success']);
        $this->assertSame('CN', $data['ship_from']);
        $this->assertSame('17 de Dez até 29 de Dez', $data['delivery_estimate']);

        $this->assertNotNull($savedDto);
        $this->assertSame('CN', $savedDto->attributes['ship_from']);
        $this->assertTrue($savedDto->attributes['origem_china']);
        $this->assertFalse($savedDto->attributes['origem_brasil']);
        $this->assertSame('17 de Dez até 29 de Dez', $savedDto->attributes['delivery_estimate']);
    }
}
