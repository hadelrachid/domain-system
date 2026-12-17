<?php

declare(strict_types=1);

namespace Tests\Unit;

use DomainSystem\Plugins\domain_drop\Adapters\DropshipProductPurchasableAdapter;
use DomainSystem\Plugins\domain_drop\Contracts\MarkdownRendererInterface;
use DomainSystem\Plugins\domain_drop\DTO\DropshipProductDto;
use DomainSystem\Plugins\domain_drop\DTO\ProductVariantDto;
use DomainSystem\Plugins\domain_drop\Services\MarkdownRendererService;
use PHPUnit\Framework\TestCase;

/**
 * Testes Unitários de Suporte a Voltagem (Tensão Elétrica),
 * Renderização Segura de Markdown e Ausência de alerts Arcaicos (MessageToast).
 */
class DomainDropVoltageAndMarkdownTest extends TestCase
{
    protected function setUp(): void
    {
        if (!is_dir(dirname(__DIR__, 2) . '/src/Plugins/domain_drop')) {
            $this->markTestSkipped('Plugin agregado externo [domain_drop] não está presente no checkout.');
            return;
        }
        parent::setUp();
    }

    public function testMarkdownRendererServiceImplementsInterfaceAndRendersTables(): void
    {
        $renderer = new MarkdownRendererService();
        $this->assertInstanceOf(MarkdownRendererInterface::class, $renderer);

        $markdown = <<<MD
### Especificações Técnicas
| Característica | Detalhe |
|---|---|
| Voltagem | 110V / 220V (Bivolt) |
| Potência | 1500W |

* Acompanha manual em português
* Garantia RachidD de 90 dias
MD;

        $html = $renderer->render($markdown);

        // Verifica renderização de cabeçalho
        $this->assertStringContainsString('<h3', $html);
        $this->assertStringContainsString('Especificações Técnicas', $html);

        // Verifica renderização de tabela com classes estilizadas
        $this->assertStringContainsString('<table class="ds-markdown-table"', $html);
        $this->assertStringContainsString('<th', $html);
        $this->assertStringContainsString('Voltagem', $html);
        $this->assertStringContainsString('1500W', $html);

        // Verifica listas
        $this->assertStringContainsString('<ul class="ds-markdown-list"', $html);
        $this->assertStringContainsString('Acompanha manual em português', $html);
    }

    public function testMarkdownInteractiveTabsRendering(): void
    {
        $renderer = new MarkdownRendererService();

        $markdown = <<<MD
:::tabs
@tab 📋 Ficha Técnica
| Especificação | Detalhe |
|---|---|
| Potência | 120W |
| Voltagem | Bivolt |

@tab 📦 Itens Inclusos
- 1x Mini Aspirador Portátil
- 1x Bico com Escova
- 1x Cabo USB

@tab 💡 Modo de Usar
1. Conecte o cabo USB para carregar.
2. Pressione o botão liga/desliga.
:::
MD;

        $html = $renderer->render($markdown);

        $this->assertStringContainsString('class="ds-markdown-tabs-wrapper"', $html);
        $this->assertStringContainsString('class="ds-markdown-tabs-nav"', $html);
        $this->assertStringContainsString('data-ds-tab-trigger="true"', $html);
        $this->assertStringContainsString('📋 Ficha Técnica', $html);
        $this->assertStringContainsString('📦 Itens Inclusos', $html);
        $this->assertStringContainsString('💡 Modo de Usar', $html);
        $this->assertStringContainsString('<table class="ds-markdown-table"', $html);
        $this->assertStringContainsString('Potência', $html);
        $this->assertStringContainsString('120W', $html);
        $this->assertStringContainsString('1x Mini Aspirador Portátil', $html);
    }

