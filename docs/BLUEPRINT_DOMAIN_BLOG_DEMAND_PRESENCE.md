# Blueprint — Inteligência de Demanda & Livro de Presença no DomainBlog

> **Plugin alvo:** `domain_blog` (Ring 3 — Blog & Landing Pages)  
> **Inspiração arquitetural:** `Inteligência de Demanda & Livro de Presença` do `domain_drop`  
> **Status:** Planejado (pronto para implementação)

---

## 1. Objetivo

Permitir que o lojista/editor enxergue com clareza no painel do **DomainBlog**:
1. **Quem entrou nos artigos e landing pages**, separando **Visitantes Humanos Reais** de **Robôs de Busca (Googlebot, Bingbot, etc.)**.
2. **Quais botões e blocos geraram interação real** dentro de cada artigo:
   - Clique no botão de compra do bloco **`product_offer`** (*Ver Tamanhos e Comprar Agora →*)
   - Clique no botão final do bloco **`cta_banner`** (*Garantir Oferta na Loja →*)
   - Interação com **`video`** (play) e **`image_carousel`** (navegação)
   - Leitura engajada (**`read_complete`** — scroll ≥ 70% + tempo mínimo em tela)
3. **Taxa de Clique Editorial (`CTR %`)** por artigo e categoria, mostrando quais artigos realmente empurram tráfego qualificado para a loja (`/produto/...`) e geram vendas no `DomainCommerce`/`DomainDrop`.

---

## 2. Arquitetura SOLID & Zero Acoplamento (Ring 3)

### Contratos (`src/Plugins/domain_blog/Contracts/`)
- `BlogPresenceTrackerInterface`: registra visualizações server-side (`article_view`) e eventos de interação client-side (`offer_click`, `cta_click`, `video_play`, `read_complete`).
- `BlogPresenceRepositoryInterface`: persistência agregada e consulta filtrada para o Livro de Presença e KPIs.

### DTO Imutável (`src/Plugins/domain_blog/DTO/`)
- `BlogPresenceEvent`:
  - `postId`, `postSlug`, `postTitle`, `category`
  - `eventType`: `article_view` | `offer_click` | `cta_click` | `video_play` | `read_complete`
  - `visitorKind`: `human` | `bot_seo` | `bot_other`
  - `userType`: `cliente_logado` | `admin` | `externo`
  - `sessionHash` (hash anônimo/LGPD-safe), `referrerHost`, `utmSource`, `utmCampaign`, `targetUrl`

### Serviços (`src/Plugins/domain_blog/Services/`)
- `BlogBotClassifier`: classifica `User-Agent` (Googlebot, Google-InspectionTool, Bingbot, etc. vs humanos reais) para nunca inflar métricas humanas com crawlers.
- `BlogPresenceTrackerService`:
  - Registra `article_view` no servidor em `BlogFrontController::show()` (zero dependência de JS para contabilizar visitas e crawls do Googlebot).
  - Recebe interações de botões via endpoint leve `POST /blog/track` (`navigator.sendBeacon`, sem atrasar o clique do usuário), com rate limit por IP/sessão e validação estrita de `event_type`.
  - Retenção automática (GC leve de eventos brutos > 90 dias) para manter o banco enxuto na Hostinger.

### Banco de Dados (Migration autônoma)
- Tabela `blog_presence_events` (índices em `(post_id, created_at)`, `(visitor_kind, event_type)` e `created_at`).

---

## 3. Painel Administrativo Dark Cockpit (`/admin/blog/presence`)

1. **Cards KPI (7 dias / 30 dias / Tudo):**
   - Leitores Humanos Únicos
   - Cliques em Ofertas (`product_offer`)
   - Cliques em Banners CTA (`cta_banner`)
   - CTR Editorial (`Cliques / Leituras Humanas %`)
   - Visitas de Robôs SEO (`Googlebot` / indexação)
2. **Ranking de Artigos por Conversão de Cliques:**
   - Tabela ordenada por cliques em botões / CTR, destacando artigos com muita leitura mas baixo CTR (oportunidade de melhorar copy/CTA).
3. **Livro de Presença (Log em Tempo Real):**
   - Filtros rápidos: **Todos** | **Somente Humanos** | **Cliques em Botões** | **Robôs SEO (Googlebot)**.
   - Mostra data/hora, artigo, ação (`Leu artigo`, `Clicou em Oferta`, `Clicou em CTA`), origem (`Google`, `Direto`, `Instagram`, etc.) e tipo de visitante.

---

## 4. Integração com o Ecossistema (MCP + Commerce)

- **Plugue MCP Read-Only (`blog:read`):** nova tool `blog_get_engagement_metrics` no `domain_blog` para que agentes de IA (Antigravity / Claude) consultem quais artigos têm mais leitores e cliques (zero PII), recomendando novos temas BOFU com base em demanda real.
- **Privacidade / LGPD:** sem armazenamento de IP bruto em texto puro (apenas hash truncado/anonimizado de sessão) e sem exposição de PII via MCP.

---

## 5. Critérios de Aceite (Testes)

- Testes unitários `core-isolated` cobrindo:
  1. Classificação `human` vs `bot_seo` (`Googlebot`).
  2. Registro server-side de `article_view` e client-side de `offer_click` / `cta_click` via `/blog/track`.
  3. Bloqueio de `event_type` inválido e rate-limit no endpoint `/blog/track`.
  4. Cálculo correto de CTR editorial excluindo robôs SEO.
  5. Tool MCP `blog_get_engagement_metrics` retornando métricas agregadas sem PII.
