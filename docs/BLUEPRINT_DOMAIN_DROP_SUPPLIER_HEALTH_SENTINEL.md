# Blueprint — Sentinela de Saúde de Fornecedor no DomainDrop (12h + Pausa Automática + Alerta Vermelho)

> **Status:** Planejado (pronta para implementação na próxima sessão)  
> **Escopo:** Plugin `domain_drop` (Ring 3) — sem acoplamento no Core OS  
> **Origem:** Proteção contínua de catálogo e conformidade com o Google Merchant Center

---

## 1. Objetivo

Evitar que produtos minerados que saíram do ar no AliExpress (página não encontrada / anúncio removido) ou zeraram completamente o estoque continuem visíveis na vitrine e no feed do Google Shopping (`/feed/google-shopping.xml`), gerando vendas impossíveis de despachar ou reprovações no Merchant Center.

---

## 2. Arquitetura Proposta (Aproveitando o Motor Existente)

1. **Ciclo Automático a cada 12 horas (`cronTick()` + `ProductPriceSyncService`):**
   - Reaproveita o `ProductPriceSyncService` já conectado ao `DropshipFrontController::cronTick()` com throttle dedicado de **12 horas** (`43200s`), processando o catálogo em lotes leves para não pesar na hospedagem compartilhada.
   - Avalia apenas produtos de dropshipping (`status = 'published'`, ignorando produtos próprios `OWN_*`).

2. **Detecção Factual (Zero Falso Positivo):**
   - **Erro de rede/timeout temporário** (`cURL timeout`, `HTTP 5xx`): **NÃO pausa** o produto — apenas incrementa um contador de falhas transitórias (`supplier_health_consecutive_failures`) para nunca derrubar o catálogo por instabilidade momentânea da API.
   - **Produto removido / offline / 404 confirmado** ou **estoque zerado em todas as variantes (`total_stock === 0`)**:
     - Pausa automaticamente o produto (`status = 'paused'`), retirando-o imediatamente da vitrine e do `/feed/google-shopping.xml` (sem gerar 404 brusco no SEO).
     - Registra em `attributes`:
       - `supplier_health`: `'offline'` | `'out_of_stock'` | `'ok'`
       - `supplier_health_reason`: motivo factual retornado pela API
       - `supplier_health_checked_at`: timestamp ISO-8601 UTC
       - `supplier_auto_paused`: `true`

3. **Destaque Visual no Painel Administrativo (`/admin/dropship`):**
   - Produtos com `supplier_health` em `'offline'` ou `'out_of_stock'` exibem:
     - **Contorno/borda vermelha destacada** no card/linha do catálogo admin;
     - **Badge explícito:** `🔴 Fornecedor Offline — Pronto para Excluir` ou `🔴 Estoque Zerado — Pausado`;
     - Filtro rápido no admin **"⚠️ Atenção / Prontos para Excluir"** + botões de ação direta (**Reverificar**, **Reativar** ou **Excluir**).

4. **Recuperação Automática (Opcional/Segura):**
   - Caso o administrador clique em **Reverificar** e o fornecedor volte com estoque válido, limpa o alerta vermelho (`supplier_health = 'ok'`) permitindo republicação imediata.

---

## 3. Critérios de Aceitação (PHPUnit)

1. Timeout de rede na API **não** pausa produto publicado.
2. Retorno factual de produto removido/offline pausa automaticamente (`status = 'paused'`), marca `supplier_health = 'offline'` e remove o item do feed Google Shopping.
3. Retorno factual de estoque zerado em todas as variantes pausa automaticamente e marca `supplier_health = 'out_of_stock'`.
4. Produtos próprios (`OWN_*`) nunca são tocados pela sentinela de fornecedor externo.
5. Todos os testes novos em `tests/Unit/` possuem guarda `core-isolated` (`class_exists()` / `markTestSkipped()`).
