# Domain System (v2.9.24)

> **Um sistema web completo, ultraleve (~30 MB) e muito rápido feito em PHP 8.2 puro — sem frameworks pesados e sem dependências desnecessárias.**

Olá! Meu nome é Hadel e sou um desenvolvedor autodidata. Criei o **Domain System** com uma ideia bem clara na cabeça: provar na prática que é possível construir um sistema web completo, modular e seguro rodando liso com apenas **~5 MB de memória RAM** e ocupando míseros **~30 MB de espaço em disco**. Ele sobe redondo em qualquer hospedagem compartilhada barata ou VPS básica de 1 GB.

Aqui não tem inchaço. Nada de instalar dezenas de bibliotecas pesadas de terceiros para fazer coisas simples.

---

[🇺🇸 Read in English](README-en.md) | [🌱 Minha História](ABOUT.md) | [🔍 Por Dentro do Sistema](docs/documentacao-sistema/README.md) | [📚 Wiki Oficial](https://github.com/hadelrachid/domain-system/wiki) | [📖 Documentação](https://hadelrachid.github.io/domain-system/) | [🗺️ Roadmap](ROADMAP.md) | [👨‍💻 Guia do Desenvolvedor](DEVELOPER_GUIDE.md) | [🤝 Comunidade](#-preciso-da-sua-ajuda-junte-se-ao-projeto)

---

## 🏛️ A Filosofia dos Três Pilares

Para manter o sistema leve, modular e rápido de clonar no GitHub, organizamos o projeto em três pilares independentes e complementares:

1. **O Núcleo (Domain-System Cockpit OS — Este Repositório):**  
   É o alicerce do sistema (`v2.9.24` com Kernel Ring 0 blindado contra XSS, DoS, circular DI, recursão infinita de eventos e vazamento de stack em produção, **Sidebar organizada em 4 grupos recolhíveis**, **Central de Notificações Operacionais (`DS.Notify`)**, **Widgets de Acesso Rápido no Dashboard**, **Gerenciador de Temas com banners locais e exclusão segura**, **Atualizador com Changelog Markdown retrátil** + Governança Arquitetural permanente em `.agents/rules/architectural-governance.md` e `AGENTS.md`). Contém o motor central (Kernel), o painel administrativo (CockPit), o sistema de usuários, segurança contra falhas (Disjuntor / Circuit Breaker), a **Loja Oficial Integrada ([DomainMarketplace `v1.0.3`](https://github.com/hadelrachid/marketplace)) já embutida e ativa por padrão** e extensões de amostragem (`clock_widget`, `radio_online`, `seo v2.9.28` e o motor visual `flextheme v2.8.15` com o tema `rachidd_store`). É enxuto, rápido de clonar e resiliente.
2. **O Hub de Plugins ([domain-system-plugins](https://github.com/hadelrachid/domain-system-plugins)):**  
   O diretório central e intermediário de catálogo que alimenta o **DomainMarketplace** e direciona para os repositórios dedicados de cada módulo de negócio (**todos estáveis e homologados**):
   * **[DomainMarketplace (`v1.0.4`)](https://github.com/hadelrachid/marketplace):** Loja oficial de Plugins e Temas integrada ao CockPit com **17/17 banners oficiais**, selo verde `✓ Oficial`, busca, instalação em 1 clique, verificação criptográfica estrita SHA-256 (com URLs imutáveis por tag e cache-busting) e resolução automática de dependências.
   * **[DomainDrop (`v2.25.12`)](https://github.com/hadelrachid/domain_drop):** Motor híbrido de **Dropshipping AliExpress (OAuth2 + Auto Pay + Cron de Rastreio 6h + sincronização de frete/prazo `queryFreight`) + Estoque Próprio Físico (`OWN_*`)** com **Fila de Supervisão (`draft`)**, medição humana por gesto real (`isTrusted`), localização passiva por IP com cache 30d no painel de Demanda, Sentinela de Saúde com pausa automática no Blog, limite de 3 unid., 4 e-mails transacionais, `/minha-conta` responsivo, **Age Gate (+18)**, Widget no Dashboard e plugues MCP.
   * **[DomainCommerce (`v2.11.8`)](https://github.com/hadelrachid/commerce):** Checkout desacoplado multigateway com Pix instantâneo, cartão até 12x via Mercado Pago (webhook absoluto + Refunds API 1-clique + ledger transacional `commerce_refunds`), InfinitePay, PayPal Orders v2 e Stripe, limite server-side de 3 unid. dropship, guarda de estoque *fail-closed*, Widget de vendas no Dashboard e Outbox/Reconciler atômico.
   * **[DomainBlog (`v2.10.2`)](https://github.com/hadelrachid/domain_blog):** Portal Editorial Magazine, Reviews de Utilidade Pública e Landing Pages em Blocos (OCP) com **medidor nativo de Leituras Humanas + Cliques + CTR (%)**, pausa automática integrada ao `DomainDrop`, **Age Gate (+18)** compartilhado, Assistente IA + plugues MCP, Widget no Dashboard, Schema.org (`Article`/`WebPage` + `FAQPage`) e sitemap automático.
   * **[DomainMail (`v1.0.3`)](https://github.com/hadelrachid/domain_mail):** Central global de e-mail transacional SMTP autenticado (Hostinger, Gmail, Brevo, Zoho) com criptografia AES-256-GCM da senha, presets em 1 clique, teste ao vivo e monitor de envios injetado via `core.mailer`.
   * **[DomainManual (`v1.0.2`)](https://github.com/hadelrachid/domain_manual):** Central de Manuais & Tutoriais em 2 colunas com **Editor Visual em Blocos** (Markdown, Vídeos do YouTube, Prints com upload direto, Destaques, Checklists e Código), sincronização não-destrutiva de guias oficiais e **Exportar / Importar JSON**.
   * **[Store Customizer (`v1.3.2`)](https://github.com/hadelrachid/store_customizer):** Customizador White-Label SOLID para lojas desacopladas — upload seguro de Logo/Favicon (SVG via `DOMDocument` + ICO), 6 paletas 1-clique Claro/Escuro, animações nos cards, redes sociais dinâmicas com ícones SVG e editor multi-modo (`Texto`, `Markdown`, `HTML Seguro`) para `/sobre`, `/privacidade` (LGPD), `/termos` (CDC) e `/contato`.
   * **[DomainMedia (`v2.1.0`)](https://github.com/hadelrachid/domain_media):** Ingestão antecipada de imagens em WebP (`thumb`/`gallery`/`original`), entrega estática LiteSpeed (~2 ms, zero PHP), anti-SSRF IPv4/IPv6 + DNS pinning, limpeza automática de `.lock` antigos e **Garbage Collector de mídias órfãs**.
   * **[DomainMCP (`v1.1.4`)](https://github.com/hadelrachid/domain_mcp):** Servidor MCP (JSON-RPC 2.0 sobre Streamable HTTP `POST /api/mcp`) para conectar Antigravity, Claude Desktop e Cursor com tokens SHA-256 escopados (`catalog:*`, `blog:*`, `themes:*`) e Hard-Deny financeiro.
   * **[DomainThemeStudio (`v1.0.0`)](https://github.com/hadelrachid/domain_theme_studio):** Construtor de temas responsivos (Mobile + Desktop) assistido por IA via `DomainMCP` com arquitetura LEGO (`domain_theme.blueprint.v1`), guarda anti-RCE (`token_get_all` + `realpath` jail), smoke render isolado e aprovação humana em 1 clique.
   * **[Dropship Sandbox (`v1.1.2`)](https://github.com/hadelrachid/dropship_sandbox):** Disjuntor paralelo de homologação para `DomainDrop` + `DomainCommerce` com modos explícitos `SANDBOX_FULL` (zero cobrança real) e `LIVE_PAYMENT_TEST` (teto R$ 5,00), trava `flock` e isolamento total de itens `SANDBOX_*`.
   * **[Academy LMS (`v2.8.6`)](https://github.com/hadelrachid/academy):** Escola online completa com área de membros, progresso do aluno e emissão de certificados.
   * **Outros módulos dedicados:** [SEO & Engine (`v2.9.28`)](https://github.com/hadelrachid/seo), [DomainMultiLang (`v1.1.1`)](https://github.com/hadelrachid/multilang), [Analytics Privado (`v2.8.8`)](https://github.com/hadelrachid/analytics), [FlexTheme (`v2.8.15`)](https://github.com/hadelrachid/flextheme), etc.
3. **O Hub de Temas ([domain-system-themes](https://github.com/hadelrachid/domain-system-themes)):**  
   O marketplace e catálogo aberto de vitrines visuais, permitindo que a comunidade e desenvolvedores terceiros hospedem temas em seus próprios repositórios no GitHub, como os temas oficiais **[RachidD Store (`v1.0.39`)](https://github.com/hadelrachid/rachidd_store)** e **[DropStore Theme (`v1.3.3`)](https://github.com/hadelrachid/dropstore_theme)** (White-Label 100% configurável via `Store Customizer`, com 6 paletas Claro/Escuro, drawer mobile, animações nos cards e MultiLang).

Você escolhe o que precisa e instala ou atualiza com 1 clique direto pelo painel de controle. Sem mexer em linha de comando se não quiser.

---

## 🧬 A Anatomia do Domain System (Um Organismo Modular)

Para visualizar como o **Domain System** cresce sem virar um monolito frágil, pense nele como um **organismo vivo**, onde cada órgão tem uma função isolada e se comunica por sinais (hooks) sem ficar costurado dentro de outro:

| Órgão / Sistema | Quem é no Domain System | Papel no Organismo |
|---|---|---|
| **❤️ Coração** | **Core OS (Ring 0)** (`HttpKernel`, `Router`, `Container`) | Bombeia cada requisição e mantém o fluxo vital rodando sem depender de nenhum plugin. |
| **🛡️ Sistema Imunológico** | **Disjuntor (Circuit Breaker)** + `Csrf`, `Auth`, `MediaHostPolicy` (SSRF) | Isola qualquer órgão (plugin) que falhar ou sofrer sobrecarga antes que derrube o organismo inteiro. |
| **🧠 Cérebro** | **[DomainMCP](https://github.com/hadelrachid/domain_mcp)** + **[DomainBlog](https://github.com/hadelrachid/domain_blog) / IA** | Raciocina, escreve, analisa catálogo e pedidos via protocolo MCP e apoia decisões editoriais e operacionais. |
| **🫘 Rins** | **[DomainMedia](https://github.com/hadelrachid/domain_media)** | Filtra links externos, valida segurança (whitelist/SSRF/magic bytes), purifica imagens pesadas em WebP leve e entrega direto pelo servidor com o domínio próprio. |
| **🫀 Fígado** | **[DomainDrop](https://github.com/hadelrachid/domain_drop)** (Mineração & Fulfillment) | Processa matéria-prima bruta de fornecedores, limpa dados, calcula margens, sincroniza estoque e despacha pedidos. |
| **🩸 Circulação & Metabolismo** | **[DomainCommerce](https://github.com/hadelrachid/commerce)** (Gateways, Webhooks & Reconciler) | Faz o valor circular (Pix, Cartão, Stripe, PayPal), reconcilia pagamentos e dispara entregas com idempotência. |
| **⚡ Hormônios & Sistema Nervoso** | **EventDispatcher & Hooks** (`media.resolve_url`, `commerce.order.paid`, etc.) | Transmite sinais entre órgãos de forma desacoplada — se um órgão é pausado ou removido, o resto continua operando com fallback seguro. |
| **🗣️ Voz & Sentidos** | **[DomainMultiLang](https://github.com/hadelrachid/multilang)** + **[SEO](https://github.com/hadelrachid/seo)** + **Temas** (`rachidd_store`) | Fala vários idiomas e moedas, conversa com o Google (`sitemap`, `robots.txt`, feeds) e apresenta o rosto da marca. |

---

## 🗺️ Blueprint & Diagrama de Arquitetura

Clique no diagrama abaixo para explorar interativamente os fluxos de inicialização, roteamento, recursos da plataforma, persistência e atualizações do **Domain System**:

[![Architecture diagram of hadelrachid/domain-system](https://gitdiagram.com/hadelrachid/domain-system/diagram.png)](https://gitdiagram.com/hadelrachid/domain-system?utm_source=readme&utm_medium=picture)

---

## 🤝 Preciso da sua ajuda: Junte-se ao projeto!

Como programo sozinho a maior parte do tempo, uso inteligências artificiais como assistentes de bancada para varrer o código atrás de detalhes que os olhos cansam de ver. Hoje o projeto já conta com uma suíte sólida de **1.260 testes automatizados no PHPUnit (8.296+ asserções)** rodando em CI paralela (3 matrices no GitHub Actions) e desempenho medido em produção de **100/100/100/100 + 2/2 no Mobile e 100 no Desktop** no Google PageSpeed Insights.

Mas convenhamos: **código bom de verdade precisa de gente de verdade.** Nada substitui o olhar crítico, a malícia de segurança e a experiência de desenvolvedores humanos.

As portas estão abertas para quem quiser somar:
* **Auditores de Código e Segurança:** Venha testar nossos limites. Procure brechas, aponte inconsistências e nos ajude a deixar tudo à prova de falhas.
* **Desenvolvedores PHP:** Ajude a manter o código limpo, simples e gostoso de manter.
* **Testadores e Lojistas:** Suba o sistema, simule compras, cadastre produtos ou aulas e me conte o que achou da experiência.
* **Criadores de Temas e Plugins:** Crie temas no Flex Builder ou construa suas próprias extensões.

Se você gosta de software enxuto e quer construir algo bacana em conjunto, seu PR (Pull Request) ou Issue será muito bem-vindo!

👉 [Veja como contribuir no Guia do Desenvolvedor](DEVELOPER_GUIDE.md)  
🔍 [Por Dentro do Domain System — Guia Passo a Passo de Arquitetura e Start no Servidor](docs/documentacao-sistema/README.md)

---

## 💡 O que o Cockpit já entrega pronto

* **Marketplace Integrado (`DomainMarketplace v1.0.3`):**  
  Já vem embutido e ativo desde a primeira instalação! Pesquise e instale plugins (`DomainCommerce`, `DomainDrop`, `DomainBlog`, `Store Customizer`, `SEO`, `Academy`) e temas (`RachidD Store`, `DropStore Theme`) em 1 clique direto no CockPit, com verificação criptográfica SHA-256 e resolução automática de dependências.
* **Painel Administrativo com Notificações:**  
  O sininho no canto superior avisa sempre que houver novidades ou novas versões de plugins e temas no GitHub.
* **Atualizador de Plugins e Temas em 1 Clique (Estilo WordPress):**  
  Acesse a aba de plugins ou temas e clique em "Atualizar". O sistema baixa o pacote oficial direto do repositório dedicado, confere a integridade criptográfica (SHA-256) e extrai com segurança, sem alertas feios de navegador.
* **Disjuntor de Segurança (Circuit Breaker):**  
  Se um plugin secundário causar um erro fatal, o sistema não deixa a tela branca de erro 500 derrubar o site. Ele desliga só o módulo problemático e mantém sua loja ou escola no ar.
* **Construtor Visual de Páginas (Flex Builder):**  
  Monte cabeçalhos, rodapés e seções arrastando blocos em uma grade de 12 colunas, escolhendo o que aparece no computador e o que aparece no celular.
* **Segurança Nativa:**  
  Proteção automática contra ataques de CSRF, injeção de SQL via PDO tipado e sanitização rigorosa contra XSS.

---

## 📊 Números e Requisitos

* **Linguagem:** PHP 8.2 ou superior.
* **Banco de Dados:** Funciona perfeitamente com **SQLite** (já vem pronto de fábrica, sem precisar instalar nada) ou **MySQL/MariaDB**.
* **Testes Automatizados:** **1.260 testes (8.296+ asserções)** no PHPUnit cobrindo Ring 0 Kernel, segurança, roteamento, pagamentos, reembolsos, blog, mídia, Age Gate (+18), manuais em blocos, widgets, filtro anti-bot, DomainThemeStudio (anti-RCE + LEGO), governança arquitetural SOLID e lifecycle.
* **Performance em Produção (PageSpeed Insights — 08/12/2026):** **100% Mobile** (100/100/100/100 + 2/2) / **100% Desktop**.
* **Zero Frameworks Pesados:** Apenas PHP puro e extensões padrão (`pdo`, `mbstring`, `zip`, `curl`, `openssl`).

---

## 🚀 Como testar na sua máquina em 2 minutos

Você só precisa ter o PHP 8.2 ou superior instalado:

```bash
# 1. Baixe o repositório
git clone https://github.com/hadelrachid/domain-system.git
cd domain-system

# 2. Inicie o servidor embutido do PHP
php -S localhost:8000 -t public
```

Pronto! Abra seu navegador em:  
👉 `http://localhost:8000`

O instalador vai abrir na hora para você escolher o banco e criar sua senha de administrador.

Para rodar a suíte completa de testes:
```bash
php phpunit.phar
```

---

## 📁 Estrutura das Pastas

Para quem gosta de navegar pelo código:

* `public/`: A porta de entrada do site (`index.php`) e arquivos estáticos (CSS, JS, imagens).
* `src/Core/`: O motor principal (rotas, injeção de dependências, eventos e verificador de atualizações).
* `src/SystemApps/`: Módulos essenciais de administração (login, controle de acessos, instalador).
* `src/Plugins/`: Onde ficam os plugins instalados.
* `themes/`: Onde ficam os temas ativos do site.
* `tests/`: Bateria completa de testes automatizados no PHPUnit.

---

## 📄 Licença

O Domain System é software livre distribuído sob a licença [MIT](LICENSE). Você pode usar, estudar, modificar e aplicar no seu negócio sem pegadinhas.
