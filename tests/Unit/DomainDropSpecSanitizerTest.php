<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use DomainSystem\Plugins\domain_drop\Services\AiProductEnricherService;
use DomainSystem\Plugins\domain_drop\Services\ProductSpecSanitizer;
use PHPUnit\Framework\TestCase;

final class DomainDropSpecSanitizerTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(ProductSpecSanitizer::class)) {
            $this->markTestSkipped('Plugin domain_drop não está presente no ambiente core-isolated.');
        }
    }

    public function testSanitizeAttributeListStripsInternalAndSupplierKeysAndHumanizesLabels(): void
    {
        $raw = [
            'Avaliações'          => '0.00 estrelas (vendas não informadas)',
            'origem_desconhecida' => '1',
            'despacho_origem'     => 'Origem a Confirmar no Fornecedor',
            'store_id'            => '1105794293',
            'store_url'           => 'https://www.aliexpress.com/store/1105794293',
            'store_country'       => 'BR',
            'store_location'      => 'BR',
            'aliexpress_url'      => 'https://pt.aliexpress.com/item/1005012968648409.html?country=BR',
            'Frete Grátis'        => 'Sim',
            'Ficha Técnica'       => 'Interna',
            'publico_alvo'        => 'Adulto (Feminino)',
            'Público-Alvo'        => 'Duplicado que deve ser ignorado',
            'faixa_etária'        => 'Adulto',
            'frete_gratis'        => true,
            'waterproof'          => true,
            'frete_padrao'        => 'Frete Grátis com Rastreamento Oficial',
            'frete_expresso'      => 'Envio Expresso Prioritário (Sedex)',
            'material'            => 'Algodão &amp; Elastano',
            'custom_flag_xyz'     => '1',
            'Link Externo'        => 'https://example.com/supplier',
            'brand'               => 'AliExpress Official',
            'Garantia'            => '7 dias (CDC)',
        ];

        $clean = ProductSpecSanitizer::sanitizeAttributeList($raw);

        $this->assertSame([
            'Público-alvo' => 'Adulto (Feminino)',
            'Faixa Etária' => 'Adulto',
            'Material'     => 'Algodão & Elastano',
            'Garantia'     => '7 dias (CDC)',
        ], $clean);
    }

    public function testGenerateSalesCopyNeverLeaksAliExpressOrInternalKeys(): void
    {
        $enricher = new AiProductEnricherService();
        $html = $enricher->generateSalesCopy('<p>Calça Jacquard Cintura Alta</p>', [
            'Avaliações'          => '0 estrelas (vendas não informadas)',
            'origem_desconhecida' => true,
            'despacho_origem'     => 'Origem a Confirmar no Fornecedor',
            'store_id'            => '1105794293',
            'store_url'           => 'https://www.aliexpress.com/store/1105794293',
            'store_country'       => 'BR',
            'store_location'      => 'BR',
            'aliexpress_url'      => 'https://pt.aliexpress.com/item/1005012968648409.html',
            'publico_alvo'        => 'Adulto (Feminino)',
            'faixa_etaria'        => 'Adulto',
            'frete_gratis'        => true,
            'frete_padrao'        => 'Frete Grátis com Rastreamento Oficial',
            'frete_expresso'      => 'Envio Expresso Prioritário (Sedex)',
            'material'            => 'Algodão &amp; Jacquard',
            'ship_from'           => 'CN',
            'origem_brasil'       => true, // ship_from CN deve prevalecer (tri-state)
        ]);

        $this->assertStringNotContainsString('aliexpress', strtolower($html));
        $this->assertStringNotContainsString('store_url', $html);
        $this->assertStringNotContainsString('store_id', $html);
        $this->assertStringNotContainsString('origem_desconhecida', $html);
        $this->assertStringNotContainsString('despacho_origem', $html);
        $this->assertStringNotContainsString('frete_gratis', $html);
        $this->assertStringNotContainsString('frete_padrao', $html);
        $this->assertStringNotContainsString('frete_expresso', $html);
        $this->assertStringNotContainsString('0 estrelas', $html);
        $this->assertStringNotContainsString('&amp;amp;', $html);
        $this->assertStringContainsString('<strong>Público-alvo:</strong> Adulto (Feminino)', $html);
        $this->assertStringContainsString('<strong>Faixa Etária:</strong> Adulto', $html);
        $this->assertStringContainsString('<strong>Material:</strong> Algodão &amp; Jacquard', $html);
        $this->assertStringContainsString('Peso Estimado:', $html);
        $this->assertStringContainsString('Importação Oficial com Rastreio', $html);
    }

    public function testGetEnrichedDescriptionCleansLegacySpecsEvenWhenMentionedInProseAndSyncsOrigin(): void
    {
        $legacyHtml = <<<'HTML'
<div class="domain-drop-product-description">
    <p>Confira abaixo as Especificações Técnicas e os principais benefícios da Calça Jacquard:</p>
    <ul>
        <li><strong>Benefício 1:</strong> Não fica transparente no treino de peso livre</li>
        <li><strong>Benefício 2:</strong> Cintura alta anatômica</li>
    </ul>
    <div>
        <h4>📐 Especificações Técnicas</h4>
        <ul>
            <li><strong>Avaliações:</strong> 0 estrelas (vendas não informadas)</li>
            <li><b>origem_desconhecida:</b> 1</li>
            <li>despacho_origem: Origem a Confirmar no Fornecedor</li>
            <li><strong>store_id:</strong> 1105794293</li>
            <li><strong>store_url:</strong> https://www.aliexpress.com/store/1105794293</li>
            <li><strong>store_country:</strong> BR</li>
            <li><strong>store_location:</strong> BR</li>
            <li><strong>aliexpress_url:</strong> https://pt.aliexpress.com/item/1005012968648409.html?country=BR</li>
            <li><strong>publico_alvo:</strong> Adulto (Feminino)</li>
            <li><strong>faixa_etaria</strong>: Adulto</li>
            <li><strong>frete_gratis:</strong> 1</li>
            <li><strong>frete_padrao:</strong> Frete Grátis com Rastreamento Oficial</li>
            <li><strong>frete_expresso:</strong> Envio Expresso Prioritário (Sedex)</li>
            <li><strong>Origem do Envio:</strong> Importação Oficial com Rastreio 🌐</li>
        </ul>
    </div>
</div>
HTML;

        $dto = new DropshipProductDto(
            aliexpressId: '1005012968648409',
            title: 'Calça Montaria Jacquard',
            slug: 'calca-montaria-jacquard',
            costPriceUsd: 10.0,
            salePriceBrl: 99.90,
            mainImageUrl: 'https://ae01.alicdn.com/img.jpg',
            description: $legacyHtml,
            attributes: ['ship_from' => 'BR', 'origem_brasil' => true]
        );

        $enriched = $dto->getEnrichedDescription();

        // A lista de benefícios ANTES do <h4> de Especificações Técnicas deve continuar intacta
        $this->assertStringContainsString('Não fica transparente no treino de peso livre', $enriched);
        $this->assertStringContainsString('Cintura alta anatômica', $enriched);

        // Nenhuma chave técnica ou URL do AliExpress pode vazar
        $this->assertStringNotContainsString('aliexpress', strtolower($enriched));
        $this->assertStringNotContainsString('store_id', $enriched);
        $this->assertStringNotContainsString('store_url', $enriched);
        $this->assertStringNotContainsString('store_country', $enriched);
        $this->assertStringNotContainsString('origem_desconhecida', $enriched);
        $this->assertStringNotContainsString('despacho_origem', $enriched);
        $this->assertStringNotContainsString('frete_gratis', $enriched);
        $this->assertStringNotContainsString('frete_padrao', $enriched);
        $this->assertStringNotContainsString('frete_expresso', $enriched);
        $this->assertStringNotContainsString('0 estrelas', $enriched);
        $this->assertStringNotContainsString(':</strong> :', $enriched);

        // Rótulos amigáveis humanizados e Origem atualizada (Brasil) + Peso Estimado
        $this->assertStringContainsString('<strong>Público-alvo:</strong> Adulto (Feminino)', $enriched);
        $this->assertStringContainsString('<strong>Faixa Etária:</strong> Adulto', $enriched);
        $this->assertStringContainsString('<strong>Peso Estimado:</strong> 200g (Envio Leve até 300g)', $enriched);
        $this->assertStringContainsString('<strong>Origem do Envio:</strong> Estoque Nacional (Brasil)', $enriched);
        $this->assertStringNotContainsString('Importação Oficial com Rastreio', $enriched);
    }

    public function testRealReviewsWithPositiveRatingArePreserved(): void
    {
        $clean = ProductSpecSanitizer::sanitizeAttributeList([
            'Avaliações' => '4.9 estrelas (320 vendas)',
        ]);

        $this->assertSame(['Avaliações' => '4.9 estrelas (320 vendas)'], $clean);
    }
}
