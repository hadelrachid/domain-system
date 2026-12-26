# Roteiro de Desenvolvimento — Domain System (v2.9.19)

Este documento acompanha passo a passo o crescimento do **Domain System**. Nosso objetivo é simples: manter o sistema leve, modular, fácil de entender e coberto por testes automatizados em PHP 8.2+.

---

## 🟢 Etapa 1: Estrutura Base e Segurança (Concluída)

* [x] **Tratamento Seguro de Falhas:** Captura centralizada de erros para que falhas em pequenos módulos nunca derrubem o site inteiro.
* [x] **Gravação Segura de Configurações (`AtomicJsonStore`):** Gravação com bloqueio de arquivo (`LOCK_EX`) para evitar que dados se corrompam em acessos simultâneos.
* [x] **Doutor do Banco de Dados (`SchemaDoctorInterface`):** Verificação e autocura de tabelas tanto em SQLite quanto em MySQL.
* [x] **Injeção de Dependências Descomplicada:** Código limpo e desacoplado, sem variáveis globais escondidas.
* [x] **Controle de Acessos:** Perfis e permissões ajustáveis pelo painel, com proteção contra CSRF e suporte a dois fatores (2FA).
* [x] **Instalador Visual:** Assistente passo a passo para criar o primeiro usuário e configurar o banco de dados em segundos.

---

## 🟢 Etapa 2: Construtor Visual e Atualizador do Sistema (Concluída)

### 2.1. Flex Builder (Editor Visual de Páginas)
- [x] **Montagem por Blocos:** Cabeçalhos, rodapés e seções montados arrastando blocos visuais na tela.
- [x] **Visualização em Tempo Real:** O que você vê no editor é exatamente o que o visitante vê no navegador.
- [x] **Design Adaptável (Desktop, Notebook, Tablet e Celular):** Ajuste fino de quais blocos aparecem em cada tamanho de tela.
- [x] **Seções Vinculadas a Páginas:** Conexão simples entre seções e modelos de página (`home.php`, `sobre.php`).

### 2.2. Sistema de Atualização do Núcleo (`SystemUpdater`)
- [x] **Atualizações Seguras pelo GitHub:** O sistema localiza novas versões, confere a impressão digital do arquivo (SHA-256) e instala sem perder suas configurações.
- [x] **Cópia de Segurança Prévia:** Backup automático antes de qualquer atualização.

---

## 🟢 Etapa 3: Escola Online e Pagamentos (Concluída)

### 3.1. Portal do Aluno (Academy LMS)
- [x] **Área de Membros Amigável:** Cadastro, login fácil, painel com aulas assistidas e barra de progresso.
- [x] **Vídeos, Textos e Apostilas em PDF:** Leitor de PDF leve integrado na própria aula, sem travar o celular do aluno.
- [x] **Certificados Automáticos:** Geração de certificado em PDF quando o aluno conclui o curso.

### 3.2. Pagamentos sem Complicação (DomainCommerce)
- [x] **Mercado Pago com Pix na Tela:** QR Code instantâneo com conferência em segundo plano e liberação imediata.
- [x] **Cartão em até 12x:** Suporte a parcelamento e opção de dividir o valor em 2 cartões diferentes.
- [x] **PayPal:** Para vender cursos ou produtos para quem mora fora do Brasil.
- [x] **Integração com Plataformas de Afiliados:** Alunos matriculados na hora via webhooks da Hotmart, Eduzz, Monetizze e ClickBank.

---

## 🟢 Etapa 4: Dropshipping Internacional com AliExpress (Concluída)

- [x] **Conexão Oficial com o AliExpress:** Conexão nativa para consultar produtos, calcular frete internacional e criar pedidos.
- [x] **Vitrine com Ofertas 24 Horas:** Seleção diária de itens em estoque nacional com frete rápido e conversão automática de dólar para real com sua margem de lucro.
- [x] **Área do Cliente (`/minha-conta`):** Rastreio de encomendas em 5 etapas e abertura de chamados com envio de fotos.
- [x] **Painel de Atendimento:** Central com botão de tradução rápida de mensagens para fornecedores internacionais.

---

## 🟢 Etapa 5: Alinhamento Oficial AliExpress & Resiliência OAuth (Concluída na v2.8.3)

- [x] **Alinhamento com Manuais Oficiais do AliExpress:** Consultas padronizadas seguindo as especificações da plataforma (`dropshiper.pdf` e `categoria-e-atributos.pdf`).
- [x] **Fotos Corretas e Sem Erros 404:** Fim de imagens trocadas na vitrine e garantia de links sempre válidos.
- [x] **OAuth 2.0 Estável:** Conexão persistente no painel, inclusive em servidores compartilhados com proxies HTTPS.
- [x] **Suíte com 764 Testes Automatizados:** Mais de 4.600 asserções validadas pelo PHPUnit no GitHub Actions.

---

## 🟢 Etapa 6: A Arquitetura dos Três Pilares & Catraca do Cockpit (Concluída na v2.8.4)

