# Blueprint Arquitetural — DomainPartners (Portal de Parceiros & Marketplace Curado com Split de Pagamento)

> **Princípio de Governança:** *"O DOMAIN-SYSTEM deve crescer em funcionalidades, não em desordem arquitetural."*
> Todo o módulo nasce como um **Plugin Ring 3 independente (`domain_partners`)**, desativável sem impactar o Core OS (`Pilar 1`), `DomainCommerce`, `DomainDrop` ou `DomainBlog`.

---

## 1. Visão de Negócio

Transformar a **`rachidd.com`** em uma **Vitrine Curada + Motor de Tráfego e Propaganda** (SEO orgânico no `DomainBlog`, YouTube, Pinterest, Google), diversificando o faturamento em **3 frentes**:
1. **Dropshipping internacional** (`DomainDrop` + AliExpress)
2. **Estoque próprio** (`OWN_*` no `DomainDrop`)
3. **Lojas & Vendedores Parceiros (`domain_partners`)** — pessoas físicas (CPF) ou lojistas (CNPJ) que já possuem estoque físico e querem vender e divulgar na vitrine da `rachidd.com`.

### Modelo Comercial
- **Entrada no site:** card dedicado *"Venda na RachidD / Seja Parceiro"* no próprio site (`rachidd.com/parceiros`) e/ou subdomínio dedicado (`parceiros.rachidd.com`).
- **Comissão por venda:** taxa configurável de **20% a 30%** (padrão configurável por categoria ou parceiro individual), cobrada **somente quando houver venda aprovada**.
- **Divisão automática no pagamento (Split):** via **Mercado Pago Marketplace (`application_fee` + OAuth do vendedor)**, no instante em que o cliente paga por PIX ou Cartão:
  - A comissão da RachidD (`20%`–`30%`) cai diretamente na conta Mercado Pago da RachidD;
  - O restante (`70%`–`80%`) cai diretamente na conta Mercado Pago do parceiro;
  - **Proteção fiscal/MEI:** evita recebimento integral de valores de terceiros e elimina bitributação.
- **Mídia leve (zero sobrecarga na Hostinger):** parceiros cadastram **fotos otimizadas** e **vídeos exclusivamente por link externo** (YouTube, Vimeo ou servidores externos compatíveis), sem upload de arquivos MP4 pesados no servidor compartilhado.

---

## 2. Reutilização Obrigatória de Abstrações Existentes (Governança — Seção 2)

Antes de criar qualquer mecanismo novo, o plugin `domain_partners` **DEVE** reaproveitar as abstrações já consolidadas no ecossistema:

| Capacidade | Abstração Existente Reaproveitada | Observação |
| :--- | :--- | :--- |
| **Checkout & Carrinho** | `PurchasableItemResolverInterface` (`DomainCommerce`) | Novo `item_type = 'partner_product'` plugado via hook `commerce.register_item_resolvers`. |
| **Agrupamento por Vendedor** | `SellerAwarePurchasableInterface` (`DomainCommerce`) | O `CartController::groupItemsBySeller()` já agrupa itens por vendedor automaticamente. |
| **Aprovação Financeira** | `PaymentApprovalCoordinator` + evento `payment.approved` | Mesmo fluxo idempotente e com reconciliação já testado. |
| **Notificações & UI Admin** | `MessageToast` + modais estilizados do OS | Zero `window.alert()` / `window.confirm()` nativos. |
| **Acompanhamento do Cliente** | Barra animada de 5 estágios (`/minha-conta`) + 4 e-mails transacionais | Parceiro avança os mesmos 5 estágios (`paid` → `processing` → `shipped` + rastreio → `in_transit` → `delivered`). |
| **Divulgação Editorial** | `DomainBlog` (`product_offer` / `affiliate_offer`) | Artigos de review e guias podem vincular produtos de parceiros e pausar automaticamente se esgotarem (`domain_partners.product.unavailable`). |

---

## 3. Arquitetura SOLID (Micro & Macro)

### Contratos Públicos (`src/Plugins/domain_partners/Contracts/`)
- `PartnerRepositoryInterface`: CRUD de lojistas/parceiros (dados cadastrais, status `pending_approval` / `active` / `suspended`, comissão `%`, credenciais OAuth Mercado Pago criptografadas).
- `PartnerProductRepositoryInterface`: CRUD de produtos do parceiro (título, descrição, variações/preços, estoque, fotos, `video_url` externo YouTube/Vimeo, status de curadoria `pending_review` / `published` / `paused` / `rejected`).
- `SplitPaymentAccountProviderInterface`: resolve o `collector_token` / `application_fee` para o gateway Mercado Pago Marketplace sem acoplar o `DomainCommerce` ao banco do `domain_partners`.

