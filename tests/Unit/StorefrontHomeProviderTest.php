<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface;
use DomainSystem\Plugins\domain_drop\Contracts\ProductMiningServiceInterface;
use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use DomainSystem\Plugins\domain_drop\Services\Storefront\ProductCardPresenter;
use DomainSystem\Plugins\domain_drop\Services\Storefront\StorefrontHomeProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class StorefrontHomeProviderTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(StorefrontHomeProvider::class) || !interface_exists(DropshipCatalogRepositoryInterface::class)) {
            $this->markTestSkipped('Plugin domain_drop não está disponível no ambiente isolado.');
        }
    }

    public function testBuildReturnsOkWithPresentedCards(): void
    {
        $dto = new DropshipProductDto(
            aliexpressId: '100500900',
            title: 'Carregador GaN 65W',
            slug: 'carregador-gan-65w',
            costPriceUsd: 10.0,
            salePriceBrl: 129.90,
            mainImageUrl: 'https://cdn.example.test/gan.jpg',
            rating: 4.9,
            ordersCount: 80,
            attributes: ['ship_from' => 'BR', 'frete_gratis' => true],
            id: 7
        );

        $catalog = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $catalog->expects($this->once())
            ->method('list')
            ->with(['status' => 'published', 'sort' => 'updated_desc'], 12)
            ->willReturn([$dto]);

        $mining = $this->createMock(ProductMiningServiceInterface::class);
        $mining->expects($this->once())
            ->method('getDailyCycleInfo')
            ->willReturn(['seconds_remaining' => 3600, 'formatted_remaining' => '01:00:00', 'is_due' => false]);

        $provider = new StorefrontHomeProvider($catalog, $mining, new ProductCardPresenter());
        $result = $provider->build(12, 'https://loja.test');

        $this->assertSame('ok', $result['state']);
        $this->assertCount(1, $result['cards']);
        $this->assertSame('Carregador GaN 65W', $result['cards'][0]['title']);
        $this->assertSame('BR', $result['cards'][0]['origin']);
        $this->assertSame(3600, $result['cycle']['seconds_remaining']);
    }

    public function testBuildReturnsEmptyWhenCatalogHasNoProducts(): void
    {
        $catalog = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $catalog->method('list')->willReturn([]);

        $mining = $this->createMock(ProductMiningServiceInterface::class);
        $mining->method('getDailyCycleInfo')->willReturn([]);

        $provider = new StorefrontHomeProvider($catalog, $mining, new ProductCardPresenter());
        $result = $provider->build(12);

        $this->assertSame('empty', $result['state']);
        $this->assertSame([], $result['cards']);
    }

    public function testBuildReturnsErrorStateAndLogsWhenCatalogThrows(): void
    {
        $catalog = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $catalog->method('list')->willThrowException(new RuntimeException('DB connection lost'));

        $mining = $this->createMock(ProductMiningServiceInterface::class);
        $mining->expects($this->never())->method('getDailyCycleInfo');

        $loggedEvents = [];
        $provider = new StorefrontHomeProvider(
            $catalog,
            $mining,
            new ProductCardPresenter(),
            static function (string $event) use (&$loggedEvents): void {
                $loggedEvents[] = $event;
            }
        );

        $result = $provider->build(12);

        $this->assertSame('error', $result['state']);
        $this->assertSame([], $result['cards']);
        $this->assertSame(['catalog_load_failed'], $loggedEvents);
    }
}
