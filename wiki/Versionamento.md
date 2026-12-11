# 📐 Política de Versionamento SemVer & Ciclo de Entregas

O ecossistema **Domain System** segue a especificação internacional **Semantic Versioning 2.0.0 (SemVer)**:

$$\text{v} \, \mathbf{X} \, . \, \mathbf{Y} \, . \, \mathbf{Z}$$

Exemplo: **`v2.9.5`**

---

## 🧭 Os Três Níveis de Evolução

| Dígito | Classificação | O que significa na prática | Quando muda | Risco de quebra |
| :---: | :---: | :--- | :--- | :---: |
| **Z** | **PATCH** | **Ajustes e Correções** | Correções de pequenos bugs, melhorias visuais, polimento de telas e ajustes de estabilidade. | **Risco Zero** |
| **Y** | **MINOR** | **Novos Recursos** | Lançamento de novas telas, novas rotas, tabelas de banco e novos recursos sem quebrar nada do que já existia. | **Compatível** |
| **X** | **MAJOR** | **Nova Geração** | Mudanças profundas no motor do sistema (Kernel) que exigem atualização planejada. | **Migração Guiada** |

---

## 🏛️ Versionamento Independente nos Três Pilares

Para evitar que uma melhoria em um plugin force uma nova versão do sistema todo, cada pilar tem sua própria vida:

1. **O Núcleo (`domain-system`):**  
   Controla a versão do sistema operacional (ex: `v2.9.5`). Os módulos vitais do `SystemApps` e os plugins de composição interna (`core: true`) acompanham estritamente essa versão (sincronizados atomicamente via `php tools/bump-version.php X.Y.Z`).
2. **Plugins Agregados (`domain-system-plugins`):**  
   Módulos externos como `domain_drop` (`v2.12.3`), `commerce` (`v2.10.7`), `domain_blog` (`v1.1.1`), `store_customizer` (`v1.0.2`), `seo` (`v2.9.16`) e `academy` (`v2.8.6`) têm seu próprio número de versão.
3. **Temas Agregados (`domain-system-themes`):**  
   Temas visuais como o `rachidd_store` (`v1.0.24`) e o `dropstore_theme` (`v1.0.2`) possuem versionamento próprio independente do núcleo.

---

## 🔒 Como uma Nova Versão é Publicada

1. **Conferência de Versão:**  
   O número da versão é validado via `php tools/bump-version.php --check`, garantindo consistência absoluta entre a tag do Git, `bootstrap.php` (`DS_VERSION`), `composer.json` e todos os 12 manifestos Core `plugin.json`.
2. **Testes Automatizados:**  
   A suíte completa de **1.021 testes no PHPUnit** precisa passar com 100% de sucesso nas 3 matrices paralelas do GitHub Actions.
3. **Pacote Automático:**  
   O envio da tag para o GitHub gera automaticamente o pacote compactado oficial (.zip) assinado com código criptográfico SHA-256 no GitHub Releases.
4. **Atualização no Painel:**  
   O painel administrativo identifica a nova versão e permite aplicar a atualização com 1 clique, fazendo backup preventivo de segurança antes de qualquer alteração.