    public function testMarkdownRendererPreventsXssVulnerabilities(): void
    {
        $renderer = new MarkdownRendererService();

        $malicious = <<<MD
### Teste de Segurança
<script>alert('xss');</script>
<img src="x" onerror="alert(1)">
[Clique aqui](javascript:alert(document.cookie))
MD;

        $html = $renderer->render($malicious);

        // Garante que não existem scripts executáveis nem manipuladores de eventos
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('onerror=', $html);
        $this->assertStringNotContainsString('javascript:', $html);
    }

    public function testMarkdownRendererConvertsExplicitBrTagsToRealLineBreaksWhileEscapingMathLessThan(): void
    {
        $renderer = new MarkdownRendererService();

        $md = 'O comprimento do pé não corresponde ao comprimento da palmilha.<br>O comprimento do pé não corresponde ao comprimento da sola.<br/>Comprimento do pé < Comprimento da palmilha < Comprimento da sola exterior';
        $html = $renderer->render($md);

        $this->assertStringNotContainsString('&lt;br&gt;', $html);
        $this->assertStringNotContainsString('&lt;br/&gt;', $html);
        $this->assertStringContainsString('palmilha.<br>O comprimento', $html);
        $this->assertStringContainsString('sola.<br>Comprimento do pé &lt; Comprimento da palmilha &lt; Comprimento da sola exterior', $html);
    }

    public function testVoltageVariationAxisIntegratesWithSkuMatrix(): void
    {
        $variantsData = [
            [
                'sku_id'         => 'sku_airfryer_110v_preto',
                'sku_attr'       => 'voltagem:110v;cor:preto',
                'options'        => ['Voltagem' => '110V / 127V', 'Cor' => 'Preto'],
                'price_brl'      => 299.90,
                'cost_price_usd' => 30.00,
                'image_url'      => 'https://example.com/airfryer-blk.jpg',
                'stock'          => 50,
            ],
            [
                'sku_id'         => 'sku_airfryer_220v_preto',
                'sku_attr'       => 'voltagem:220v;cor:preto',
                'options'        => ['Voltagem' => '220V', 'Cor' => 'Preto'],
                'price_brl'      => 299.90,
                'cost_price_usd' => 30.00,
                'image_url'      => 'https://example.com/airfryer-blk.jpg',
                'stock'          => 40,
            ],
            [
                'sku_id'         => 'sku_airfryer_bivolt_inox',
                'sku_attr'       => 'voltagem:bivolt;cor:inox',
                'options'        => ['Voltagem' => 'Bivolt (110V-220V)', 'Cor' => 'Inox'],
                'price_brl'      => 349.90,
                'cost_price_usd' => 35.00,
                'image_url'      => 'https://example.com/airfryer-inox.jpg',
                'stock'          => 15,
            ],
        ];

        $product = new DropshipProductDto(
            aliexpressId: '1005008899776655',
            title: 'Fritadeira Elétrica Air Fryer Digital 4.5L 1500W',
            slug: 'fritadeira-eletrica-air-fryer-digital-45l-6655',
            costPriceUsd: 30.00,
            salePriceBrl: 299.90,
            mainImageUrl: 'https://example.com/airfryer-main.jpg',
            category: 'Eletroportáteis & Cozinha',
            description: 'Fritadeira digital sem óleo com timer e controle touch.',
            attributes: [
                'variation_axes' => [
                    'Voltagem' => ['110V / 127V', '220V', 'Bivolt (110V-220V)'],
                    'Cor'      => ['Preto', 'Inox'],
                ],
                'voltagens_disponiveis' => ['110V / 127V', '220V', 'Bivolt (110V-220V)'],
                'additional_markdown'   => "### Especificações da Fritadeira\n| Tensão | Potência |\n|---|---|\n| 110V/220V | 1500W |\n",
                'variants'              => $variantsData,
            ],
            id: 101
        );

        $axes = $product->getVariationAxes();
        $this->assertArrayHasKey('Voltagem', $axes);
        $this->assertCount(3, $axes['Voltagem']);
        $this->assertContains('110V / 127V', $axes['Voltagem']);
        $this->assertContains('220V', $axes['Voltagem']);

        // Teste de disponibilidade de opção de voltagem
        $this->assertTrue($product->isOptionAvailable('Voltagem', '110V / 127V'));
        $this->assertTrue($product->isOptionAvailable('Voltagem', '220V'));
        $this->assertFalse($product->isOptionAvailable('Voltagem', '380V Trifásico'));

        // Localização de variante pelo SKU
        $v110 = $product->findVariantBySku('sku_airfryer_110v_preto');
        $this->assertNotNull($v110);
        $this->assertSame('110V / 127V', $v110->options['Voltagem']);
        $this->assertSame('Preto', $v110->options['Cor']);

        // Atributo Markdown preservado
        $this->assertSame("### Especificações da Fritadeira\n| Tensão | Potência |\n|---|---|\n| 110V/220V | 1500W |\n", $product->attributes['additional_markdown']);
    }

