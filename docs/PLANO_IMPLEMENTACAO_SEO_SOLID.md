# 📋 Plano de Implementação Arquitetural (SOLID): Plugin `SEO & Performance`

> **Documento de Referência Técnica (Single Source of Truth)**  
> **Plugin Alvo:** `src/Plugins/seo`  
> **Repositório Oficial (Versões & Releases):** [https://github.com/hadelrachid/seo](https://github.com/hadelrachid/seo) (Espelho local: `d:\xampp\htdocs\plugins-repos\seo`)  
> **Hub Agregador:** [https://github.com/hadelrachid/domain-system-plugins](https://github.com/hadelrachid/domain-system-plugins) (`plugins/seo`)  
> **Versão Atual:** `v2.8.6` → **Meta Final:** `v2.9.4`  
> **Core Compatível:** Domain-System OS `v2.9.3+` (PHP 8.2+ nativo, Zero Dependências Externas)  
> **Data de Criação:** 30 de Novembro de 2026

---

## 1. Estado Atual Mapeado (Inventário Real do Código)

Para evitar regressões ou suposições incorretas em futuras sessões, este é o inventário real do plugin `src/Plugins/seo` hoje:

| Camada | Arquivo Existente | Responsabilidade Atual |
| :--- | :--- | :--- |
| **Bootstrap** | `Plugin.php` | Registra singletons no container, `provideLink('core.seo', SeoManagerInterface::class)`, middleware global `SeoMiddleware` e rotas `/admin/seo`, `/admin/seo/audit`, `/admin/seo/ai-feed`. |
| **Contratos** | `Contracts/SeoManagerInterface.php` | Título, meta description, canonical, favicon, `addMeta()`, `generateTags()`, enqueue e render de CSS/JS. |
| **Contratos** | `Contracts/AssetMinifierInterface.php` | `minifyCss()`, `minifyJs()`. |
| **Contratos** | `Contracts/HtmlOptimizerInterface.php` | `compressHtml()`. |
| **Contratos** | `Contracts/PageSpeedAuditInterface.php` | `audit(url, strategy)`, `getPublicTestUrl(url, strategy)`. |
| **Serviços** | `Services/SeoManager.php` | Implementa `SeoManagerInterface` + delega assets para `AssetPipeline`. |
| **Serviços** | `Services/AssetPipeline.php` | Bundle e cache de CSS/JS em `public/assets/cache`. |
| **Serviços** | `Services/NativeAssetMinifier.php` | Minificador PHP puro de CSS e JS. |
| **Serviços** | `Services/HtmlOptimizer.php` | Minificação segura de buffer HTML. |
| **Serviços** | `Services/PageSpeedAuditService.php` | Consulta Google PageSpeed Insights API v5 (`category=performance`) com fallback para Profiler Local e gera `ai_diagnostics`. |
| **Repositório** | `Repositories/PdoPageSpeedAuditRepository.php` | Persiste e consulta histórico de auditorias (sem interface dedicada ainda). |
| **Controller** | `Controllers/SeoAdminController.php` | Renderiza `/admin/seo`, executa auditorias (`runAudit`) e serve JSON `/admin/seo/ai-feed`. |
| **Middleware** | `Middlewares/SeoMiddleware.php` | Otimiza respostas HTML globais. |
| **View** | `views/admin/performance.php` | Dashboard com cards Mobile/Desktop, oportunidades Lighthouse e Central de Otimização I.A. |

### Pontos de Atenção Identificados no Código Atual:
1. **Segurança (CSRF):** `SeoAdminController::runAudit()` recebe `POST /admin/seo/audit`, mas ainda não valida `$csrfToken` via `hash_equals()`.
2. **Acoplamento de Domínio:** `SeoAdminController` possui `$defaultUrl = 'https://rachidd.com'` hardcoded em vez de resolver dinamicamente a partir do ambiente (`BASE_URL` / configuração).
3. **DIP no Repositório:** `SeoAdminController` depende da classe concreta `PdoPageSpeedAuditRepository` em vez de uma interface `PageSpeedAuditRepositoryInterface`.
4. **SSL no Profiler Local:** `PageSpeedAuditService::runLocalProfiler()` usa `CURLOPT_SSL_VERIFYPEER => false` (deve restringir relaxamento estritamente a `localhost`/`127.0.0.1` e manter verificação estrita para domínios públicos).

---

## 2. Arquitetura Alvo (Princípios SOLID & Ring 3)

### Regra de Ouro de Desacoplamento
- O plugin `seo` **NUNCA** deve importar classes, repositórios ou modelos concretos de `domain_drop`, `commerce`, `academy` ou `pages`.
- Toda comunicação entre plugins acontece estritamente por **Hooks do OS** (`seo.sitemap.collect`, `seo.merchant_feed.collect`) e pelo link do runtime `core.seo` (`SeoManagerInterface`).
- Toda dependência em Controllers e Services deve ser tipada contra **Interfaces (`Contracts/`)** injetadas via construtor (DIP).

```mermaid
classDiagram
    direction TB

    class SeoPlugin {
        <<Ring 3 Orchestrator>>
        +osRegister(OsConnectorInterface)
        +osBoot(OsRuntimeInterface)
    }

    class SeoManagerInterface {
        <<Contract>>
        +setTitle(string)
        +setDescription(string)
        +setCanonical(string)
        +setSocialCard(SocialCardDto)
        +addJsonLd(array)
        +generateTags() string
    }

    class StructuredDataBuilderInterface {
        <<Contract / SRP>>
        +buildProduct(array) array
        +buildCourse(array) array
        +buildBreadcrumb(array) array
        +buildOrganization(array) array
        +renderScripts(array) string
    }

    class SocialCardMetaBuilderInterface {
        <<Contract / SRP>>
        +buildTags(array) array
    }

    class SitemapGeneratorInterface {
        <<Contract / SRP>>
        +generateXml(array entries) string
    }

    class RobotsTxtGeneratorInterface {
        <<Contract / SRP>>
        +generate(string baseUrl, array disallowPaths) string
    }

    class MerchantFeedGeneratorInterface {
        <<Contract / SRP>>
        +generateGoogleShoppingXml(array products, array storeMeta) string
    }

    class RedirectRepositoryInterface {
        <<Contract / DIP>>
        +findBySourcePath(string) ?array
        +save(string source, string target, int code) bool
        +delete(int id) bool
        +recordHit(int id) void
        +listAll() array
    }

    class PageSpeedAuditRepositoryInterface {
        <<Contract / DIP>>
        +save(array audit) int
        +getLatestPair() array
        +getHistory(int limit) array
        +getSummaryForAi() array
    }

    class AssetCacheManagerInterface {
        <<Contract / SRP>>
        +getStats() array
        +clearAll() int
    }

    SeoPlugin --> SeoManagerInterface
    SeoPlugin --> SitemapGeneratorInterface
    SeoPlugin --> RobotsTxtGeneratorInterface
    SeoPlugin --> MerchantFeedGeneratorInterface
    SeoPlugin --> RedirectRepositoryInterface
    SeoPlugin --> PageSpeedAuditRepositoryInterface
    SeoPlugin --> AssetCacheManagerInterface
    SeoManagerInterface --> StructuredDataBuilderInterface : delega JSON-LD
    SeoManagerInterface --> SocialCardMetaBuilderInterface : delega OG/Twitter
```

---

## 3. Especificação dos Novos Contratos e Classes Coesas

### 3.1. Contratos (`src/Plugins/seo/Contracts/`)

| Interface | Métodos Essenciais | Responsabilidade Única (SRP) |
| :--- | :--- | :--- |
| `PageSpeedAuditRepositoryInterface` | `save()`, `getLatestPair()`, `getHistory()`, `getSummaryForAi()` | Abstrair persistência de auditorias (DIP). |
| `AssetCacheManagerInterface` | `getStats(): array`, `clearAll(): int` | Medir e limpar arquivos em `public/assets/cache` com proteção contra Path Traversal. |
| `SitemapGeneratorInterface` | `generateXml(array $entries): string` | Gerar XML Sitemap 0.9 válido, escapado (`ENT_XML1`), com limite de 50.000 URLs e deduplicação. |
| `RobotsTxtGeneratorInterface` | `generate(string $baseUrl, array $disallowPaths = []): string` | Gerar `robots.txt` dinâmico com diretiva `Sitemap:` e bloqueio de rotas privadas. |
| `StructuredDataBuilderInterface` | `buildProduct()`, `buildCourse()`, `buildBreadcrumb()`, `buildOrganization()`, `renderScripts()` | Construir e serializar blocos `<script type="application/ld+json">` imunes a XSS (`JSON_HEX_TAG`). |
| `SocialCardMetaBuilderInterface` | `buildOpenGraphAndTwitter(array $data): array` | Gerar pares `og:*`, `product:*` e `twitter:*` padronizados para WhatsApp, Facebook e X. |
| `MerchantFeedGeneratorInterface` | `generateGoogleShoppingXml(array $items, array $channel): string` | Gerar XML RSS 2.0 com namespace `g:` (`http://base.google.com/ns/1.0`) para Google Merchant Center. |
| `RedirectRepositoryInterface` | `findBySourcePath()`, `save()`, `delete()`, `recordHit()`, `listAll()` | Persistir regras de redirecionamento `301`/`302` com Prepared Statements (SQLite + MySQL). |
| `RedirectResolverInterface` | `resolve(string $requestPath): ?array`, `validateNoLoop(string $source, string $target): bool` | Resolver redirecionamentos em tempo real impedindo loops infinitos e open redirects maliciosos. |

### 3.2. Controladores Decompostos por SRP (`src/Plugins/seo/Controllers/`)

Para evitar o surgimento de um *God Controller*, as rotas serão separadas em controladores pequenos e coesos:

1. **`SeoAdminController`** *(já existente — focado em Dashboard & Auditoria)*:
   - `GET /admin/seo` — Painel principal (4 pilares Lighthouse + Central I.A. + Cache).
   - `POST /admin/seo/audit` — Executa auditoria (com validação CSRF obrigatória).
   - `POST /admin/seo/clear-cache` — Limpa cache de assets minificados via `AssetCacheManagerInterface` (CSRF + AJAX JSON).
   - `GET /admin/seo/ai-feed` — Exporta JSON estruturado para otimização via I.A. (Antigravity).
2. **`SeoPublicFeedController`** *(novo — rotas públicas consumidas por crawlers/Google)*:
   - `GET /sitemap.xml` — Dispara hook `seo.sitemap.collect`, retorna `application/xml; charset=UTF-8` com cache HTTP curto.
   - `GET /robots.txt` — Retorna `text/plain; charset=UTF-8` dinâmico.
   - `GET /feed/google-shopping.xml` — Dispara hook `seo.merchant_feed.collect`, retorna XML Google Merchant Center.
3. **`SeoRedirectAdminController`** *(novo — gestão de redirecionamentos 301/302)*:
   - `GET /admin/seo/redirects` — Lista regras e contagem de hits.
   - `POST /admin/seo/redirects/save` — Cria/atualiza regra 301/302 com validação anti-loop e CSRF.
   - `POST /admin/seo/redirects/delete` — Remove regra com CSRF.

---

## 4. Roteiro de Implementação em 5 Etapas (TDD — Testes Sempre!)

Cada etapa só é considerada concluída após **100% dos testes PHPUnit passarem com 0 falhas e 0 warnings**, incremento SemVer em `src/Plugins/seo/plugin.json` e espelhamento nos repositórios externos (`plugins-repos/seo` e `domain-system-plugins`).

### ✅ Etapa 1 — Blindagem de Segurança, DIP & Cache de Assets (`v2.9.0`)
- [x] Criar `Contracts/PageSpeedAuditRepositoryInterface.php` e fazer `PdoPageSpeedAuditRepository` implementá-la.
- [x] Blindar `SeoAdminController::runAudit()` com validação estrita de CSRF (`hash_equals()`).
- [x] Remover URL hardcoded `'https://rachidd.com'` no `SeoAdminController`, resolvendo dinamicamente a URL base atual do site (com fallback seguro).
- [x] Corrigir `PageSpeedAuditService::runLocalProfiler()` para manter `CURLOPT_SSL_VERIFYPEER => true` em domínios públicos (relaxando apenas em `localhost`/`127.0.0.1`).
- [x] Criar `Contracts/AssetCacheManagerInterface.php` + `Services/AssetCacheManager.php` + rota `POST /admin/seo/clear-cache` com botão no painel `/admin/seo`.
- [x] **Testes:** `tests/Unit/SeoSecurityAndCacheTest.php` (CSRF 403 em token inválido, resolução dinâmica de URL, limpeza segura de cache sem Path Traversal).

### ✅ Etapa 2 — `sitemap.xml` Dinâmico & `robots.txt` Inteligente (`v2.9.1`)
- [x] Criar `Contracts/SitemapGeneratorInterface.php` + `Services/XmlSitemapGenerator.php`.
- [x] Criar `Contracts/RobotsTxtGeneratorInterface.php` + `Services/RobotsTxtGenerator.php` (bloqueando `/admin`, `/login`, `/checkout`, `/minha-conta`, `/api`, `/webhook`).
- [x] Criar `Controllers/SeoPublicFeedController.php` e registrar `GET /sitemap.xml` e `GET /robots.txt` em `Plugin.php`.
- [x] Integrar o hook `seo.sitemap.collect` nos plugins provedores (sem acoplamento reverso):
  - `domain_drop`: publica URLs de produtos ativos (`/produto/{slug}`) e páginas de categoria.
  - `academy`: publica URLs de cursos publicados.
  - `pages`: publica páginas institucionais publicadas.
- [x] **Testes:** `tests/Unit/SeoSitemapAndRobotsTest.php` (validação XML bem-formado com `DOMDocument`, escape de caracteres especiais, deduplicação de URLs, diretivas `robots.txt`).

### ✅ Etapa 3 — Rich Snippets (`JSON-LD / Schema.org`) & OpenGraph / WhatsApp Cards (`v2.9.2`)
- [x] Criar `Contracts/StructuredDataBuilderInterface.php` + `Services/SchemaOrgBuilder.php`:
  - `buildProduct()` (`@type: Product`, `Offer` em `BRL`, `InStock`, `sku`, `AggregateRating` quando houver avaliações reais).
  - `buildCourse()` (`@type: Course`).
  - `buildBreadcrumb()` (`@type: BreadcrumbList`).
  - `buildOrganization()` (`@type: Organization`).
  - Serialização com `JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT`.
- [x] Criar `Contracts/SocialCardMetaBuilderInterface.php` + `Services/SocialCardMetaBuilder.php` (`og:title`, `og:description`, `og:image`, `og:url`, `og:type`, `product:price:amount`, `product:price:currency`, `twitter:card`).
- [x] Estender `SeoManagerInterface` / `SeoManager` com `addJsonLd(array $schema): self` e `setSocialCard(array $cardData): self`, renderizando tudo automaticamente em `generateTags()` (100% retrocompatível).
- [x] Conectar a página pública de produto do `domain_drop` (`product.php` / controller) para preencher `Product` JSON-LD e Social Card usando título/subtítulo SEO editáveis.
- [x] **Testes:** `tests/Unit/SeoStructuredDataAndSocialCardTest.php` (schema válido, prevenção de quebra de tag `</script>` / XSS, tags OpenGraph/Twitter completas).

### ✅ Etapa 4 — Google Merchant Center Feed & Lighthouse 4 Pilares (`v2.9.3`)
- [x] Criar `Contracts/MerchantFeedGeneratorInterface.php` + `Services/GoogleMerchantFeedGenerator.php`.
- [x] Adicionar rota `GET /feed/google-shopping.xml` em `SeoPublicFeedController` consumindo hook `seo.merchant_feed.collect` (emitido pelo `domain_drop` apenas para produtos ativos com preço > 0 e imagem HTTPS válida).
- [x] Evoluir `PageSpeedAuditService`:
  - Consultar as **4 categorias oficiais** da API v5 (`performance`, `seo`, `accessibility`, `best-practices`) em uma única chamada (`&category=performance&category=seo&category=accessibility&category=best-practices`).
  - Persistir as 4 notas no histórico (`PdoPageSpeedAuditRepository`, com migração segura `ALTER TABLE` idempotente).
  - Atualizar `/admin/seo` e `/admin/seo/ai-feed` para exibir os 4 indicadores e permitir auditar URLs rápidas (Home, Loja, Produto).
- [x] **Testes:** `tests/Unit/SeoMerchantFeedAndLighthouseTest.php` (XML Google Merchant validado com `DOMDocument`, preço em `BRL`, parsing das 4 categorias Lighthouse).

### ✅ Etapa 5 — Redirecionamentos `301`/`302` & Anti-404 (`v2.9.4`)
- [x] Criar migração idempotente `seo_redirects` (compatível com SQLite e MySQL/MariaDB): `id`, `source_path` (UNIQUE), `target_url`, `status_code` (`301`/`302`), `hits`, `created_at`, `updated_at`.
- [x] Criar `Contracts/RedirectRepositoryInterface.php`, `Repositories/PdoRedirectRepository.php`, `Contracts/RedirectResolverInterface.php` e `Services/RedirectResolver.php` (validação anti-loop `A → B → A`, bloqueio de open-redirect para esquemas inseguros como `javascript:`).
- [x] Criar `Middlewares/RedirectMiddleware.php` (execução leve antes do dispatch via `router.before_dispatch` + middleware global para URLs cadastradas) e `Controllers/SeoRedirectAdminController.php`.
- [x] Adicionar aba/seção de Redirecionamentos 301 no painel `/admin/seo` com notificações modernas (zero `alert()`/`confirm()`).
- [x] **Testes:** `tests/Unit/SeoRedirectsTest.php` (redirect 301/302, incremento de hits, bloqueio de loop circular, rejeição de esquemas perigosos, CSRF).
- [x] **Auditoria Independente Pós-Implementação:** 4 achados críticos identificados e 100% corrigidos (`provideHook` em `osRegister`, interceptação `router.before_dispatch` anti-404 multi-segmento, propriedades `DropshipProductDto` no `domain_drop` e remoção do último domínio hardcoded).

---

## 5. Critérios Inegociáveis de Qualidade & Segurança

1. **Zero Dependências Externas:** Tudo escrito em PHP 8.2+ nativo (`declare(strict_types=1);`, extensões padrão `pdo`, `curl`, `json`, `dom`).
2. **Sem Regressão de Performance:** O middleware de SEO e redirecionamento não pode impactar os **97% Mobile / 94% Desktop** já alcançados no Google PageSpeed Insights (consultas indexadas e leves, zero chamadas HTTP externas em requisições de visitantes).
3. **Segurança por Padrão:**
   - 100% PDO Prepared Statements.
   - Validação CSRF (`hash_equals`) em todas as rotas `POST`.
   - Escape XML (`ENT_XML1`) em sitemaps/feeds e flags `JSON_HEX_*` em JSON-LD contra XSS.
   - Verificação estrita de SSL (`CURLOPT_SSL_VERIFYPEER => true`, `CURLOPT_SSL_VERIFYHOST => 2`).
4. **Protocolo de Release & Sincronização:**
   - Após cada etapa verde no PHPUnit, espelhar `src/Plugins/seo` → `d:\xampp\htdocs\plugins-repos\seo` (repositório oficial [https://github.com/hadelrachid/seo](https://github.com/hadelrachid/seo), onde a versão/tag é incrementada e publicada) e `d:\xampp\htdocs\domain-system-plugins\plugins\seo` (Hub agregador), mantendo o `marketplace.json` sincronizado com os hashes SHA-256 gerados pelo GitHub Actions.
