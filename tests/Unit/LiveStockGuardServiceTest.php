<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface;
use DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface;
use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use DomainSystem\Plugins\domain_drop\DTO\ProductVariantDto;
use DomainSystem\Plugins\domain_drop\Services\LiveStockGuardService;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Testes do Guarda de Estoque ao Vivo via API Oficial AliExpress + Sugestão de Similares.
 */
final class LiveStockGuardServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(LiveStockGuardService::class) || !class_exists(DropshipProductDto::class)) {
            $this->markTestSkipped('Plugin domain_drop não está presente neste ambiente core-isolated.');
        }
    }

    private function makeProduct(int $id, string $title, string $category, string $aeId, int $stock = 10): DropshipProductDto
    {
        return new DropshipProductDto(
            aliexpressId: $aeId,
            title: $title,
            slug: 'produto-' . $id,
            costPriceUsd: 10.0,
            salePriceBrl: 99.90,
            mainImageUrl: 'https://cdn.example.com/p' . $id . '.jpg',
            category: $category,
            attributes: [
                'variants' => [
                    [
                        'sku_id'         => 'SKU_' . $id,
                        'sku_attr'       => '14:193#Preto',
                        'options'        => ['Cor' => 'Preto', 'Tamanho' => 'G'],
                        'price_brl'      => 99.90,
                        'cost_price_usd' => 10.0,
                        'stock'          => $stock,
                    ],
                ],
            ],
            status: 'published',
            id: $id
        );
    }

    public function testBlocksOutOfStockSkuAndSuggestsSimilarProductsFromSameCategory(): void
    {
        $target = $this->makeProduct(10, 'Calça Jeans Cargo Preta Masculina', 'moda', '100500101010');
        $similar1 = $this->makeProduct(11, 'Calça Cargo Masculina Sarja', 'moda', '100500111111', 8);
        $similar2 = $this->makeProduct(12, 'Camiseta Básica Algodão', 'moda', '100500121212', 5);
        $outSimilar = $this->makeProduct(13, 'Calça Jeans Esgotada', 'moda', '100500131313', 0);

        $catalogRepo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $catalogRepo->method('findById')->with(10)->willReturn($target);
        $catalogRepo->method('list')->willReturn([$target, $similar2, $similar1, $outSimilar]);
        $catalogRepo->expects($this->never())->method('updateStatus');

        $apiClient = $this->createMock(AliExpressApiClientInterface::class);
        $apiClient->expects($this->once())
            ->method('getProductDetails')
            ->with('100500101010', 'pt', 'USD')
            ->willReturn([
                'aliexpress_ds_product_get_response' => [
                    'result' => [
                        'ae_item_base_info_dto' => ['product_status_type' => 'onSelling'],
                        'ae_item_sku_info_dtos' => [
                            'ae_item_sku_info_d_t_o' => [
                                ['sku_id' => 'SKU_10', 'sku_available_stock' => 0],
                                ['sku_id' => 'SKU_10_OUTRO', 'sku_available_stock' => 5],
                            ],
                        ],
                    ],
                ],
            ]);

        $guard = new LiveStockGuardService($catalogRepo, $apiClient, 180, '');
        $res = $guard->checkAvailability(10, 'SKU_10', 1);

        $this->assertFalse($res['available']);
        $this->assertSame(0, $res['available_stock']);
        $this->assertStringContainsString('indisponível', mb_strtolower($res['message']));
        $this->assertCount(2, $res['similar_products'], 'Deve excluir o próprio produto e o similar sem estoque.');
        // Similar com mais palavras em comum ("Calça Cargo Masculina") deve vir primeiro!
        $this->assertSame(11, $res['similar_products'][0]['id']);
        $this->assertStringContainsString('/produto/produto-11', $res['similar_products'][0]['url']);
    }

    public function testOfflineAliExpressProductPausesLocalCatalogAndSuggestsSimilars(): void
    {
        $target = $this->makeProduct(20, 'Tênis Esportivo Runner', 'calcados', '100500202020');
        $similar = $this->makeProduct(21, 'Tênis Corrida Leve', 'calcados', '100500212121', 4);

        $catalogRepo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $catalogRepo->method('findById')->with(20)->willReturn($target);
        $catalogRepo->method('list')->willReturn([$similar]);
        $catalogRepo->expects($this->once())->method('updateStatus')->with(20, 'draft');

        $apiClient = $this->createMock(AliExpressApiClientInterface::class);
        $apiClient->method('getProductDetails')->willReturn([
            'aliexpress_ds_product_get_response' => [
                'result' => [
                    'ae_item_base_info_dto' => ['product_status_type' => 'offline'],
                ],
            ],
        ]);

        $guard = new LiveStockGuardService($catalogRepo, $apiClient, 180, '');
        $res = $guard->checkAvailability(20, null, 1);

        $this->assertFalse($res['available']);
        $this->assertCount(1, $res['similar_products']);
        $this->assertSame(21, $res['similar_products'][0]['id']);
    }

    public function testAvailableStockPassesAndUsesMicroCache(): void
    {
        $target = $this->makeProduct(30, 'Relógio Smart Pro', 'eletronicos', '100500303030');

        $catalogRepo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $catalogRepo->method('findById')->with(30)->willReturn($target);

        $apiClient = $this->createMock(AliExpressApiClientInterface::class);
        $apiClient->expects($this->once())
            ->method('getProductDetails')
            ->willReturn([
                'result' => [
                    'ae_item_base_info_dto' => ['product_status_type' => 'onSelling'],
                    'ae_item_sku_info_dtos' => [
                        ['sku_id' => 'SKU_30', 'sku_available_stock' => 15],
                    ],
                ],
            ]);

        $guard = new LiveStockGuardService($catalogRepo, $apiClient, 180, '');

        $first = $guard->checkAvailability(30, 'SKU_30', 2);
        $second = $guard->checkAvailability(30, 'SKU_30', 2);

        $this->assertTrue($first['available']);
        $this->assertSame(15, $first['available_stock']);
        $this->assertTrue($second['available']);
    }

    public function testApiTimeoutFailsClosedToPreventOversellingWithoutConfirmation(): void
    {
        $target = $this->makeProduct(40, 'Fone Bluetooth', 'eletronicos', '100500404040');

        $catalogRepo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $catalogRepo->method('findById')->with(40)->willReturn($target);

        $apiClient = $this->createMock(AliExpressApiClientInterface::class);
        $apiClient->method('getProductDetails')->willThrowException(new RuntimeException('cURL timeout'));

        $guard = new LiveStockGuardService($catalogRepo, $apiClient, 180, '');
        $res = $guard->checkAvailability(40, 'SKU_40', 1);

        $this->assertFalse($res['available']);
        $this->assertTrue($res['transient_error'] ?? false);
        $this->assertStringContainsString('Não foi possível confirmar', (string)$res['message']);
    }
}
