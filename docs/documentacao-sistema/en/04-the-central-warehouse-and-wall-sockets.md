# Chapter 04 — The Central Warehouse (`Container`) & Wall Sockets (`Contracts`)

> 🇺🇸 **English** | [🇧🇷 Versão em Português](../04-o-almoxarifado-central-e-as-tomadas.md) | [⬅️ Chapter 03](03-the-hive-queen.md) | [🗂️ Index](README.md)

> **Real source files inspected in this chapter:**  
> `src/Core/Container/Container.php` • `src/Core/Contracts/ContainerInterface.php` • `src/Core/Contracts/*` (38 official contracts) • `src/Core/Providers/CoreServiceProvider.php`

---

## 1. The Pain of Scattering `new` Everywhere

Imagine building a house where, instead of installing **wall sockets**, you solder the refrigerator, TV, and blender wires straight into the copper cables buried inside the plaster.

Does it work on day one? **Sure.**  
What happens the day the refrigerator breaks or you want to upgrade the TV? **You have to smash open the wall.**

In ordinary PHP code, calling `new ConcreteClass()` inside Controllers and Services is the exact same mistake: **soldering appliances into the wall**.

```php
// ❌ Tight coupling: soldered straight into the wall
class OrderController
{
    public function confirm(): void
    {
        $mailer = new PhpMailSender(); // Locked forever to native mail()!
        $mailer->send(...);
    }
}
```

If tomorrow you install the **DomainMail** plugin (authenticated SMTP with AES-256-GCM encryption) or want to unit-test that controller without firing real emails, you would have to rewrite dozens of files across the platform.

---

## 2. The Golden Rule: *"First the Socket (Contract), Then the Plugs (Classes)"*

This is where the **D** in **SOLID** shines — the **Dependency Inversion Principle (DIP)**:

> **High-level modules must not depend on concrete implementations. Both should depend on abstractions (Contracts / Interfaces).**

![Dependency Inversion Principle (DIP): Core OS wired to the universal Contract (Interface) wall socket with interchangeable SQLite, MySQL, and SMTP/Sandbox plugs](../assets/dip-tomada-plugues.jpg)

In **Domain System**, every official core socket lives under `src/Core/Contracts/` (currently **38 clean, focused interfaces**):

- `DatabaseConnectionInterface` → the database socket (SQLite locally today, MySQL/MariaDB in production tomorrow);
- `SessionManagerInterface` → the session and CSRF protection socket;
- `JsonStoreInterface` → the atomic JSON persistence socket (`AtomicJsonStore`);
- `EventDispatcherInterface` → the pheromone broadcast radio (hooks and events);
- `RouterInterface`, `ThemeManagerInterface`, `NotificationManagerInterface`, `TranslatorInterface`, `SafeRedirectValidatorInterface`, `SchemaDoctorInterface`...

When a Controller or Service needs to persist JSON or read the session, it **never** asks *"which concrete class exists?"*. It simply requests the **socket** in its constructor:

```php
// ✅ Decoupled (pure DIP): asks for the socket, not the manufacturer
class CircuitBreaker
{
    public function __construct(
        string $pluginsConfigPath,
        string $disarmedPath,
        JsonStoreInterface $jsonStore,
        ?NotificationManagerInterface $notifications = null
    ) { ... }
}
```

`CircuitBreaker` has no idea whether `$jsonStore` writes to disk with `flock`, lives in memory during a PHPUnit test, or talks to remote storage. It only cares that the plug fits `JsonStoreInterface`.

---

## 3. The Central Warehouse: Inside `Container` (`src/Core/Container/Container.php`)

If nobody scatters `new` across the codebase, **who builds objects and hands out the right plug for each socket?**

That is the **Dependency Injection (DI) `Container`** — the **Central Warehouse** of Domain System. In just **152 lines of pure PHP 8.2** (zero external dependencies!), it coordinates the entire ecosystem using three internal arrays:

