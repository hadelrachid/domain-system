# Blueprint Arquitetural — Construtor Declarativo de Blogs & Sites (Zero-API + Multi-IA)

**Projeto:** DomainSystem (3 Pilares — Core OS, `domain_blog` e `flextheme` / Builder Flex)  
**Versão do Documento:** `1.0.0`  
**Status:** Especificação & Modelagem SOLID (documento vivo para refinamento incremental)

---

## 1. Visão Geral e Princípio Fundamental

O objetivo deste projeto é transformar o **DomainSystem** em um **Construtor Declarativo AI-Native** capaz de montar **artigos completos (`domain_blog`)** e **sites responsivos inteiros (`flextheme` / Builder Flex)** utilizando **qualquer Inteligência Artificial** — **com ou sem API Key paga**.

### A Regra de Ouro (Por que esta arquitetura é segura e escalável)
> **A IA nunca gera código PHP, SQL ou HTML executável.**  
> O DomainSystem exporta um **Manual Formal da Régua de Blocos (Prompt Kit)**; a IA apenas organiza as peças permitidas em um **Blueprint JSON (ou Markdown estruturado)**; e o próprio DomainSystem **valida, higieniza, gera preview e renderiza** usando exclusivamente componentes oficiais já testados e responsivos.

```mermaid
flowchart LR
    A["Cockpit / Editor<br/>(Blog ou Builder Flex)"] -->|"1. Clica 'Copiar Prompt Kit'"| B["Prompt Kit Builder<br/>(Dados reais + Manual da Régua)"]
    B -->|"2. Usuário cola em qualquer IA<br/>(ChatGPT, Gemini, Claude, DeepSeek)"| C["Qualquer IA<br/>(Zero API Key ou API Direta)"]
    C -->|"3. Devolve Blueprint JSON"| D["TextArea de Importação<br/>(Colar JSON / MD)"]
    D -->|"4. Validação Bloco a Bloco"| E["Validator & Sanitizer<br/>(Anti-XSS + Blindagem de Preço/URL)"]
    E -->|"5. Carrega em Rascunho"| F["Editor Visual + Preview Ao Vivo<br/>(Revisão 100% Humana)"]
    F -->|"6. Snapshot + Publicar"| G["Site / Blog em Produção"]
```

### Dois Modos Complementares (Mesma Arquitetura)
| Modo | Como funciona | Custo de API |
|---|---|---|
| **Modo Zero-API (Copiar & Colar)** | O sistema gera o **Prompt Kit** pronto; o usuário copia, cola no ChatGPT/Gemini/Claude/DeepSeek gratuito do navegador, copia o JSON devolvido e cola no `<textarea>` do editor. | **R\$ 0,00** |
| **Modo API Direta (1 Clique)** | O sistema envia o mesmo Prompt Kit automaticamente via `BlogAiHttpGateway` (Gemini, DeepSeek, OpenAI ou Anthropic) com token salvo em **Configurar IA**. | Conforme provedor |

---

## 2. Fase 1 — `domain_blog`: Blueprint de Artigos & Landing Pages (`v2.5.0`)

O `domain_blog` já possui toda a base necessária (`ContentBlockValidator`, `ProductPageContextExtractor`, `BlockRendererRegistry` e 11 tipos oficiais de bloco). A Fase 1 serve como **prova de conceito em produção** do fluxo Zero-API.

### 2.1. A Linguagem Oficial da Régua de Blocos (`blog_blueprint.v1`)

Todos os 11 blocos oficiais suportados no contrato:

| Tipo (`type`) | Função Editorial | Estrutura `data` |
|---|---|---|
| `heading` | Subtítulo SEO (H2/H3) | `{"level": 2, "text": "..."}` |
| `paragraph` | Texto com Markdown seguro (`**negrito**`, `- lista`) | `{"text": "..."}` |
| `divider` | Separador visual | `{"variant": "gold" \| "subtle" \| "dots"}` |
| `image` | Foto única com alt/legenda | `{"url": "...", "alt": "...", "caption": "..."}` |
| `image_carousel` | Galeria deslizante mobile-first | `{"title": "...", "items": [{"url": "...", "caption": "..."}]}` |
| `video` | Embed seguro YouTube/Vimeo | `{"url": "...", "title": "..."}` |
| `table` | Tabela de medidas / comparativo | `{"caption": "...", "headers": [...], "rows": [[...]]}` |
| `product_offer` | Card de Oferta com UTM e preço real | `{"title": "...", "product_url": "...", "image_url": "...", "badge": "...", "was_price_brl": 0.0, "price_brl": 0.0, "cta_label": "..."}` |
| `pros_cons` | Prós e pontos de atenção | `{"pros": [...], "cons": [...]}` |
| `faq` | Perguntas Frequentes (Schema.org `FAQPage`) | `{"items": [{"q": "...", "a": "..."}]}` |
| `cta_banner` | Chamada final de conversão | `{"title": "...", "subtitle": "...", "cta_label": "...", "cta_url": "..."}` |

