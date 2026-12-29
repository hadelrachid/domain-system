# Blueprint Técnico: `DomainThemeStudio` (AI Theme Builder via DomainMCP)

> **A Cartada Final do DomainSystem OS:** permitir que qualquer IA conectada via **MCP (`DomainMCP`)** — como **Gemini / Antigravity**, Claude Desktop ou Cursor — crie, edite, valide e pré-visualize temas completos e responsivos (**Mobile + Desktop**) diretamente no servidor (XAMPP ou Hostinger), conectados ao **MySQL** via contratos oficiais, com **segurança nível bancário (Zero RCE)** e **aprovação humana em 1 clique**.

---

## 1. Visão Arquitetural (Fluxo Ponta a Ponta)

```mermaid
flowchart LR
    U["Usuário (Prompt no Antigravity / Gemini)"] --> MCP["DomainMCP (POST /api/mcp)\nToken SHA-256 + Escopo themes:write"]
    MCP --> STUDIO["Plugin Ring 3: domain_theme_studio\n(Hook domain_mcp.register)"]
    STUDIO --> GUARD["ThemeCodeSecurityGuard\n(Token Guard + realpath Jail + php -l)"]
    GUARD --> FS["themes/<slug-rascunho>/\n(Sempre INATIVO / Draft)"]
    FS --> PREVIEW["Preview Isolado\n/admin/themes/preview?theme=<slug>"]
    MYSQL["MySQL (DomainDrop + DomainBlog + Commerce)"] --> HOOKS["Hooks Oficiais\ntheme.layout.data / theme.home.data"]
    HOOKS --> PREVIEW
    PREVIEW --> HUMAN["Aprovação Humana no Cockpit\n(Botão ✓ Ativar este Tema)"]
```

### Princípios Inegociáveis (SOLID + Ring 0 / Ring 3)
1. **Zero Acoplamento no Core e no `DomainMCP`:** o `domain_theme_studio` é um plugin Ring 3 independente que se pluga ao `DomainMCP` exclusivamente via hook `domain_mcp.register`.
2. **Conexão com MySQL 100% pelos Contratos Existentes:** nenhum tema gerado por IA abre PDO ou executa SQL cru. Todos os dados dinâmicos chegam prontos via `$layoutData`, `$homeData`, `StoreCustomizerRepository`, `DomainDrop`, `DomainBlog`, `DomainCommerce` e `DomainMultiLang`.
3. **Hard-Deny de Ativação e Exclusão Remota:** a IA **nunca** pode ativar um tema no ar, sobrescrever o tema ativo em produção, nem apagar temas. A publicação final é sempre um clique humano no Cockpit (`/admin/themes`).

---

## 2. Estrutura do Novo Plugin (`src/Plugins/domain_theme_studio/`)

```text
src/Plugins/domain_theme_studio/
├── plugin.json                              # Manifesto Ring 3 (depends: ["domain_mcp"])
├── Plugin.php                               # OsExtensionInterface -> domain_mcp.register
├── Contracts/
│   ├── ThemeSecurityGuardInterface.php      # Validação estática (AST/tokens + MIME + path jail)
│   └── ThemeDraftWorkspaceInterface.php     # Operações isoladas de leitura/escrita em themes/<slug>
├── DTO/
│   ├── ThemeSpecDto.php                     # Contrato oficial entregue à IA
│   └── ThemeValidationReportDto.php         # Resultado do lint + smoke render + responsividade
├── Services/
│   ├── ThemeCodeSecurityGuard.php           # Bloqueio de RCE via token_get_all() + DOMDocument SVG
│   ├── ThemeDraftWorkspaceService.php       # realpath() jail + proteção contra editar tema ativo
│   ├── ThemeArchitectureSpecProvider.php    # Gera o manual vivo de pastas, variáveis e breakpoints
│   └── ThemeSmokeValidatorService.php       # Valida theme.json, php -l, renderização sem 500 e CSS mobile
└── Mcp/
    ├── ThemeGetArchitectureSpecTool.php     # theme_get_architecture_spec (themes:read)
    ├── ThemeListInstalledTool.php           # theme_list_installed        (themes:read)
    ├── ThemeCreateDraftTool.php             # theme_create_draft          (themes:write)
    ├── ThemeWriteFileTool.php               # theme_write_file            (themes:write)
    └── ThemeValidateAndPreviewTool.php      # theme_validate_and_preview  (themes:read)
```