```php
class Container implements ContainerInterface
{
    private array $bindings = [];   // Recipe catalog: "for socket X, build Y"
    private array $instances = [];  // Ready-to-use stock (cached Singletons)
    private array $resolving = [];  // Active build stack (circular dependency guard)
}
```

```mermaid
flowchart LR
    C["Controller or Service"] -->|"requests Interface"| CT["Central Warehouse - Container"]
    CT -->|"1. Already cached"| INST["Cached Singleton"]
    CT -->|"2. Bound recipe"| BIND["Runs Provider Closure"]
    CT -->|"3. Not bound"| AUTO["autowire via Reflection"]
    INST -->|"returns plug"| C
    BIND -->|"returns plug"| C
    AUTO -->|"returns plug"| C
```

### `bind()` vs. `singleton()` — Fresh Factory or Shared Instance?

The Warehouse provides two binding modes:

1. **`$container->bind($socket, $factory)` (Transient):**  
   Every time someone calls `$container->make($socket)`, the Warehouse builds a **brand-new instance**. Ideal for lightweight, short-lived objects with per-operation state.
2. **`$container->singleton($socket, $factory)` (Shared Instance — Lazy Loading):**  
   The **first** time a socket is requested, the Warehouse runs the factory, caches the object inside `$this->instances[$abstract]`, and returns the **exact same instance** on every subsequent call:

```php
// src/Core/Container/Container.php (lines 27-41)
public function singleton(string $abstract, callable|string $concrete): void
{
    $this->bind($abstract, function () use ($concrete, $abstract) {
        if (!isset($this->instances[$abstract])) {
            if (is_callable($concrete)) {
                $this->instances[$abstract] = $concrete($this);
            } elseif ($concrete === $abstract) {
                $this->instances[$abstract] = $this->autowire($concrete);
            } else {
                $this->instances[$abstract] = $this->make($concrete);
            }
        }
        return $this->instances[$abstract];
    });
}
```

Notice the performance win (**Lazy Loading**): registering 30 singletons during boot costs nearly **0 ms and 0 bytes of RAM**, because each Closure only executes if the current HTTP request actually needs that service!

---

## 4. The Chief Electrician: `CoreServiceProvider` (`src/Core/Providers/CoreServiceProvider.php`)

When the Hive Queen (`Application`) wakes up, she delegates to **`CoreServiceProvider::register()`** to wire every vital core socket into the Warehouse before any plugin boots:

```php
// src/Core/Providers/CoreServiceProvider.php (real excerpts)
$container->singleton(TranslatorInterface::class, function() use ($basePath) {
    return new \DomainSystem\Core\I18n\Translator($basePath . '/resources/lang');
});

$container->singleton(JsonStoreInterface::class, function() {
    return new \DomainSystem\Core\Storage\AtomicJsonStore();
});

$container->singleton(SessionManagerInterface::class, function($c) {
    return $c->make(\DomainSystem\Core\Security\SessionManager::class);
});
```

### Swapping Implementations Without Touching a Single Line of the Core Engine

See how this plays out in live production inside **Domain System**:

1. **Database Engine (SQLite ↔ MySQL):**  
   `CoreServiceProvider` reads `DB_DSN` from `.env`. Locally it plugs in `sqlite:database.sqlite`; in production it plugs in `mysql:host=...`. No Controller, Repository, or Plugin cares which database sits underneath — they all speak `DatabaseConnectionInterface`.
2. **Transactional Mail (`PhpMailSender` ↔ `DomainMail`):**  
   Out of the box, the core uses a basic sender. The moment you enable the **DomainMail** plugin, it binds its authenticated SMTP driver onto `core.mailer`. Instantly, `DomainCommerce` and `DomainDrop` start delivering authenticated emails without modifying a single line of their code!
