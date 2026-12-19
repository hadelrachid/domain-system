<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DomainBlogAffiliateBlockTest extends TestCase
{
    protected function setUp(): void
    {
        if (
            !class_exists(\DomainSystem\Plugins\domain_blog\Blocks\AffiliateOfferBlockRenderer::class)
            || !class_exists(\DomainSystem\Plugins\domain_blog\Blocks\BlockRendererRegistry::class)
            || !class_exists(\DomainSystem\Plugins\domain_blog\Services\ContentBlockValidator::class)
            || !class_exists(\DomainSystem\Plugins\domain_blog\DTO\ContentBlockDto::class)
        ) {
            $this->markTestSkipped('Plugin domain_blog indisponível no modo Core OS Isolado.');
        }
    }

    public function testAffiliateOfferBlockRendersWithSponsoredRelAndPreservesTrackingUrl(): void
    {
        $registry = \DomainSystem\Plugins\domain_blog\Blocks\BlockRendererRegistry::createDefault();
        $affUrl = 'https://s.click.aliexpress.com/e/_c0d3x?aff_fcid=12345&tt=CPS_NORMAL';

        $block = new \DomainSystem\Plugins\domain_blog\DTO\ContentBlockDto('affiliate_offer', [
            'title'         => 'Fone Bluetooth QCY MeloBuds ANC',
            'affiliate_url' => $affUrl,
            'partner_name'  => 'AliExpress',
            'image_url'     => 'https://rachidd.com/assets/media/products/sample_gallery.webp',
            'badge'         => 'Parceiro Oficial • AliExpress',
            'price_label'   => 'A partir de R$ 219,90',
            'cta_label'     => 'Ver Oferta no AliExpress ↗',
        ], 0);

        $html = $registry->renderAll([$block]);

        $this->assertStringContainsString('dblog-affiliate-card', $html);
        $this->assertStringContainsString('rel="sponsored nofollow noopener noreferrer"', $html);
        $this->assertStringContainsString('target="_blank"', $html);
        $this->assertStringContainsString('aff_fcid=12345&amp;tt=CPS_NORMAL', $html);
        $this->assertStringNotContainsString('utm_source=blog', $html, 'URL de afiliado não pode ter query UTM sobrescrevendo tracking do parceiro');
        $this->assertStringContainsString('Link de afiliado:', $html);
        $this->assertStringContainsString('A partir de R$ 219,90', $html);
    }

    public function testAffiliateOfferValidatorRejectsNonHttpOrJavascriptUrls(): void
    {
        $validator = new \DomainSystem\Plugins\domain_blog\Services\ContentBlockValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('affiliate_offer');

        $validator->validateAndHydrate([
            [
                'type' => 'affiliate_offer',
                'data' => [
                    'title'         => 'Oferta Maliciosa',
                    'affiliate_url' => 'javascript:alert(1)',
                ],
            ],
        ]);
    }
}
