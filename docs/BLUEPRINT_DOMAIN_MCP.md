# Blueprint Arquitetural — `domain_mcp` (Servidor MCP Oficial do DomainSystem)

**Projeto:** DomainSystem (3 Pilares — Core OS + Ecossistema de Plugins)  
**Plugin Proposto:** `src/Plugins/domain_mcp` (Ring 3 — Opcional e Desacoplado)  
**Protocolo:** Model Context Protocol (MCP) — JSON-RPC 2.0 sobre HTTP (`POST /api/mcp`)  
**Compatibilidade:** PHP 8.2+ em hospedagem compartilhada (Hostinger) — **sem daemon externo**  
**Versão do Documento:** `1.0.0`

---

## 1. Visão Geral

O **`domain_mcp`** transforma qualquer instalação do **DomainSystem** em um servidor **MCP (Model Context Protocol)** nativo. Com ele, agentes de IA externos (como **Antigravity, Claude Desktop, Cursor, ChatGPT/Agentes MCP**) conectam-se diretamente ao seu site (`https://rachidd.com/mcp`) de forma autenticada, controlada por escopos e auditada — podendo ler schemas/produtos reais e criar **rascunhos validados** no Blog ou **previews** no Builder Flex sem precisar copiar e colar JSON manualmente.

### Princípio de Adaptação Fina (Zero Duplicação)
- O `domain_mcp` **não contém lógica de negócio** de Blog, Dropshipping, E-commerce ou Temas.
- Ele atua apenas como uma **camada de protocolo JSON-RPC 2.0** (Adapter Pattern) que delega para os contratos SOLID já existentes nos plugins instalados.
- Cada plugin do ecossistema registra suas próprias Tools, Resources e Prompts via hook `domain_mcp.register` (**Open/Closed Principle**): se `domain_drop` ou `domain_blog` não estiverem instalados, o `domain_mcp` simplesmente não expõe as tools daquele plugin — **zero acoplamento rígido**.

```mermaid
flowchart LR
    AGENT["Agente MCP Externo<br/>(Antigravity / Claude / Cursor)"] -->|"POST /mcp (JSON-RPC 2.0)<br/>Authorization: Bearer dsmcp_..."| GUARD["McpAuthMiddleware<br/>(SHA-256 Token + Escopos + Rate Limit)"]
    GUARD --> DISP["McpJsonRpcDispatcher<br/>(initialize, tools/list, tools/call,<br/>resources/list, resources/read, prompts/list)"]
    DISP --> REG["McpRegistry<br/>(hook: domain_mcp.register)"]
    REG --> BLOG["domain_blog<br/>(BlogBlueprintImporterInterface,<br/>BlogPostRepositoryInterface)"]
    REG --> DROP["domain_drop<br/>(DropshipCatalogRepositoryInterface,<br/>ProductContextProviderInterface)"]
    REG --> FLEX["flextheme (Fase 2)<br/>(SiteBlueprintValidator,<br/>SiteBlueprintSnapshot)"]
    DISP --> AUDIT["McpAuditLogger<br/>(storage/logs/mcp_audit.jsonl)"]
```

---

## 2. Arquitetura SOLID do `domain_mcp`

```
src/Plugins/domain_mcp/
├── plugin.json
├── Plugin.php                                  (Registra /mcp, admin /admin/mcp e hook domain_mcp.register)
├── Contracts/
│   ├── McpToolInterface.php                    (getName, getDescription, getInputSchema, getRequiredScope, execute)
│   ├── McpResourceInterface.php                (getUri, getName, getMimeType, getRequiredScope, read)
│   ├── McpPromptInterface.php                  (getName, getDescription, getArguments, render)
│   ├── McpRegistryInterface.php                (registerTool, registerResource, registerPrompt, list/find)
│   ├── McpTokenStoreInterface.php              (createToken, verifyToken, revokeToken, listTokens)
│   └── McpAuditLoggerInterface.php             (record: timestamp, token_id, method, tool, status, latency_ms)
├── Services/
│   ├── McpRegistry.php                         (Rejeita duplicidade explícita por nome/URI)
│   ├── McpJsonRpcDispatcher.php                (Spec JSON-RPC 2.0 + MCP handshake initialize/ping)
│   ├── McpTokenStore.php                       (Persistência atômica com hash SHA-256 e chmod 0600)
│   ├── McpRateLimiter.php                      (Janela deslizante em disco por token_id — sem MySQL)
│   └── McpAuditLogger.php                      (JSONL append-only sem vazar tokens ou segredos)
├── Controllers/
│   ├── McpEndpointController.php               (POST /mcp — JSON-RPC 2.0 puro, sem sessão/CSRF web)
│   └── McpAdminController.php                  (GET/POST /admin/mcp — gerar/revogar tokens e ver logs)
└── views/admin/
    └── index.php                               (Gerenciador de Tokens por Escopo + Snippet pronto para conectar)
```