3. **AliExpress Live API ↔ `Dropship Sandbox`:**  
   In `DomainDrop`, the `AliExpressApiClientInterface` factory checks the `domain_drop.resolve_api_client` filter. Enabling **Dropship Sandbox** swaps in a simulated client on the exact same socket — letting you test checkout and fulfillment end-to-end without spending a cent!

---

## 5. Automatic Assembly: `autowire()` with Reflection

What if a new Controller (such as `ManualAdminController`) was never manually bound in a Service Provider, yet declares in its constructor:

```php
public function __construct(
    ManualRepositoryInterface $repo,
    SessionManagerInterface $session
) { ... }
```

When the Router invokes `$container->make(ManualAdminController::class)`, the Warehouse runs its private **`autowire()`** engine:
1. Uses PHP 8.2 `ReflectionClass` to inspect every constructor parameter;
2. Recursively calls `$this->make(...)` for each typed dependency (including PHP 8 **Union Types** such as `DatabaseConnectionInterface|PDO`!);
3. Falls back to default parameter values (`isDefaultValueAvailable()`) when optional;
4. Returns the fully assembled Controller ready to handle the request!

---

## 🔍 The Audit Magnifier: 4 Real Findings in the Warehouse

Inspecting `src/Core/Container/Container.php` line by line highlights four key engineering safeguards (plus one subtle pitfall to keep in mind):

### 🔎 Finding 1: Circular Dependency Armor (`$this->resolving`)
If Class `A` requires Class `B`, and Class `B` requires Class `A`, a naive Container loops forever until PHP hits memory exhaustion.

Domain System's Container tracks active resolutions in `$this->resolving[$abstract] = true` with guaranteed cleanup in `finally`:

```php
// src/Core/Container/Container.php (lines 54-56)
if (isset($this->resolving[$abstract])) {
    throw new Exception("Circular dependency detected while resolving [{$abstract}].");
}
```
Instead of crashing the server, it fails fast with a clear, traceable exception (verified by the Kernel test suite!).

### 🔎 Finding 2: Native PHP 8 Union Type Support (`ReflectionUnionType`)
In `Container.php` (lines 126–138), `autowire()` resolves both `ReflectionNamedType` and `ReflectionUnionType`. That lets repositories declare `DatabaseConnectionInterface|PDO $db` — resolving `DatabaseConnectionInterface` in production while accepting raw `PDO` in isolated unit tests!

### 🔎 Finding 3: Polymorphic Interface Resolution (`is_subclass_of`)
At lines 70–76 of `Container.php`, when an interface is requested without an exact binding key, the Container scans bound keys for a compatible subclass or sub-interface (`is_subclass_of($boundKey, $abstract)`), preventing unnecessary wiring errors when plugins bind concrete classes that already implement a base contract.

### 🔎 Finding 4 (Watch-out): How `has()` Behaves on Concrete Classes
Look closely at line 46 of `Container.php`:

```php
public function has(string $abstract): bool
{
    return isset($this->bindings[$abstract]) || isset($this->instances[$abstract]) || class_exists($abstract);
}
```

Because of `|| class_exists($abstract)`, `$container->has(SomeConcreteClass::class)` returns `true` **even when it was never explicitly bound**, since `autowire()` can instantiate it.  
**Best practice for plugin authors:** whenever checking if an optional service is available before calling `make()`, **always check the Interface** (e.g., `$container->has(NotificationManagerInterface::class)`), never the concrete class — because `class_exists()` returns `false` for unbound interfaces!

---

## 📌 Summary in One Sentence

> *"When your code requests a **Socket (`Contract`)** from the **Warehouse (`Container`)** instead of soldering `new` into the wall, swapping SQLite for MySQL, native mail for SMTP, or production for Sandbox stops being risky surgery and becomes simply swapping a plug."*

---

> ⬅️ **Previous Chapter:** [Chapter 03 — The Hive Queen](03-the-hive-queen.md)  
> ➡️ **Next Chapter:** [Chapter 05 — Awakening the Hive (`boot()`, Plugins & Pheromones)](05-awakening-the-hive.md)