    public function testPurchaseNoticePromotionalLimitAndPersistence(): void
    {
        $notice = 'Máx. de 3 un./comprador por este preço';

        $product = new DropshipProductDto(
            aliexpressId: '1005007788991122',
            title: 'Multímetro Digital Profissional com Display LCD',
            slug: 'multimetro-digital-profissional-1122',
            costPriceUsd: 8.50,
            salePriceBrl: 49.90,
            mainImageUrl: 'https://example.com/multimeter.jpg',
            category: 'Ferramentas & Utilidades',
            description: 'Multímetro de precisão para medição de tensão AC/DC.',
            attributes: [
                'purchase_notice' => $notice,
            ],
            id: 202
        );

        $this->assertSame($notice, $product->attributes['purchase_notice']);

        // Extração de limite numérico promocional por comprador
        $maxUnits = 50;
        if (preg_match('/(?:máx(?:ima)?\.?|limite(?:\s+de)?)\s*(?:de)?\s*(\d+)\s*(?:un|peça|item)/iu', $product->attributes['purchase_notice'], $m)) {
            $maxUnits = (int)$m[1];
        }

        $this->assertSame(3, $maxUnits, 'Deve extrair corretamente o limite de 3 unidades por comprador.');
    }

    public function testZeroNativeAlertsInAdminViewAndPresenceOfMessageToast(): void
    {
        $indexPath = dirname(__DIR__, 2) . '/src/Plugins/domain_drop/views/admin/index.php';
        $content = file_get_contents($indexPath);

        // Garante que a classe MessageToast foi declarada
        $this->assertStringContainsString('class MessageToast', $content);
        $this->assertStringContainsString('window.MessageToast = MessageToast', $content);

        // Garante que NÃO existe chamada de alert( na view de administração
        $this->assertDoesNotMatchRegularExpression('/(?<![a-zA-Z0-9_])alert\s*\(/', $content, 'Nenhuma chamada nativa alert() deve existir em index.php');
    }