### Garantias SOLID
- **SRP:** Autenticação/tokens (`McpTokenStore`), protocolo JSON-RPC (`McpJsonRpcDispatcher`), registro (`McpRegistry`), auditoria (`McpAuditLogger`) e rate limit (`McpRateLimiter`) são classes independentes.
- **OCP:** Qualquer plugin novo (`academy`, `seo`, `multilang`, `cjdropshipping`) adiciona novas Tools/Resources escutando `domain_mcp.register` — sem tocar em uma única linha do `domain_mcp`.
- **ISP/DIP:** Contratos pequenos e específicos; nenhum `method_exists()` e nenhuma dependência concreta de plugins Ring 3.

---

## 3. Protocolo MCP sobre HTTP (Compatível com Hostinger PHP)

Como hospedagens PHP compartilhadas operam em modelo request/response (sem processo persistente), o `domain_mcp` adota o transporte **MCP Streamable HTTP (JSON-RPC 2.0 via `POST /mcp`)**:

### Métodos JSON-RPC Suportados
| Método MCP | Descrição |
|---|---|
| `initialize` | Handshake: retorna `protocolVersion`, `capabilities` (`tools`, `resources`, `prompts`) e `serverInfo` (`DomainSystem MCP`). |
| `ping` | Health-check leve (`{}`). |
| `resources/list` | Lista os Resources permitidos para os escopos do token autenticado. |
| `resources/read` | Lê um Resource específico por `uri`. |
| `tools/list` | Lista as Tools permitidas para os escopos do token autenticado com seus JSON Schemas. |
| `tools/call` | Valida escopo + argumentos e executa a Tool, registrando auditoria. |
| `prompts/list` | Lista os Prompts prontos do ecossistema. |
| `prompts/get` | Renderiza um Prompt com os argumentos fornecidos. |

---

## 4. Catálogo Inicial de Primitivas MCP (MVP v1.0)

### 4.1. Resources (Somente Leitura)
| URI | Escopo | Plugin | Conteúdo Retornado |
|---|---|---|---|
| `domainsystem://ecosystem/plugs` | `ecosystem:read` | `domain_mcp` | Lista de plugins ativos e capacidades MCP conectadas |
| `domainsystem://blog/block-schema` | `blog:read` | `domain_blog` | Schema formal `domain_blog.blueprint.v1` (todos os 11 blocos) |
| `domainsystem://blog/categories` | `blog:read` | `domain_blog` | Categorias cadastradas no blog |
| `domainsystem://catalog/product/{slug}` | `catalog:read` | `domain_drop` | Metadados reais do produto (preço, preço De, fotos, variações, prazo) |

### 4.2. Tools (Ações Controladas)
| Tool | Escopo Obrigatório | Plugin | Comportamento & Trava de Segurança |
|---|---|---|---|
| `blog_list_posts` | `blog:read` | `domain_blog` | Lista artigos (título, slug, status, categoria) com paginação. |
| `blog_create_draft` | `blog:draft` | `domain_blog` | Valida o Blueprint via `BlogBlueprintImporterInterface` (blindando preço/URL real) e **salva obrigatoriamente como `status = 'draft'`** (nunca publica direto!). |
| `blog_toggle_pause` | `blog:manage` | `domain_blog` | Pausa ou reativa um post específico (útil quando um produto sai de estoque). |
| `catalog_list_products` | `catalog:read` | `domain_drop` | Lista produtos publicados/rascunho do catálogo (sem dados sensíveis de custo/margem interna). |
| `catalog_get_product` | `catalog:read` | `domain_drop` | Retorna ficha pública completa do produto pelo `slug` ou `id`. |
| `site_preview_blueprint` *(Fase 2)* | `site:preview` | `flextheme` | Valida `site_blueprint.v1`, cria snapshot automático e abre URL de preview em rascunho. |

### 4.3. Prompts (Receitas Reutilizáveis)
- `write_product_review_bofu(product_slug, focus_keywords)`: lê `domainsystem://catalog/product/{slug}` + `domainsystem://blog/block-schema` e orienta o agente a chamar `blog_create_draft` com um artigo completo de fundo de funil.
- `audit_paused_or_broken_offers()`: lista artigos publicados e confere se os produtos referenciados continuam ativos no catálogo.

---

## 5. Modelo de Segurança Zero-Trust (Obrigatório para Produção)

1. **Tokens com Hash SHA-256:**
   - Ao criar um token em `/admin/mcp`, o sistema gera `dsmcp_<32 bytes hex>` e exibe o valor **uma única vez** na tela.
   - Em disco (`config/plugins/domain_mcp_tokens.json`, permissão `0600` + gravação atômica), guarda-se apenas `id`, `label`, `token_hash` (SHA-256), `scopes[]`, `created_at`, `expires_at` e `revoked`.
   - Verificação constante via `hash_equals()`.
2. **Princípio do Menor Privilégio (Escopos):**
   - Cada token só enxerga no `tools/list` e `resources/list` aquilo que seus escopos autorizam.
   - Escopos disponíveis: `ecosystem:read`, `catalog:read`, `blog:read`, `blog:draft`, `blog:manage`, `site:preview`.
