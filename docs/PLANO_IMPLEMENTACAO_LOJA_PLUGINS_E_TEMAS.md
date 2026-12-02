# Plano de Implementação: Plugin `marketplace` (Loja de Plugins e Loja de Temas no CockPit)

**Projeto:** Domain-System OS (CockPit)  
**Plugin Alvo:** `src/Plugins/marketplace` (Plugin Oficial embarcado & atualizável independentemente)  
**Repositório Oficial:** [https://github.com/hadelrachid/marketplace](https://github.com/hadelrachid/marketplace) (Espelho local: `d:\xampp\htdocs\plugins-repos\marketplace`)  
**Hub Agregador:** [https://github.com/hadelrachid/domain-system-plugins](https://github.com/hadelrachid/domain-system-plugins) (`plugins/marketplace` + `README.md`)  
**Escopo:** Fase 1 (Catálogo Oficial dos 5 Repositórios) + Fundação Arquitetural para Fase 2 (Ecossistema Comunitário Aberto via GitHub)  
**Princípios:** SOLID (SRP, OCP, LSP, ISP, DIP), Zero Regressão, Segurança Zero-Trust (SHA-256 + ZipSlip + Circuit Breaker)  
**Data:** 2026-12-01  

---

## 1. Visão Geral & Diagnóstico Atual

O **Domain-System** já possui uma base sólida para atualizações remotas:
- `src/Core/Plugin/Services/PluginUpdateChecker.php` — consome `domain-system-plugins/marketplace.json`, valida `SHA-256`, faz backup e extração segura via `ExtractorFactory`.
- `src/Core/Theme/ThemeUpdateChecker.php` — consome `domain-system-themes/marketplace.json`, resolve URLs de releases de repositórios dedicados (ex.: `hadelrachid/rachidd_store`), valida `SHA-256` e atualiza temas com 1 clique.
- `src/SystemApps/SystemAdmin/Controllers/AdminController.php` — já expõe `/admin/plugins` (`plugins`) e `/admin/themes` (`themes_panel`) com upload manual de `.zip` e atualização remota.

### O que falta hoje para virar uma Loja (Marketplace) completa:
1. **Descoberta de pacotes não instalados:** os checkers atuais iteram apenas sobre pastas já instaladas localmente (`src/Plugins/*` e `themes/*`). Itens disponíveis no GitHub ainda não instalados ficam invisíveis.
2. **Instalação 1-clique a partir do catálogo:** falta o fluxo `installFromMarketplace(slug)` (download → verificação `SHA-256` → checagem de dependências → extração atômica → opção de ativar).
3. **Metadados ricos de vitrine:** categorias, ícone/thumbnail, selo de verificação (`Oficial` / `Comunidade`), link direto ao repositório GitHub, dependências declaradas (ex.: `domain_drop` → `commerce`) e notas de versão.
4. **Interface de Loja no CockPit:** abas/páginas dedicadas de **Loja de Plugins** (`/admin/plugins/store`) e **Loja de Temas** (`/admin/themes/store`) com busca, filtros, estado em tempo real (`Disponível`, `Instalado`, `Atualizar vX.Y.Z`) e instalação sem sair do painel.

---

## 2. Fontes Oficiais da Fase 1 (Catálogo Inicial)

Na **Fase 1**, a loja consumirá exclusivamente os **5 repositórios oficiais** já ativos no GitHub, mantendo descentralização e compatibilidade total com os 3 Pilares:

| # | Item / Escopo | Repositório Oficial | Papel na Loja |
| :-: | :--- | :--- | :--- |
| 1 | **Hub Oficial de Plugins (Total)** | `https://github.com/hadelrachid/domain-system-plugins` | Catálogo mestre (`marketplace.json`) com todos os plugins oficiais (`flextheme`, `seo`, `analytics`, `cookie_consent`, `radio_online`, `clock_widget`, `domain_drop`, `commerce`, `academy`) |
| 2 | **DomainDrop (Ring 3)** | `https://github.com/hadelrachid/domain_drop` | Destaque na Loja de Plugins (Dropshipping AliExpress) — exibe link do repo dedicado, versão, dependências (`commerce`) e instalação 1-clique |
| 3 | **DomainCommerce (Ring 3)** | `https://github.com/hadelrachid/commerce` | Destaque na Loja de Plugins (E-commerce, Carrinho, PIX/Mercado Pago) — link do repo dedicado e instalação 1-clique |
| 4 | **DomainAcademy (Ring 3)** | `https://github.com/hadelrachid/academy` | Destaque na Loja de Plugins (LMS / Cursos / Certificados) — link do repo dedicado e instalação 1-clique |
| 5 | **RachidD Store (Tema Oficial)** | `https://github.com/hadelrachid/rachidd_store` *(via `domain-system-themes`)* | Destaque na Loja de Temas — vitrine visual, preview, versão, link do repo dedicado e instalação 1-clique |

> **Regra de Ouro:** O `marketplace.json` dos hubs continua sendo a fonte única de índice rápido (1 requisição HTTP com cache de 12h + botão "Atualizar Catálogo"), enquanto cada item aponta para seu `repository` dedicado e `download_url` oficial com `sha256` obrigatório.

---

## 3. Arquitetura SOLID Proposta

Para respeitar **SRP** e **OCP** sem inflar `AdminController`, `PluginUpdateChecker` ou o núcleo `src/Core`, toda a Loja será isolada como o plugin oficial `src/Plugins/marketplace/`:

```text
src/Plugins/marketplace/
├── plugin.json
├── Plugin.php                                 # Registra singletons, rotas /admin/*/store e itens de menu no CockPit
├── Contracts/
│   ├── MarketplaceCatalogInterface.php        # Busca, cache e merge de catálogo (plugins ou temas)
│   ├── PackageInstallerInterface.php          # Download + SHA-256 + ZipSlip + extração atômica
│   └── DependencyResolverInterface.php        # Verifica/resolve dependências declaradas (ex: domain_drop -> commerce)
├── DTO/
│   ├── MarketplaceItem.php                    # Value Object imutável (slug, title, version, status, repo, sha256, category, verified, dependencies...)
│   └── InstallResult.php                      # Resultado padronizado (success, slug, installedVersion, message, missingDependencies)
├── Services/
│   ├── PluginMarketplaceCatalog.php           # Consome domain-system-plugins/marketplace.json + cruza com src/Plugins/*
│   ├── ThemeMarketplaceCatalog.php            # Consome domain-system-themes/marketplace.json + cruza com themes/*
│   ├── RemotePackageInstaller.php             # Motor único de download + validação SHA-256 + extração segura (reutilizado por plugins e temas)
│   └── PluginDependencyResolver.php           # Garante aviso/instalação prévia de dependências (ex: commerce antes de domain_drop)
├── Controllers/
│   └── MarketplaceController.php              # SRP: dedicado exclusivamente às lojas (Plugins & Temas)
└── views/
    └── admin/
        ├── plugins_store.php                  # Vitrine da Loja de Plugins
        └── themes_store.php                   # Vitrine da Loja de Temas
```

### Rotas no `SystemAdmin`:
| Método | Rota | Ação | Proteção |
| :---: | :--- | :--- | :--- |
| `GET` | `/admin/plugins/store` | Renderiza a **Loja de Plugins** (com busca, filtro por categoria e status local) | `admin` |
| `POST` | `/admin/plugins/store/install` | Instala (ou atualiza) 1 plugin pelo `slug` via `RemotePackageInstaller` | `admin` + `CSRF` |
| `POST` | `/admin/plugins/store/refresh` | Limpa cache do catálogo e recarrega do GitHub | `admin` + `CSRF` |
| `GET` | `/admin/themes/store` | Renderiza a **Loja de Temas** (cards visuais, preview, status local) | `admin` |
| `POST` | `/admin/themes/store/install` | Instala (ou atualiza) 1 tema pelo `slug` via `RemotePackageInstaller` | `admin` + `CSRF` |
| `POST` | `/admin/themes/store/refresh` | Limpa cache do catálogo de temas e recarrega do GitHub | `admin` + `CSRF` |

---

## 4. Evolução Retrocompatível do `marketplace.json` (v2)

Os arquivos `marketplace.json` em `domain-system-plugins` e `domain-system-themes` ganharão campos opcionais ricos (100% retrocompatíveis com instalações antigas do Domain-System):

```json
{
  "slug": "domain_drop",
  "name": "domain_drop",
  "title": "DomainDrop — Dropshipping AliExpress",
  "version": "2.10.24",
  "author": "Hadel Rachid",
  "category": "ecommerce",
  "ring": 3,
  "verified": true,
  "featured": true,
  "repository": "https://github.com/hadelrachid/domain_drop",
  "dependencies": ["commerce"],
  "tags": ["dropshipping", "aliexpress", "catalogo", "automacao"],
  "description": "Motor completo de Dropshipping integrado à API oficial do AliExpress...",
  "download_url": "https://github.com/hadelrachid/domain-system-plugins/releases/latest/download/domain_drop.zip",
  "sha256": "...",
  "size_bytes": 1234567
}
```

> **Enriquecimento nos scripts de build:** atualizar `tools/build-plugins.php` (em `domain-system-plugins`) e `tools/build-themes.php` (em `domain-system-themes`) para ler automaticamente `repository`, `author`, `dependencies`, `category`, `tags` e `preview_image` diretamente do `plugin.json` / `theme.json` de cada pacote.

---

## 5. Segurança Zero-Trust (Obrigatória em Toda Instalação Remota)

1. **Allowlist de Origens HTTPS:** o `RemotePackageInstaller` só permite downloads via `https://` de domínios confiáveis (`github.com`, `objects.githubusercontent.com`, `raw.githubusercontent.com`, `codeload.github.com`) — bloqueio SSRF contra IPs privados/locais.
2. **Verificação Obrigatória de `SHA-256`:** nenhuma extração ocorre se o `sha256` do catálogo estiver ausente ou divergir do `.zip` baixado.
3. **Proteção ZipSlip & Sanitização de Slug:** `slug` restrito estritamente a `/^[a-z0-9_-]{2,64}$/` + extração exclusiva via `ExtractorFactory` (que rejeita `../` e symlinks).
4. **Instalação Atômica com Rollback:** extrai primeiro em `temp/install_{slug}_{uniqid}`, valida a presença de `plugin.json` (ou `theme.json` + `index.php`) e faz swap atômico; se falhar, mantém o estado anterior intacto.
5. **Isolamento Pós-Instalação (Disjuntor):** plugins recém-instalados entram **desativados por padrão** (com botão imediato "Ativar agora"), garantindo que o **Circuit Breaker** valide o primeiro boot de forma isolada.
6. **Bloqueio de Ring 0 (Core):** plugins com `"core": true` nunca podem ser sobrescritos pela loja.

---

## 6. Etapas de Implementação (Roadmap)

### Etapa 1 — Contratos, DTOs e Motor de Catálogo (`src/Core/Marketplace/`)
- Criar `MarketplaceCatalogInterface`, `PackageInstallerInterface`, `DependencyResolverInterface`.
- Criar DTOs `MarketplaceItem` e `InstallResult`.
- Implementar `PluginMarketplaceCatalog` e `ThemeMarketplaceCatalog` reutilizando o cache seguro em `temp/cache/` e cruzando catálogo remoto × instalações locais para calcular o status de cada item (`available`, `installed`, `update_available`, `incompatible`).
- Implementar `PluginDependencyResolver` para detectar dependências ausentes (ex.: avisar ou instalar `commerce` antes de ativar `domain_drop`).
- **Testes unitários:** `PluginMarketplaceCatalogTest`, `ThemeMarketplaceCatalogTest`, `PluginDependencyResolverTest`.

### Etapa 2 — Motor de Instalação Remota Seguro (`RemotePackageInstaller`)
- Implementar `RemotePackageInstaller` com:
  - Allowlist HTTPS (anti-SSRF).
  - Download com timeout seguro e limite máximo de tamanho (ex.: 50 MB).
  - Verificação estrita `hash_equals($expectedSha256, hash_file('sha256', $tmpZip))`.
  - Extração em staging via `ExtractorFactory` + validação de manifesto (`plugin.json` / `theme.json`).
  - Swap atômico + limpeza de temporários + rollback automático em caso de erro.
- **Testes unitários:** `RemotePackageInstallerTest` (testa sucesso, hash inválido, slug malicioso, URL SSRF bloqueada, zip sem manifesto, rollback).

### Etapa 3 — Enriquecimento dos Catálogos Oficiais (5 Repositórios)
- Atualizar `plugin.json` de `domain_drop`, `commerce`, `academy` e demais plugins oficiais com `repository`, `category`, `tags` e `dependencies`.
- Atualizar `tools/build-plugins.php` (em `domain-system-plugins`) e `tools/build-themes.php` (em `domain-system-themes`) para propagar automaticamente esses campos para o `marketplace.json`.
- Atualizar `rachidd_store/theme.json` com `preview_image` (screenshot/banner) e `tags`.
- Publicar nova release dos hubs para gerar `marketplace.json` v2 oficial.

### Etapa 4 — Controller e Interface da Loja no CockPit (`SystemAdmin`)
- Criar `MarketplaceController` (`/admin/plugins/store` e `/admin/themes/store`) e registrar as rotas + atalhos no menu lateral / abas dentro de **Plugins** e **Temas**.
- Criar views responsivas seguindo o design system do CockPit:
  - **Loja de Plugins:** barra de busca instantânea, filtros (`Todos`, `E-commerce & Drop`, `Educação`, `SEO & Performance`, `Visual / Temas`, `Utilidades`), cards com selo `✓ Oficial`, versão, dependências, link para o GitHub e botão dinâmico (**Instalar**, **Atualizar vX.Y.Z**, **Instalado ✓ / Ativar**).
  - **Loja de Temas:** grid visual com preview do tema (`rachidd_store`), autor, versão, link para o GitHub e botão dinâmico (**Instalar Tema**, **Atualizar**, **Pré-visualizar / Ativar**).
- Feedback claro de progresso, erros de rede (degradação graciosa se offline) e alerta de dependência (ex.: botão "Instalar `commerce` + `domain_drop`").
- **Testes:** testes de controller (CSRF, permissões `admin`, renderização offline/online, resposta JSON/redirect).

### Etapa 5 — Fundação para a Comunidade (Fase 2 — Pronta para Ativar)
- Criar template de Pull Request (`.github/PULL_REQUEST_TEMPLATE/submit-package.md`) em `domain-system-plugins` e `domain-system-themes`.
- Criar workflow `.github/workflows/validate-submission.yml` que roda automaticamente em todo PR comunitário:
  - Valida JSON do manifesto (`plugin.json` / `theme.json`).
  - Executa `php -l` em 100% dos arquivos PHP.
  - Roda scanner estático básico (proibição de `eval`, `base64_decode` suspeito, credenciais hardcoded).
  - Verifica que a release/tag no repositório do autor existe e calcula o `SHA-256` oficial.
- No CockPit, diferenciar visualmente o selo **`✓ Oficial`** (`verified: true`) de **`🌐 Comunidade`** (`verified: false`), com aviso transparente ao administrador.

---

## 7. Critérios de Conclusão (Definition of Done)

- [ ] Instalação limpa do Domain-System (como em `rachidd.xyz`) consegue abrir **Loja de Plugins** e instalar `commerce`, `domain_drop`, `academy` e demais plugins oficiais em **1 clique**, sem baixar `.zip` manualmente.
- [ ] Instalação limpa consegue abrir **Loja de Temas** e instalar `rachidd_store` em **1 clique**, com verificação `SHA-256`.
- [ ] Zero dependência de rede obrigatória para o painel abrir (cache local + degradação graciosa se GitHub estiver inacessível).
- [ ] 100% dos testes unitários novos e da suíte completa (`php phpunit.phar`) verdes nos 3 Pilares.
- [ ] Nenhuma regressão no upload manual de `.zip` nem nos atualizadores existentes.
