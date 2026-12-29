# Roadmap de Evolução UX — Sidebar, Dashboard Principal & Manuais (DomainSystem OS)

Plano incremental (1 plugin / etapa por vez, com revisão e testes completos em cada entrega) para consolidar o Cockpit administrativo do **DomainSystem OS** em nível SaaS comercial.

---

## 1. Reorganização da Régua de Menus (Sidebar em 5 Grupos)

Substituir a lista vertical plana (~22 itens misturados) em `themes/admin/layout.php` por **5 grupos com títulos discretos e recolhíveis**, 100% retrocompatível com plugins existentes:

1. **🏠 Principal**
   - `Dashboard` (Cockpit unificado com cards/KPIs dos plugins ativos)
2. **🛒 Loja & Vendas**
   - `DomainDrop`, `DomainCommerce`, `Identidade da Loja (Store Customizer)`, `Sandbox Dropship` *(quando ativo)*
3. **✍️ Conteúdo & Crescimento**
   - `Blog (DomainBlog)`, `Páginas`, `Biblioteca de Mídia (DomainMedia)`, `Academy`, `SEO`, `Idiomas (MultiLang)`
4. **🧩 Aparência & Extensões**
   - `Temas`, `Menus`, `Módulos (Plugins)`, `Loja de Plugins`, `Loja de Temas`
5. **⚙️ Sistema & Suporte**
   - `Configurações`, `DomainMail (SMTP)`, `Usuários`, `Controle de Acessos (ACL)`, `Supervisão`, `Atualizações`, `MCP (IA)`, `Shortcodes`, `Central de Manuais (DomainManual)`

### Regras de Arquitetura
- Suporte opcional à chave `'group' => 'main' | 'commerce' | 'content' | 'appearance' | 'system'` no hook `admin.menu`.
- Fallback automático por rota (`/admin/...`) no `layout.php` para plugins que não declararem `group`.
- Quando `domain_manual` estiver ativo, ocultar automaticamente o item legado **"Manual de Instruções"** (`/admin/manual`) para evitar duplicidade.

---

## 2. Dashboard Principal — Interface Unificada de Widgets por Plugin

Evoluir o **Dashboard Principal (`/admin`)** para que cada plugin ativo possa plugar um **card/widget padronizado** (KPIs + status + atalho rápido), construído de forma incremental (1 plugin por vez):

- **`DomainCommerce`:** faturamento do mês, pedidos pagos/pendentes, último checkout.
- **`DomainDrop`:** produtos na Fila de Supervisão (`draft`), pedidos aguardando despacho/rastreio, saúde do fornecedor.
- **`DomainBlog`:** artigos publicados/rascunhos, visualizações e atalho `+ Novo Artigo`.
- **`DomainMail`:** status SMTP (Configurado / Pendente), últimos envios e taxa de entrega.
- **`Store Customizer`:** tema ativo, paleta atual (Claro/Escuro) e atalho para personalizar vitrine.
- **`DomainManual`:** progresso da documentação (`X/Y` plugins documentados) e atalho para a Central.
- **`SEO` / `Analytics` / `MultiLang`:** resumo de indexação, visitas recentes e idiomas ativos.

---

## 3. Roteiro Diário de Manuais no `DomainManual` (1 Plugin por Dia)

Criar e revisar cada tutorial no editor visual em blocos (`/admin/manuals`) com textos claros, prints de tela, checklist e espaço para vídeo do YouTube — e ao final gerar o pacote oficial via **⬇ Exportar JSON**:

- [x] **Dia 1:** `store_customizer` *(manual base criado + v1.3.2)*
- [x] **Dia 2:** `domain_mail` *(manual oficial adicionado no `DomainManual v1.0.2` com sync não-destrutivo)*
- [ ] **Dia 3:** `domain_drop` (OAuth AliExpress, mineração, Fila de Supervisão, preços, despacho, rastreio e Sentinela)
- [ ] **Dia 4:** `domain_blog` (Editor em blocos, Markdown, cards de oferta, vídeo, Schema.org e SEO)
- [ ] **Dia 5:** `commerce` (Mercado Pago Pix/Cartão, PayPal, Stripe, webhooks e reconciliação)
- [ ] **Dia 6:** `multilang` (Idiomas, traduções e conversão de moedas)
- [ ] **Dia 7:** `domain_media` (Biblioteca de mídia e otimização de imagens)
- [ ] **Dia 8:** `seo` & `marketplace` (Metadados, Sitemap, Loja oficial e integridade SHA-256)
- [ ] **Dia 9:** `domain_mcp` (Integração com assistentes de IA via MCP)
- [ ] **Dia 10:** Manuais do **Sistema Base (Core OS)** (Instalação, Temas, Menus, Usuários/ACL, Atualizações e Supervisão)

---

## 4. Melhoria do Detector de Robôs vs. Pessoas Reais (`DomainDrop` / `Analytics`)

Tornar a aba **Pessoas Reais** da *Trilha de Interações Recentes* muito mais fiel, eliminando falsos positivos de crawlers disfarçados de Chrome:

- [ ] **Faixas de IP de Crawlers Conhecidos:** classificar automaticamente como **Robôs / SEO** faixas oficiais de busca e cloud (ex.: `2001:4860::/32` do Google, Bingbot, Meta/OpenAI/ByteSpider, AWS/GCP/Azure datacenters).
- [ ] **Sinal de Execução Real de Navegador (JS Beacon):** exigir interação real de navegador (beacon JS assíncrono / scroll / tempo na página) para marcar como **Visitante Humano**, rebaixando requisições HTTP secas (scrapers com proxy residencial que não executam JS) para **Robôs / SEO**.
- [ ] **Detecção de Rajada Distribuída:** sinalizar acessos em rajada a múltiplos produtos em poucos segundos sem sessão/cookie ou vindos de proxies fora do idioma da loja.
- [ ] **Exclusão do IP do Administrador:** opção para ignorar automaticamente o próprio IP/sessão logada de `admin` nos relatórios de leads/visitantes.

---

## 5. Expansão Futura — Conector Shopee Affiliate Open API (Brasil)

- [ ] Criar plugin/conector oficial usando a **Shopee Affiliate Open API (GraphQL + SHA-256, gratuita)** com `AppId` e `Secret` criptografados (AES-256-GCM).
- [ ] Busca de produtos em alta em R$, comissões, avaliações e geração automática de links curtos de afiliado.
- [ ] Integração direta com Cards de Oferta do `DomainBlog` (artigos de review convertendo na Shopee) e vitrine de ofertas.

---

## 6. Exclusão de Temas Inativos no Gerenciador (`/admin/themes`)

- [x] Exibir o botão **Excluir** em [themes_panel.php](file:///d:/xampp/htdocs/domain-system/themes/admin/themes_panel.php) para qualquer tema **inativo** (inclusive temas empacotados em `src/Plugins/flextheme/themes/`), mantendo bloqueio apenas para o **tema ativo no ar** e temas internos vitais (`admin`, `manager`, `subscriber`, `user`, `default`).
- [x] Atualizar `AdminController::deleteTheme()` para validar no servidor se o tema é o ativo no ar (`$this->themeActivator->getActiveTheme()`) e suportar exclusão tanto em `/themes/<slug>` quanto em `src/Plugins/*/themes/<slug>`.



