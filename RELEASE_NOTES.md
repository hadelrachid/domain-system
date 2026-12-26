## 🚀 Domain-System OS v2.9.19 — Governança Arquitetural, Esteira E2E AliExpress Auto Pay, Blog com Medidor Humano/CTR, Age Gate (+18) & DomainMedia GC

A versão **v2.9.19** consolida a operação em produção do ecossistema nos **3 Pilares**, atingindo **1.200 testes automatizados (7.946+ asserções)** com **0 falhas e 0 erros**:

- **Governança Arquitetural Permanente:** Regras obrigatórias versionadas em `.agents/rules/architectural-governance.md`, `.agents/rules/release-checklist.md` e `AGENTS.md` (integridade de contratos PHP 8.2, distinção formal `flock`/claim atômico/`lease` e checklist de 6 Gates).
- **DomainDrop (`v2.24.1`):** Auto Pay AliExpress auditado ponta a ponta, Cron canônico unificado (6h) em `bin/sync_tracking.php`, 4 e-mails transacionais com cronograma/contagem regressiva, `/minha-conta` responsivo no celular, precificação individual por variação com checkbox inteligente, Sentinela de Saúde com pausa automática de artigos no Blog, limite de 3 unidades por pedido, fluxo manual de 5 etapas para Estoque Próprio e **Age Gate (+18)**.
- **DomainBlog (`v2.10.1`):** Medidor nativo de **Leituras Humanas + Cliques nas Ofertas + CTR (%)** (filtro de robôs + exclusão automática do admin + botão *Zerar Visitas*), ponte desacoplada de auto-pausa com o `DomainDrop`, **Age Gate (+18)** compartilhado com a loja, normalização de Markdown e zero `confirm()`/`prompt()` nativos.
- **DomainMedia (`v2.1.0`):** Entrega estática LiteSpeed WebP (~2 ms, zero PHP), anti-SSRF IPv4/IPv6 + DNS pinning, higiene automática de arquivos `.lock` (>24h) e **Garbage Collector de mídias órfãs**.
- **DomainCommerce (`v2.11.7`) & DomainMCP (`v1.1.3`):** Trava server-side de 3 unidades dropship, guarda de estoque *fail-closed*, Refunds API 1-clique e servidor MCP nativo sobre HTTP (`POST /api/mcp`).

---

## 🚀 Domain-System OS v2.9.5 — Blindagem Ring 0 Kernel, CI Paralela, DomainDrop Híbrido (`OWN_*`), White-Label & DomainBlog Editorial

A versão **v2.9.5** eleva a resiliência do núcleo (**Ring 0**) ao padrão corporativo após 2 ciclos completos de auditoria de segurança e expande o ecossistema com loja híbrida, white-label e portal editorial:

---

### 🛡️ 1. Blindagem do Núcleo Ring 0 (Segurança & Anti-Queda)
- **`ErrorRenderer` & `ErrorHandler`:** Ocultação rigorosa de stack traces, arquivo e linha em produção (`APP_DEBUG=false`), escape XSS no nome de plugins desarmados, respostas `application/json` corretas em AJAX e `terminate=false` no shutdown.
- **`CsrfMiddleware` & `Request`:** Rejeição de `$_GET['csrf_token']`, guarda `is_string()` contra array `csrf_token[]`, cap de 10 MB (`MAX_RAW_BODY_BYTES`) e decodificação JSON restrita a `Content-Type` JSON.
- **`Router`, `Container`, `EventDispatcher` & `OsRuntime`:** Coerção segura de parâmetros escalares (`int`/`float`/`bool`), isolamento `try/catch` em `router.before_dispatch` (preservando `HttpResponseException` 301/302), proteção contra dependência circular no Container, limite de recursão (`MAX_RECURSION_DEPTH = 16`) no `EventDispatcher` e bloqueio de namespace case-insensitive no `OsRuntime` para plugins Ring 3.
- **`CircuitBreaker` & `HttpKernel`:** Remoção de regex sobre `$e->getMessage()` (fim de DoS por desarme remoto), persistência atômica em `config/disarmed.json` e proteção anti-lockout no `HttpKernel`.