3. **Operações Explicitamente Proibidas via MCP (Hard Deny):**
   - ❌ Acionar **Auto Pay** ou criar pedidos financeiros no AliExpress/CJDropshipping;
   - ❌ Processar estornos/reembolsos no `commerce`;
   - ❌ Criar/editar usuários administradores ou ler senhas/API Keys (`config/plugins/*.json`);
   - ❌ Instalar, ativar ou desativar plugins;
   - ❌ Publicar site/artigo diretamente em produção sem revisão humana (no MVP, toda criação via MCP nasce como **`draft`** ou **`preview`**).
4. **Rate Limit & Proteção contra Abuso:**
   - Limite padrão de **60 requisições/minuto por token** (armazenado em `storage/cache/`, zero carga no MySQL);
   - Payload máximo aceito em `POST /mcp`: **512 KB** (`413 Payload Too Large` acima disso);
   - Bypass controlado de CSRF web apenas na rota `/mcp` (autenticada exclusivamente por `Authorization: Bearer dsmcp_...`, rejeitando cookies de sessão web para evitar CSRF cross-origin).
5. **Auditoria Completa:**
   - Toda chamada grava 1 linha em `storage/logs/mcp_audit.jsonl`: `timestamp`, `token_id`, `ip`, `method`, `tool_or_uri`, `status` (`ok`/`denied`/`error`), `latency_ms`.

---

## 6. Roadmap Incremental

- [x] **Fase 1 — Núcleo `domain_mcp v1.0.0` (Protocolo + Segurança + Painel Admin):**
  - [x] Contratos (`McpToolInterface`, `McpResourceInterface`, `McpPromptInterface`, `McpRegistryInterface`, `McpTokenStoreInterface`);
  - [x] `McpJsonRpcDispatcher` (`initialize`, `ping`, `tools/list`, `tools/call`, `resources/list`, `resources/read`, `prompts/list`, `prompts/get`);
  - [x] `McpTokenStore` (SHA-256, escopos, expiração, revogação, proteção contra JSON corrompido) + `McpRateLimiter` + `McpAuditLogger`;
  - [x] Painel `/admin/mcp` para criar/revogar tokens, visualizar log de auditoria e copiar o JSON de configuração pronto para Antigravity / Claude Desktop / Cursor.
- [x] **Fase 2 — Plugues Oficiais no Ecossistema (`domain_blog` + `domain_drop`):**
  - [x] `domain_blog` registra via `domain_mcp.register`: `blog_list_posts`, `blog_create_draft`, `blog_toggle_pause` e resources `block-schema` / `categories`;
  - [x] `domain_drop` registra via `domain_mcp.register`: `catalog_list_products`, `catalog_get_product` e resource `product/{slug}`.
- [ ] **Fase 3 — Integração com `flextheme` / Builder Flex:**
  - [ ] `flextheme` registra `site_preview_blueprint` + resource `site/blueprint-schema` com snapshot e rollback automático.
- [ ] **Fase 4 — Atendimento Inteligente (`domain_support`: E-mail SMTP + WhatsApp Cloud API + Pedidos/RMA):**
  - [ ] Plugin Ring 3 opcional (`domain_support`) integrado ao `core.mailer`, `commerce`, `domain_drop` (rastreio/disputas RMA) e **WhatsApp Cloud API oficial (Meta)** com webhook de entrada;
  - [ ] Plugues via `domain_mcp.register` com escopos dedicados (`support:read`, `support:draft_reply`): diagnóstico automático de pedido + rastreio ao vivo + geração de **rascunhos de resposta** (E-mail/WhatsApp) para aprovação humana (Human-in-the-Loop);
  - [ ] Resposta automática opcional apenas para consultas objetivas de rastreio (`/rastrear?codigo=...`), mantendo **Hard-Deny** para estornos, reembolsos e decisões financeiras (sempre escaladas para aprovação humana).

---

## 7. Matriz Mínima de Testes Obrigatórios (antes da v1.0.0)

| Cenário de Teste | Resultado Esperado |
|---|---|
| Requisição sem `Authorization: Bearer` | HTTP `401` + erro JSON-RPC `-32001` |
| Token revogado ou expirado | HTTP `401` |
| Token com escopo `blog:read` tentando chamar `blog_create_draft` | HTTP `403` + log `denied` na auditoria |
| `tools/list` com escopo `catalog:read` | Lista **apenas** tools de `catalog:read` (oculta tools de escrita) |
| `blog_create_draft` com bloco XSS + preço inventado | Descarta bloco XSS, blinda preço real e salva estritamente como `draft` |
| Registro duplicado de Tool/Resource | Lança `LogicException` explícita |
| Excesso de requisições (> 60/min) | HTTP `429` + `Retry-After` |
| `core-isolated` CI (sem `domain_blog`/`domain_drop`) | `domain_mcp` inicializa normalmente expondo apenas `ecosystem/plugs` |