- [x] **Núcleo Super Leve:** O repositório central (`domain-system`) focado apenas no Cockpit OS e infraestrutura vital.
- [x] **Repositório de Extensões ([domain-system-plugins](https://github.com/hadelrachid/domain-system-plugins)):** Módulos de negócio com versionamento próprio.
- [x] **Repositório de Temas ([domain-system-themes](https://github.com/hadelrachid/domain-system-themes)):** Temas desacoplados, começando pelo `rachidd_store` v1.0.0.
- [x] **Atualizador Estilo WordPress:** Notificações no sininho e botão "Atualizar Agora" para cada extensão direto pelo painel de controle.
- [x] **Catraca Estrita no Cockpit (v2.8.4):** Bloqueio imediato de contas não-administrativas no login do admin, preservação de rotas e sincronização de permissões em tempo real.
- [x] **Inteligência no Atualizador de Extensões (v2.8.5):** Botão desabilitado com estado "Atualizado" quando a versão mais recente já estiver instalada e proteção contra chamadas redundantes.
- [x] **Resiliência do Disjuntor e Tolerância a Duplicatas (v2.8.6):** Proteção contra duplicidade de namespaces no carregador de plugins e normalização de URLs no retorno de emergência.

---

## 🟢 Etapa 7: Auditoria SOLID, DomainDrop v2.10.21, DomainCommerce v2.8.8 & Performance (Concluída na v2.9.3)

- [x] **Decomposição SRP no DomainDrop (`v2.10.21`):** Desidratação de `DropshipAdminController` (-953 linhas) em controladores especializados (`DropshipOAuthAdminController`, `DropshipMediaAdminController`, `DropshipOrderAdminController`) e delegação de `ProductMiningService` (-264 linhas) para `ProductAssemblyLine` e `LinkProductScraperService`.
- [x] **Variações Elétricas, SEO & Abas Markdown:** Suporte nativo a voltagem (`127V`, `220V`, `Bivolt`), cores e tamanhos; título e subtítulo editáveis para Google Ads/SEO; observação pré-compra e abas estilo AliExpress (*Avaliações*, *Detalhes*, *Informações Gerais*, *Loja*, *Semelhantes*).
- [x] **Interface Reativa sem Bloqueios:** Classe unificada `MessageToast` com confirmação assíncrona (`MessageToast.confirm()`) em glassmorphism (zero `alert`/`confirm` nativos) e salvamento de preços via AJAX (`JsonResponse`).
- [x] **Homologação do DomainCommerce (`v2.8.8`):** Verificação estrita de pares SSL (`CURLOPT_SSL_VERIFYPEER => true`, `CURLOPT_SSL_VERIFYHOST => 2`) em Mercado Pago, PayPal e Stripe; tipagem estrita de `CommerceSettingsInterface` no `WebhookController`; credenciais do Mercado Pago (Sandbox/Orders) validadas em tempo real.
- [x] **Performance de Elite & Testes:** **827 testes automatizados no PHPUnit** e desempenho medido em produção de **97% Mobile / 94% Desktop** no Google PageSpeed Insights.

---

## 🟢 Etapa 8: Blindagem Ring 0, Loja Híbrida (`OWN_*`), White-Label & Portal Editorial (Concluída na v2.9.5)

- [x] **Blindagem do Núcleo Ring 0 (`v2.9.5`):** Auditoria em 2 ciclos cobrindo `ErrorRenderer`, `CsrfMiddleware`, `Request` (10 MB cap), `Router`, `CircuitBreaker` (anti-DoS), `Container` (anti-ciclo), `EventDispatcher` (limite de recursão) e `OsRuntime` (isolamento Ring 3).
- [x] **Estoque Próprio Físico Híbrido (`DomainDrop v2.12.3`):** Cadastro de produtos próprios (`OWN_*`) convivendo com Dropshipping AliExpress, baixa automática de estoque no `payment.approved`, bloqueio de despacho AliExpress para `OWN_*` e controle de categorias visíveis na vitrine.
- [x] **Google Merchant Listings & PageSpeed 100 (`SEO v2.9.16` + `RachidD Store v1.0.24`):** Schema.org com política de devolução CDC 7 dias, `OfferShippingDetails`, reviews reais e nota **100% Mobile / 100% Desktop** em produção.
- [x] **White-Label & Portal Editorial (`Store Customizer v1.0.2`, `DropStore Theme v1.0.2`, `DomainBlog v1.1.1`):** Loja 100% personalizável e motor de blog/landing pages em blocos (OCP) com categorias, UTM automático e sitemap.
- [x] **CI Paralela & Bumper Atômico (`tools/bump-version.php`):** **1.021 testes (6.493 asserções)** no PHPUnit rodando em 3 matrices paralelas no GitHub Actions.

---

## 🔵 Etapa 9: Próximos Passos (Planejamento Futuro)

- [ ] **Integração Auto-Pay PayPal PJ no AliExpress:** Finalização da liquidação automática de ordens internacionais após aprovação cadastral da conta PJ.
- [ ] **Cálculo de Frete Correios / Melhor Envio para Estoque Próprio (`OWN_*`):** Cotação dinâmica de PAC/SEDEX por CEP para itens físicos próprios.
- [ ] **Hardening P1 de Cabeçalhos & Rate Limit:** `SecurityHeadersMiddleware`, `RateLimitMiddleware` nativo e validador estrito de host em `SafeRedirectValidator`.
- [ ] **Espaço de Dúvidas & Caderno de Anotações no Academy LMS:** Fórum leve por aula e anotações pessoais durante os vídeos.

---

## 🤝 Quer trocar uma ideia sobre o projeto?

O roadmap é aberto e feito para resolver necessidades da vida real. Se você tem sugestões, encontrou algo para melhorar ou quer contribuir com código:
1. Abra uma **Issue** ou discussão no GitHub: [https://github.com/hadelrachid/domain-system](https://github.com/hadelrachid/domain-system)
2. Mande um e-mail para mim: `hadelrachid@gmail.com`
3. Fique à vontade para mandar um Pull Request!
