<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class DomainBlogBotFilterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(\DomainSystem\Plugins\domain_blog\Services\BlogTrafficBotFilter::class)) {
            $this->markTestSkipped('Plugin domain_blog ausente no ambiente core-isolated.');
        }
    }

    public function testBlocksCloudDatacenterIpsGoogleIpv6AndAllowsBrazilianHumans(): void
    {
        $f = \DomainSystem\Plugins\domain_blog\Services\BlogTrafficBotFilter::class;
        $chromeUa = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/124.0.0.0 Safari/537.36';

        // Bots de nuvem e crawlers mesmo com User-Agent de Chrome
        $this->assertTrue($f::isBot($chromeUa, '2001:4860:7:303::91'));
        $this->assertTrue($f::isBot($chromeUa, '129.226.204.33'));
        $this->assertTrue($f::isBot($chromeUa, '43.153.53.60'));
        $this->assertTrue($f::isBot($chromeUa, '9.129.49.5'));
        $this->assertTrue($f::isBot($chromeUa, '47.88.12.34'));
        $this->assertTrue($f::isBot($chromeUa, '114.119.130.10'));
        $this->assertTrue($f::isBot('playwright/1.44', '177.115.55.98'));

        // Leitores humanos reais do Brasil passam normalmente
        $this->assertFalse($f::isBot($chromeUa, '177.115.55.98', 'pt-BR,pt;q=0.9'));
        $this->assertFalse($f::isBot($chromeUa, '201.1.20.254', 'pt-BR'));
    }
}
