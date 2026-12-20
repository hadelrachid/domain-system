<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Core\Http\Request;
use DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface;
use DomainSystem\Plugins\domain_drop\Controllers\DropshipFrontController;
use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use DomainSystem\Plugins\domain_drop\Services\Storefront\MerchantFeedItemBuilder;
use DomainSystem\Plugins\seo\Services\GoogleMerchantFeedGenerator;
use DomainSystem\Plugins\seo\Services\SeoManager;
use PHPUnit\Framework\TestCase;

final class DomainDropOrganicSeoAuditFixesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(SeoManager::class) || !class_exists(DropshipFrontController::class)) {
            $this->markTestSkipped('Plugins seo/domain_drop não instalados neste ambiente (core-isolated).');
        }
    }

    public function testSeoManagerExposesGetCanonical(): void
    {
        $seo = new SeoManager();
        $this->assertSame('', $seo->getCanonical());
        $seo->setCanonical('https://rachidd.com/produto/mini-pc-mllse');
        $this->assertSame('https://rachidd.com/produto/mini-pc-mllse', $seo->getCanonical());
    }

    public function testSingleProductRedirects301WhenAccessedByNumericId(): void
    {
        $product = new DropshipProductDto(
            aliexpressId: '100500999111',
            title: 'Mini PC MLLSE M2 Pro',
            slug: 'mini-pc-mllse-m2-pro',
            costPriceUsd: 90.0,
            salePriceBrl: 999.90,
            mainImageUrl: 'https://example.com/pc.jpg',
            status: 'published',
            id: 1340
        );

        $repo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $repo->method('findById')->with(1340)->willReturn($product);

        $controller = new DropshipFrontController($repo);
        $req = new Request([], [], [], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/produto/1340']);
        $resp = $controller->singleProduct($req, '1340');

        $this->assertSame(301, $resp->getStatusCode());
        $this->assertStringEndsWith('/produto/mini-pc-mllse-m2-pro', (string)$resp->getHeader('Location'));
    }

    public function testMerchantFeedEmitsSalePriceAndWordBoundaryTitle(): void
    {
        $product = new DropshipProductDto(
            aliexpressId: '100500888222',
            title: 'Mini PC MLLSE M2 Pro Intel 8GB RAM 128GB SSD Wi-Fi Dual Band',
            slug: 'mini-pc-mllse-m2-pro',
            costPriceUsd: 90.0,
            salePriceBrl: 999.90,
            mainImageUrl: 'https://rachidd.com/assets/media/products/pc.webp',
            category: 'Eletrônicos',
            description: 'Mini PC compacto ideal para escritório.',
            attributes: ['preco_original_brl' => 1299.90, 'frete_gratis' => true],
            status: 'published',
            id: 1340
        );

        $builder = new MerchantFeedItemBuilder();
        $item = $builder->build($product, 'https://rachidd.com');
        $this->assertNotNull($item);
        $this->assertSame(1299.90, $item['price']);
        $this->assertSame(999.90, $item['sale_price']);

        $xml = (new GoogleMerchantFeedGenerator())->generateGoogleShoppingXml([$item], ['title' => 'RachidD.com', 'link' => 'https://rachidd.com']);
        $this->assertStringContainsString('<g:price>1299.90 BRL</g:price>', $xml);
        $this->assertStringContainsString('<g:sale_price>999.90 BRL</g:sale_price>', $xml);
    }

    public function testReturnPolicyPageReturnsHttp200WithCdcPolicy(): void
    {
        $repo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $controller = new DropshipFrontController($repo);
        $req = new Request([], [], [], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/politica-de-devolucao']);
        $resp = $controller->returnPolicy($req);

        $this->assertSame(200, $resp->getStatusCode());
        $this->assertStringContainsString('7 (sete) dias corridos', $resp->getContent());
        $this->assertStringContainsString('contato@rachidd.com', $resp->getContent());
    }
}