---

## 3. Contrato de Segurança (`ThemeCodeSecurityGuard`)

Para operar com segurança real na Hostinger sem abrir brecha de RCE:

| Camada | Regra Obrigatória | O que bloqueia |
| :--- | :--- | :--- |
| **1. Escopo MCP** | Token precisa conter `themes:write` (separado de `catalog:*` e `blog:*`) | Tokens editoriais nunca podem tocar em temas |
| **2. Proteção do Tema Ativo** | Consulta `core.theme.resolver` / `EnvSiteState` antes de qualquer escrita | Impede que a IA edite ou quebre o site que está no ar |
| **3. `realpath()` Jail** | Toda escrita confinada a `DOMAIN_SYSTEM_ROOT/themes/<slug>/` | Bloqueia `../`, symlinks, `.env`, `config/`, `src/`, `public/` |
| **4. Allowlist de Extensões** | Apenas `.php`, `.css`, `.js`, `.json`, `.svg`, `.png`, `.jpg`, `.webp` (limite 512 KB/arquivo, máx. 40 arquivos/tema) | Bloqueia `.htaccess`, `.phtml`, `.phar`, `.sh`, `.exe`, ZIP bombs |
| **5. PHP Token Guard (`token_get_all`)** | Analisa todos os tokens PHP antes de gravar no disco | Bloqueia **100%**: `exec`, `shell_exec`, `system`, `passthru`, `proc_open`, `popen`, `pcntl_*`, `eval`, `assert`, `create_function`, `unserialize`, `file_put_contents`, `fwrite`, `unlink`, `rmdir`, `rename`, `copy`, `chmod`, `curl_exec`, `fsockopen`, `PDO`, `mysqli`, `new \Reflection*`, backticks `` `...` `` e acesso direto a `$_GET`/`$_POST`/`$_REQUEST`/`$_FILES`/`$_ENV`/`$_SERVER` |
| **6. SVG & JSON Sanitizer** | SVG validado via `DOMDocument` (`LIBXML_NONET`, sem `<script>` ou `on*`); `theme.json` validado por schema | Bloqueia Stored XSS em ícones/logos e manifestos corrompidos |
| **7. Auditoria JSONL** | Registra `timestamp`, `token_hash_prefix`, `theme_slug`, `file`, `sha256` em `storage/mcp_theme_audit.jsonl` | Rastreabilidade completa de cada alteração feita por IA |

---

## 4. Contrato das 5 Ferramentas MCP (Schemas JSON-RPC 2.0)

### 4.1 `theme_get_architecture_spec` (`themes:read`)
Retorna à IA o "mapa completo" para nunca errar a estrutura:
- Árvore obrigatória de pastas (`theme.json`, `assets/css/`, `assets/js/`, `layouts/main.php`, `partials/header.php`, `partials/footer.php`, `templates/home.php`, `sobre.php`, `privacidade.php`, `termos.php`, `contato.php`).
- **Variáveis de banco (MySQL) disponíveis nos templates:**
  - `$layoutData['brand']` (nome, logo, favicon, paleta Light/Dark, redes sociais, WhatsApp, endereço)
  - `$layoutData['visible_departments']`, `$layoutData['i18n']`, `$layoutData['origin_url']`
  - `$homeData['products']`, `$homeData['flash_deals']`, `$homeData['blog_posts']`, `$homeData['categories']`
  - `$seo->renderMetaTags()`, `$seo->renderCssTags()`, `$seo->renderJsTags()`
- **Regras de Responsividade Obrigatória:** Mobile-first (`360px`–`480px`), Tablet (`768px`), Desktop (`1024px`–`1280px`), menu hamburger drawer no mobile, `img { max-width: 100%; height: auto; }`, zero overflow horizontal (`overflow-x: clip`), `prefers-reduced-motion`.

