<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface;
use DomainSystem\Plugins\domain_drop\Contracts\DropshipCatalogRepositoryInterface;
use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use DomainSystem\Plugins\domain_drop\Services\ProductVisibilityExpiryService;
use PHPUnit\Framework\TestCase;

/**
 * Testes do controle de validade de vitrine por card (Horas/Dias), auto-ocultação e revalidação em 1 clique.
 */
final class ProductVisibilityExpiryServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(ProductVisibilityExpiryService::class) || !class_exists(DropshipProductDto::class)) {
            $this->markTestSkipped('Plugin domain_drop não está presente neste ambiente core-isolated.');
        }
    }

    private function makeDto(int $id, string $status = 'published', array $attributes = []): DropshipProductDto
    {
        return new DropshipProductDto(
            aliexpressId: '100500999' . $id,
            title: 'Produto Teste #' . $id,
            slug: 'produto-teste-' . $id,
            costPriceUsd: 12.0,
            salePriceBrl: 119.90,
            mainImageUrl: 'https://cdn.example.com/p' . $id . '.jpg',
            category: 'moda',
            attributes: $attributes,
            status: $status,
            id: $id
        );
    }

    public function testSetProductTtlInDaysHoursAndNone(): void
    {
        $savedDtos = [];
        $baseNow = strtotime('2026-12-03 12:00:00');
        $prod = $this->makeDto(10);

        $repo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $repo->method('findById')->with(10)->willReturn($prod);
        $repo->method('save')->willReturnCallback(function (DropshipProductDto $dto) use (&$savedDtos): int {
            $savedDtos[] = $dto;
            return (int)$dto->id;
        });

        $svc = new ProductVisibilityExpiryService($repo);

        // 1. 3 dias
        $resDays = $svc->setProductTtl(10, 3, 'days', $baseNow);
        $this->assertTrue($resDays['success']);
        $this->assertSame('2026-12-06 12:00:00', $resDays['expires_at']);
        $this->assertSame('⏳ Expira em 3d 0h', $resDays['label']);
        $this->assertSame(3, $savedDtos[0]->getVisibilityTtlValue());
        $this->assertSame('days', $savedDtos[0]->getVisibilityTtlUnit());

        // 2. 12 horas
        $resHours = $svc->setProductTtl(10, 12, 'hours', $baseNow);
        $this->assertTrue($resHours['success']);
        $this->assertSame('2026-12-04 00:00:00', $resHours['expires_at']);
        $this->assertSame('⏳ Expira em 12h 0m', $resHours['label']);

        // 3. Sem limite
        $resNone = $svc->setProductTtl(10, 0, 'none', $baseNow);
        $this->assertTrue($resNone['success']);
        $this->assertNull($resNone['expires_at']);
        $this->assertNull($resNone['label']);
    }

    public function testSweepExpiredProductsMovesOnlyExpiredToDraftWithReason(): void
    {
        $now = strtotime('2026-12-10 10:00:00');
        $expired = $this->makeDto(1, 'published', [
            'visibility_ttl_value'  => 3,
            'visibility_ttl_unit'   => 'days',
            'visibility_expires_at' => '2026-12-10 09:00:00',
        ]);
        $active = $this->makeDto(2, 'published', [
            'visibility_ttl_value'  => 3,
            'visibility_ttl_unit'   => 'days',
            'visibility_expires_at' => '2026-12-12 09:00:00',
        ]);
        $unlimited = $this->makeDto(3, 'published', []);

        $saved = [];
        $repo = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $repo->method('list')->with(['status' => 'published'], 200, 0)->willReturn([$expired, $active, $unlimited]);
        $repo->method('save')->willReturnCallback(function (DropshipProductDto $dto) use (&$saved): int {
            $saved[] = $dto;
            return (int)$dto->id;
        });

        $svc = new ProductVisibilityExpiryService($repo);
        $count = $svc->sweepExpiredProducts($now);

        $this->assertSame(1, $count);
        $this->assertCount(1, $saved);
        $this->assertSame(1, $saved[0]->id);
        $this->assertSame('draft', $saved[0]->status);
        $this->assertNotNull($saved[0]->getVisibilityExpiredReason());
    }

    public function testRevalidateAndRepublishChecksAliExpressStatusAndRenewsExpiry(): void
    {
        $now = strtotime('2026-12-10 15:00:00');
        $expiredDraft = $this->makeDto(7, 'draft', [
            'visibility_ttl_value'      => 48,
            'visibility_ttl_unit'       => 'hours',
            'visibility_expires_at'     => '2026-12-09 15:00:00',
            'visibility_expired_reason' => 'Validade expirada',
        ]);

        // Caso 1: anúncio offline no AliExpress -> mantém em revisão
        $repo1 = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $repo1->method('findById')->with(7)->willReturn($expiredDraft);
        $repo1->expects($this->never())->method('save');

        $apiOffline = $this->createMock(AliExpressApiClientInterface::class);
        $apiOffline->method('getProductDetails')->willReturn([
            'result' => ['ae_item_base_info_dto' => ['product_status_type' => 'offline']],
        ]);

        $resOff = (new ProductVisibilityExpiryService($repo1, $apiOffline))->revalidateAndRepublish(7, $now);
        $this->assertFalse($resOff['success']);
        $this->assertSame('draft', $resOff['status']);

        // Caso 2: anúncio onSelling no AliExpress -> republica e renova por +48h
        $savedDto = null;
        $repo2 = $this->createMock(DropshipCatalogRepositoryInterface::class);
        $repo2->method('findById')->with(7)->willReturn($expiredDraft);
        $repo2->expects($this->once())->method('save')->willReturnCallback(function (DropshipProductDto $dto) use (&$savedDto): int {
            $savedDto = $dto;
            return 7;
        });

        $apiLive = $this->createMock(AliExpressApiClientInterface::class);
        $apiLive->method('getProductDetails')->willReturn([
            'result' => ['ae_item_base_info_dto' => ['product_status_type' => 'onSelling']],
        ]);

        $resLive = (new ProductVisibilityExpiryService($repo2, $apiLive))->revalidateAndRepublish(7, $now);
        $this->assertTrue($resLive['success']);
        $this->assertSame('published', $resLive['status']);
        $this->assertSame('2026-12-12 15:00:00', $resLive['expires_at']);
        $this->assertNotNull($savedDto);
        $this->assertSame('published', $savedDto->status);
        $this->assertNull($savedDto->getVisibilityExpiredReason());
    }

    public function testAdminCardRendersSingle30DayComboboxAndLabeledDeleteButton(): void
    {
        $product = $this->makeDto(42, 'published', [
            'visibility_ttl_value'  => 3,
            'visibility_ttl_unit'   => 'days',
            'visibility_expires_at' => date('Y-m-d H:i:s', time() + (3 * 86400)),
        ]);

        $card = new \DomainSystem\Plugins\domain_drop\Cards\StandardProductCard($product, ['baseUrl' => 'https://rachidd.com']);
        $html = $card->render();

        $this->assertStringContainsString('id="prod-ttl-days-42"', $html);
        $this->assertStringContainsString('3 dias (72h)', $html);
        $this->assertStringContainsString('30 dias (720h)', $html);
        $this->assertStringNotContainsString('prod-ttl-unit-42', $html);
        $this->assertStringContainsString('✕ Excluir', $html);
    }
}
