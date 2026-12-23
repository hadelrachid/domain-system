# REGRA PERMANENTE — GOVERNANÇA E INTEGRIDADE ARQUITETURAL DO DOMAIN-SYSTEM

## 1. Princípio fundamental

> *"O DOMAIN-SYSTEM deve crescer em funcionalidades, não em desordem arquitetural."*

Toda implementação deve preservar a arquitetura existente, respeitando SOLID, contratos, interfaces, injeção de dependência, coesão e baixo acoplamento.

## 2. Reutilização obrigatória de abstrações

Antes de criar qualquer classe, serviço, componente, mecanismo ou interface, a IA deve:

1. Investigar se já existe uma solução equivalente no Core OS.
2. Verificar se algum plugin já oferece um contrato apropriado.
3. Verificar se existem eventos, hooks ou serviços reutilizáveis.
4. Avaliar se a solução existente atende integralmente à necessidade.
5. Justificar tecnicamente qualquer nova abstração.

Exemplos: `MessageToast`, modais estilizados do OS (nunca `window.alert()` / `window.confirm()` nativos), contratos, eventos, serviços compartilhados e componentes administrativos.

Não criar mecanismos paralelos sem justificativa arquitetural documentada.

## 3. Integridade dos contratos

- Respeitar interfaces e assinaturas existentes (`Contracts/*`).
- Não contornar contratos por meio de chamadas diretas a implementações concretas.
- Evitar dependências circulares.
- Não introduzir acoplamento indevido entre plugins Ring 3.
- Preservar compatibilidade dos consumidores (preferir parâmetros opcionais ao final ou interfaces segregadas).
- Documentar alterações incompatíveis e seus impactos antes de aplicá-las.

## 4. Governança em duas escalas

Toda auditoria e implementação deve considerar:

- **Microarquitetura:** classes, métodos, responsabilidades (SRP/OCP/LSP/ISP/DIP), interfaces e dependências.
- **Macroarquitetura:** plugins, Core OS isolado (`Pilar 1`), eventos, contratos, fluxos de negócio, resiliência (idempotência, `flock`/claim atômico com lease, ponto único de Cron) e integrações externas.
- Desativar ou remover qualquer plugin Ring 3 não pode derrubar o Core OS nem outros módulos independentes.

## 5. Critérios obrigatórios para alterações

Toda alteração relevante deve apresentar de forma objetiva:

- Problema que pretende resolver e evidências no código existente.
- Arquivos e componentes afetados.
- Contratos utilizados ou modificados e eventuais dependências introduzidas.
- Testes executados e respectivos resultados (cumprindo integralmente o [release-checklist.md](release-checklist.md)).
- Riscos de regressão e justificativa para eventuais novas abstrações.

## 6. Proibição de melhorias sem fundamentação

- Não realizar refatorações meramente estéticas ou reestruturações desnecessárias fora do escopo solicitado.
- Não substituir componentes estáveis apenas por preferência de implementação.
- Toda mudança deve demonstrar benefício técnico concreto, preservação dos contratos e ausência de regressões.

## 7. Validação independente

- Nenhuma implementação deve ser considerada concluída somente porque a IA declara que terminou.
- É obrigatório apresentar evidências verificáveis: `php -l` com zero erros, suíte PHPUnit completa sem filtros (`0 falhas, 0 erros`), verificação `SHA256_DIFFS=0` nos Hubs e commits/tags publicados na ordem estrita dos 3 Pilares.

## 8. Objetivo de longo prazo

O DOMAIN-SYSTEM deve permanecer evolutivo, modular, resiliente e sustentável por muitos anos. Novos plugins e funcionalidades devem poder ser incorporados sem exigir reconstruções desnecessárias do Core ou comprometer módulos existentes.
