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

    public function testAnonymousRawHttpGetWaitsForJsBeaconWhileWebdriverLogsAsBotAndUnverifiedIsRejected(): void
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

        $logStorage = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\DemandLogStorageInterface::class);
        // Webdriver deve ser gravado em logStorage como bot_crawler (aba Robôs/SEO)
        $logStorage->expects($this->once())
            ->method('appendInteraction')
            ->with($this->callback(static fn ($ev): bool => $ev->userType === 'bot_crawler' && $ev->productId === '100500999'));

        $metricsRepo = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\DemandMetricsRepositoryInterface::class);
        // Nenhum dos 3 cenários (GET seco, webdriver=1, POST sem js_verified) deve inflar métricas humanas
        $metricsRepo->expects($this->never())->method('incrementMetric');

        $tracker = new \DomainSystem\Plugins\domain_drop\Services\SessionGuardedDemandTracker(
            repository: $metricsRepo,
            session: null,
            debounceSeconds: 2,
            logStorage: $logStorage
        );

        $front = new \DomainSystem\Plugins\domain_drop\Controllers\DropshipFrontController(
            catalogRepo: $catalogRepo,
            demandTracker: $tracker
        );

        // 1. GET HTTP seco anônimo (proxy móvel sem JS) NÃO chama tracker e emite server_tracked: false
        $getResp = $front->singleProduct(new \DomainSystem\Core\Http\Request(), 'colete-peitoral-teste');
        $this->assertSame(200, $getResp->getStatusCode());
        $this->assertStringContainsString('server_tracked: false', $getResp->getContent());

        // 2. Beacon JS com webdriver=1 registra em Robôs/SEO (bot_crawler) sem incrementar métricas humanas
        $wdReq = (new \DomainSystem\Core\Http\Request())->withJsonBody([
            'product_id' => '100500999',
            'title'      => 'Colete Peitoral Teste',
            'category'   => 'pet',
            'action'     => 'view_details',
            'webdriver'  => 1,
        ]);
        $wdResp = $front->trackDemand($wdReq);
        $this->assertStringContainsString('"tracked":false', $wdResp->getContent());
        $this->assertStringContainsString('"user_type":"bot_crawler"', $wdResp->getContent());

        // 3. POST anônimo de view_details com js_verified=0 explícito deve ser rejeitado
        $unverifiedReq = (new \DomainSystem\Core\Http\Request())->withJsonBody([
            'product_id'  => '100500999',
            'action'      => 'view_details',
            'js_verified' => 0,
        ]);
        $unverifiedResp = $front->trackDemand($unverifiedReq);
        $this->assertStringContainsString('"reason":"js_unverified"', $unverifiedResp->getContent());
    }

    public function testLoggedInCustomerSetsServerTrackedTrueToAvoidJsDoubleCount(): void
    {
        $catalogRepo = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface::class);
        $catalogRepo->method('findBySlug')->willReturn(new \DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto(
            aliexpressId: '100500888',
            title: 'Produto Cliente Logado',
            slug: 'produto-cliente-logado',
            costPriceUsd: 5.0,
            salePriceBrl: 59.90,
            mainImageUrl: 'https://example.com/img.jpg',
            category: 'pet',
            id: 88
        ));

        $session = $this->createMock(SessionManagerInterface::class);
        $session->method('get')->willReturnCallback(static fn (string $k, mixed $d = null): mixed => match ($k) {
            'customer_id'    => 42,
            'customer_name'  => 'Maria Cliente',
            'customer_email' => 'maria@example.com',
            default          => $d,
        });
        $session->method('getCsrfToken')->willReturn('tok_test');

        $tracker = $this->createMock(\DomainSystem\Plugins\domain_drop\Contracts\DemandTrackerInterface::class);
        $tracker->expects($this->once())
            ->method('recordInteraction')
            ->with($this->callback(static fn ($ev): bool => $ev->userType === 'cliente_logado' && $ev->customerId === 42));

        $front = new \DomainSystem\Plugins\domain_drop\Controllers\DropshipFrontController(
            catalogRepo: $catalogRepo,
            demandTracker: $tracker,
            session: $session
        );

        $resp = $front->singleProduct(new \DomainSystem\Core\Http\Request(), 'produto-cliente-logado');
        $this->assertSame(200, $resp->getStatusCode());
        $this->assertStringContainsString('server_tracked: true', $resp->getContent());
        $this->assertStringNotContainsString('setTimeout(sendHumanViewBeacon', $resp->getContent());
        $this->assertStringContainsString('ev.isTrusted === false', $resp->getContent());
    }

    public function testIpGeoLookupServiceResolvesBatchFormatsFlagsAndUsesDiskCache(): void
    {
        $tmpCache = sys_get_temp_dir() . '/ds_ip_geo_test_' . uniqid() . '.json';
        $remoteCalls = 0;

        $svc = new \DomainSystem\Plugins\domain_drop\Services\IpGeoLookupService(
            cacheFile: $tmpCache,
            batchFetcher: static function (array $ips) use (&$remoteCalls): array {
                $remoteCalls++;
                return [
                    [
                        'status'      => 'success',
                        'query'       => '187.49.219.70',
                        'country'     => 'Brazil',
                        'countryCode' => 'BR',
                        'region'      => 'SP',
                        'city'        => 'Ribeirão Preto',
                        'isp'         => 'AR TELECOM',
                        'mobile'      => false,
                        'proxy'       => false,
                        'hosting'     => false,
                    ],
                    [
                        'status'      => 'success',
                        'query'       => '109.236.41.71',
                        'country'     => 'Albania',
                        'countryCode' => 'AL',
                        'region'      => '11',
                        'city'        => 'Tirana',
                        'isp'         => 'Abissnet sh.a.',
                        'mobile'      => false,
                        'proxy'       => false,
                        'hosting'     => false,
                    ],
                ];
            }
        );

        try {
            $first = $svc->resolveBatch(['127.0.0.1', '187.49.219.70', '109.236.41.71']);
            $this->assertSame(1, $remoteCalls);
            $this->assertSame('🏠 Rede Local', $first['127.0.0.1']['label']);
            $this->assertSame('BR', $first['187.49.219.70']['country_code']);
            $this->assertStringContainsString('Ribeirão Preto, SP', $first['187.49.219.70']['label']);
            $this->assertStringContainsString('Tirana, Albania', $first['109.236.41.71']['label']);

            // Segunda chamada deve vir 100% do cache em disco (zero novas chamadas remotas)
            $second = $svc->resolveBatch(['187.49.219.70', '109.236.41.71']);
            $this->assertSame(1, $remoteCalls);
            $this->assertSame($first['187.49.219.70']['label'], $second['187.49.219.70']['label']);
        } finally {
            if (is_file($tmpCache)) {
                @unlink($tmpCache);
            }
        }
    }
}
