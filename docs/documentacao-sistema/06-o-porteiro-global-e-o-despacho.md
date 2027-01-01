# Capítulo 06 — O Porteiro Global (`Router`) e o Despacho da Requisição (`HttpKernel`)

> 🇧🇷 **Português** | [🇺🇸 English version](en/06-the-global-gatekeeper.md) | [⬅️ Capítulo 05](05-o-despertar-da-colmeia.md) | [🗂️ Índice](README.md)

> **Arquivos reais dissecados neste capítulo:**  
> `src/Core/Routing/Router.php` • `src/Core/Http/HttpKernel.php` • `src/Core/Http/Request.php` • `src/Core/Routing/Middlewares/CsrfMiddleware.php`

---

## 1. A Analogia da Catraca de Metrô (OCP na Prática)

Imagine uma estação de metrô com dezenas de plataformas (a Loja, o Blog, a Escola Academy, o Painel Admin, a API MCP).

Você colocaria um segurança diferente dentro de cada vagão para conferir o bilhete? **Não!** Você coloca uma **catraca central na entrada**. Quem não tiver bilhete válido nem chega perto dos trens.

No **Domain System**, esse papel é dividido entre dois especialistas que trabalham juntos:
- **`HttpKernel` (`src/Core/Http/HttpKernel.php`):** o chefe da estação — verifica se há modo manutenção, despacha a requisição para o Roteador, aciona o Disjuntor em caso de pane e envolve as telas do `/admin` na casca do Cockpit (nunca vazando o layout admin para rotas públicas).
- **`Router` (`src/Core/Routing/Router.php`):** o porteiro e maestro de rotas — encontra qual Controller atende a URL e faz a requisição atravessar a **esteira de Middlewares (Pipeline)** antes de tocar no código de negócio.

![O Porteiro Global: Router e Pipeline de Middlewares (CsrfMiddleware, AuthMiddleware, Router Match e Controller Auto-Wired)](assets/roteador-pipeline-middlewares.jpg)

---

## 2. Como o `Router` Encontra a Rota Certa (Sem `switch/case` Gigante)

No padrão **OCP (*Open/Closed Principle*)**, o `Router` está fechado para modificação, mas aberto para extensão: cada plugin registra suas próprias rotas via `$router->addRoute(...)` durante o boot:

```php
// Exemplo real: rota pública com parâmetro dinâmico {slug}
$router->addRoute('GET', '/produto/{slug}', [DropshipFrontController::class, 'singleProduct'], 'domain_drop');

// Exemplo real: rota administrativa com exigência explícita de permissão (capability)
$router->addRoute('POST', '/admin/blog/{id}/pause', [BlogAdminController::class, 'togglePause'], 'domain_blog', ['manage_blog']);
```

Quando chega uma requisição, `Router::dispatch()` (linhas 54–93):
1. Normaliza a URI removendo query strings (`?utm=...`) e barras finais redundantes (`/loja/` → `/loja`);
2. Emite o feromônio `router.before_dispatch`;
3. Tenta primeiro **match exato O(1)** em `$this->routes[$method][$uri]`;
4. Se não houver match exato, compila os padrões dinâmicos `{slug}`, `{id}` ou catch-all `{*path}` via `compileRoutePattern()` usando `preg_quote()` para escapar qualquer caractere especial de regex.

---

## 3. A Esteira de Middlewares (O Padrão "Cebola")

Antes de executar o Controller, o `Router` monta uma **cebola de camadas** em `runPipeline()` (linhas 123–138):

```php
// src/Core/Routing/Router.php (linhas 123-138)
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
    AUTH --> PLUG["Middlewares de Plugins - SEO e Cookies"]
    PLUG --> CTRL["Controller Auto-Wired"]
    CTRL --> RESP["HTTP Response"]
```