### ⚡ 2. Otimização de CI & Ferramenta Atômica de Versão
- **CI Paralela em 3 Matrices (`.github/workflows/tests.yml`):** Execução paralela de `Unit`, `Plugins` e `Integration/Architecture/Regression` com cache de Composer (`actions/cache@v4`) e cancelamento automático de execuções obsoletas.
- **Bumper Atômico (`tools/bump-version.php`):** Valida (`--check`) e sincroniza atomicamente `DS_VERSION` (`bootstrap.php`), `composer.json` e todos os 12 manifestos Core `plugin.json`.

### 🧩 3. Evolução do Ecossistema (3 Pilares)
- **DomainDrop (`v2.12.3`):** Suporte híbrido a **Produtos Físicos de Estoque Próprio (`OWN_*`)** com baixa automática no `payment.approved`, controle de categorias visíveis na vitrine e Schema.org Google Merchant Listings completo (`seo v2.9.16`).
- **Store Customizer (`v1.0.2`) + DropStore Theme (`v1.0.2`):** Arquitetura White-Label desacoplada com Light/Dark, PageSpeed 100 e zero marca fixa.
- **DomainBlog (`v1.1.1`):** Portal Editorial Magazine com Categorias (`/blog/categoria/{slug}`), Editor em Blocos (OCP + hook `domain_blog.blocks.register`), UTM com preservação de `#fragment`, Schema.org (`Article`/`FAQPage`) e blindagem completa contra XSS/HY093.
- **Suíte PHPUnit:** **1.021 testes (6.493 asserções)** com **0 falhas e 0 erros**; PageSpeed em produção **100% Mobile / 100% Desktop**.

---

## 🚀 Domain-System OS v2.9.4 — DomainMarketplace v1.0.1 Embutido + Tema RachidD Store v1.0.5 Desacoplado

A versão **v2.9.4** aprimora radicalmente a experiência de primeira instalação (*Out-of-the-Box*) do Domain-System OS:

---

### 🛍️ 1. Loja Oficial Integrada (`DomainMarketplace v1.0.1`)
- **Embutido e Ativo por Padrão:** O plugin oficial **DomainMarketplace (`v1.0.1`)** agora acompanha a instalação limpa do Core OS já ativado no painel administrativo.
- **Instalação em 1 Clique (Zero-Trust SHA-256):** Instale `DomainCommerce`, `DomainDrop`, `SEO Engine`, `Academy` e temas oficiais diretamente pelo CockPit com verificação criptográfica SHA-256 e resolução automática de dependências — sem precisar baixar ZIPs manualmente.

### 🎨 2. Tema `RachidD Store v1.0.5` & `FlexTheme v2.8.11`
- **100% Desacoplado na Instalação Limpa:** Corrigida a dependência rígida de `FlagHelper` / `CategoryTaxonomyService` quando o plugin opcional `domain_drop` ainda não foi instalado, eliminando o disparo do Disjuntor (Circuit Breaker) no primeiro boot.
- **Home Pública Segura e Otimizada:** Removida a mineração síncrona na vitrine pública e corrigida a inicialização do contador regressivo 24h com `DOMContentLoaded`.

### 🧪 3. Qualidade & Integração dos 3 Pilares
- **876 testes automatizados no PHPUnit** (5.440 asserções) aprovados com **0 falhas e 0 erros**, incluindo a nova suíte de auditoria cruzada `CommerceDomainDropIntegrationAuditTest`.
- Compatível com `DomainCommerce v2.8.14` (Mercado Pago, Stripe com chaves restritas `rk_live_` e PayPal Orders v2) e `DomainDrop v2.10.28`.

---

## 🚀 Domain-System OS v2.9.3 — Auditoria Arquitetural SOLID, Homologação DomainDrop v2.10.21 & DomainCommerce v2.8.8, PageSpeed 97%/94%

A versão **v2.9.3** consolida a maturidade de produção de todo o ecossistema, oficializando **DomainDrop (`v2.10.21`)** e **DomainCommerce (`v2.8.8`)** como módulos **Estáveis e Homologados** após auditoria cirúrgica de arquitetura SOLID, segurança SSL e desempenho em produção:

---

