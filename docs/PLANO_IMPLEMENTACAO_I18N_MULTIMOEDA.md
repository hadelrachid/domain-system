# Plano de Implementação Arquitetural (SOLID): Plugin `multilang` (Multi-Idioma & Multi-Moeda Global)

**Projeto:** Domain-System OS (CockPit)  
**Plugin Alvo:** `src/Plugins/multilang` (Ring 3 — Opcional, Desacoplado)  
**Repositório Oficial:** [https://github.com/hadelrachid/multilang](https://github.com/hadelrachid/multilang) (Espelho local: `d:\xampp\htdocs\plugins-repos\multilang`)  
**Hub Agregador:** [https://github.com/hadelrachid/domain-system-plugins](https://github.com/hadelrachid/domain-system-plugins) (`plugins/multilang` + `README.md`)  
**Idiomas Iniciais:** Português (`pt-BR`), Inglês (`en-US`) e Espanhol (`es-ES`)  
**Moedas Iniciais:** Real (`BRL — R$`), Dólar Americano (`USD — US$`) e Euro (`EUR — €`)  
**Princípios:** SOLID (SRP, OCP, LSP, ISP, DIP), Zero Dependências Externas, Zero Regressão de PageSpeed (97% Mobile / 94% Desktop)  
**Data:** 2026-12-01  

---

## 1. Visão & Regra de Ouro de Desacoplamento

O objetivo é permitir que qualquer loja ou portal rodando sobre o **Domain-System** (começando pelo tema `rachidd_store` + `domain_drop` + `commerce`) detecte automaticamente o idioma e a moeda de visitantes internacionais (ex.: EUA, Canadá, Espanha, Portugal, América Latina) — com opção de troca manual em 1 clique — **sem acoplar temas ou plugins ao `i18n`**.

- Se o plugin `i18n` estiver **desativado ou ausente**, todos os temas e plugins operam normalmente em `pt-BR` e `BRL (R$)` (degradação graciosa).
- Toda comunicação ocorre estritamente pelo link do OS `core.i18n` (`LocaleManagerInterface` e `CurrencyFormatterInterface`) e por hooks (`i18n.translations.register`, `i18n.locale.resolved`).

---

## 2. Arquitetura SOLID Proposta (`src/Plugins/i18n/`)

```text
src/Plugins/i18n/
├── plugin.json
├── Plugin.php                                    # Registra singletons, provideLink('core.i18n'), middleware leve e rotas
├── Contracts/
│   ├── LocaleDetectorInterface.php               # Detecta idioma/país (Cookie/Sessão > CF-IPCountry > Accept-Language > Default)
│   ├── TranslatorInterface.php                   # Traduz chaves de UI via dicionários locais PHP/JSON (0 ms)
│   ├── CurrencyFormatterInterface.php            # Converte e formata valores BRL -> USD / EUR com cotação em cache
│   ├── ExchangeRateProviderInterface.php         # Busca e cacheia taxas BRL/USD/EUR (TTL 6h, fallback seguro)
│   └── ProductTranslationRepositoryInterface.php # Cache em banco de traduções de produtos/cursos (1x por item/idioma)
├── DTO/
│   └── VisitorLocaleDto.php                      # Value Object imutável (locale, language, countryCode, currency, source)
├── Services/
│   ├── VisitorLocaleDetector.php                 # Detecção determinística sem API paga e sem latência
│   ├── FileDictionaryTranslator.php              # Carrega dicionários em lang/{locale}.php + suporta extensões via hook
│   ├── ExchangeRateService.php                   # Cotação diária com cache em storage/cache/i18n_rates.json (reaproveita padrão do CurrencyConverterService)
│   └── CurrencyFormatterService.php              # Formata R$ 199,90 | US$ 34.90 | € 32,50 respeitando separadores locais
├── Repositories/
│   └── PdoProductTranslationRepository.php       # Tabela idempotente `i18n_content_translations` (SQLite + MySQL)
├── Middlewares/
│   └── LocaleDetectionMiddleware.php             # Resolve locale/moeda no início da requisição (pula /admin, /api, /webhook)
├── Controllers/
│   ├── LocaleSwitchController.php                # POST /i18n/switch (CSRF) ou GET /i18n/set?locale=en-US&currency=USD
│   └── I18nAdminController.php                   # Painel /admin/i18n (idiomas ativos, cotações, taxas manuais/automáticas)
└── lang/
    ├── pt-BR.php                                 # Dicionário base (Menus, Botões, Checkout, Frete, Trust Stats)
    ├── en-US.php                                 # Tradução oficial em Inglês
    └── es-ES.php                                 # Tradução oficial em Espanhol
```

---

## 3. Fluxo de Detecção Automática (Zero Latência)

A ordem estrita de prioridade garante precisão sem nunca travar o carregamento da página:

1. **Preferência Manual do Visitante:** cookie seguro (`ds_locale` / `ds_currency`, `HttpOnly`, `SameSite=Lax`) salvo quando o usuário clica no seletor `🌐` no topo do site.
2. **Cabeçalho de País da CDN/Proxy (se presente):** `HTTP_CF_IPCOUNTRY` (Cloudflare) ou `GEOIP_COUNTRY_CODE`:
   - `US`, `CA`, `GB`, `AU` → `en-US` + `USD`
   - `ES` → `es-ES` + `EUR`
   - `MX`, `AR`, `CO`, `CL`, `PE` → `es-ES` + `USD`
   - `PT` → `pt-BR` *(ou `pt-PT` futuro)* + `EUR`
   - `BR` → `pt-BR` + `BRL`
3. **Cabeçalho Nativo do Navegador (`Accept-Language`):**
   - `en*` → `en-US` + `USD`
   - `es*` → `es-ES` + `EUR`
   - Padrão de fallback → `pt-BR` + `BRL`

> **Zero chamadas HTTP externas durante a requisição do visitante:** a detecção roda em `< 0.1 ms` em memória, mantendo os **97% Mobile / 94% Desktop** no Google PageSpeed.

---

## 4. Tradução em Duas Camadas

### Camada 1 — Interface do Tema & Checkout (Dicionários Estáticos)
- Helper seguro `i18n_t('Ver Detalhes')` (ou via `TranslatorInterface` injetado): se o plugin `i18n` não estiver ativo, devolve a string original intacta.
- Seletor interativo no topo do `rachidd_store` (evoluindo o pill `🌐 BRL (R$)` já existente em `partials/header.php` para um dropdown leve `🇧🇷 PT • R$` | `🇺🇸 EN • US$` | `🇪🇸 ES • €`).

### Camada 2 — Catálogo Dinâmico (`domain_drop` & `academy`)
- Tabela idempotente `i18n_content_translations`:
  - `id`, `entity_type` (`product` | `course` | `page`), `entity_id`, `locale`, `title`, `subtitle`, `description`, `updated_at` — `UNIQUE(entity_type, entity_id, locale)`.
- **Preenchimento inteligente (custo zero ou mínimo):**
  - Integração opcional com a própria API oficial do AliExpress (`target_language=EN|ES|PT`) na mineração/sincronização do `domain_drop`, **ou** tradução sob demanda gravada 1 única vez no banco (nunca retraduz a cada pageview).

---

## 5. Regra Logística de Origem por País (Integração `multilang` ↔ `domain_drop`)

Os entrepostos brasileiros do AliExpress (`ship_from = 'BR'`) despacham **exclusivamente dentro do Brasil**, enquanto entrepostos da China (`CN` / global) despacham para o mundo todo. Por isso, o `multilang` expõe o país do visitante (`VisitorLocaleDto::countryCode`) via filtro/hook para o `domain_drop`:

- **Visitante fora do Brasil (`countryCode !== 'BR'` — EUA, Canadá, México, América Latina, Europa, etc.):**
  - Vitrine (`home.php`), busca e **todas as categorias** filtram automaticamente para exibir **somente produtos com envio global / China** (ocultando produtos exclusivos de entreposto `BR`).
  - O filtro de origem Brasil/China **não é exibido** para visitantes estrangeiros (mostra apenas catálogo global/China).
  - Preços convertidos para `USD` ou `EUR` e interface em `en-US` ou `es-ES`.
- **Visitante no Brasil (`countryCode === 'BR'`):**
  - Prioriza produtos de **🇧🇷 Entreposto Brasil (`BR`)** (entrega rápida 3–7 dias, sem imposto de importação na entrega), podendo exibir também itens globais da China (`CN`) conforme a curadoria da loja.
  - **Filtro interativo no site para o Brasil (combobox/chips):** permite ao comprador brasileiro escolher livremente entre **`Todos (Brasil + China)`**, **`🇧🇷 Apenas Estoque no Brasil`** ou **`🌐 Apenas Importados (China)`**.

---

## 6. Multi-Moeda & Pagamento Internacional (Alinhamento com `commerce`)

- **Exibição de Preços (Vitrine & Produto):**
  - Todo preço armazenado em `BRL` é exibido convertido em tempo real via `CurrencyFormatterInterface::formatFromBrl(float $brlPrice)` com aviso transparente quando a moeda de exibição for diferente da moeda de liquidação.
- **Checkout Internacional (Evolução do `commerce`):**
  - Clientes no Brasil (`BRL`) continuam pagando via **Mercado Pago (PIX / Cartão)**.
  - Para vendas internacionais reais em `USD` / `EUR`, o `commerce` já possui `PaymentGatewayInterface` (SOLID), permitindo plugar **Stripe** ou **PayPal** como gateway adicional selecionado automaticamente quando a moeda do checkout for `USD` ou `EUR`.

---

## 6. SEO Internacional (`hreflang` + `seo` Plugin)

- Integração via hook com o `SeoManager` (`v2.9.4`):
  - Emissão automática de `<html lang="en">` / `es` / `pt-BR`.
  - Tags `<link rel="alternate" hreflang="pt-BR" ...>`, `hreflang="en"`, `hreflang="es"` e `hreflang="x-default"`.
  - Proteção de cache: varia apenas por cookie/locale sem quebrar a URL canônica.

---

## 7. Roteiro de Implementação em 4 Etapas (TDD)

### Etapa 1 — Core `i18n`, Detecção de Locale & Dicionários (`v1.0.0-alpha`)
- Criar contratos (`LocaleDetectorInterface`, `TranslatorInterface`, `CurrencyFormatterInterface`, `ExchangeRateProviderInterface`).
- Implementar `VisitorLocaleDetector`, `FileDictionaryTranslator` (com `pt-BR.php`, `en-US.php`, `es-ES.php`), `ExchangeRateService` e `CurrencyFormatterService`.
- **Testes:** `tests/Unit/I18nLocaleAndCurrencyTest.php` (detecção `CF-IPCountry`, `Accept-Language`, cookie override, conversão `BRL → USD/EUR`, formatação).

### Etapa 2 — Middleware, Seletor no `rachidd_store` & Painel `/admin/i18n` (`v1.0.0-beta`)
- Implementar `LocaleDetectionMiddleware`, `LocaleSwitchController` (com validação de allowlist de locales/moedas e anti-open-redirect no `return_to`) e `I18nAdminController`.
- Conectar o seletor `🌐` em `rachidd_store/partials/header.php` e traduzir strings de UI de `header.php`, `home.php`, `footer.php` e `product.php` com fallback gracioso.
- **Testes:** `tests/Unit/I18nMiddlewareAndSwitchTest.php`.

### Etapa 3 — Traduções de Produtos em Banco (`i18n_content_translations`) & `hreflang` (`v1.0.0`)
- Implementar `PdoProductTranslationRepository` (SQLite + MySQL) e hook de tradução para `domain_drop` / `academy`.
- Conectar `hreflang` no `seo` plugin via hook.
- **Testes:** `tests/Unit/I18nProductTranslationsTest.php`.

### Etapa 4 — Gateway Internacional (`Stripe` / `PayPal`) no `commerce` *(Opcional — Vendas Globais)*
- Implementar `StripePaymentGateway implements PaymentGatewayInterface` no `commerce` para liquidação real em `USD` / `EUR` para compradores dos EUA, Canadá e Europa.

---

## 8. Critérios de Conclusão (Definition of Done)

- [ ] Visitante com navegador em Inglês (`en-US`/`en-CA`) vê a loja automaticamente em Inglês e preços em `US$`; visitante da Espanha vê em Espanhol e `€`; visitante do Brasil vê em Português e `R$`.
- [ ] Troca manual no seletor `🌐` persiste entre páginas sem recarregar chamadas externas.
- [ ] Desativar o plugin `i18n` não gera nenhum erro nem altera o comportamento padrão em `pt-BR / R$`.
- [ ] Zero queda no Google PageSpeed (**97% Mobile / 94% Desktop** preservados).
- [ ] 100% dos testes PHPUnit verdes e publicação nos 3 Pilares (`hadelrachid/i18n`, `domain-system-plugins` e `domain-system`).