    public function testEditableTitleAndSubtitleForSeoAndCheckoutSafety(): void
    {
        $customTitle = 'Mini Aspirador Portátil Sem Fio 120W';
        $customSubtitle = 'Alta sucção para carros e teclados com filtro HEPA lavável';

        $product = new DropshipProductDto(
            aliexpressId: '1005009988776655',
            title: $customTitle,
            slug: 'mini-aspirador-portatil-120w-6655',
            costPriceUsd: 12.00,
            salePriceBrl: 89.90,
            mainImageUrl: 'https://example.com/vacuum.jpg',
            category: 'Automotivo & Utilidades',
            description: 'Aspirador de alta potência.',
            attributes: [
                'subtitle' => $customSubtitle,
                'subtitulo' => $customSubtitle,
                'variants' => [
                    [
                        'sku_id' => 'sku_vac_preto_bivolt',
                        'options' => ['Cor' => 'Preto', 'Voltagem' => 'Bivolt'],
                        'price_brl' => 99.90,
                        'stock' => 50,
                    ]
                ]
            ],
            id: 305
        );

        $this->assertSame($customTitle, $product->title);
        $this->assertSame($customSubtitle, $product->attributes['subtitle']);

        // Validação da Segurança no Checkout via Adapter
        $adapter = new DropshipProductPurchasableAdapter($product);
        $this->assertSame(305, $adapter->getId(), 'O ID interno de roteamento do checkout deve ser preservado.');
        $this->assertSame($customTitle, $adapter->getTitle(), 'O título editado deve ser exibido com elegância no checkout.');
        $this->assertSame('1005009988776655', $adapter->getProduct()->aliexpressId, 'O ID do AliExpress permanece intacto para o fornecedor.');

        // Com SKU selecionada no checkout
        $adapterWithSku = new DropshipProductPurchasableAdapter($product, 'sku_vac_preto_bivolt');
        $this->assertStringContainsString($customTitle, $adapterWithSku->getTitle());
        $this->assertStringContainsString('Preto', $adapterWithSku->getTitle());
        $this->assertStringContainsString('Bivolt', $adapterWithSku->getTitle());

        // Validação dos templates
        $adminView = file_get_contents(dirname(__DIR__, 2) . '/src/Plugins/domain_drop/views/admin/index.php');
        $this->assertStringContainsString('id="configProductTitle"', $adminView);
        $this->assertStringContainsString('id="configProductSubtitle"', $adminView);

        $frontView = file_get_contents(dirname(__DIR__, 2) . '/src/Plugins/domain_drop/views/front/product.php');
        $this->assertStringContainsString('$productSubtitle', $frontView);
        $this->assertStringContainsString('ds-product-subtitle', $frontView);
    }

    public function testAliExpressNavTabsAndMarkdownInteractiveTabsInStorefront(): void
    {
        $frontView = file_get_contents(dirname(__DIR__, 2) . '/src/Plugins/domain_drop/views/front/product.php');

        // 1. Barra de guias navegáveis estilo AliExpress (#nav-specification, #nav-description, #nav-review, #nav-store, #nav-moretolove)
        $this->assertStringContainsString('id="productNavTabs"', $frontView);
        $this->assertStringContainsString('class="ae-nav-tabs-bar"', $frontView);
        $this->assertStringContainsString('href="#nav-specification"', $frontView);
        $this->assertStringContainsString('href="#nav-description"', $frontView);
        $this->assertStringContainsString('href="#nav-review"', $frontView);
        $this->assertStringContainsString('href="#nav-store"', $frontView);
        $this->assertStringContainsString('href="#nav-moretolove"', $frontView);

        // 2. Seções ancoradas correspondentes
        $this->assertStringContainsString('id="nav-specification"', $frontView);
        $this->assertStringContainsString('id="nav-description"', $frontView);
        $this->assertStringContainsString('id="nav-review"', $frontView);
        $this->assertStringContainsString('id="nav-store"', $frontView);
        $this->assertStringContainsString('id="nav-moretolove"', $frontView);

        // 3. Suporte a Abas Interativas de Markdown e manipulação de eventos
        $this->assertStringContainsString('dsSwitchMarkdownTab', $frontView);
        $this->assertStringContainsString('handleAeTabClick', $frontView);

        // 4. Presets no modal de ajustes do Admin
        $adminView = file_get_contents(dirname(__DIR__, 2) . '/src/Plugins/domain_drop/views/admin/index.php');
        $this->assertStringContainsString("insertMarkdownTemplate('tabs_completo')", $adminView);
        $this->assertStringContainsString("insertMarkdownTemplate('tab_especificacoes')", $adminView);
        $this->assertStringContainsString("insertMarkdownTemplate('tab_itens')", $adminView);
        $this->assertStringContainsString("insertMarkdownTemplate('tab_instrucoes')", $adminView);
        $this->assertStringContainsString("insertMarkdownTemplate('tab_garantia')", $adminView);
    }
}