### 🏗️ 1. Refatoração Arquitetural SOLID (`DomainDrop v2.10.21`)
- **Decomposição SRP de Controladores:** `DropshipAdminController` foi reduzido em **953 linhas (-38,6%)**, delegando responsabilidades para 3 sub-controladores coesos (`DropshipOAuthAdminController`, `DropshipMediaAdminController` e `DropshipOrderAdminController`) mantendo 100% de retrocompatibilidade via Façade.
- **Desidratação do `ProductMiningService`:** Redução de **264 linhas** ao delegar o processamento em lote para a linha de montagem (`ProductAssemblyLine::runBatch()`) e extração web para `LinkProductScraperService`.
- **Variações Elétricas, SEO e Abas Interativas:** Suporte a **Tensão Elétrica (127V / 220V / Bivolt)**, tamanhos e cores; **Título e Subtítulo editáveis** focados em SEO/Google Ads; **Observações Pré-Compra** e **Abas estilo AliExpress** renderizadas com Markdown (*Avaliações*, *Detalhes*, *Informações Gerais*, *Loja* e *Você também vai gostar*).
- **UX Moderna (`MessageToast` + AJAX):** Eliminação total de `confirm()` e `alert()` nativos em favor de `MessageToast.confirm()` com modal assíncrono em glassmorphism, além de salvamento de preços e margens via AJAX (`JsonResponse`).

### 💳 2. Segurança e Homologação Financeira (`DomainCommerce v2.8.8`)
- **Verificação Estrita de SSL:** Imposição explícita de `CURLOPT_SSL_VERIFYPEER => true` e `CURLOPT_SSL_VERIFYHOST => 2` nos drivers **Mercado Pago**, **PayPal** e **Stripe**.
- **Webhooks Tipados (PHP 8.2 Clean):** Injeção tipada de `CommerceSettingsInterface` no `WebhookController`, eliminando avisos de propriedade dinâmica e garantindo bloqueio imediato de gateways desabilitados.
- **Homologação Mercado Pago:** Validação em tempo real de credenciais Sandbox/Produção (Access Token + Public Key) com suporte a Pix instantâneo, Cartão e Checkout Pro.

