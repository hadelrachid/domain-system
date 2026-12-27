# Contrato Permanente — Rastreamento Oficial AliExpress Dropshipping (IOP)

> **Status:** Obrigatório e validado em produção (`ORD_20261222160717_2a0027` / `#8216808987679708` → `NN502357195BR`, `in_transit`).
> **Interface formal (ISP / DIP):** `DomainSystem\Plugins\domain_drop\Contracts\AliExpressOrderTrackingReaderInterface`

---

## 1. Por que este contrato existe

A AliExpress Open Platform (IOP/TOP) mantém múltiplos endpoints legados com nomes parecidos. Em produção real, chamar apenas `aliexpress.ds.order.get` ou `aliexpress.logistics.ds.trackinginfo.query` faz pedidos **já postados e em trânsito** ficarem presos silenciosamente em `awaiting_code`, porque:

1. `aliexpress.logistics.ds.trackinginfo.query` exige que o código `logistics_no` já seja conhecido previamente.
2. `aliexpress.ds.order.get` é um nome legado que pode retornar resposta incompleta/vazia dependendo da conta e região, enquanto o endpoint documentado em `dropshiper.docx` é `aliexpress.trade.ds.order.get`.
3. O endpoint oficial de rastreio em chamada única é **`aliexpress.ds.order.tracking.get`**, que exige **apenas `ae_order_id` + `language`** e retorna o código de rastreio (`mail_no`), transportadora e histórico completo de eventos.

---

## 2. Hierarquia Obrigatória de Consulta (Respeitada via Interface)

Toda implementação de cliente AliExpress no `DomainDrop` **DEVE** implementar `AliExpressOrderTrackingReaderInterface`, respeitando a ordem estrita abaixo em `AliExpressTrackingProvider::fetchTracking()`:

| Prioridade | Constante do Contrato | Endpoint IOP | Entrada Mínima | Papel |
| :---: | :--- | :--- | :--- | :--- |
| **1 (Primária)** | `ENDPOINT_ORDER_TRACKING` | `aliexpress.ds.order.tracking.get` | `ae_order_id`, `language` (`pt_BR`) | Descobre `mail_no`, `carrier_name`/`cp_name`, `cp_website_url`, `eta_time_stamps` e `detail_node_list` em **1 chamada**. |
| **2 (Fallback)** | `ENDPOINT_ORDER_GET` | `aliexpress.trade.ds.order.get` | `single_order_query: {"order_id": "..."}` | Fallback oficial para extrair `logistics_info_list[0].logistics_no` se a Prioridade 1 não retornar dados. |
| **3 (Legado)** | `ENDPOINT_ORDER_GET_LEGACY_FALLBACK` | `aliexpress.ds.order.get` | `single_order_query: {"order_id": "..."}` | Fallback retroativo caso alguma conta antiga ainda responda no método anterior. |
| **4 (Complemento)** | — | `aliexpress.logistics.ds.trackinginfo.query` | `logistics_no`, `out_ref`, `service_name`, `to_area` | Usado apenas quando `tracking_code` já existe e os endpoints acima não retornaram eventos. |

---

## 3. Fluxo Automático de Notificação ao Cliente

Quando `AbstractTrackingContainer::syncShipment()` (seja via botão manual ou via cron automático `/dropship/cron-tick` → `syncPendingShipments(20)`) detecta mudança de estado ou descoberta do `tracking_code`:

1. Dispara o hook `domain_drop.tracking.updated`.
2. O listener em `src/Plugins/domain_drop/Plugin.php` atualiza `dropship_orders` (`tracking_code` + `status`).
3. Se `previous_status` era `awaiting_code` (ou vazio) e `tracking_code` foi localizado → envia automaticamente o e-mail **Etapa 3 de 4** (`DropshipCustomerNotificationService::notifyOrderShipped()`).
4. Se `status === 'delivered'` (e não era `delivered`) → envia automaticamente o e-mail **Etapa 4 de 4** (`DropshipCustomerNotificationService::notifyOrderDelivered()`).

---

## 4. Proteção contra Regressões

- **Contrato em código:** `src/Plugins/domain_drop/Contracts/AliExpressOrderTrackingReaderInterface.php`
- **Teste unitário obrigatório:** `tests/Unit/AliExpressOrderTrackingGetTest.php` (valida a implementação da interface, as constantes oficiais de endpoint e o parsing de `mail_no` + `detail_node_list`).
