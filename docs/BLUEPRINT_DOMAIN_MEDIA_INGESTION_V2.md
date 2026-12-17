# Blueprint — DomainMedia v2.0 (Ingestão Antecipada, Variantes WebP e Entrega Estática LiteSpeed)

> **Plugins envolvidos:** `domain_media` (Ring 3) + integração desacoplada via hooks com `domain_drop` e `seo`  
> **Status:** Planejado e aprovado para implementação (próxima etapa)

---

## 1. Objetivo

Eliminar 100% da dependência de downloads remotos ou processamento PHP durante a navegação do cliente (especialmente em galerias mobile), alcançando **~2 ms por imagem (LiteSpeed estático)** e **100/100 no PageSpeed** sem perder o isolamento total do `DomainMedia`.

---

## 2. Separação de Camadas (Armazenamento Permanente vs Cache Temporário)

| Camada | Diretório | Política |
| :--- | :--- | :--- |
| **Armazenamento Permanente de Catálogo** | `public/assets/media/products/{hash}_{variant}.webp` | Nunca apagado pelo `purgeAll()` do cache temporário; entregue direto pelo LiteSpeed (`Expires: 1 year`, zero PHP após ingestão). |
| **Cache Temporário On-Demand** | `public/assets/cache/media/` | Usado apenas para fallback/mídias avulsas sob demanda, com GC automático por limite de disco (MB). |

- Todos os caminhos gravados no banco são **relativos** (ex.: `/assets/media/products/a83f..._thumb.webp`), permitindo troca futura de domínio ou CDN sem migrar registros.
- **Deduplicação por `source_hash` (SHA-256 24 chars):** se 10 produtos compartilharem a mesma imagem, existe apenas 1 conjunto de arquivos físicos no disco.

---

## 3. Variantes de Imagem (GD WebP Nativo)

| Variante | Dimensão Máx. | Peso Médio | Onde é usada |
| :--- | :---: | :---: | :--- |
| `thumb` | `160 × 160` | ~4–8 KB | Miniaturas 72×72 da galeria do produto (mobile/desktop) e swatches de variantes |
| `gallery` | `800 × 800` | ~35–60 KB | Cards da Home, `/loja` e imagem principal da página do produto |
| `original` | Original | Variável | Zoom de alta resolução e Feed do Google Merchant Center |

- Preserva proporção original (sem distorção) e mantém `.gif` animado intacto quando detectado.
- Se `GD`/`imagewebp` não estiver disponível no ambiente, faz fallback seguro para o arquivo original sem quebrar a ingestão.
- Zero transformação arbitrária por parâmetros de URL (somente variantes fechadas `thumb | gallery | original`).

---

## 4. Contratos SOLID & Zero Acoplamento (DIP)

### Novos Contratos (`src/Plugins/domain_media/Contracts/`)
- `MediaAssetRepositoryInterface`: persistência na tabela `domain_media_assets` (`id`, `source_hash`, `source_url`, `product_id`, `original_path`, `gallery_path`, `thumb_path`, `mime`, `status` [`pending|processing|ready|failed|source_expired`], `attempts`, `last_error`, `processed_at`, `created_at`).
- `MediaVariantGeneratorInterface`: gera `thumb` (160×160) e `gallery` (800×800) em WebP com fallback gracioso.
- `MediaIngestionServiceInterface`:
  - `enqueue(string $sourceUrl, string $productId = ''): string` (idempotente por `source_hash`)
  - `processBatch(int $limit = 10): array` (lock por hash, retry com backoff, recuperação de jobs travados em `processing`)

### Hooks Desacoplados (Zero importação direta entre plugins)
- `media.ingest.enqueue` — disparado pelo `domain_drop` ao minerar/salvar produto (nunca bloqueia a mineração!).
- `media.resolve_url` (já existente) — aceita `$meta['variant']` (`'thumb' | 'gallery' | 'original'`):
  - Se o asset estiver `ready` e o arquivo físico existir em `public/assets/media/products/...`, retorna a URL estática direta (`https://rachidd.com/assets/media/products/{hash}_{variant}.webp` → **2 ms via LiteSpeed, zero PHP**).
  - Se o `DomainMedia` estiver pausado/desativado ou o asset ainda estiver `pending`, faz fallback instantâneo para a URL original HTTPS (zero imagem quebrada).

---

## 5. Worker Hostinger + Frontend Mobile (`product.php`)

- **Worker leve:** drena lotes em segundo plano via cron + botão **"⚡ Ingerir Imagens do Catálogo"** em `/admin/media` (para processar os produtos já existentes no catálogo em poucos cliques).
- **Concorrência:** lock exclusivo **por hash** (nunca lock global travando imagens diferentes), revalidando o disco após adquirir o lock (zero download duplicado).
- **Galeria Mobile (`domain_drop/views/front/product.php`):**
  - Foto principal com `fetchpriority="high"` usando variante `gallery`.
  - Miniaturas 72×72 usando variante `thumb` (~5 KB), `loading="lazy"` fora da área inicial e `decoding="async"`.
  - `selectProductImage()` faz pré-carregamento (`new Image()`) antes de substituir a foto principal para transição instantânea e sem piscar.

---

## 6. Critérios de Aceite (Testes Unitários `core-isolated`)

1. Ingestão bem-sucedida gerando `thumb`, `gallery` e `original` com deduplicação por `source_hash`.
2. Concorrência: 2 requisições simultâneas para o mesmo hash fazem apenas 1 download remoto.
3. Segurança: SSRF IPv4/IPv6 + `CURLOPT_RESOLVE` DNS pinning + rejeição de imagem inválida / > 5 MB.
4. `purgeAll()` do cache temporário **nunca** apaga arquivos permanentes em `public/assets/media/products/`.
5. Fallback gracioso quando `GD` indisponível, quando imagem falha ou quando `DomainMedia` é pausado/desativado.
6. Integração `DomainDrop → DomainMedia → galeria` entregando `thumb` nas miniaturas e `gallery` na foto principal.