### 4.2 `theme_list_installed` (`themes:read`)
- **Input:** `{}`
- **Output:** lista de temas em `/themes/*` e `src/Plugins/flextheme/themes/*`, indicando `slug`, `version`, `is_active`, `is_editable_draft`, `preview_url` e lista de arquivos.

### 4.3 `theme_create_draft` (`themes:write`)
- **Input:**
  ```json
  {
    "slug": "boutique-minimal-2027",
    "title": "Boutique Minimal 2027",
    "description": "Tema minimalista responsivo em bege e dourado integrado ao DomainDrop e DomainBlog.",
    "author": "AI Theme Studio",
    "supports_store_customizer": true
  }
  ```
- **Ação:** cria `themes/boutique-minimal-2027/` com `theme.json` válido (incluindo `"settings_url": "/admin/store-customizer"` e `"settings_plugin": "store_customizer"` se solicitado) e subpastas padrão. **Falha** se o `slug` já existir como tema ativo.

### 4.4 `theme_write_file` (`themes:write`)
- **Input:**
  ```json
  {
    "slug": "boutique-minimal-2027",
    "path": "assets/css/theme.css",
    "content": "/* CSS Mobile-First ... */"
  }
  ```
- **Ação:** passa pelo `ThemeCodeSecurityGuard` (path jail + extensão + Token Guard PHP + validação JSON/SVG) → grava de forma atômica (`.tmp` + `rename`) → retorna `{ "ok": true, "bytes": 4210, "sha256": "..." }`.

### 4.5 `theme_validate_and_preview` (`themes:read`)
- **Input:** `{ "slug": "boutique-minimal-2027" }`
- **Ação:**
  1. Verifica existência dos arquivos obrigatórios (`theme.json`, `layouts/main.php`, `templates/home.php`, `partials/header.php`, `partials/footer.php`).
  2. Checa sintaxe de todos os `.php` do tema e existência de `@media` responsivas no CSS.
  3. Executa renderização isolada (`ob_start()` com mock de `$homeData`/`$layoutData`/`SeoManager`) garantindo **zero Fatal Error / Warning**.
  4. Retorna:
     ```json
     {
       "valid": true,
       "checks": { "structure": "pass", "security_guard": "pass", "php_syntax": "pass", "responsive_css": "pass", "smoke_render": "pass" },
       "preview_url": "https://rachidd.com/admin/themes/preview?theme=boutique-minimal-2027",
       "next_step": "Abra a URL de preview no navegador (Desktop e Mobile). Se aprovar, clique em 'Ativar este Tema' no Cockpit (/admin/themes)."
     }
     ```

---

## 5. Plano de Implementação em 4 Fases (Limpo e Auditável)

- **Fase 1 — Segurança & Workspace (Core do Plugin):**
  - Implementar `ThemeCodeSecurityGuard` (`token_get_all` + `realpath` jail + SVG `DOMDocument`) e `ThemeDraftWorkspaceService`.
  - **Testes obrigatórios:** 20+ casos de ataque (tentativa de `exec()`, `eval()`, `PDO`, `../.env`, edição do tema ativo, XSS em SVG, extensão `.phar`).
- **Fase 2 — As 5 Tools MCP + Plugue `domain_mcp.register`:**
  - Registrar as 5 tools no `DomainMCP` com escopos `themes:read` e `themes:write` + botão opcional no painel do `DomainMCP` para gerar token com permissão de temas.
- **Fase 3 — Smoke Validator & Preview Automático:**
  - Implementar `ThemeSmokeValidatorService` validando estrutura, sintaxe PHP, `@media` mobile e renderização real sem erros 500 + geração opcional de `assets/banner.png`.
- **Fase 4 — Teste Real Ponta a Ponta no Antigravity (Demo para YouTube / CodeLegion):**
  - Conectar o Antigravity ao servidor via MCP, pedir um tema completo por prompt, abrir o preview no celular e no desktop ao vivo e ativar com 1 clique no `/admin/themes`!
