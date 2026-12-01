<?php

declare(strict_types=1);

namespace DomainSystem\Tests\Unit;

use DomainSystem\Plugins\domain_drop\Contracts\AiProductEnricherInterface;
use DomainSystem\Plugins\domain_drop\Contracts\AliExpressApiClientInterface;
use DomainSystem\Plugins\domain_drop\Contracts\Assembly\AssemblyStationInterface;
use DomainSystem\Plugins\domain_drop\Contracts\Assembly\ProductAssemblyContextInterface;
use DomainSystem\Plugins\domain_drop\Contracts\Assembly\ProductAssemblyLineInterface;
use DomainSystem\Plugins\domain_drop\Contracts\CurrencyConverterInterface;
use DomainSystem\Plugins\domain_drop\Contracts\WarehouseOriginResolverInterface;
use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use DomainSystem\Plugins\domain_drop\Repositories\PdoDropshipCatalogRepository;
use DomainSystem\Plugins\domain_drop\Services\ProductMiningService;
use DomainSystem\Plugins\domain_drop\Services\Validation\MiningValidationHub;
use DomainSystem\Plugins\domain_drop\Services\WarehouseOriginResolver;
use PDO;
use PHPUnit\Framework\TestCase;

class DomainDropOriginAndManualOverridesTest extends TestCase
{
    private PDO $pdo;
    private PdoDropshipCatalogRepository $repo;

