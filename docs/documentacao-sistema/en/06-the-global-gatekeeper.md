# Chapter 06 — The Global Gatekeeper (`Router`) & Request Dispatching (`HttpKernel`)

> 🇺🇸 **English** | [🇧🇷 Versão em Português](../06-o-porteiro-global-e-o-despacho.md) | [⬅️ Chapter 05](05-awakening-the-hive.md) | [🗂️ Index](README.md)

> **Real source files inspected in this chapter:**  
> `src/Core/Routing/Router.php` • `src/Core/Http/HttpKernel.php` • `src/Core/Http/Request.php` • `src/Core/Routing/Middlewares/CsrfMiddleware.php`

---

## 1. The Subway Turnstile Analogy (OCP in Practice)

Picture a busy subway station with dozens of platforms (the Storefront, the Blog, the Academy LMS, the Admin Cockpit, the MCP API).

Would you place a separate ticket inspector inside every single train car? **No!** You place **one central turnstile at the entrance**. Anyone without a valid ticket never even reaches the platforms.

In **Domain System**, this responsibility is cleanly split between two collaborators:
- **`HttpKernel` (`src/Core/Http/HttpKernel.php`):** the station master — enforces maintenance policy, dispatches the request to the Router, feeds exceptions to the Circuit Breaker, and wraps `/admin` responses inside the Cockpit shell (never leaking admin chrome onto public routes).
- **`Router` (`src/Core/Routing/Router.php`):** the gatekeeper and route matcher — finds the Controller responsible for the URL and drives the request through the **Middleware Pipeline** before touching any business code.

![The Global Gatekeeper: Router and Middleware Pipeline (CsrfMiddleware, AuthMiddleware, Router Match, and Auto-Wired Controller)](../assets/roteador-pipeline-middlewares.jpg)

---

## 2. How `Router` Matches Routes (Zero Giant `switch/case`)

Following **OCP (*Open/Closed Principle*)**, the `Router` is closed for modification yet open for extension: every plugin registers its own routes via `$router->addRoute(...)` during boot:

```php
// Real example: public route with dynamic {slug} parameter
$router->addRoute('GET', '/produto/{slug}', [DropshipFrontController::class, 'singleProduct'], 'domain_drop');

// Real example: admin route with explicit capability enforcement
$router->addRoute('POST', '/admin/blog/{id}/pause', [BlogAdminController::class, 'togglePause'], 'domain_blog', ['manage_blog']);
```

When a request arrives, `Router::dispatch()` (lines 54–93):
1. Normalizes the URI by stripping query strings (`?utm=...`) and trailing slashes (`/loja/` → `/loja`);
2. Fires the `router.before_dispatch` pheromone event;
3. Attempts an **O(1) exact match** in `$this->routes[$method][$uri]` first;
4. Falls back to compiled dynamic patterns (`{slug}`, `{id}`, or catch-all `{*path}`) via `compileRoutePattern()`, using `preg_quote()` to escape any regex metacharacters safely.

---

## 3. The Middleware Pipeline (The "Onion" Pattern)

Before executing the Controller, `Router::runPipeline()` (lines 123–138) wraps the handler in concentric middleware layers:

```php
// src/Core/Routing/Router.php (lines 123-138)
private function runPipeline(Request $request, array $routeConfig, array $matches): mixed
{
    $pipeline = array_reverse($this->globalMiddlewares);

    $next = function ($req) use ($routeConfig, $matches) {
        return $this->executeHandler($routeConfig['handler'], $matches, $req);
    };

    foreach ($pipeline as $middlewareClass) {
        $middleware = $this->container->make($middlewareClass);
        $next = function ($req) use ($middleware, $next, $routeConfig) {
            return $middleware->handle($req, $next, $routeConfig);
        };
    }

    return $next($request);
}
```

