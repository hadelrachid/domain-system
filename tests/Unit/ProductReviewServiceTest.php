<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface;
use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use DomainSystem\Plugins\domain_drop\Services\ProductReviewService;
use PHPUnit\Framework\TestCase;

/**
 * Testes do sistema de avaliações reais de produtos (sem placeholders Marcelo R. / Camila S.).
 */
final class ProductReviewServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(ProductReviewService::class) || !class_exists(DropshipProductDto::class)) {
            $this->markTestSkipped('Plugin domain_drop não está presente neste ambiente core-isolated.');
        }
    }

    private function makeDto(int $id, array $reviews = []): DropshipProductDto
    {
        return new DropshipProductDto(
            aliexpressId: '100500888' . $id,
            title: 'Calça Alfaiataria',
            slug: 'calca-alfaiataria-' . $id,
            costPriceUsd: 15.0,
            salePriceBrl: 149.90,
            mainImageUrl: 'https://cdn.example.com/calca.jpg',
            category: 'moda',
            attributes: $reviews !== [] ? ['reviews' => $reviews] : [],
            status: 'published',
            id: $id
        );
    }

    public function testEmptyProductHasZeroReviewsAndZeroDistribution(): void
    {
        $repo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $svc = new ProductReviewService($repo);

        $summary = $svc->getRatingSummary($this->makeDto(1));
        $this->assertSame(0, $summary['count']);
        $this->assertSame(0, $summary['distribution'][5]['percent']);
        $this->assertSame(0, $summary['distribution'][4]['percent']);
    }

    public function testAddReviewValidatesSanitizesAndRecalculatesAverage(): void
    {
        $savedDto = null;
        $existing = [
            [
                'id'                => 'rev_1',
                'author'            => 'Ana Beatriz',
                'rating'            => 4,
                'comment'           => 'Chegou direitinho e veste muito bem.',
                'verified_purchase' => true,
                'country'           => 'Brasil',
                'created_at'        => '2026-12-01 10:00:00',
            ],
        ];
        $prod = $this->makeDto(5, $existing);

        $repo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $repo->method('findById')->with(5)->willReturn($prod);
        $repo->method('save')->willReturnCallback(function (DropshipProductDto $dto) use (&$savedDto): int {
            $savedDto = $dto;
            return 5;
        });

        $svc = new ProductReviewService($repo);

        $bad = $svc->addReview(5, 'A', 5, 'Oi');
        $this->assertFalse($bad['success']);

        $ok = $svc->addReview(5, '<b>Rafael Costa</b>', 5, '<script>alert(1)</script>Excelente acabamento e tecido ótimo!', true);
        $this->assertTrue($ok['success']);
        $this->assertSame('Rafael Costa', $ok['review']['author']);
        $this->assertStringNotContainsString('<script>', $ok['review']['comment']);
        $this->assertTrue($ok['review']['verified_purchase']);

        $this->assertNotNull($savedDto);
        $this->assertSame(4.5, $savedDto->rating);

        $summary = $svc->getRatingSummary($savedDto);
        $this->assertSame(2, $summary['count']);
        $this->assertSame(50, $summary['distribution'][5]['percent']);
        $this->assertSame(50, $summary['distribution'][4]['percent']);
    }

    public function testProductViewNoLongerContainsHardcodedPlaceholderReviews(): void
    {
        $viewFile = dirname(__DIR__, 2) . '/src/Plugins/domain_drop/views/front/product.php';
        $html = (string)file_get_contents($viewFile);

        $this->assertStringNotContainsString('Marcelo R.', $html);
        $this->assertStringNotContainsString('Camila S.', $html);
        $this->assertStringContainsString('id="ddReviewForm"', $html);
    }
}
