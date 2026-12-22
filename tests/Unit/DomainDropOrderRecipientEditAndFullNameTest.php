<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Core\Contracts\SessionManagerInterface;
use DomainSystem\Core\Http\Request;
use DomainSystem\Plugins\domain_drop\Controllers\CustomerAccountController;
use DomainSystem\Plugins\domain_drop\Controllers\DropshipOrderAdminController;
use DomainSystem\Plugins\domain_drop\Repositories\PdoDropshipOrderRepository;
use PDO;
use PHPUnit\Framework\TestCase;

final class DomainDropOrderRecipientEditAndFullNameTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (
            !class_exists(DropshipOrderAdminController::class)
            || !class_exists(PdoDropshipOrderRepository::class)
            || !class_exists(CustomerAccountController::class)
        ) {
            $this->markTestSkipped('Plugin domain_drop não instalado no ambiente isolado.');
        }
    }

    public function testUpdateRecipientUpdatesNameCpfAndAddressAndPreservesExtraOrderMetadata(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $repo = new PdoDropshipOrderRepository($pdo);

        $repo->create([
            'order_ref'         => 'ORD_RECIP_01',
            'customer_name'     => 'Rachid Daher',
            'customer_email'    => 'comprador@example.com',
            'customer_document' => '12345678901',
            'shipping_address'  => [
                'name'                => 'Rachid Daher',
                'cpf'                 => '12345678901',
                'phone'               => '12996421820',
                'street'              => 'Rua Teste',
                'number'              => '84',
                'neighborhood'        => 'Centro',
                'city'                => 'Sao Jose dos Campos',
                'state'               => 'SP',
                'zip'                 => '12239853',
                'selected_color'      => 'Preto',
                'formatted_clipboard' => 'STALE_CLIPBOARD',
                'dossier'             => [
                    'customer' => ['name' => 'Rachid Daher', 'cpf' => '12345678901', 'phone' => '12996421820'],
                ],
            ],
            'status'         => 'paid',
            'total_paid_brl' => 47.61,
        ]);

        $flashType = null;
        $flashMsg = null;
        $session = $this->createMock(SessionManagerInterface::class);
        $session->method('getCsrfToken')->willReturn('csrf_ok');
        $session->method('setFlash')->willReturnCallback(static function (string $t, string $m) use (&$flashType, &$flashMsg): void {
            $flashType = $t;
            $flashMsg = $m;
        });

        $controller = new DropshipOrderAdminController(
            session: $session,
            orderRepo: $repo
        );

        $request = new Request(
            query: [],
            request: [
                'csrf_token'        => 'csrf_ok',
                'order_ref'         => 'ORD_RECIP_01',
                'customer_name'     => 'Hadel Rachid Daher Neto',
                'customer_document' => '111.222.333-44',
                'birth_date'        => '1985-08-25',
                'phone'             => '(12) 99642-1820',
                'street'            => 'Rua Antonio Vaz Santoro',
                'number'            => '84',
                'complement'        => 'casa',
                'neighborhood'      => 'Residencial Altos do Bosque',
                'city'              => 'São José dos Campos',
                'state'             => 'sp',
                'zip'               => '12239-853',
            ],
            server: ['REQUEST_METHOD' => 'POST']
        );

        $controller->updateRecipient($request, '1');

        $this->assertSame('success', $flashType);
        $this->assertStringContainsString('ORD_RECIP_01', (string)$flashMsg);

        $updated = $repo->findByOrderRef('ORD_RECIP_01');
        $this->assertIsArray($updated);
        $this->assertSame('Hadel Rachid Daher Neto', $updated['customer_name']);
        $this->assertSame('11122233344', $updated['customer_document']);

        $addr = json_decode((string)$updated['shipping_address'], true);
        $this->assertIsArray($addr);
        $this->assertSame('Hadel Rachid Daher Neto', $addr['name']);
        $this->assertSame('11122233344', $addr['cpf']);
        $this->assertSame('1985-08-25', $addr['birth_date']);
        $this->assertSame('Preto', $addr['selected_color']);
        $this->assertSame('SP', $addr['state']);
        $this->assertArrayNotHasKey('formatted_clipboard', $addr);
        $this->assertSame('Hadel Rachid Daher Neto', $addr['dossier']['customer']['name']);
        $this->assertSame('1985-08-25', $addr['dossier']['customer']['birth_date']);
    }

    public function testUpdateRecipientRejectsSingleWordName(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $repo = new PdoDropshipOrderRepository($pdo);
        $repo->create([
            'order_ref'      => 'ORD_RECIP_02',
            'customer_name'  => 'Rachid Daher',
            'customer_email' => 'comprador@example.com',
            'status'         => 'paid',
            'total_paid_brl' => 47.61,
        ]);

        $flashType = null;
        $session = $this->createMock(SessionManagerInterface::class);
        $session->method('getCsrfToken')->willReturn('csrf_ok');
        $session->method('setFlash')->willReturnCallback(static function (string $t) use (&$flashType): void {
            $flashType = $t;
        });

        $controller = new DropshipOrderAdminController(session: $session, orderRepo: $repo);
        $request = new Request(
            query: [],
            request: [
                'csrf_token'    => 'csrf_ok',
                'order_ref'     => 'ORD_RECIP_02',
                'customer_name' => 'Rachid',
            ],
            server: ['REQUEST_METHOD' => 'POST']
        );

        $controller->updateRecipient($request, '1');
        $this->assertSame('error', $flashType);
    }

    public function testCustomerRegistrationEnforcesFullNameForCustomsAndReceitaFederal(): void
    {
        $ctrlFile = dirname(__DIR__, 2) . '/src/Plugins/domain_drop/Controllers/CustomerAccountController.php';
        $loginView = dirname(__DIR__, 2) . '/src/Plugins/domain_drop/views/front/customer_login.php';
        $this->assertFileExists($ctrlFile);
        $this->assertFileExists($loginView);

        $ctrlSrc = (string)file_get_contents($ctrlFile);
        $viewSrc = (string)file_get_contents($loginView);

        $this->assertStringContainsString("preg_match('/^\\p{L}{2,}(?:\\s+\\p{L}+)+$/u', \$name)", $ctrlSrc);
        $this->assertStringContainsString('Receita Federal', $ctrlSrc);
        $this->assertStringContainsString('Nome Completo (igual ao CPF)', $viewSrc);
        $this->assertStringContainsString('Receita Federal', $viewSrc);
    }

    public function testAliExpressDispatchSendsBirthdayInDsExtendRequestTradeExtraParam(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $repo = new PdoDropshipOrderRepository($pdo);
        $repo->create([
            'order_ref'             => 'ORD_BIRTH_01',
            'customer_name'         => 'Maria Aparecida Oliveira',
            'customer_email'        => 'maria@example.com',
            'customer_document'     => '12345678901',
            'aliexpress_product_id' => '100500999999',
            'product_title'         => 'Microfone USB',
            'quantity'              => 1,
            'shipping_address'      => [
                'country'      => 'BR',
                'birth_date'   => '1985-08-25',
                'phone'        => '12999998888',
                'street'       => 'Rua Teste',
                'number'       => '100',
                'neighborhood' => 'Centro',
                'city'         => 'Sao Paulo',
                'state'        => 'SP',
                'zip'          => '01310100',
            ],
            'status'         => 'paid',
            'total_paid_brl' => 47.61,
        ]);

        $capturedBirthday = null;
        $api = $this->createMock(\DomainSystem\Plugins\domain_drop\Services\AliExpressApiClient::class);
        $api->expects($this->once())
            ->method('createDropshipOrder')
            ->willReturnCallback(static function (
                array $logisticsAddress,
                array $productItems,
                bool $tryToPay = true,
                ?string $payCurrency = null
            ) use (&$capturedBirthday): array {
                $capturedBirthday = $logisticsAddress['_trade_birthday'] ?? null;
                return ['result' => ['is_success' => true, 'order_list' => ['819912345678']]];
            });

        $dispatcher = new \DomainSystem\Plugins\domain_drop\Services\AliExpressOrderDispatchService($api, $repo);
        $res = $dispatcher->dispatchOrder('ORD_BIRTH_01', true);

        $this->assertTrue($res['success']);
        $this->assertSame('25081985', $capturedBirthday);
    }

    public function testAliExpressDispatchTransliteratesAccentsAndUppercasesRecipientName(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $repo = new PdoDropshipOrderRepository($pdo);
        $api = $this->createMock(\DomainSystem\Plugins\domain_drop\Services\AliExpressApiClient::class);
        $dispatcher = new \DomainSystem\Plugins\domain_drop\Services\AliExpressOrderDispatchService($api, $repo);

        $this->assertSame('Sao Jose dos Campos', $dispatcher->toAliExpressAscii('São José dos Campos', false));
        $this->assertSame('JOSE JOAO DA CONCEICAO', $dispatcher->toAliExpressAscii('José João da Conceição', true));
        $this->assertSame('Rua Sao Bento, N 84 Apto 2', $dispatcher->toAliExpressAscii('Rua São Bento, Nº 84 #Apto 2', false));
    }

    public function testOrderDetailRendersDedicatedOrderAndCustomerPage(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $repo = new PdoDropshipOrderRepository($pdo);
        $id = $repo->create([
            'order_ref'         => 'ORD_DETAIL_01',
            'customer_name'     => 'MAURA PEREIRA DE AZEVEDO',
            'customer_email'    => 'maura@example.com',
            'customer_document' => '16106911649',
            'product_title'     => 'Microfone USB de Mesa',
            'shipping_address'  => [
                'city'       => 'Sao Jose dos Campos',
                'state'      => 'SP',
                'birth_date' => '1980-05-10',
            ],
            'status'         => 'paid',
            'total_paid_brl' => 47.61,
        ]);

        $session = $this->createMock(SessionManagerInterface::class);
        $session->method('getCsrfToken')->willReturn('tok_detail');
        $session->method('getFlash')->willReturn(null);

        $controller = new DropshipOrderAdminController(session: $session, orderRepo: $repo);
        $response = $controller->orderDetail(new Request([], [], ['REQUEST_METHOD' => 'GET']), (string)$id);
        $html = $response->getContent();

        $this->assertStringContainsString('ORD_DETAIL_01', $html);
        $this->assertStringContainsString('MAURA PEREIRA DE AZEVEDO', $html);
        $this->assertStringContainsString('10/05/1980', $html);
        $this->assertStringContainsString('1. Produto, Despacho AliExpress', $html);
        $this->assertStringContainsString('2. Cliente, Endereço', $html);
        $this->assertStringContainsString('3. Pós-Venda, Disputas', $html);
    }
}