```mermaid
flowchart LR
    REQ["HTTP Request"] --> CSRF["CsrfMiddleware"]
    CSRF --> AUTH["AuthMiddleware"]
    AUTH --> PLUG["Plugin Middlewares - SEO and Cookies"]
    PLUG --> CTRL["Auto-Wired Controller"]
    CTRL --> RESP["HTTP Response"]
```

Each middleware can:
- **Short-circuit before the Controller:** if the CSRF token is missing (`CsrfMiddleware`) or the user lacks the required capability (`AuthMiddleware`), the request stops immediately with `403` or a redirect to `/login` — the Controller is never even instantiated!
- **Enrich on the way back out:** `SeoMiddleware` and `AnalyticsTrackerMiddleware` let the Controller render its HTML, then inject meta tags, JSON-LD, or lightweight tracking scripts on the return trip.

---

## 4. Automatic Controller Injection (`executeHandler` & `invokeReflection`)

Once a request clears every middleware, `Router` resolves the Controller through the **Central Warehouse (`Container`)** and uses `ReflectionMethod` to populate its action arguments automatically:

- Needs `Request $request`? Injects the current request;
- Needs `string $slug` or `int $id`? Extracts and safely casts the URL segment;
- Needs a Service or Interface? Resolves it straight from the `Container`!

Controllers stay lean, strictly typed, and effortless to test in PHPUnit without touching global state.

---

## 🔍 The Audit Magnifier: 4 Real Findings in the Global Gatekeeper

### 🔎 Finding 1: Zero Silent Route Hijacking (`RouteAlreadyRegisteredException`)
In `Router::addRoute()` (lines 39–41):

```php
if (isset($this->routes[$method][$path])) {
    throw new RouteAlreadyRegisteredException($method, $path);
}
```
No third-party plugin can silently overwrite a critical route such as `/login`, `/admin`, or `/webhook/mercadopago` already claimed by the core or another module.

### 🔎 Finding 2: Fault Isolation for `router.before_dispatch` Listeners
In `Router::dispatch()` (lines 60–68), dispatching `router.before_dispatch` is wrapped in a `try/catch`:
- If a listener throws `HttpResponseException` (such as a legitimate `301`/`302` redirect), the Router **honors and returns that response**;
- If a broken Ring 3 plugin throws any unexpected error, the Router **logs and isolates it** so the site keeps serving requests!

### 🔎 Finding 3: Boundary Guard & Anti-Lockout Shield in `HttpKernel`
In `HttpKernel::handle()` (lines 110–128):
1. `RouteBoundaryGuardInterface` guarantees that **no public or student route** can ever be wrapped in the admin workspace layout;
2. Wrapping an `/admin` view in `$workspace->wrap(...)` is protected by a dedicated `try/catch` (**anti-lockout**) — even if an admin layout widget crashes, the raw HTML is still served so administrators never lose access to the Circuit Breaker!

### 🔎 Finding 4: Hardened `Request` Capture (10 MB Anti-DoS & Strict JSON)
In `src/Core/Http/Request.php` (lines 38–53):
- Reading `php://input` is capped at **10 MB (`MAX_RAW_BODY_BYTES = 10485760`)**, mitigating memory exhaustion (DoS) payloads;
- JSON bodies are decoded **only** when `Content-Type` explicitly specifies `application/json` or `+json` (blocking CORS preflight bypasses via `text/plain`);
- `CsrfMiddleware` strictly rejects `csrf_token` passed in `$_GET`, accepting only POST/JSON bodies or the `X-CSRF-Token` header.

---

## 📌 Summary in One Sentence

> *"With the single turnstile of `Router`, the onion Middleware pipeline, route-collision protection, and `HttpKernel`'s anti-lockout guard, every HTTP request passes through the exact same security checkpoints before touching a single line of business logic."*

---

> ⬅️ **Previous Chapter:** [Chapter 05 — Awakening the Hive (`boot()`, Plugins & Pheromones)](05-awakening-the-hive.md)  
> ➡️ **Next Chapter:** Chapter 07 — Layered Security (Auth, Session, ACL & Guards) *(coming soon)*
