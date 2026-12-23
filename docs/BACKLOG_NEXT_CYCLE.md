# Backlog do Próximo Ciclo — DomainSystem

Itens registrados pelo operador para execução com **Ciclo de Auditoria + Revisão + Release Checklist**:

1. **DomainMCP — Zero `alert()` / `confirm()` nativos do navegador**
   - Substituir todos os avisos/confirmações nativos de JavaScript em `src/Plugins/domain_mcp/views/admin/` pelo sistema unificado de notificações **`MessageToast`** e diálogos modais assíncronos (`OK` / `Sim` / `Não` / `Cancelar`) do DomainSystem OS.
   - *(Regra geral: auditar também os demais plugins para garantir 100% de uso do `MessageToast` / modais do OS em vez de `alert()`/`confirm()`/`prompt()` nativos.)*

2. **DomainDrop — Sanitizar marcação Markdown na `<meta name="description">`, JSON-LD e Feed XML**
   - Remover símbolos literais de Markdown (`**`, `__`, `###`, `- `) em `MerchantFeedItemBuilder::sanitizeDescription()` para que produtos com descrição em Markdown (ex.: `#1299`, `#1284`) tenham meta description e feed Google Shopping 100% limpos.

3. **Passo 4 — DomainBlog**
   - Publicar novos reviews/guias usando os 6 novos blocos editoriais + bloco de Afiliados; e/ou implementar [BLUEPRINT_DOMAIN_BLOG_DEMAND_PRESENCE.md](BLUEPRINT_DOMAIN_BLOG_DEMAND_PRESENCE.md).

4. **DomainDrop — Auxílio de Foto Limpa para Google Merchant Center (Modal 🖼️ Fotos)**
   - Adicionar orientação visual / alerta rápido no modal **🖼️ Fotos** (e/ou ação de promover foto limpa para capa) lembrando o operador de evitar bordas/faixas promocionais na Foto #1 (capa principal) para aprovação no Google Shopping sem reprovação por *"Sobreposição promocional na imagem"*.

5. **Manual do Plugin `DomainDrop` (Descoberto Automaticamente pelo Help Geral do OS)**
   - Documentar diretamente no **Manual do `DomainDrop`** (para ser detectado e exibido automaticamente pelo Manual/Help Geral do DomainSystem OS) as boas práticas operacionais descobertas na prática:
     - Padrão de imagens limpas na capa (#1) para o Google Merchant Center + ativação de *Melhorias automáticas de imagem*;
     - Configuração do Auto Pay AliExpress + Mercado Pago + Crons (`dispatch_orders.php`, `sync_tracking.php`, `check_supplier_health.php`, `reconcile_fulfillment.php`);
     - Uso da Sentinela 12h (aba *Atenção / Prontos para Excluir*).

6. **DomainPartners — Portal de Parceiros & Marketplace Curado com Split de Pagamento (20%–30%)**
   - Blueprint completo em [BLUEPRINT_DOMAIN_PARTNERS_MARKETPLACE.md](BLUEPRINT_DOMAIN_PARTNERS_MARKETPLACE.md).
   - Card *"Venda na RachidD / Seja Parceiro"* no site (`/parceiros` e/ou subdomínio `parceiros.rachidd.com`) para pessoas físicas ou lojistas cadastrarem produtos, fotos e vídeos via link externo (YouTube/Vimeo), com curadoria admin, comissão de 20% a 30% por venda e divisão automática via **Mercado Pago Split (`application_fee`)**.
