# Capítulo 05 — O Despertar da Colmeia (`boot()`, Plugins e Feromônios)

> 🇧🇷 **Português** | [🇺🇸 English version](en/05-awakening-the-hive.md) | [⬅️ Capítulo 04](04-o-almoxarifado-central-e-as-tomadas.md) | [🗂️ Índice](README.md)

> **Arquivos reais dissecados neste capítulo:**  
> `src/Core/Plugin/PluginManager.php` • `src/Core/Plugin/Services/*` • `src/Core/Events/EventDispatcher.php` • `src/SystemApps/*` (7 aplicativos de sistema)

---

## 1. Por Que Plugins Precisam de Hierarquia (Anéis de Proteção)

Em muitos sistemas tradicionais, todos os módulos vivem no mesmo balaio: um plugin de calendário recém-instalado tem exatamente o mesmo nível de confiança que o módulo de login ou o banco de dados. Se o plugin de calendário der um erro fatal, **ele derruba até o painel administrativo** — e você fica trancado para fora do próprio site.

No **Domain System**, o despertar da colmeia segue a mesma lógica dos sistemas operacionais modernos (Linux/Windows): **Anéis de Proteção (*Protection Rings*)**.

![O Despertar da Colmeia: SystemApps, Plugins Ring 3, EventDispatcher (Feromônios) e Disjuntor (Circuit Breaker)](assets/colmeia-plugins-feromonios.jpg)

1. **Guarda Real — `src/SystemApps/` (Anel Interno / Core Protegido):**  
   São os **7 aplicativos vitais** sem os quais o painel não existe: `auth`, `Database`, `installer`, `nav_menus`, `SystemAdmin`, `SystemMonitor` e `SystemUpdater`. Eles acordam primeiro, com prioridade máxima, e não podem ser desativados por acidente.
2. **Operárias de Negócio — `src/Plugins/` (Ring 3 / Espaço do Usuário):**  
   São os módulos de negócio que dão superpoderes ao site (`domain_drop`, `domain_blog`, `commerce`, `academy`, `domain_mail`, `domain_mcp`, `domain_theme_studio`, `store_customizer`, etc.). Eles acordam **depois** da Guarda Real e rodam **sob supervisão do Disjuntor (`CircuitBreaker`)**.

---

## 2. O Maestro que Não Faz Nada Sozinho: `PluginManager` (Padrão Facade)

Se você abrir `src/Core/Plugin/PluginManager.php`, vai notar uma beleza arquitetural do princípio **SRP** (*Single Responsibility Principle*): o `PluginManager` **não** lê ZIP, **não** varre disco e **não** mexe em JSON sozinho. Ele é uma **Fachada (Facade)** que coordena 5 especialistas injetados pelo Almoxarifado (Container):

| Especialista | Responsabilidade Única (SRP) |
| :--- | :--- |
| **`PluginDiscoverer`** | Varre as pastas (`SystemApps/` e `Plugins/`), lê os manifestos `plugin.json` e ignora plugins desarmados pelo Disjuntor antes mesmo de carregar o arquivo PHP. |
| **`PluginBootStack`** | Mantém duas pilhas separadas: a pilha protegida de `SystemApps` e a pilha de `UserPlugins` (Ring 3). |
| **`PluginBootstrapper`** | Executa o boot em 2 fases (`osRegister` → `osBoot`) com isolamento `try/catch` e gancho de shutdown (`handleFatalCrash`). |
| **`PluginStateManager`** | Lê e grava quais plugins estão ativos ou inativos em `config/plugins.json`. |
| **`PluginInstaller`** | Instala, atualiza (com verificação SHA-256) e remove pacotes ZIP com segurança. |

Veja no código real como o `PluginManager` mantém a fronteira entre os Anéis rigorosamente separada:

```php
// src/Core/Plugin/PluginManager.php (linhas 82-88)
public function bootPlugins(): void
{
    $this->bootstrapper->bootPlugins(
        $this->bootStack->getSystemApps(),
        $this->bootStack->getUserPlugins()
    );
}
```

E logo no construtor (`linha 54`), ele já arma o **Quadro de Transferência Automática (QTA / Disjuntor)** para capturar até erros fatais que o `try/catch` comum não pega:

```php
register_shutdown_function([$this->bootstrapper, 'handleFatalCrash']);
```

---

## 3. O Fluxo do Despertar em 2 Fases

```mermaid
flowchart LR
    A["Application boot"] --> B["PluginDiscoverer varre SystemApps"]
    B --> C["PluginDiscoverer varre Plugins Ring 3"]
    C --> D["PluginBootstrapper fase 1 - osRegister"]
    D --> E["PluginBootstrapper fase 2 - osBoot"]
    E --> F["EventDispatcher dispara init e hooks"]
    E -.->|"Falha fatal em Ring 3"| G["CircuitBreaker desarma apenas o plugin"]
```

Por que o boot acontece em **2 fases** (`osRegister` e depois `osBoot`)?
- **Fase 1 (`osRegister`):** cada plugin apenas **se apresenta** — declara quais links do núcleo precisa (`$os->requireLink('core.db')`) e quais eventos quer escutar (`$os->listenHook('router.register')`). Nenhum plugin executa consultas pesadas ainda.
- **Fase 2 (`osBoot`):** agora que o mapa completo de serviços está registrado no Container, cada plugin liga suas fábricas DI e pendura seus ouvintes de eventos.

