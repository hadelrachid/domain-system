<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Core\Contracts\OsRuntimeInterface;
use DomainSystem\Core\Http\Request;
use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use DomainSystem\Plugins\domain_drop\Services\Storefront\MerchantFeedItemBuilder;
use DomainSystem\Plugins\seo\Contracts\RobotsTxtGeneratorInterface;
use DomainSystem\Plugins\seo\Contracts\SitemapGeneratorInterface;
use DomainSystem\Plugins\seo\Controllers\SeoPublicFeedController;
use DomainSystem\Plugins\seo\Services\GoogleMerchantFeedGenerator;
use PHPUnit\Framework\TestCase;

final class GoogleMerchantFeedSanitizationTest extends TestCase
{
    protected function setUp(): void
    {
        if (
            !class_exists(GoogleMerchantFeedGenerator::class)
            || !class_exists(SeoPublicFeedController::class)
            || !class_exists(MerchantFeedItemBuilder::class)
        ) {
            $this->markTestSkipped('Plugins seo e domain_drop indisponíveis no modo Core OS Isolado.');
        }
    }

    public function testMerchantFeedItemBuilderSanitizesAliExpressMetadataAndBuildsFactualFields(): void
    {
        $dirtyDescription = <<<HTML
<p>Calça montaria feminina com modelagem cintura alta em tecido cirrê grosso confortável.</p>
<p>✨ Qualidade Comprovada Item selecionado.</p>
<p>🚚 Envio com Rastreio no WhatsApp.</p>
<p>📐 Especificações Técnicas store_id: 1105794293 store_url: https://www.aliexpress.com/store/1105794293 aliexpress_url: https://pt.aliexpress.com/item/123.html entreposto_brasil: 1 frete_expresso: Sedex</p>
HTML;

        $product = new DropshipProductDto(
            aliexpressId: '1005012969954341',
            title: 'Calça Feminina Cintura Alta Montaria',
            slug: 'calca-feminina-cintura-alta-montaria-4341',
            costPriceUsd: 6.50,
            salePriceBrl: 90.99,
            mainImageUrl: 'https://ae-pic-a1.aliexpress-media.com/kf/main.jpg',
            images: [
                'https://ae-pic-a1.aliexpress-media.com/kf/main.jpg',
                'https://ae-pic-a1.aliexpress-media.com/kf/extra1.jpg',
                'https://ae-pic-a1.aliexpress-media.com/kf/extra2.jpg',
                'http://insecure.example.com/skip.jpg',
            ],
            category: 'Moda Fitness',
            description: $dirtyDescription,
            rating: 0.0,
            ordersCount: 16,
            attributes: [
                'frete_gratis' => true,
                'frete_valor'  => 0.0,
            ],
            status: 'published',
            id: 4341
        );

        $builder = new MerchantFeedItemBuilder();
        $item = $builder->build($product, 'https://rachidd.com');

        $this->assertIsArray($item);
        $this->assertSame('no', $item['identifier_exists']);
        $this->assertSame(0.0, $item['shipping_price']);
        $this->assertSame('BR', $item['shipping_country']);
        $this->assertSame('https://ae-pic-a1.aliexpress-media.com/kf/main.jpg', $item['image_link']);
        $this->assertSame([], $item['additional_image_links']);

        $desc = (string)$item['description'];
        $this->assertStringContainsString('Calça montaria feminina', $desc);
        $this->assertStringNotContainsString('aliexpress', strtolower($desc));
        $this->assertStringNotContainsString('store_id', $desc);
        $this->assertStringNotContainsString('entreposto_brasil', $desc);
        $this->assertStringNotContainsString('whatsapp', strtolower($desc));
        $this->assertStringNotContainsString('sedex', strtolower($desc));
        $this->assertStringNotContainsString('https://', $desc);

        // Gera XML completo e valida tags obrigatórias do Google Merchant Center
        $xml = (new GoogleMerchantFeedGenerator())->generateGoogleShoppingXml([$item], [
            'title' => 'RachidD',
            'link'  => 'https://rachidd.com',
        ]);

        $this->assertStringContainsString('<g:identifier_exists>no</g:identifier_exists>', $xml);
        $this->assertStringContainsString('<g:image_link>https://ae-pic-a1.aliexpress-media.com/kf/main.jpg</g:image_link>', $xml);
        $this->assertStringNotContainsString('<g:additional_image_link>', $xml);
        $this->assertStringContainsString('<g:shipping>', $xml);
        $this->assertStringContainsString('<g:country>BR</g:country>', $xml);
        $this->assertStringContainsString('<g:price>0.00 BRL</g:price>', $xml);
    }

    public function testSeoPublicFeedControllerSupportsMediaResolveUrlPlugAndFallback(): void
    {
        $sitemap = $this->createMock(SitemapGeneratorInterface::class);
        $robots = $this->createMock(RobotsTxtGeneratorInterface::class);

        $baseItem = [
            'id'                     => 'SKU_1',
            'title'                  => 'Produto Teste',
            'description'            => 'Descrição limpa sem links https://malicious.example.com/x',
            'link'                   => 'https://rachidd.com/produto/teste',
            'image_link'             => 'https://ae01.alicdn.com/kf/a.jpg',
            'additional_image_links' => ['https://ae01.alicdn.com/kf/b.jpg'],
            'price'                  => 59.90,
            'currency'               => 'BRL',
        ];

        $runtime = $this->createMock(OsRuntimeInterface::class);
        $runtime->method('applyFilter')->willReturnCallback(
            static function (string $hook, mixed $value, mixed ...$args) use ($baseItem) {
                if ($hook === 'seo.merchant_feed.collect') {
                    return [$baseItem];
                }
                if ($hook === 'media.resolve_url' && is_string($value)) {
                    return 'https://rachidd.com/media/cache/' . md5($value) . '.jpg';
                }
                return $value;
            }
        );

        $controller = new SeoPublicFeedController(
            sitemapGenerator: $sitemap,
            robotsGenerator: $robots,
            runtime: $runtime,
            cacheDir: null
        );

        $request = new Request(
            [],
            [],
            ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/feed/google-shopping.xml', 'HTTP_HOST' => 'rachidd.com', 'HTTPS' => 'on']
        );
        $response = $controller->googleShoppingFeed($request);
        $xml = (string)$response->getContent();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('https://rachidd.com/media/cache/' . md5('https://ae01.alicdn.com/kf/a.jpg') . '.jpg', $xml);
        $this->assertStringContainsString('https://rachidd.com/media/cache/' . md5('https://ae01.alicdn.com/kf/b.jpg') . '.jpg', $xml);
        $this->assertStringNotContainsString('https://malicious.example.com/x', $xml);
        $this->assertStringContainsString('<g:identifier_exists>no</g:identifier_exists>', $xml);
    }
}
