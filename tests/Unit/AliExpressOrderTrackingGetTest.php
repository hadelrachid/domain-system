<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_drop\Contracts\AliExpressOrderTrackingReaderInterface;
use DomainSystem\Plugins\domain_drop\Services\AbstractTrackingContainer;
use DomainSystem\Plugins\domain_drop\Services\AliExpressApiClient;
use DomainSystem\Plugins\domain_drop\Services\Tracking\AliExpressTrackingProvider;
use PHPUnit\Framework\TestCase;

final class AliExpressOrderTrackingGetTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(AliExpressTrackingProvider::class) || !class_exists(AliExpressApiClient::class)) {
            $this->markTestSkipped('Plugin domain_drop não está instalado no ambiente core-isolated.');
        }
    }

    public function testAliExpressApiClientImplementsFormalTrackingReaderContract(): void
    {
        $this->assertTrue(interface_exists(AliExpressOrderTrackingReaderInterface::class));
        $this->assertTrue(is_subclass_of(AliExpressApiClient::class, AliExpressOrderTrackingReaderInterface::class));
        $this->assertSame('aliexpress.ds.order.tracking.get', AliExpressOrderTrackingReaderInterface::ENDPOINT_ORDER_TRACKING);
        $this->assertSame('aliexpress.trade.ds.order.get', AliExpressOrderTrackingReaderInterface::ENDPOINT_ORDER_GET);
        $this->assertSame('aliexpress.ds.order.get', AliExpressOrderTrackingReaderInterface::ENDPOINT_ORDER_GET_LEGACY_FALLBACK);
    }

    public function testTrackingProviderDiscoversMailNoAndEventsViaOfficialDsOrderTrackingGet(): void
    {
        $client = $this->getMockBuilder(AliExpressApiClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getDropshipOrderTracking'])
            ->getMock();

        $client->expects($this->once())
            ->method('getDropshipOrderTracking')
            ->with('8216808987679708', 'pt_BR')
            ->willReturn([
                'result' => [
                    'ret'  => 'true',
                    'data' => [
                        'tracking_detail_line_list' => [
                            [
                                'mail_no'        => 'NM821680898BR',
                                'carrier_name'   => 'AliExpress Selection Standard',
                                'cp_name'        => 'Cainiao',
                                'cp_website_url' => 'https://global.cainiao.com/',
                                'detail_node_list' => [
                                    [
                                        'time_stamp'           => '1766850000000',
                                        'tracking_detail_desc' => 'Pacote em trânsito para o país de destino',
                                        'tracking_name'        => 'In transit',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ]);

        $provider = new AliExpressTrackingProvider($client);
        $res = $provider->fetchTracking([
            'provider'          => 'aliexpress_cainiao',
            'provider_order_id' => '8216808987679708',
            'tracking_code'     => '',
        ]);

        $this->assertIsArray($res);
        $this->assertSame('NM821680898BR', $res['tracking_code']);
        $this->assertSame('AliExpress Selection Standard', $res['carrier']);
        $this->assertSame('https://global.cainiao.com/', $res['official_url']);
        $this->assertSame(AbstractTrackingContainer::STATUS_IN_TRANSIT, $res['status']);
        $this->assertCount(1, $res['events']);
        $this->assertSame('Pacote em trânsito para o país de destino', $res['last_event_text']);
    }
}