### Isolamento de Segurança
- **Curadoria obrigatória:** nenhum produto cadastrado por parceiro vai ao ar direto na vitrine (`rachidd_store`) sem aprovação explícita do administrador (`status: pending_review` → `published`).
- **Isolamento por tenant/vendedor:** cada parceiro enxerga e edita exclusivamente seus próprios produtos e seus próprios pedidos (verificação estrita de `partner_id` em toda rota).
- **Vídeos externos sanitizados:** validação de domínio permitido (`youtube.com`, `youtu.be`, `vimeo.com`, etc.) — sem armazenamento de vídeos pesados em disco.
- **Proteção contra quebra de contratos:** o `MercadoPagoGateway` no `DomainCommerce` recebe os parâmetros de Split (`application_fee` + token do vendedor) por **contexto opcional** (DTO/array de metadados), mantendo 100% intactas as assinaturas atuais de `PaymentGatewayInterface`.

---

## 4. Fluxo Operacional de Ponta a Ponta

1. **Cadastro do Parceiro:** pessoa ou lojista acessa o card *"Venda Conosco"* (`/parceiros` ou `parceiros.rachidd.com`), preenche CPF/CNPJ, dados de contato/endereço, aceita os termos (comissão 20%–30%) e conecta sua conta Mercado Pago via OAuth.
2. **Aprovação da Conta:** administrador aprova o parceiro no painel do DomainSystem.
3. **Cadastro de Produtos:** parceiro cadastra seus produtos (fotos, link de vídeo YouTube/Vimeo, variações, estoque e preço final) → entra em fila de curadoria (`pending_review`).
4. **Curadoria & Propaganda:** administrador aprova o produto para a vitrine (`rachidd_store`) e pode gerar artigo SEO no `DomainBlog` para atrair tráfego orgânico.
5. **Venda & Split Automático:** cliente compra na `rachidd.com` → Mercado Pago divide automaticamente (`20%`–`30%` RachidD / `70%`–`80%` Parceiro) → `payment.approved` notifica o parceiro por e-mail/painel.
6. **Expedição & Rastreio:** parceiro separa o pacote, cola o código de rastreio dos Correios/transportadora no painel e avança o status (1 a 5), atualizando automaticamente a barra do cliente em `/minha-conta` e disparando os e-mails transacionais.

---

## 5. Plano de Implementação em Fases

- **Fase 1 — Validação Piloto (Zero código novo):** cadastrar 1 ou 2 parceiros pilotos usando o módulo de **Estoque Próprio** (`DomainDrop v2.23.20`) + artigos do `DomainBlog` para validar demanda e taxa de conversão.
- **Fase 2 — Plugin `domain_partners` (Cadastro, Curadoria & Vitrine):** cadastro público de parceiros, painel do parceiro para subir produtos (fotos + link YouTube/Vimeo), fila de aprovação admin e exibição na vitrine via `PurchasableItemResolverInterface`.
- **Fase 3 — Split de Pagamento Mercado Pago Marketplace:** fluxo OAuth para conectar conta Mercado Pago do parceiro e envio de `application_fee` (20%–30%) no checkout PIX/Cartão.
- **Fase 4 — Painel de Expedição do Parceiro & Subdomínio `parceiros.rachidd.com`:** tela dedicada para o parceiro atualizar status/rastreio dos próprios pedidos, relatórios de comissão e apontamento opcional de subdomínio.

---

## 6. Critérios de Aceitação & Testes Obrigatórios

- Guarda `core-isolated`: Core OS e testes do Pilar 1 continuam 100% verdes sem o plugin `domain_partners`.
- Testes unitários de:
  - Cálculo exato do Split (`20%` e `30%` em centavos, sem erro de arredondamento);
  - Isolamento de permissão (Parceiro A nunca acessa/edita produto ou pedido do Parceiro B);
  - Curadoria obrigatória (produto novo nunca nasce `published`);
  - Sanitização de links externos de vídeo (bloqueio de `javascript:` / URLs maliciosas).
- Cumprimento integral dos **6 Gates** de `.agents/rules/release-checklist.md`.
