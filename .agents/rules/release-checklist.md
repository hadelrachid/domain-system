---
trigger: always_on
description: Checklist obrigatório pré-publicação e ordem de push para os 3 Pilares do DomainSystem
---

# Checklist Obrigatório de Testes e Publicação (DomainSystem — 3 Pilares)

Antes de **qualquer** commit, tag ou push envolvendo `domain-system`, plugins ou temas, cumpra obrigatoriamente todos os 6 gates na ordem abaixo:

1. **Revisão regressiva do `git diff` completo**
   - Inspecionar linha a linha todo `git diff` antes de commitar/taguear, verificando assinaturas de métodos, parâmetros nomeados em factories DI (`Plugin.php`), contratos e efeitos colaterais em ocorrências múltiplas no mesmo arquivo.

2. **Lint completo (`php -l`)**
   - Executar `php -l` em todos os arquivos `.php` criados ou modificados. Zero erros de sintaxe.

3. **Suíte PHPUnit completa (`php phpunit.phar`, SEM filtro de arquivos)**
   - Sempre rodar a suíte inteira (`php phpunit.phar` — todos os 1.100+ testes, incluindo o `PluginControllerWiringSmokeTest`), **nunca** apenas um subconjunto escolhido de arquivos, antes de publicar.
   - Exigir **0 falhas e 0 erros**.

4. **Guarda de isolamento (`core-isolated`)**
   - Todo teste novo em `tests/Unit/` que utilize classes de plugins Ring 3 (`commerce`, `domain_drop`, `academy`, `seo`, `marketplace`, etc.) deve iniciar o `setUp()` com `if (!class_exists(...)) { $this->markTestSkipped(...); }` para o job `Pilar 1: Core OS Isolado` no GitHub Actions não quebrar.

5. **Espelhamento limpo nos Hubs**
   - Sempre usar `robocopy ... /E /XD .git /XF *.txt *.zip .DS_Store` para nunca vazar arquivos temporários de auditoria/exportação nas releases.
   - Fazer `git pull --rebase origin main` nos hubs antes de espelhar/commitar.
   - Conferir **0 divergências** de arquivos `.php`/`.json` entre `src/Plugins/<slug>` e `domain-system-plugins/plugins/<slug>` (e `domain-system-themes/themes/<slug>`).

6. **Ordem estrita de Push no GitHub**
   1. Repositórios dedicados (`plugins-repos/*`, `themes-repos/*`) + tag `vX.Y.Z`
   2. Hubs (`domain-system-plugins`, `domain-system-themes`) + tag `vX.Y.Z`
   3. **Por último:** `domain-system` (`main`), garantindo que o workflow `3 Pilares Integrados` do GitHub Actions já baixe os hubs atualizados.
