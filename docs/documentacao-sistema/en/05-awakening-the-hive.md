# Chapter 05 — Awakening the Hive (`boot()`, Plugins & Pheromones)

> 🇺🇸 **English** | [🇧🇷 Versão em Português](../05-o-despertar-da-colmeia.md) | [⬅️ Chapter 04](04-the-central-warehouse-and-wall-sockets.md) | [🗂️ Index](README.md)

> **Real source files inspected in this chapter:**  
> `src/Core/Plugin/PluginManager.php` • `src/Core/Plugin/Services/*` • `src/Core/Events/EventDispatcher.php` • `src/SystemApps/*` (7 core system apps)

---

## 1. Why Plugins Need Hierarchy (Protection Rings)

In many traditional CMS platforms, every extension lives in the exact same trust bucket: a freshly installed calendar widget runs with the same privileges as authentication and database drivers. If that widget throws a fatal error, **it takes down the admin panel too** — locking you out of your own site.

In **Domain System**, awakening the hive follows the same principle as modern operating systems (Linux/Windows): **Protection Rings**.

![Awakening the Hive: SystemApps, Ring 3 User Plugins, EventDispatcher Pheromones, and Circuit Breaker](../assets/colmeia-plugins-feromonios.jpg)

1. **The Royal Guard — `src/SystemApps/` (Inner Protected Ring):**  
   The **7 vital system applications** required for the platform to function: `auth`, `Database`, `installer`, `nav_menus`, `SystemAdmin`, `SystemMonitor`, and `SystemUpdater`. They boot first with top priority and cannot be accidentally disabled.
2. **Business Worker Bees — `src/Plugins/` (Ring 3 / User Space):**  
   Optional business modules that power your storefront, blog, school, or AI workflows (`domain_drop`, `domain_blog`, `commerce`, `academy`, `domain_mail`, `domain_mcp`, `domain_theme_studio`, `store_customizer`, etc.). They wake up **after** the Royal Guard and operate **under Circuit Breaker supervision**.

---

## 2. The Conductor Who Never Works Alone: `PluginManager` (Facade Pattern)

Opening `src/Core/Plugin/PluginManager.php` reveals the **SRP** (*Single Responsibility Principle*) in pure form: `PluginManager` does **not** unzip files, does **not** scan folders, and does **not** write JSON itself. It is a **Facade** delegating to five specialists injected by the Central Warehouse (Container):

| Specialist | Single Responsibility (SRP) |
| :--- | :--- |
| **`PluginDiscoverer`** | Scans `SystemApps/` and `Plugins/`, reads `plugin.json` manifests, and skips plugins tripped by the Circuit Breaker before PHP ever loads their files. |
| **`PluginBootStack`** | Keeps two isolated stacks: protected `SystemApps` and Ring 3 `UserPlugins`. |
| **`PluginBootstrapper`** | Runs 2-phase boot (`osRegister` → `osBoot`) with `try/catch` isolation and a shutdown handler (`handleFatalCrash`). |
| **`PluginStateManager`** | Persists enabled/disabled plugin states in `config/plugins.json`. |
| **`PluginInstaller`** | Installs, updates (with strict SHA-256 verification), and removes ZIP packages safely. |

Look at how `PluginManager` preserves the strict boundary between Rings in real code:

```php
// src/Core/Plugin/PluginManager.php (lines 82-88)
public function bootPlugins(): void
{
    $this->bootstrapper->bootPlugins(
        $this->bootStack->getSystemApps(),
        $this->bootStack->getUserPlugins()
    );
}
```

And right inside its constructor (`line 54`), it arms the **Automatic Transfer Switch / Circuit Breaker** to catch even fatal errors that regular `try/catch` blocks cannot intercept:

```php
register_shutdown_function([$this->bootstrapper, 'handleFatalCrash']);
```

---

## 3. The 2-Phase Boot Flow

```mermaid
flowchart LR
    A["Application boot"] --> B["PluginDiscoverer scans SystemApps"]
    B --> C["PluginDiscoverer scans Ring 3 Plugins"]
    C --> D["PluginBootstrapper phase 1 - osRegister"]
    D --> E["PluginBootstrapper phase 2 - osBoot"]
    E --> F["EventDispatcher fires init and hooks"]
    E -.->|"Fatal crash in Ring 3"| G["CircuitBreaker trips faulty plugin only"]
```

Why does booting happen in **two phases** (`osRegister` followed by `osBoot`)?
- **Phase 1 (`osRegister`):** each plugin introduces itself — declaring which core links it needs (`$os->requireLink('core.db')`) and which hooks it intends to listen to (`$os->listenHook('router.register')`). No heavy queries run yet.
- **Phase 2 (`osBoot`):** once the full service map is registered in the Container, each plugin binds its DI factories and attaches its event listeners.