    protected function setUp(): void
    {
        if (!class_exists(PdoDropshipCatalogRepository::class) || !class_exists(ProductMiningService::class)) {
            $this->markTestSkipped('Plugin domain_drop não está presente neste ambiente (arquitetura desacoplada).');
        }

        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec("
            CREATE TABLE domain_drop_catalog (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                aliexpress_id TEXT UNIQUE NOT NULL,
                title TEXT NOT NULL,
                slug TEXT NOT NULL,
                cost_price_usd REAL NOT NULL DEFAULT 0,
                sale_price_brl REAL NOT NULL DEFAULT 0,
                main_image_url TEXT NOT NULL DEFAULT '',
                images TEXT NOT NULL DEFAULT '[]',
                category TEXT NOT NULL DEFAULT '',
                description TEXT NOT NULL DEFAULT '',
                rating REAL NOT NULL DEFAULT 0,
                orders_count INTEGER NOT NULL DEFAULT 0,
                attributes TEXT NOT NULL DEFAULT '{}',
                status TEXT NOT NULL DEFAULT 'published',
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )
        ");

        $this->repo = new PdoDropshipCatalogRepository($this->pdo);
    }

    public function testDtoGetSellerInfoPreservesUnknownAndFlagsSyntheticIdentifiers(): void
    {
        $unknownDto = new DropshipProductDto(
            aliexpressId: '100500999111',
            title: 'Produto Sem Origem Confirmada',
            slug: 'produto-sem-origem',
            costPriceUsd: 10.0,
            salePriceBrl: 99.90,
            mainImageUrl: 'https://ae01.alicdn.com/test.jpg',
            attributes: ['ship_from' => 'UNKNOWN', 'store_country' => 'BR']
        );

        $info = $unknownDto->getSellerInfo();
        $this->assertSame('UNKNOWN', $info['ship_from']);
        $this->assertFalse($info['is_brazil']);
        $this->assertSame('Origem não confirmada', $info['warehouse']);
        $this->assertTrue($info['is_synthetic_seller_id']);
        $this->assertNull($info['real_seller_id']);
        $this->assertTrue($info['is_synthetic_store_name']);
        $this->assertNull($info['real_store_name']);
        $this->assertSame('BR', $info['store_country']);

        $realSellerDto = new DropshipProductDto(
            aliexpressId: '100500999222',
            title: 'Produto Com Vendedor Real',
            slug: 'produto-vendedor-real',
            costPriceUsd: 15.0,
            salePriceBrl: 149.90,
            mainImageUrl: 'https://ae01.alicdn.com/test2.jpg',
            attributes: [
                'ship_from'   => 'CN',
                'seller_id'   => 'STORE-9988',
                'seller_name' => 'Baseus Official Store',
            ]
        );

        $realInfo = $realSellerDto->getSellerInfo();
        $this->assertSame('CN', $realInfo['ship_from']);
        $this->assertFalse($realInfo['is_brazil']);
        $this->assertSame('Centro Internacional (China)', $realInfo['warehouse']);
        $this->assertFalse($realInfo['is_synthetic_seller_id']);
        $this->assertSame('STORE-9988', $realInfo['real_seller_id']);
        $this->assertFalse($realInfo['is_synthetic_store_name']);
        $this->assertSame('Baseus Official Store', $realInfo['real_store_name']);
    }

    public function testUpdateOriginUnknownWritesHonestLabelAndSetsManualOverride(): void
    {
        $dto = new DropshipProductDto(
            aliexpressId: '100500777111',
            title: 'Fone Teste',
            slug: 'fone-teste',
            costPriceUsd: 8.0,
            salePriceBrl: 79.90,
            mainImageUrl: 'https://ae01.alicdn.com/fone.jpg',
            attributes: ['ship_from' => 'BR', 'origem_brasil' => true]
        );

        $id = $this->repo->save($dto);
        $this->assertTrue($this->repo->updateOrigin($id, 'UNKNOWN'));

        $updated = $this->repo->findById($id);
        $this->assertNotNull($updated);
        $this->assertSame('UNKNOWN', $updated->attributes['ship_from'] ?? '');
        $this->assertSame('Origem não confirmada', $updated->attributes['despacho_origem'] ?? '');
        $this->assertArrayHasKey('warehouse_origin', $updated->attributes['manual_overrides'] ?? []);
    }

    public function testAutomatedMiningUpsertPreservesManualAdminOverridesWhileUpdatingNonEditedFields(): void
    {
        // 1. Produto salvo inicialmente pela mineração
        $initial = new DropshipProductDto(
            aliexpressId: '100500888999',
            title: 'Titulo Original AliExpress',
            slug: 'titulo-original-aliexpress',
            costPriceUsd: 10.00,
            salePriceBrl: 99.90,
            mainImageUrl: 'https://ae01.alicdn.com/orig.jpg',
            images: ['https://ae01.alicdn.com/orig.jpg'],
            category: 'Eletrônicos & Telefonia',
            description: 'Descrição original',
            rating: 4.5,
            ordersCount: 120,
            attributes: ['ship_from' => 'CN', 'origem_china' => true],
            status: 'published'
        );
        $id = $this->repo->save($initial);

        // 2. Admin edita preço, categoria, origem e configurações manuais (título SEO, imagens, voltagem)
        $this->repo->updatePrice($id, 189.90);
        $this->repo->updateCategory($id, 'Casa, Iluminação & Eletro');
        $this->repo->updateOrigin($id, 'BR');

        $curated = $this->repo->findById($id);
        $this->assertNotNull($curated);
        $curatedAttrs = $curated->attributes;
        $curatedAttrs['seo_subtitle'] = 'Subtítulo SEO Google Ads';
        $curatedAttrs['voltagens'] = ['127V', '220V', 'Bivolt'];
        $curatedAttrs['manual_overrides']['title'] = date('Y-m-d H:i:s');
        $curatedAttrs['manual_overrides']['config'] = date('Y-m-d H:i:s');
        $curatedAttrs['manual_overrides']['images'] = date('Y-m-d H:i:s');

        $this->repo->save(new DropshipProductDto(
            aliexpressId: $curated->aliexpressId,
            title: 'Título Editado Pelo Admin SEO',
            slug: $curated->slug,
            costPriceUsd: $curated->costPriceUsd,
            salePriceBrl: $curated->salePriceBrl,
            mainImageUrl: 'https://ae01.alicdn.com/curada-capa.jpg',
            images: ['https://ae01.alicdn.com/curada-capa.jpg', 'https://ae01.alicdn.com/curada-2.jpg'],
            category: $curated->category,
            description: $curated->description,
            rating: $curated->rating,
            ordersCount: $curated->ordersCount,
            attributes: $curatedAttrs,
            status: $curated->status,
            id: $curated->id
        ));

        // 3. Nova mineração automática tenta fazer upsert (id = null, mesmo aliexpressId) com dados sobrescritos
        $resyncedFromApi = new DropshipProductDto(
            aliexpressId: '100500888999',
            title: 'Titulo Bruto Novo Do Fornecedor',
            slug: 'titulo-bruto-novo',
            costPriceUsd: 11.50,
            salePriceBrl: 115.00,
            mainImageUrl: 'https://ae01.alicdn.com/novo-api.jpg',
            images: ['https://ae01.alicdn.com/novo-api.jpg'],
            category: 'Ferramentas & Utilidades',
            description: 'Descrição nova da API',
            rating: 4.9,
            ordersCount: 950,
            attributes: ['ship_from' => 'CN', 'origem_china' => true],
            status: 'draft',
            id: null
        );
        $returnedId = $this->repo->save($resyncedFromApi);
        $this->assertSame($id, $returnedId);

        // 4. Verifica preservação integral da curadoria humana + atualização automática dos demais campos
        $final = $this->repo->findById($id);
        $this->assertNotNull($final);

        // Campos editados manualmente foram PRESERVADOS:
        $this->assertSame('Título Editado Pelo Admin SEO', $final->title);
        $this->assertSame(189.90, $final->salePriceBrl);
        $this->assertSame('Casa, Iluminação & Eletro', $final->category);
        $this->assertSame('https://ae01.alicdn.com/curada-capa.jpg', $final->mainImageUrl);
        $this->assertCount(2, $final->images);
        $this->assertSame('BR', $final->attributes['ship_from'] ?? '');
        $this->assertTrue(!empty($final->attributes['origem_brasil']));
        $this->assertSame('Subtítulo SEO Google Ads', $final->attributes['seo_subtitle'] ?? '');
        $this->assertSame(['127V', '220V', 'Bivolt'], $final->attributes['voltagens'] ?? []);

        // Campos NÃO editados manualmente foram ATUALIZADOS automaticamente pela sincronização:
        $this->assertSame(4.9, $final->rating);
        $this->assertSame(950, $final->ordersCount);
        $this->assertSame(11.50, $final->costPriceUsd);
        $this->assertSame('Descrição nova da API', $final->description);
    }

    public function testMiningServiceAllModeDoesNotStampBrAndRecordsBatchDiagnostics(): void
    {
        $capturedPayloads = [];
        $api = $this->createMock(AliExpressApiClientInterface::class);
        $api->method('searchProducts')->willReturnCallback(function (array $payload) use (&$capturedPayloads) {
            $capturedPayloads[] = $payload;
            return [
                ['itemId' => '100500111222', 'title' => 'Mouse Sem Fio', 'evaluate_rate' => 4.8, 'volume' => 800],
            ];
        });

        $fx = $this->createMock(CurrencyConverterInterface::class);
        $fx->method('getExchangeRate')->willReturn(5.0);
        $fx->method('calculateSalePrice')->willReturn(99.90);

        $ai = $this->createMock(AiProductEnricherInterface::class);
        $ai->method('polishTitle')->willReturnArgument(0);
        $ai->method('generateSalesCopy')->willReturnArgument(0);

        $line = new class implements ProductAssemblyLineInterface {
            public array $receivedCandidates = [];
            public function addStation(AssemblyStationInterface $station): ProductAssemblyLineInterface { return $this; }
            public function run(ProductAssemblyContextInterface $context): ProductAssemblyContextInterface { return $context; }
            public function runBatch(array $candidates, array $sharedOptions = []): array
            {
                $this->receivedCandidates = $candidates;
                return [
                    'approved'  => [],
                    'rejected'  => [['item_id' => '100500111222', 'station' => 'MediaSanitizationStation', 'reason' => 'no_image']],
                    'telemetry' => ['total_received' => count($candidates), 'rejected_count' => 1],
                ];
            }
        };

        $hub = new class extends MiningValidationHub {
            public function __construct() {}
            public function ingestAndValidateBatch(array $rawItems): array
            {
                return [
                    'valid_items'       => $rawItems,
                    'quarantined_items' => [],
                    'total_ingested'    => count($rawItems),
                    'total_approved'    => count($rawItems),
                    'total_quarantined' => 0,
                ];
            }
        };

        $service = new ProductMiningService(
            $api,
            $fx,
            $ai,
            $this->repo,
            null,
            null,
            null,
            null,
            null,
            $hub,
            new WarehouseOriginResolver(),
            $line
        );

        $service->mineTrendingProducts('Eletrônicos', 5, false, 'volume_desc', 'ALL');

        // 1. Modo ALL nunca envia ship_from_country
        $this->assertNotEmpty($capturedPayloads);
        foreach ($capturedPayloads as $payload) {
            $this->assertArrayNotHasKey('ship_from_country', $payload);
        }

        // 2. Candidato enviado à esteira não foi carimbado artificialmente como BR
        $this->assertNotEmpty($line->receivedCandidates);
        $candidate = $line->receivedCandidates[0];
        $this->assertArrayNotHasKey('ship_from', $candidate);
        $this->assertArrayNotHasKey('origem_brasil', $candidate);
        $this->assertSame('ALL', $candidate['target_warehouse_origin'] ?? null);

        $resolver = new WarehouseOriginResolver();
        $this->assertSame(WarehouseOriginResolverInterface::ORIGIN_UNKNOWN, $resolver->resolve($candidate));

        // 3. Telemetria e rejeições da esteira estão rastreáveis via getLastBatchDiagnostics()
        $diag = $service->getLastBatchDiagnostics();
        $this->assertSame(0, $diag['approved_count']);
        $this->assertSame(1, $diag['rejected_count']);
        $this->assertCount(1, $diag['rejected']);
        $this->assertSame('MediaSanitizationStation', $diag['rejected'][0]['station']);
    }
}