### 2.2. Exemplo do Contrato `blog_blueprint.v1`
```json
{
  "schema": "domain_blog.blueprint.v1",
  "title": "Título SEO Otimizado (55-70 caracteres)",
  "slug": "slug-amigavel-seo",
  "type": "article",
  "category": "Moda & Roupas",
  "excerpt": "Meta description persuasiva entre 130 e 155 caracteres.",
  "cover_image_url": "https://rachidd.com/uploads/produtos/capa.jpg",
  "tags": ["palavra-chave-1", "palavra-chave-2"],
  "blocks": [
    { "type": "paragraph", "data": { "text": "Introdução envolvente..." } },
    { "type": "heading", "data": { "level": 2, "text": "Principais diferenciais" } },
    { "type": "image_carousel", "data": { "title": "Galeria real", "items": [{ "url": "https://...", "caption": "Detalhe 1" }] } },
    { "type": "product_offer", "data": { "title": "Nome do Produto", "product_url": "https://rachidd.com/produto/...", "price_brl": 99.90 } },
    { "type": "divider", "data": { "variant": "gold" } },
    { "type": "faq", "data": { "items": [{ "q": "Pergunta?", "a": "Resposta." }] } },
    { "type": "cta_banner", "data": { "title": "Garanta agora", "cta_label": "Comprar →", "cta_url": "https://rachidd.com/produto/..." } }
  ]
}
```

### 2.3. Fluxo Zero-API no Editor (`/admin/blog/new` e `/admin/blog/{id}/edit`)
1. **Botão `📋 Copiar Prompt Kit (Zero API)` (`POST /admin/blog/prompt-kit`):**
   - Opcionalmente recebe o `product_url` (lê os dados reais do produto via `ProductContextProviderInterface`) e `focus_prompt` (palavras-chave);
   - Gera o prompt completo contendo os dados reais do produto + o manual dos 11 blocos + as regras de SEO/Google Ads;
   - Copia direto para a área de transferência (e exibe em modal/caixa para conferência).