---

## 4. The Hive's Pheromones: `EventDispatcher` (`src/Core/Events/EventDispatcher.php`)

How does `DomainCommerce` notify `DomainDrop` that a payment succeeded — or how does `DomainDrop` tell `DomainBlog` that a product went out of stock — **without one plugin directly importing the other?**

Through the **Pheromones** of **`EventDispatcher`** (just **98 lines of pure PHP 8.2**!). It acts as a broadcast radio with two modes:

### Mode A: `dispatch()` — Action Broadcast (*Fire and Forget*)
One module broadcasts: *"Hey hive, `payment.approved` just happened for order X!"*  
Whichever modules are listening (`DomainDrop`, `Academy`, `DomainMail`) react independently. If `Academy` is not installed, nothing breaks!

```php
// Listener (lower priority number runs first; default = 10)
$dispatcher->addListener('payment.approved', function ($order) {
    // Enroll student or trigger fulfillment
}, 10);

// Broadcaster
$dispatcher->dispatch('payment.approved', $order);
```

### Mode B: `applyFilters()` — Chained Assembly Line
A value enters one end of the conveyor belt, and each participating plugin can **enrich or transform** it before passing it along:

```php
// src/Core/Events/EventDispatcher.php (lines 85-91)
foreach ($this->listeners[$filterName] as $priority => $listenersGroup) {
    foreach ($listenersGroup as $listener) {
        $argsToPass = array_merge([$value], $args);
        $value = call_user_func_array($listener, $argsToPass);
    }
}
return $value;
```

Real production filters running in Domain System today:
- `media.resolve_url` → **DomainMedia** swaps heavy external image URLs for local WebP files served statically by LiteSpeed (~2 ms);
- `domain_drop.resolve_api_client` → **Dropship Sandbox** replaces the live AliExpress client with a safe simulator without touching `DomainDrop` code;
- `domain_mcp.register` → any plugin (`DomainDrop`, `DomainBlog`, `DomainThemeStudio`) plugs its own AI tools into **DomainMCP**.

---

## 🔍 The Audit Magnifier: 3 Real Findings in Hive Awakening

### 🔎 Finding 1: Infinite Recursion Guard in `EventDispatcher` (`MAX_RECURSION_DEPTH = 16`)
Imagine Plugin A listens to `product.updated` and fires `stock.checked`, while Plugin B listens to `stock.checked` and fires `product.updated` right back. Without protection, that creates an **infinite loop** that crashes PHP in milliseconds!

In `src/Core/Events/EventDispatcher.php` (lines 43–49 and 73–78), the core tracks active recursion depth per event inside `$this->dispatchDepth[$eventName]`:

```php
private const MAX_RECURSION_DEPTH = 16;

$depth = ($this->dispatchDepth[$eventName] ?? 0) + 1;
if ($depth > self::MAX_RECURSION_DEPTH) {
    error_log("[EventDispatcher] Recursion depth limit (" . self::MAX_RECURSION_DEPTH . ") reached for event '{$eventName}'.");
    return;
}
```
Once an event exceeds 16 nested dispatches, the radio cuts the echo, logs a warning, and keeps the request alive!

### 🔎 Finding 2: Deterministic Priority Ordering (`ksort`)
Both `dispatch()` and `applyFilters()` call `ksort($this->listeners[$eventName])` before iterating. A priority-`5` listener (e.g., security or caching) **always** runs before a priority-`10` or `20` listener, regardless of filesystem directory order on Linux or Windows.

### 🔎 Finding 3: Anti-Lockout Shield for `SystemApps` (`isCore`)
In `PluginManager` (lines 101–111), both `enable()` and `disable()` guard with `if ($this->isCore($pluginName)) return;` before touching `plugins.json`. Neither a malformed request nor human error can accidentally turn off `auth`, `Database`, or `SystemAdmin` from the cockpit!

---

## 📌 Summary in One Sentence

> *"By separating extensions into Protection Rings, booting the hive in two phases under an automatic Circuit Breaker, and exchanging messages via loop-guarded Pheromones (`EventDispatcher`), dozens of plugins collaborate without ever coupling to each other's code."*

---

> ⬅️ **Previous Chapter:** [Chapter 04 — The Central Warehouse (Container) and Wall Sockets (Contracts)](04-the-central-warehouse-and-wall-sockets.md)  
> ➡️ **Next Chapter:** [Chapter 06 — The Global Gatekeeper (`Router`) & Request Dispatching (`HttpKernel`)](06-the-global-gatekeeper.md)
