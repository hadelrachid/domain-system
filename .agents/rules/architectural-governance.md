# Governança Arquitetural Permanente (DomainSystem OS)

> **Princípio-guia:** *"O DOMAIN-SYSTEM deve crescer em funcionalidades, não em desordem arquitetural."*

Toda alteração, novo recurso ou refatoração no Core OS, plugins ou temas deve respeitar obrigatoriamente estas 5 diretrizes:

1. **Reaproveitar antes de criar**
   - Antes de introduzir qualquer classe, interface, serviço, modal, alerta, fila ou mecanismo novo, verificar se já existe uma abstração equivalente no Core OS ou em módulo autorizado.
   - Na UI administrativa e pública do OS, usar sempre os componentes nativos do sistema (ex.: `MessageToast` e modais estilizados do OS) — **nunca** `window.alert()` ou `window.confirm()` nativos do navegador.

2. **SOLID nas duas escalas (Micro e Macro)**
   - **Microarquitetura:** manter classes coesas (SRP), extensíveis sem reescrita (OCP) e dependentes de abstrações (DIP).
   - **Macroarquitetura (entre plugins):** plugins Ring 3 devem se comunicar exclusivamente via contratos públicos, Container DI e eventos (`EventDispatcher`), nunca por acoplamento rígido a implementações concretas de outro plugin.
   - Desativar ou remover qualquer plugin Ring 3 não pode derrubar o Core OS nem outros módulos independentes.

3. **Compatibilidade de Contratos Públicos**
   - Nunca alterar assinaturas de interfaces públicas (`Contracts/*`) de forma incompatível sem auditar todos os consumidores e testes (preferir parâmetros opcionais ao final ou novos métodos/interfaces segregadas — ISP/LSP).

4. **Resiliência e Idempotência em Fluxos Críticos**
   - Operações de pagamento, despacho de fornecedor, sincronização de rastreio e notificações por e-mail devem ser idempotentes, protegidas contra concorrência (`flock`/claim atômico com lease) e resilientes a falhas transitórias de rede/API (nunca gerar duplicidade de cobrança, pedido ou e-mail).
   - Sempre manter um único ponto de entrada canônico para rotinas de Cron/agendamento, sem locks divergentes.

5. **Rastreabilidade e Regressão**
   - Toda correção relevante deve incluir teste de regressão na suíte `tests/Unit/` (com guarda `core-isolated` quando envolver classes Ring 3) e cumprir integralmente o [release-checklist.md](release-checklist.md) antes de qualquer commit, tag ou push.