---

## 4. Os Feromônios da Colmeia: `EventDispatcher` (`src/Core/Events/EventDispatcher.php`)

Como o `DomainCommerce` avisa o `DomainDrop` que um Pix foi pago — ou como o `DomainDrop` avisa o `DomainBlog` que um produto ficou sem estoque — **sem um plugin dar `import` direto no outro?**

Através dos **Feromônios** do **`EventDispatcher`** (apenas **98 linhas de PHP 8.2 puro**!). Ele funciona como um rádio comunicador com dois modos:

### Modo A: `dispatch()` — Aviso de Ação (*Fire and Forget*)
Um módulo grita no rádio: *"Ei colmeia, aconteceu `payment.approved` para o pedido X!"*.  
Quem estiver escutando (`DomainDrop`, `Academy`, `DomainMail`) reage de forma independente. Se o `Academy` não estiver instalado, nada quebra!

```php
// Quem escuta (prioridade menor executa primeiro; padrão = 10)
$dispatcher->addListener('payment.approved', function ($order) {
    // Libera acesso ao curso ou dispara envio
}, 10);

// Quem emite o feromônio
$dispatcher->dispatch('payment.approved', $order);
```

### Modo B: `applyFilters()` — Linha de Montagem em Cadeia
Aqui, um valor entra em uma ponta da esteira e cada plugin interessado pode **enriquecer ou transformar** esse valor antes de devolvê-lo:

```php
// src/Core/Events/EventDispatcher.php (linhas 85-91)
foreach ($this->listeners[$filterName] as $priority => $listenersGroup) {
    foreach ($listenersGroup as $listener) {
        $argsToPass = array_merge([$value], $args);
        $value = call_user_func_array($listener, $argsToPass);
    }
}
return $value;
```

Exemplos reais rodando hoje no Domain System:
- `media.resolve_url` → o **DomainMedia** intercepta URLs externas pesadas e devolve a versão WebP servida direto pelo LiteSpeed (~2 ms);
- `domain_drop.resolve_api_client` → o **Dropship Sandbox** troca o cliente real do AliExpress por um simulador seguro sem tocar no código do `DomainDrop`;
- `domain_mcp.register` → qualquer plugin (`DomainDrop`, `DomainBlog`, `DomainThemeStudio`) pluga suas próprias ferramentas de IA no **DomainMCP**.

---

## 🔍 A Lupa de Auditoria: 3 Achados Reais no Despertar da Colmeia

### 🔎 Achado 1: Trava Anti-Recursão Infinita no `EventDispatcher` (`MAX_RECURSION_DEPTH = 16`)
Imagine que o Plugin A escuta o evento `produto.atualizado` e dispara `estoque.verificado`, e o Plugin B escuta `estoque.verificado` e dispara `produto.atualizado` de volta. Sem proteção, isso gera um **loop infinito** que derruba o PHP em milissegundos!

Em `src/Core/Events/EventDispatcher.php` (linhas 43–49 e 73–78), o núcleo contabiliza a profundidade de cada evento em `$this->dispatchDepth[$eventName]`:

```php
private const MAX_RECURSION_DEPTH = 16;

$depth = ($this->dispatchDepth[$eventName] ?? 0) + 1;
if ($depth > self::MAX_RECURSION_DEPTH) {
    error_log("[EventDispatcher] Recursion depth limit (" . self::MAX_RECURSION_DEPTH . ") reached for event '{$eventName}'.");
    return;
}
```
Se passar de 16 chamadas encadeadas do mesmo evento, o rádio corta o eco automaticamente e registra o aviso no log, salvando a requisição!

### 🔎 Achado 2: Ordem Determinística por Prioridade (`ksort`)
Tanto `dispatch()` quanto `applyFilters()` executam `ksort($this->listeners[$eventName])` antes de iterar. Isso garante que um ouvinte com prioridade `5` (ex.: segurança ou cache) rode **sempre antes** de um ouvinte com prioridade `10` ou `20`, independentemente da ordem alfabética das pastas no servidor Linux ou Windows.

### 🔎 Achado 3: Proteção Contra Auto-Bloqueio de `SystemApps` (`isCore`)
No `PluginManager` (linhas 101–111), os métodos `enable()` e `disable()` checam `if ($this->isCore($pluginName)) return;` antes de tocar em `plugins.json`. Assim, nenhuma requisição malformada ou erro humano consegue desligar o `auth`, `Database` ou `SystemAdmin` pelo painel!

---

## 📌 Resumo em Uma Frase

> *"Separando os módulos em Anéis de Proteção, acordando a colmeia em duas fases sob um Disjuntor automático e trocando mensagens por Feromônios (`EventDispatcher`) com trava anti-loop, dezenas de plugins colaboram sem jamais precisar conhecer o código uns dos outros."*

---

> ⬅️ **Capítulo Anterior:** [Capítulo 04 — O Almoxarifado Central (Container) e as Tomadas (Contracts)](04-o-almoxarifado-central-e-as-tomadas.md)  
> ➡️ **Próximo Capítulo:** [Capítulo 06 — O Porteiro Global (`Router`) e o Despacho da Requisição (`HttpKernel`)](06-o-porteiro-global-e-o-despacho.md)
