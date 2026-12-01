> 🇧🇷 [Ler em Português](#-domaindrop--dropshipping-com-sdk-do-aliexpress) | 🇺🇸 [Read in English](#-domaindrop--aliexpress-sdk-dropshipping-engine)

---

# 🇧🇷 DomainDrop — Dropshipping com SDK do AliExpress (v2.10.21 — Estável & Homologado)

O **DomainDrop** (`src/Plugins/domain_drop`) é o motor autônomo de comércio eletrônico e dropshipping do **Domain System**. Construído sobre arquitetura **SOLID**, ele conecta o protocolo **AliExpress Open Platform SDK** (`TOP` com assinatura `HMAC-SHA256`, OAuth 2.0 e SSL estrito) a uma vitrine ultrarrápida (97% Mobile / 94% Desktop no PageSpeed), sem depender de plataformas terceiras pesadas.

---

## 🚀 Arquitetura SOLID e Funcionalidades (`v2.10.21`)

1. **Controladores Decompostos (SRP) & Linha de Montagem (`ProductAssemblyLine`):**
   - `DropshipAdminController` atua como Façade limpa delegando para 3 sub-controladores especializados: `DropshipOAuthAdminController`, `DropshipMediaAdminController` e `DropshipOrderAdminController`.
   - `ProductMiningService` delega normalização, validação contratual e empacotamento para `ProductAssemblyLine` (`CandidateNormalizationStation`, `CatalogPackagingStation`) e extração web para `LinkProductScraperService`.
2. **SDK Oficial AliExpress Open Platform (`AliExpressApiClientInterface`):**
   - Consulta de detalhes de produtos (`aliexpress.ds.product.get`), feeds recomendados (`aliexpress.ds.recommend.feed.get`), validação de estoque ao vivo antes do checkout, cálculo de frete (`aliexpress.logistics.buyer.freight.get`), criação automatizada de ordens (`aliexpress.trade.buy.placeorder`) e rastreamento logístico (`queryTrackingInfo`).
3. **Variações Avançadas, SEO & Abas Interativas em Markdown:**
   - Suporte a **Tensão Elétrica / Voltagem (`127V`, `220V`, `Bivolt`)**, além de tamanhos (`P`, `M`, `G`, `GG`) e cores.
   - **Título e Subtítulo Editáveis** focados em SEO e Google Ads sem afetar o vínculo de SKU no checkout.
   - **Observação Pré-Compra** (ex.: limite de unidades por comprador) e **Abas Estilo AliExpress** em Markdown (*Avaliações*, *Detalhes*, *Informações Gerais*, *Loja* e *Você também vai gostar*).
4. **UX Reativa Moderna (`MessageToast` & AJAX):**
   - Classe unificada `MessageToast` com confirmação assíncrona em glassmorphism (`MessageToast.confirm()`), eliminando 100% dos `confirm()`/`alert()` nativos.
   - Salvamento instantâneo de preços e margens via AJAX (`JsonResponse`) e mineração progressiva em lotes para evitar timeouts 504.
5. **Espaço do Cliente Completo (`/minha-conta`, `/entrar`, `/cadastro`):**
   - Autenticação isolada em `domain_drop_customers` (separada da tabela `users` administrativa).
   - **🛰️ Acompanhamento de Entrega Integrado:** Linha do tempo de 5 etapas com links diretos para **Correios**, **Cainiao** e eventos do SDK.
   - **💬 Reclamações, Observações & Dúvidas:** Abertura de solicitações com upload seguro de fotos/PDF (validação de *magic bytes*) e **vinculação opcional de ordem de pedido ou produto da loja**.
6. **Gestão Administrativa de Clientes, Pedidos & Mediação Bilingue (`/admin/dropship`):**
   - **👥 Clientes & Compradores (`/admin/dropship/customers`):** Listagem estilo CRM com busca por nome/e-mail/CPF, métricas de compras/chamados e histórico de chamados recentes.
   - **📦 Pedidos, SLA & Disputas (`/admin/dropship/orders`):** Barra de progresso de SLA e **Mediação 1-Clique com Fornecedor** (`SellerMediationService`), traduzindo automaticamente chamados para **Chinês Simplificado (`zh-CN`)** para vendedores internacionais (`CN`) ou mantendo em **Português (`pt-BR`)** para fornecedores nacionais (`BR`).
7. **Isolamento de Temas Nativos (`"flex_builder": false`):**
   - Temas dedicados de e-commerce (`rachidd_store`) declaram `"flex_builder": false` no `theme.json`, isolando seu cabeçalho e rodapé nativos da edição de partes do Flex Builder.

---

<br>

# 🇺🇸 DomainDrop — AliExpress SDK Dropshipping Engine (v2.10.21 — Stable & Certified)

**DomainDrop** (`src/Plugins/domain_drop`) is the autonomous dropshipping and physical e-commerce engine for **Domain System**, built with **SOLID** architecture and integrating the **Official AliExpress Open Platform SDK** (`TOP` protocol with `HMAC-SHA256`, OAuth 2.0, and strict SSL verification) into our ~30 MB core.

---

## 🚀 SOLID Architecture & Features (`v2.10.21`)

1. **SRP Controllers & Assembly Line (`ProductAssemblyLine`):**
   - `DropshipAdminController` serves as a clean Façade delegating to `DropshipOAuthAdminController`, `DropshipMediaAdminController`, and `DropshipOrderAdminController`.
   - `ProductMiningService` delegates batch normalization and packaging to `ProductAssemblyLine` and web extraction to `LinkProductScraperService`.
2. **Official AliExpress Open Platform SDK (`AliExpressApiClientInterface`):**
   - Product lookup, recommendation feeds, live pre-checkout availability checks, freight calculation, automated order placement, and live logistics tracking.
3. **Rich Variants, SEO & Markdown Storefront Tabs:**
   - Full support for **Electrical Voltage (`127V`, `220V`, `Bivolt`)**, sizes, and colors.
   - **SEO-Editable Title & Subtitle** for Google Ads/organic search, pre-checkout buyer notices, and **AliExpress-style Markdown tabs** (*Reviews*, *Details*, *Overview*, *Store*, *You may also like*).
4. **Modern Reactive UX (`MessageToast` & AJAX):**
   - Unified `MessageToast` notification class with glassmorphism async confirmation modals (`MessageToast.confirm()`), zero native browser alerts, and AJAX pricing updates.
5. **Customer Portal & Admin CRM (`/minha-conta`, `/admin/dropship`):**
   - Isolated customer auth (`domain_drop_customers`), 5-stage Correios/Cainiao/SDK tracking, dispute uploads, and 1-click **Bilingual Supplier Mediation** (`zh-CN` / `pt-BR`).
