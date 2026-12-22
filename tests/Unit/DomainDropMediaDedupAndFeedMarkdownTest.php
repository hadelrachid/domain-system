<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Core\Contracts\SessionManagerInterface;
use DomainSystem\Core\Http\Request;
use DomainSystem\Core\Http\Responses\JsonResponse;
use DomainSystem\Plugins\domain_drop\Contracts\CurrencyConverterInterface;
use DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface;
use DomainSystem\Plugins\domain_drop\Controllers\DropshipMediaAdminController;
use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use DomainSystem\Plugins\domain_drop\Services\Storefront\MerchantFeedItemBuilder;
use PHPUnit\Framework\TestCase;

final class DomainDropMediaDedupAndFeedMarkdownTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (
            !class_exists(DropshipMediaAdminController::class)
            || !class_exists(MerchantFeedItemBuilder::class)
            || !class_exists(DropshipProductDto::class)
        ) {
            $this->markTestSkipped('Plugin domain_drop não instalado no ambiente isolado.');
        }
    }

    public function testMerchantFeedSanitizeDescriptionStripsMarkdownSyntax(): void
    {
        $raw = "A **Calça Feminina Montaria** oferece caimento __impecável__.\n"
            . "### Principais Benefícios\n"
            . "- **Disfarça Celulites:** tecido `jacquard` encorpado.\n"
            . "Confira [guia completo](https://rachidd.com/blog/calca) agora.\n"
            . "📐 Especificações Técnicas\nstore_id: 12345";

        $clean = MerchantFeedItemBuilder::sanitizeDescription($raw, 'Calça Montaria', 'Moda');

        $this->assertStringContainsString('Calça Feminina Montaria', $clean);
        $this->assertStringContainsString('Principais Benefícios', $clean);
        $this->assertStringContainsString('Disfarça Celulites:', $clean);
        $this->assertStringContainsString('guia completo', $clean);
        $this->assertStringNotContainsString('**', $clean);
        $this->assertStringNotContainsString('__', $clean);
        $this->assertStringNotContainsString('###', $clean);
        $this->assertStringNotContainsString('`', $clean);
        $this->assertStringNotContainsString('https://rachidd.com/blog/calca', $clean);
        $this->assertStringNotContainsString('store_id', $clean);
    }

    public function testUpdateImagesDeduplicatesAliExpressMirrorsAndKeepsChosenCoverFirst(): void
    {
        $existing = new DropshipProductDto(
            aliexpressId: '1005012968648409',
            title: 'Produto Teste Galeria',
            slug: 'produto-teste-galeria',
            costPriceUsd: 10.0,
            salePriceBrl: 99.90,
            mainImageUrl: 'https://ae-pic-a1.aliexpress-media.com/kf/S111promo.jpg',
            images: [
                'https://ae-pic-a1.aliexpress-media.com/kf/S111promo.jpg',
                'https://ae01.alicdn.com/kf/S111promo.jpg',
                'https://ae-pic-a1.aliexpress-media.com/kf/S222clean.jpg',
            ],
            category: 'Eletrônicos',
            description: 'Descrição teste',
            rating: 4.9,
            ordersCount: 100,
            attributes: [],
            status: 'published',
            id: 77
        );

        $savedDto = null;
        $repo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $repo->method('findById')->with(77)->willReturn($existing);
        $repo->expects($this->once())
            ->method('save')
            ->willReturnCallback(static function (DropshipProductDto $dto) use (&$savedDto): int {
                $savedDto = $dto;
                return 77;
            });

        $session = $this->createMock(SessionManagerInterface::class);
        $session->method('getCsrfToken')->willReturn('tok_valid');

        $converter = $this->createMock(CurrencyConverterInterface::class);

        $controller = new DropshipMediaAdminController($repo, $session, $converter, null);

        $request = new Request(
            query: [],
            request: [
                'csrf_token' => 'tok_valid',
                'main_image_url' => 'https://ae-pic-a1.aliexpress-media.com/kf/S222clean.jpg',
                'images_json' => json_encode([
                    'https://ae-pic-a1.aliexpress-media.com/kf/S111promo.jpg',
                    'https://ae01.alicdn.com/kf/S111promo.jpg',
                    'https://ae-pic-a1.aliexpress-media.com/kf/S222clean.jpg',
                    'https://ae01.alicdn.com/kf/S222clean.jpg',
                    'https://ae-pic-a1.aliexpress-media.com/kf/S333detail.jpg',
                ]),
            ],
            server: [
                'REQUEST_METHOD' => 'POST',
                'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
                'HTTP_ACCEPT' => 'application/json',
            ]
        );

        $response = $controller->updateImages($request, '77');

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertInstanceOf(DropshipProductDto::class, $savedDto);
        $this->assertSame('https://ae-pic-a1.aliexpress-media.com/kf/S222clean.jpg', $savedDto->mainImageUrl);
        $this->assertSame([
            'https://ae-pic-a1.aliexpress-media.com/kf/S222clean.jpg',
            'https://ae-pic-a1.aliexpress-media.com/kf/S111promo.jpg',
            'https://ae-pic-a1.aliexpress-media.com/kf/S333detail.jpg',
        ], $savedDto->images);
    }

    public function testProductViewRespectsChosenCoverOnInitialLoadAndDeduplicatesGallery(): void
    {
        $viewPath = dirname(__DIR__, 2) . '/src/Plugins/domain_drop/views/front/product.php';
        $this->assertFileExists($viewPath);
        $content = (string)file_get_contents($viewPath);

        // Na carga inicial, initProductVariants passa isInitialLoad=true e não sobrescreve main-product-img
        $this->assertStringContainsString('function findAndApplyMatchingVariant(preferredAxis, isInitialLoad)', $content);
        $this->assertStringContainsString('findAndApplyMatchingVariant(null, true);', $content);
        $this->assertStringContainsString('if (!isInitialLoad && matched.image_url)', $content);

        // Deduplicação de espelhos AliExpress na montagem de $allImages com mainImageUrl em primeiro lugar
        $this->assertStringContainsString("dedupKey = 'ae_kf:' . strtolower(\$kfMatch[1])", $content);
    }

    public function testMerchantFeedPrioritizesChosenMainImageAndOmitsRawSupplierThumbnails(): void
    {
        $product = new DropshipProductDto(
            aliexpressId: '1005012968648409',
            title: 'Headset Gamer Picun G3',
            slug: 'headset-gamer-picun-g3',
            costPriceUsd: 18.0,
            salePriceBrl: 200.19,
            mainImageUrl: 'https://ae01.alicdn.com/kf/S_CLEAN_COVER.jpg',
            images: [
                'https://ae-pic-a1.aliexpress-media.com/kf/S_PROMO_BADGE.jpg',
                'https://ae01.alicdn.com/kf/S_INFOGRAPHIC_TEXT.jpg',
                'https://ae01.alicdn.com/kf/S_CLEAN_COVER.jpg',
            ],
            category: 'Eletrônicos',
            description: 'Headset gamer sem fio com microfone removível.',
            rating: 4.9,
            ordersCount: 45,
            attributes: ['frete_gratis' => true],
            status: 'published',
            id: 1309
        );

        $item = (new MerchantFeedItemBuilder())->build($product, 'https://rachidd.com');

        $this->assertIsArray($item);
        $this->assertSame('https://ae01.alicdn.com/kf/S_CLEAN_COVER.jpg', $item['image_link']);
        $this->assertSame([], $item['additional_image_links']);
    }
}