Cada middleware pode:
- **Barrar antes do Controller:** se faltar token CSRF (`CsrfMiddleware`) ou se o usuário não tiver a `capability` exigida (`AuthMiddleware`), a requisição morre ali com `403` ou redirect para `/login` — o Controller nem é instanciado!
- **Enriquecer depois do Controller:** o `SeoMiddleware` e o `AnalyticsTrackerMiddleware` deixam o Controller gerar o HTML e, na volta da cebola, injetam meta tags, JSON-LD ou o script leve de rastreamento.

---

## 4. Injeção Automática no Controller (`executeHandler` & `invokeReflection`)

Quando a requisição passa por todos os middlewares, o `Router` pede o Controller ao **Almoxarifado (`Container`)** e usa `ReflectionMethod` para preencher automaticamente os parâmetros do método:

- Se o método pedir `Request $request` → injeta a requisição atual;
- Se pedir `string $slug` ou `int $id` → captura da URL e converte com segurança;
- Se pedir um Serviço/Interface → pede direto ao `Container`!

Assim, os Controllers ficam limpos, tipados e fáceis de testar no PHPUnit sem depender de variáveis globais.

---

## 🔍 A Lupa de Auditoria: 4 Achados Reais no Porteiro Global

### 🔎 Achado 1: Fim do Sequestro de Rotas (`RouteAlreadyRegisteredException`)
Em `Router::addRoute()` (linhas 39–41):

```php
if (isset($this->routes[$method][$path])) {
    throw new RouteAlreadyRegisteredException($method, $path);
}
```
Nenhum plugin de terceiros consegue sobrescrever silenciosamente uma rota vital como `/login`, `/admin` ou `/webhook/mercadopago` já registrada pelo núcleo ou por outro módulo.

### 🔎 Achado 2: Isolamento do Listener `router.before_dispatch`
Em `Router::dispatch()` (linhas 60–68), o disparo do evento `router.before_dispatch` é envolvido em `try/catch`:
- Se o listener lançar `HttpResponseException` (ex.: um redirecionamento `301`/`302` legítimo), o Router **respeita e devolve a resposta**;
- Se um plugin Ring 3 lançar qualquer outra exceção quebrada, o Router **isola o erro no `error_log`** e continua despachando o site normalmente!

### 🔎 Achado 3: Guarda de Fronteira e Proteção Anti-Lockout no `HttpKernel`
Em `HttpKernel::handle()` (linhas 110–128):
1. O `RouteBoundaryGuardInterface` garante que **nenhuma rota pública ou de aluno** jamais seja embrulhada pelo layout administrativo;
2. Ao envolver uma tela `/admin` no workspace, a chamada `$workspace->wrap(...)` fica dentro de um `try/catch` dedicado (**anti-lockout**) — mesmo se um tema/widget do painel quebrar, o conteúdo bruto ainda é entregue para o administrador conseguir operar o Disjuntor!

### 🔎 Achado 4: Blindagem do `Request` (Anti-DoS 10 MB e JSON Estrito)
Em `src/Core/Http/Request.php` (linhas 38–53):
- A leitura de `php://input` tem teto rígido de **10 MB (`MAX_RAW_BODY_BYTES = 10485760`)**, barrando ataques de exaustão de memória (DoS);
- O corpo só é decodificado como JSON quando `Content-Type` contém explicitamente `application/json` ou `+json` (evitando bypass de CORS preflight via `text/plain`);
- E o `CsrfMiddleware` rejeita estritamente `csrf_token` enviado na query string (`$_GET`), aceitando apenas corpo POST/JSON ou cabeçalho `X-CSRF-Token`.

---

## 📌 Resumo em Uma Frase

> *"Com a catraca única do `Router`, a cebola de Middlewares, a proteção contra colisão de rotas e o anti-lockout do `HttpKernel`, toda requisição atravessa as mesmas barreiras de segurança antes de encostar em uma única linha de regra de negócio."*

---

> ⬅️ **Capítulo Anterior:** [Capítulo 05 — O Despertar da Colmeia (`boot()`, Plugins e Feromônios)](05-o-despertar-da-colmeia.md)  
> ➡️ **Próximo Capítulo:** Capítulo 07 — Segurança em Camadas (Autenticação, Sessão, ACL e Proteções) *(em breve)*
