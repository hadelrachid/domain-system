<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Core\Contracts\SessionManagerInterface;
use PHPUnit\Framework\TestCase;

final class DomainDropBotFilterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(\DomainSystem\Plugins\domain_drop\Services\BotUserAgentDetector::class)) {
            $this->markTestSkipped('Plugin domain_drop ausente no ambiente core-isolated.');
        }
    }

    public function testDetectsGoogleIpv6BingbotMetaEmptyUaAndScrapers(): void
    {
        $detector = \DomainSystem\Plugins\domain_drop\Services\BotUserAgentDetector::class;
        $normalUa = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/124.0.0.0 Safari/537.36';

        // Google IPv6 (caso real da tela do usuário: 2001:4860:7:303::91)
        $this->assertTrue($detector::isBot($normalUa, '2001:4860:7:303::91'));
        // Google IPv4, Bingbot, Applebot, Meta IPv6
        $this->assertTrue($detector::isBot($normalUa, '66.249.66.10'));
        $this->assertTrue($detector::isBot($normalUa, '40.77.167.25'));
        $this->assertTrue($detector::isBot($normalUa, '17.241.75.10'));
        $this->assertTrue($detector::isBot($normalUa, '2a03:2880:f10c::face:b00c'));
        // Datacenters de nuvem (Tencent Cloud, IBM, Alibaba, Huawei) — casos reais da tela
        $this->assertTrue($detector::isBot($normalUa, '129.226.204.33'));
        $this->assertTrue($detector::isBot($normalUa, '43.153.53.60'));
        $this->assertTrue($detector::isBot($normalUa, '43.153.109.182'));
        $this->assertTrue($detector::isBot($normalUa, '9.129.49.5'));
        $this->assertTrue($detector::isBot('', '43.153.53.60'));
        $this->assertTrue($detector::isBot('', '129.226.204.33'));
        $this->assertTrue($detector::isBot($normalUa, '47.88.12.34'));
        $this->assertTrue($detector::isBot($normalUa, '114.119.130.10'));
        // Clientes HTTP
        $this->assertTrue($detector::isBot('python-requests/2.31.0', '177.115.55.98'));
        $this->assertTrue($detector::isBot('curl/8.5.0', '177.115.55.98'));
        // Checagem retroativa somente por IP (usada em views/admin/demand.php com $userAgent = '')
        $this->assertTrue($detector::isBot('', '2001:4860:7:303::91'));
        $this->assertFalse($detector::isBot('', '177.115.55.98'));

        // Visitante humano real do Brasil NÃO deve ser marcado como bot
        $this->assertFalse($detector::isBot($normalUa, '177.115.55.98'));
        $this->assertFalse($detector::isBot($normalUa, '201.1.20.254'));
    }

    public function testSessionGuardedTrackerSkipsLoggedInAdminAndFlagsDistributedBursts(): void
    {
        $repo = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\DemandMetricsRepositoryInterface::class);
        $logStorage = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\DemandLogStorageInterface::class);

        // 1. Sessão logada de Admin deve ser ignorada silenciosamente
        $adminSession = $this->createMock(SessionManagerInterface::class);
        $adminSession->method('has')->with('user_id')->willReturn(true);
        $adminSession->method('get')->willReturnCallback(static fn (string $k, mixed $d = null) => $k === 'user_role' ? 'admin' : $d);

        $repo->expects($this->never())->method('incrementMetric');

        $trackerAdmin = new \DomainSystem\Plugins\domain_drop\Services\SessionGuardedDemandTracker($repo, $adminSession, 2, $logStorage);
        $adminEvent = new \DomainSystem\Plugins\domain_drop\DTO\DemandEvent(
            productId: '1005001',
            productTitle: 'Produto Teste',
            categorySlug: 'eletronicos',
            actionType: 'view',
            userType: 'externo',
            ipAddress: '201.1.20.254'
        );
        $this->assertFalse($trackerAdmin->recordInteraction($adminEvent));

        // 2. Rajada distribuída (>= 4 IPs distintos em 5s) deve ser rebaixada para bot_crawler
        $now = date('Y-m-d H:i:s');
        $burstLog = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\DemandLogStorageInterface::class);
        $burstLog->method('getRecentInteractions')->willReturn([
            ['ip_address' => '27.130.185.169', 'timestamp' => $now],
            ['ip_address' => '14.191.66.101',  'timestamp' => $now],
            ['ip_address' => '78.160.191.109', 'timestamp' => $now],
        ]);
        $burstLog->expects($this->once())
            ->method('appendInteraction')
            ->with($this->callback(static fn ($ev): bool => $ev->userType === 'bot_crawler'));

        $repo2 = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\DemandMetricsRepositoryInterface::class);
        $repo2->expects($this->never())->method('incrementMetric');

        $trackerBurst = new \DomainSystem\Plugins\domain_drop\Services\SessionGuardedDemandTracker($repo2, null, 2, $burstLog);
        $burstEvent = new \DomainSystem\Plugins\domain_drop\DTO\DemandEvent(
            productId: '1005002',
            productTitle: 'Produto Rajada',
            categorySlug: 'moda',
            actionType: 'view',
            userType: 'externo',
            ipAddress: '187.222.19.167'
        );
        $this->assertFalse($trackerBurst->recordInteraction($burstEvent));
    }

    public function testAnonymousRawHttpGetWaitsForJsBeaconWhileWebdriverIsRejected(): void
    {
        $catalogRepo = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface::class);
        $catalogRepo->method('findBySlug')->willReturn(new \DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto(
            aliexpressId: '100500999',
            title: 'Colete Peitoral Teste',
            slug: 'colete-peitoral-teste',
            costPriceUsd: 5.0,
            salePriceBrl: 59.90,
            mainImageUrl: 'https://example.com/img.jpg',
            category: 'pet',
            id: 99
        ));

        $tracker = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\DemandTrackerInterface::class);
        // GET HTTP seco anônimo (proxy móvel sem JS) NÃO deve chamar recordInteraction como humano
        $tracker->expects($this->never())->method('recordInteraction');

        $front = new \DomainSystem\Plugins\domain_drop\Controllers\DropshipFrontController(
            catalogRepo: $catalogRepo,
            demandTracker: $tracker
        );

        $getResp = $front->singleProduct(new \DomainSystem\Core\Http\Request(), 'colete-peitoral-teste');
        $this->assertSame(200, $getResp->getStatusCode());

        // Beacon JS com webdriver=1 deve ser rejeitado sem chamar recordInteraction
        $wdReq = (new \DomainSystem\Core\Http\Request())->withJsonBody([
            'product_id' => '100500999',
            'action'     => 'view_details',
            'webdriver'  => true,
        ]);
        $wdResp = $front->trackDemand($wdReq);
        $this->assertStringContainsString('"tracked":false', $wdResp->getContent());
    }
}