### ⚡ 3. Performance em Produção & Qualidade Verificada
- **Google PageSpeed Insights (Produção):** **97% Mobile** e **94% Desktop**.
- **Suíte Automatizada:** **827 testes automatizados no PHPUnit** aprovados com 0 falhas e 0 warnings.
- **Catálogo Sincronizado:** Todos os 8 plugins oficiais do [domain-system-plugins](https://github.com/hadelrachid/domain-system-plugins) estão com status **✅ Estável e Homologado** e checksums SHA-256 sincronizados.

---

## 🚀 Domain-System OS v2.9.0 — Mineração Progressiva em 9 Categorias (Anti 504 Timeout) e URLs Canônicas pt_BR

A versão **v2.9.0** aprimora a robustez do ecossistema de dropshipping e auto-atualização para servidores compartilhados e produção:

---

### ⚡ 1. Mineração Progressiva em Lotes AJAX (Fim do 504 Gateway Time-out)
- **Eliminação de Timeout de Servidor:** Em vez de processar todas as 9 categorias em uma única requisição HTTP síncrona (que estourava os 30s-60s da Hostinger/Nginx), a mineração agora opera em etapas sequenciais leves de 2 a 4 segundos por categoria via `/admin/dropship/mine-category-step`.
- **Barra de Progresso Dinâmica (0% a 100%):** O painel do DomainDrop Hub exibe o progresso em tempo real com indicador de categoria ativa, contagem de produtos ingeridos e percentual contínuo.
- **Unificação dos Gatilhos:** Tanto o gatilho rápido do banner de 24h quanto o modal de aquisição personalizada (com opção de zerar catálogo) utilizam o mesmo motor progressivo seguro.

### 🇧🇷 2. Padronização de Links Oficiais Canônicos com Localização Brasil
- Todas as URLs do fornecedor agora são geradas no formato canônico brasileiro com parâmetros de país, moeda e idioma (`https://pt.aliexpress.com/item/{ID}.html?country=BR&locale=pt_BR&currency=BRL`).
- Evita redirecionamentos internacionais errôneos e páginas de "Página não encontrada" causadas por falta de contexto regional.

### 🛡️ 3. Validador de Expiração de Anúncios (`ws_offline_date`)
- O `ProductExistenceGuard` valida contratualmente a data de desativação do anúncio no AliExpress, bloqueando produtos expirados.

---

## 🚀 Domain-System OS v2.8.9 — Pipeline de Validação Contratual, Container de Ingestão e Toast de Conformidade CDC/Procon

A versão **v2.8.9** consolida a arquitetura corporativa de resiliência e integridade de dados para dropshipping e comércio eletrônico:

---

### 🛡️ 1. Pipeline de Validação Contratual e Container de Ingestão
- **0% de Erros 404:** O `ProductExistenceGuard` inspeciona o status oficial no fornecedor (`onSelling`) e valida o identificador numérico real antes de qualquer persistência no banco.
- **Elegibilidade Logística para o Brasil:** O `RegionalLogisticsGuard` detecta bloqueios de país (*"Item is not allowed to this country"*), custos abusivos de frete e assegura conformidade com Remessa Conforme e armazéns nacionais.
- **Reconciliação de Preços (Fim do Preço Isca):** O `PriceIntegrityGuard` valida a matriz de SKUs e impede a inserção de produtos com valores distorcidos ou micro-preços de acessórios (R$ 0,50).
- **Higienização de Mídia:** O `ContentIntegrityGuard` valida URLs de imagens CDN (`ae-pic-a1.aliexpress-media.com`) e protocolo HTTPS.
- **Quarentena Diagnóstica:** Produtos rejeitados são isolados em Dead Letter Queue (DLQ) com motivo detalhado e timestamp para auditoria.

### 🔔 2. Toast Notifications Nativas no Clique de Compra (CDC / Procon)
- Checagem relâmpago de disponibilidade e estoque em tempo real ao clicar em *"Comprar Agora"* ou *"Comprar ➔"*.
- Notificação flutuante com design moderno em glassmorphism (sem nenhum `window.alert()` intrusivo).
- Proteção jurídica contra vendas de produtos esgotados (Art. 30 e 35 do CDC).

### 🧪 3. Cobertura de Testes Automatizados
- Nova suite `DomainDropMiningValidationPipelineTest` com 100% de sucesso.
- Total de **134 testes e 1.144 asserções aprovadas** no PHPUnit.

---

## 🚀 Domain-System OS v2.8.8 — Notificações Toast, Modais Nativos e Atualizador Blindado de Plugins

A versão **v2.8.8** traz o refinamento visual do painel administrativo e aprimoramentos no motor de atualização e empacotamento de plugins:

---

### 🎨 1. Notificações Flutuantes (Toast) no Painel de Plugins
- As mensagens de sucesso, erro ou alerta no painel de plugins agora utilizam exclusivamente a interface flutuante `window.OS.notify(...)` (Cockpit OS).
- Eliminação de alertas legados e caixas estáticas.

### 🛡️ 2. Submissão Segura com Modais Nativos (`OS.confirm`)
- Botões de atualização e exclusão utilizam submissão progressiva resiliente: funcionam em qualquer ambiente (inclusive Hostinger/LiteSpeed) preservando o token de gesto do usuário.
- URLs de ação normalizadas de forma absoluta com suporte agnóstico a domínios raiz e subpastas.

### 📦 3. Sincronização e Reinstalação de Extensões
- Plugins na versão estável mais recente agora exibem botão interativo que permite reinstalação ou sincronização sob demanda direto do repositório oficial.

---

## 🚀 Domain-System OS v2.8.6 — Resiliência do Disjuntor, Normalização de Rotas Seguras & Tolerância a Pastas Duplicadas

A versão **v2.8.6** soluciona cenários reais de transição e ambientes de produção, blindando a inicialização de plugins contra arquivos duplicados e corrigindo o redirecionamento de emergência no navegador.

---

### 🛡️ 1. Proteção de Inicialização Contra Colisão de Classes (`PluginDiscoverer`)
- **Tolerância a Pastas Duplicadas:**  
  Quando uma extensão é renomeada ou existem cópias legadas no disco (como `commerce` e `domaincommerce`), o carregador agora verifica se a classe já foi declarada antes de exigir o arquivo. Isso previne o erro fatal de duplicidade de classes no PHP e mantém a cabine operando sem interrupções.
- **Isolamento de Plugins Desarmados no Boot:**  
  O rastreador de extensões agora consulta ativamente o registro do Disjuntor antes de incluir qualquer módulo na memória.

---

### 🔄 2. Resolução Confiável do Retorno Seguro (`ErrorRenderer`)
- **Correção de Redirecionamento em Domínios Raiz:**  
  O botão *"Recarregar Sistema Seguro"* agora gera caminhos limpos (`/admin`) em servidores que operam na raiz do domínio, eliminando a ocorrência de barras duplas (`//admin`) que faziam os navegadores tentarem conexões externas inexistentes.

---

### ⚡ 3. Desarmamento Abrangente no Disjuntor (`CircuitBreaker`)
- **Desativação Forçada e Unificada:**  
  Mesmo que um módulo problemático não esteja explicitamente configurado no arquivo `plugins.json`, o Disjuntor agora desliga o plugin e grava o alerta em `config/disarmed.json` e `temp/disarmed.json`, garantindo visualização imediata no painel administrativo.

---

### 🧪 4. Bateria de Testes do Core
- **767 testes automatizados** e **4.615 asserções** validados no PHPUnit com 100% de sucesso.
- Novos testes unitários cobrindo o desarmamento forçado de plugins não mapeados e a tolerância de erros do manipulador global.

---

## 🚀 Domain-System OS v2.8.5 — Bloqueio Inteligente no Atualizador de Extensões & Refinamento Operacional

A versão **v2.8.5** aprimora o motor nativo de atualizações do Cockpit Administrativo, introduzindo travas visuais e no backend para evitar downloads e execuções desnecessárias quando as extensões instaladas já estão nas versões mais recentes.

---

### 🔄 1. Botão de Atualização Inteligente no Painel de Plugins
- **Desativação Visual Preventiva:**  
  Quando um plugin já está atualizado com a versão mais recente do catálogo oficial, o botão de ação fica desabilitado (`disabled`) exibindo o rótulo *"Atualizado"* com um ícone de verificação.
- **Destaque Dinâmico para Versões Superiores:**  
  O botão de atualização só fica habilitado quando o repositório remoto declarar uma versão comprovadamente maior (`version_compare($remote, $local, '>')`), destacando a versão de destino: *"Atualizar para vX.Y.Z"*.
- **Contador Realista de Atualizações:**  
  O indicador de atualizações pendentes no topo da página e as notificações do sistema agora contabilizam apenas extensões que realmente necessitam de upgrade.

---

### 🛡️ 2. Trava de Segurança no Backend (`PluginUpdateChecker`)
- **Bloqueio de Requisições Redundantes:**  
  O manipulador `updatePluginFromRemote` confere a versão local antes de disparar o download. Caso o plugin já esteja na versão mais recente, a requisição é encerrada com mensagem amigável: *"O plugin já está na versão mais recente. Nenhuma atualização disponível."*

---

### 🧪 3. Bateria de Testes do Core
- **766 testes automatizados** e **4.611 asserções** validados no PHPUnit com 100% de aprovação.
- Novos testes unitários cobrindo o bloqueio do atualizador e a renderização condicional dos botões no Cockpit.

---

## 🚀 Domain-System OS v2.8.4 — Catraca de Segurança no Cockpit, Desacoplamento Total do Core & Sincronização em Tempo Real

A versão **v2.8.4** fecha o ciclo de isolamento e blindagem do **Domain-System Core OS**, garantindo que o núcleo seja 100% agnóstico em relação a qualquer plugin de aplicação ou tema visual.

---

### 🛡️ 1. Catraca de Segurança no Login Administrativo (Boundary Protection)
- **Bloqueio Imediato de Contas Comuns no Cockpit:**  
  A tela de login do sistema (`/login`) agora atua como uma catraca estrita do ambiente administrativo. Contas comuns (clientes da loja, alunos ou membros do site) que tentarem autenticar por esta rota são imediatamente barradas.
- **Mensagem Amigável e Anti-Enumeração:**  
  Em caso de tentativa de login não administrativo, o formulário responde com o erro padrão seguro: *"Credenciais inválidas. Verifique seu e-mail e senha."*, sem vazar informações sobre a existência da conta.
- **Limpeza Automática de Sessões:**  
  Ao acessar a tela de login do Cockpit, qualquer resquício de sessão não-administrativa anterior é destruído de forma limpa, evitando travamentos em loops de redirecionamento.

---

### 🔄 2. Preservação de Rotas e Suporte Agnóstico a Subpastas (XAMPP / Apache)
- **Preservação de `redirect` no Login:**  
  Ao tentar acessar `/admin` deslogado, o destino original é transportado e mantido no formulário de login, garantindo que o gestor caia diretamente na página solicitada após autenticar.
- **Resolução de `BASE_URL` Confiável:**  
  Caminhos relativos são combinados dinamicamente com o subdiretório da aplicação (como `/domain-system/admin`), eliminando redirecionamentos quebrados fora da raiz do servidor.

---

### ⚡ 3. Sincronização de Papéis e Permissões em Tempo Real
- **Atualização Instantânea de Papéis:**  
  Se um usuário for promovido a administrador no banco de dados, o `AuthMiddleware` detecta a nova permissão no primeiro acesso e atualiza a sessão ativa na hora, sem exigir que o gestor limpe cookies manualmente.
- **Fallback Robusto no ACL (`IdentityManager`):**  
  O validador de papéis agora confere de forma resiliente tanto a tabela relacional `user_roles` quanto o campo direto `role` da tabela de usuários.

---

### 🏛️ 4. Desacoplamento Estrito do Core OS
- **Núcleo 100% Neutro:**  
  Remoção de referências rígidas a regras de negócio de plugins específicos dentro das telas administrativas e controladores do Core.
- **Botão de Troca de Conta:**  
  Inclusão do botão *"Sair / Trocar de Conta"* em telas de restrição de acesso para facilitar a troca direta entre diferentes credenciais.

---

### 🧪 5. Bateria de Testes do Core
- **764 testes automatizados** e **4.605 asserções** validados no PHPUnit com 100% de sucesso.
- Novos testes unitários específicos para catraca de login, preservação de rotas e isolamento de privilégios.

---

## 🚀 Domain-System OS v2.8.3 — Arquitetura dos Três Pilares & Atualizador em 1 Clique

A versão **v2.8.3** estabeleceu a divisão definitiva da plataforma em três pilares independentes e introduziu o motor nativo de atualização de extensões estilo WordPress.

---

### 🏛️ 1. Arquitetura em Três Pilares (Core OS Ultra Leve)
- **Desacoplamento do Repositório Central:**  
  O repositório principal (`domain-system`) foca unicamente no essencial: o Sistema Operacional Web, barramento de eventos, injeção de dependências e segurança do Cockpit.
- **Ciclo de Vida Independente:**  
  Plugins e Temas passam a ter seus próprios repositórios e versionamento SemVer autônomo.

---

### 🔄 2. Motor de Atualização de Plugins em 1 Clique
- **Notificação Visual no Painel:**  
  Alerta no topo do painel administrativo indicando quando existem versões atualizadas de extensões disponíveis.
- **Instalação Segura com 1 Clique:**  
  Download direto de arquivos ZIP assinados, conferência de integridade por hash SHA-256 e extração automatizada sem necessidade de intervenção manual no servidor.

---

### 🧪 3. Suíte de Testes Automatizados
- **760 testes automatizados** e **4.593 asserções** validados no PHPUnit com 100% de sucesso.

---

## 🚀 Domain-System OS v2.7.4 — Resiliência OAuth2 AliExpress & Sessão Persistente

Esta versão **v2.7.4** resolve a preservação de sessão e o fluxo de redirecionamento no retorno da autorização OAuth 2.0 do AliExpress em ambientes de produção (como Hostinger).

### 📦 Correções & Melhorias no DomainDrop & Core
- **Padronização de Cookie de Sessão com `SameSite=Lax`:**
  Permite que o navegador preserve a sessão do administrador ao ser redirecionado de volta da tela de autorização do AliExpress (`api-sg.aliexpress.com` → painel da loja).
- **Lista de Rotas Seguras nos Middlewares:**
  Inclusão das rotas `/admin/dropship/callback` e `/admin/dropship/oauth/callback` na lista segura, evitando deslogar o usuário durante o retorno do login internacional.
- **Contrato Oficial do Cliente AliExpress (`AliExpressApiClientInterface`):**
  Definição explícita de métodos para geração de link de autorização, criação e renovação de tokens de acesso.

---

## 🚀 Domain-System OS v2.7.3 — OAuth2 AliExpress, Estoque ao Vivo & Blindagem de Segurança

Esta versão **v2.7.3** consolida o fluxo oficial **OAuth 2.0 Server-side** com o AliExpress, verificação de disponibilidade em tempo real e melhorias de segurança nas extensões.

### 📦 Novidades no DomainDrop
- **Conexão Oficial com Conta AliExpress:**
  Botão no painel administrativo para autorizar o aplicativo oficial via OAuth 2.0 com renovação automática de token antes do vencimento.
- **Verificação de Estoque e Frete ao Vivo:**
  Conferência em tempo real dos preços e prazos de entrega antes da confirmação do pedido.