2. **Área `📥 Importar Blueprint (Colar JSON ou Markdown)` (`POST /admin/blog/import-blueprint`):**
   - O usuário cola a resposta bruta da IA (mesmo que venha cercada de texto ou blocos ```` ```json ````) em um `<textarea>` e clica em **`🧩 Montar Blocos no Editor`**;
   - O backend extrai o JSON, valida bloco a bloco via `ContentBlockValidator` (descartando apenas blocos inválidos sem perder o restante), blinda `product_url` e `price_brl` quando houver produto de referência, e devolve o rascunho validado;
   - O editor carrega tudo **em modo Rascunho** (nunca salva nem publica automaticamente) para revisão e edição livre do humano!

### 2.4. Contratos SOLID da Fase 1
- `BlogPromptKitBuilderInterface::buildPrompt(array $productContext, string $focusPrompt, array $categories): string`
- `BlogBlueprintImporterInterface::importRawPayload(string $rawInput, ?array $referenceProduct = null, array $categories = []): array`
- Reaproveitamento total: o próprio `BlogArticleGeneratorService` passa a usar `BlogPromptKitBuilderInterface` e `BlogBlueprintImporterInterface`, eliminando duplicação entre Modo API Direta e Modo Zero-API!

---

## 3. Fase 2 — `flextheme` / Builder Flex: Construtor Declarativo de Sites (`site_blueprint.v1`)

Aplicando exatamente a mesma filosofia do Blog ao **FlexTheme / Builder Flex**, qualquer desenvolvedor ou IA poderá criar, evoluir ou tematizar um site completo para o DomainSystem sem quebrar o Core OS.

### 3.1. Estrutura do `site_blueprint.v1` (Receita Completa de Site)

```json
{
  "schema": "domain_system.site_blueprint.v1",
  "recipe_type": "ecommerce_dropship",
  "site": {
    "title": "RachidD Store",
    "tagline": "Curadoria inteligente com compra protegida",
    "description": "Loja oficial com curadoria selecionada e entrega rastreada.",
    "locale": "pt-BR",
    "logo": {
      "path": "/uploads/brand/logo.png",
      "recommended_dimensions": "240x64px (PNG ou SVG transparente)",
      "favicon_path": "/uploads/brand/favicon.png",
      "favicon_dimensions": "64x64px"
    }
  },
  "tokens": {
    "theme_mode": "dark",
    "color_primary": "#D4AF37",
    "color_secondary": "#38BDF8",
    "color_background": "#0B0F17",
    "color_surface": "#141A22",
    "color_text": "#F8FAFC",
    "font_heading": "Inter",
    "font_body": "Inter",
    "border_radius": "10px"
  },
  "header": {
    "layout": "sticky_centered",
    "show_search": true,
    "show_account": true,
    "show_cart": true,
    "menus": [
      { "label": "Início", "url": "/" },
      { "label": "Loja", "url": "/loja" },
      { "label": "Blog", "url": "/blog" },
      { "label": "Rastrear Pedido", "url": "/rastrear" }
    ]
  },
  "pages": [
    {
      "slug": "/",
      "title": "Página Inicial",
      "sections": [
        { "type": "hero_banner", "data": { "headline": "...", "subheadline": "...", "cta_label": "Ver Ofertas", "cta_url": "/loja" } },
        { "type": "trust_badges", "data": { "items": ["Compra Protegida", "Envio Rastreado", "7 dias CDC"] } },
        { "type": "product_showcase", "data": { "source": "domain_drop", "limit": 12, "show_flash_deals": true } },
        { "type": "blog_highlights", "data": { "source": "domain_blog", "limit": 3 } },
        { "type": "faq_section", "data": { "items": [] } }
      ]
    }
  ],
  "footer": {
    "layout": "4_columns",
    "columns": [
      { "title": "Institucional", "links": [{ "label": "Política de Envio", "url": "/politica-de-envio" }] }
    ],
    "social": {
      "instagram": "https://instagram.com/...",
      "youtube": "https://youtube.com/...",
      "whatsapp": "https://wa.me/..."
    },
    "copyright": "© 2026 RachidD Store. Todos os direitos reservados."
  }
}
```

### 3.2. Catálogo de Receitas / Modelos Prontos (Site Recipes)
O Cockpit/Builder Flex poderá oferecer **receitas-base** copiáveis em 1 clique para a IA evoluir:
1. **`ecommerce_dropship`** — Vitrine de produtos, ofertas relâmpago, barra de confiança, rastreio e blog integrado.
2. **`editorial_blog`** — Portal de conteúdo, destaque principal, grade por categorias, busca e newsletter.
3. **`landing_page_conversion`** — Página única focada em Google Ads (Hero, Dor/Solução, Prova Social, Oferta, FAQ, CTA).
4. **`institutional_business`** — Site institucional / portfólio / serviços (Sobre, Serviços, Casos, Depoimentos, Contato).

### 3.3. Camadas Obrigatórias de Segurança & Governança (Zero Risco)

| Risco | Mitigação Arquitetural Obrigatória |
|---|---|
| **XSS / Script Injection no JSON** | Whitelist estrita de `type` de seções e tokens CSS (`#RRGGBB`, fontes permitidas, `px`/`rem`). Zero `<script>`, zero `javascript:`, zero HTML bruto não sanitizado. |
| **Quebrar o site em produção** | Todo Blueprint importado abre **primeiro em Preview Rascunho** (`/admin/flex-builder/preview`), nunca sobrescreve a produção direto. |
| **Arrependimento / Rollback** | **Snapshot automático** (`storage/backups/flextheme_blueprint_{timestamp}.json`) antes de cada publicação, com botão **↩️ Restaurar Versão Anterior** em 1 clique. |
| **Assets ausentes (Logo/Banner)** | O Blueprint declara o caminho esperado + dimensões recomendadas (`240x64px`), e a UI mostra um checklist visual dos arquivos que o dono do site precisa subir na pasta `/uploads/brand/`. |
| **JSON parcial ou malformado** | Validação seção por seção com relatório claro de erros (ex.: *"Seção #4 ignorada: tipo desconhecido"*), preservando todas as seções válidas. |

### 3.4. Arquitetura de Plugues do Ecossistema (Contratos Macho/Fêmea — O Site Nunca é uma Ilha)

Um site montado pelo **Site Blueprint** no **Builder Flex** **não pode ser uma ilha isolada**. Ele deve nascer com **plugues padronizados (contratos/interfaces)** para se conectar automaticamente a todos os plugins do ecossistema DomainSystem — vendendo produtos físicos/dropshipping, informando via blog, rastreando pedidos, traduzindo idiomas e medindo conversão:

```mermaid
flowchart TB
    SITE["Site Blueprint / Builder Flex<br/>(Plugues Fêmea — Slots & Contratos)"]
    SITE ---|"SiteShowcaseSlotInterface"| DROP["domain_drop<br/>(Vitrine, Ofertas, Estoque Próprio, /rastrear)"]
    SITE ---|"SiteCheckoutSlotInterface"| COMM["commerce<br/>(Carrinho, Pix/Cartão/Stripe/PayPal, Pedidos)"]
    SITE ---|"SiteEditorialSlotInterface"| BLOG["domain_blog<br/>(Artigos, Categorias, Landing Pages, Reviews)"]
    SITE ---|"SiteI18nSlotInterface"| LANG["multilang<br/>(Seletor de Idioma, Moeda, hreflang)"]
    SITE ---|"SiteSeoSlotInterface"| SEO["seo<br/>(Meta Tags, JSON-LD, Sitemap, Google Shopping)"]
    SITE ---|"SiteTelemetrySlotInterface"| ANA["analytics + cookie_consent<br/>(Métricas, Eventos, LGPD/GDPR)"]
```

#### Matriz de Plugues (Fêmea no Site ↔ Macho nos Plugins)
| Plugue Fêmea (Slot no Site Blueprint) | Plugue Macho (Plugin Provedor) | O que entrega quando conectado | Se o plugin estiver ausente/desativado |
|---|---|---|---|
| `ecosystem.catalog` (`product_showcase`, `flash_deals`, `categories_grid`) | **`domain_drop`** (Drop + Estoque Próprio `OWN_*`) | Cards com preço ao vivo, desconto, estoque, filtros e links `/produto/{slug}` | Degrada graciosamente (oculta seção sem erro 500) |
| `ecosystem.commerce` (`cart_drawer`, `checkout_cta`, `order_tracking`) | **`commerce`** | Botões Comprar, Carrinho, Checkout (Mercado Pago / Stripe / PayPal), `/minha-conta` | Oculta botões transacionais mantendo o site institucional no ar |
| `ecosystem.blog` (`blog_highlights`, `blog_categories`) | **`domain_blog`** | Últimos artigos publicados, destaque editorial e links `/blog/{slug}` | Oculta vitrine do blog sem quebrar a Home |
| `ecosystem.i18n` (`language_currency_switcher`) | **`multilang`** | Troca de idioma (`pt-BR`, `es-ES`, `en-US`) e moeda (`BRL`, `EUR`, `USD`) | Usa idioma/moeda padrão da loja |
| `ecosystem.seo` (`head_metadata`, `structured_data`) | **`seo`** | Canonical, OpenGraph, JSON-LD, `/sitemap.xml` e `/feed/google-shopping.xml` | Fallback limpo de `<title>` e `<meta description>` |
| `ecosystem.compliance_analytics` (`cookie_banner`, `event_tracker`) | **`cookie_consent` + `analytics`** | Aviso LGPD/GDPR e métricas de conversão | Site continua operando normalmente |

#### Regras de Ouro dos Plugues do Ecossistema
1. **Descoberta Dinâmica no Prompt Kit:** ao clicar em **`📋 Copiar Prompt Kit do Site`**, o Builder Flex consulta o `SiteEcosystemRegistryInterface` para listar exatamente **quais plugues/plugins estão ativos** naquela instalação — assim a IA monta a receita já conectada às lojas, rotas e vitrines reais disponíveis.
2. **Desacoplamento Total (DIP / Ring Isolation):** o `flextheme` nunca importa classes concretas de `domain_drop`, `commerce` ou `domain_blog`; ele conversa apenas com os contratos/slots (`SiteSectionProviderInterface` / hooks `flextheme.ecosystem.register`).
3. **Visibilidade no Cockpit:** na tela do Blueprint no Builder Flex, o dono do site vê um painel **"🔌 Conexões do Ecossistema"** mostrando em verde os plugues conectados (`DomainDrop`, `Commerce`, `DomainBlog`, `SEO`, `Multilang`) e permitindo ligar/desligar cada integração na receita do site.

---

## 4. Arquitetura SOLID da Solução Completa

```
src/Plugins/domain_blog/
├── Contracts/
│   ├── BlogPromptKitBuilderInterface.php      (SRP: gera o Prompt Kit Zero-API e API)
│   └── BlogBlueprintImporterInterface.php     (SRP: parseia, valida e higieniza JSON/MD)
├── Services/
│   ├── BlogPromptKitBuilder.php
│   └── BlogBlueprintImporterService.php

src/Plugins/flextheme/ (Fase 2)
├── Contracts/
│   ├── SiteBlueprintSchemaInterface.php       (Whitelist de tokens, seções e receitas)
│   ├── SiteBlueprintValidatorInterface.php    (Validação estrita + sanitização)
│   ├── SiteBlueprintSnapshotInterface.php     (Backup automático e rollback 1 clique)
│   └── SiteBlueprintApplierInterface.php      (Aplica no Builder Flex em modo rascunho)
├── Recipes/
│   ├── ecommerce_dropship.json
│   ├── editorial_blog.json
│   ├── landing_page_conversion.json
│   └── institutional_business.json
```

### Princípios SOLID Garantidos
- **SRP:** Geração de Prompt Kit, Importação/Validação de Blueprint, Snapshot/Rollback e Renderização ficam em classes separadas.
- **OCP:** Adicionar um novo tipo de bloco no Blog ou uma nova seção no Builder Flex apenas registra um novo renderizador + entrada no schema — sem alterar o importador.
- **LSP / ISP:** Interfaces pequenas e específicas (sem `method_exists()`).
- **DIP:** Controllers dependem exclusivamente das interfaces; o `BlogArticleGeneratorService` reutiliza o mesmo `BlogPromptKitBuilderInterface` e `BlogBlueprintImporterInterface` do modo Zero-API.

---

## 5. Roadmap Incremental & Checklist de Evolução

- [x] **Fase 1 (`domain_blog v2.5.0`) — Prova de Conceito Zero-API no Blog:**
  - [x] Extrair `BlogPromptKitBuilder` e `BlogBlueprintImporterService` (reaproveitados pelo gerador API);
  - [x] Adicionar botão **`📋 Copiar Prompt Kit (Zero API)`** + `<textarea>` **`📥 Colar JSON da IA`** no editor `/admin/blog`;
  - [x] Suportar colagem direta de JSON (com ou sem cercas ```` ```json ```` e texto ao redor) + alerta claro de blocos válidos/ignorados;
  - [x] Testes unitários (importação válida, JSON quebrado, bloco malicioso descartado, blindagem de preço/URL real, CSRF).
- [ ] **Fase 2 (`flextheme` — Site Blueprint v1):**
  - [ ] Mapear todos os tokens e seções atuais do FlexTheme / Builder Flex;
  - [ ] Criar `SiteBlueprintValidator` + `SiteBlueprintSnapshotService` (rollback em 1 clique);
  - [ ] Criar as 4 receitas iniciais (`ecommerce_dropship`, `editorial_blog`, `landing_page_conversion`, `institutional_business`);
  - [ ] Adicionar aba **`🧬 Blueprint IA (Zero-API)`** no Builder Flex com `📋 Copiar Receita + Prompt`, `<textarea>` de importação, checklist de logo/imagens e Preview em Rascunho.
- [ ] **Fase 3 (Futuro — Ecossistema / Marketplace de Blueprints):**
  - [ ] Exportar qualquer site criado no Builder Flex como `.blueprint.json` compartilhável;
  - [ ] Biblioteca comunitária de Blueprints no hub `domain-system-themes`.

---

## 6. Notas & Melhorias Futuras *(espaço aberto para novas ideias)*

- *(Anote aqui ajustes de blocos, novas receitas de nicho, ou suporte a importação de Markdown simplificado além de JSON.)*
