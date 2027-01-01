# Capítulo 04 — O Almoxarifado Central (`Container`) e as Tomadas (`Contracts`)

> 🇧🇷 **Português** | [🇺🇸 English version](en/04-the-central-warehouse-and-wall-sockets.md) | [⬅️ Capítulo 03](03-a-rainha-da-colmeia.md) | [🗂️ Índice](README.md)

> **Arquivos reais dissecados neste capítulo:**  
> `src/Core/Container/Container.php` • `src/Core/Contracts/ContainerInterface.php` • `src/Core/Contracts/*` (38 contratos oficiais) • `src/Core/Providers/CoreServiceProvider.php`

---

## 1. A Dor que Nasce Quando Você Usa `new` em Todo Lugar

Imagine construir uma casa onde, em vez de instalar **tomadas na parede**, você solda o fio da geladeira, da TV e do liquidificador direto nos cabos de cobre dentro do reboco.

Funciona no primeiro dia? **Funciona.**  
O que acontece no dia em que a geladeira queima ou você quer trocar a TV por uma mais moderna? **Você precisa quebrar a parede inteira.**

No código PHP comum, dar `new MinhaClasseConcreta()` espalhado dentro dos Controllers e Serviços é exatamente isso: **soldar o aparelho direto na parede**.

```php
// ❌ Acoplamento rígido: soldado na parede
class PedidoController
{
    public function confirmar(): void
    {
        $mailer = new PhpMailSender(); // Preso para sempre ao mail() nativo!
        $mailer->send(...);
    }
}
```

Se amanhã você instalar o plugin **DomainMail** (SMTP autenticado com criptografia AES-256-GCM) ou quiser testar esse controller no PHPUnit sem disparar e-mails reais, teria que sair editando dezenas de arquivos no sistema inteiro.

---

## 2. A Regra de Ouro: *"Primeiro a Tomada (Contract), Depois os Plugues (Classes)"*

É aqui que entra a letra **D** do **SOLID** — o **Princípio da Inversão de Dependência (DIP — *Dependency Inversion Principle*)**:

> **Módulos de alto nível não devem depender de implementações concretas. Ambos devem depender de abstrações (Contratos / Interfaces).**

![Inversão de Dependência (DIP): Core OS conectado à Tomada (Contract / Interface) com plugues intercambiáveis SQLite, MySQL e SMTP/Sandbox](assets/dip-tomada-plugues.jpg)

No **Domain System**, todas as tomadas oficiais do núcleo moram juntas em `src/Core/Contracts/` (hoje são **38 interfaces** claras e enxutas):

- `DatabaseConnectionInterface` → a tomada do banco de dados (SQLite hoje, MySQL/MariaDB na Hostinger amanhã);
- `SessionManagerInterface` → a tomada de sessão e proteção CSRF;
- `JsonStoreInterface` → a tomada de persistência atômica em JSON (`AtomicJsonStore`);
- `EventDispatcherInterface` → a tomada do rádio de feromônios (hooks e eventos);
- `RouterInterface`, `ThemeManagerInterface`, `NotificationManagerInterface`, `TranslatorInterface`, `SafeRedirectValidatorInterface`, `SchemaDoctorInterface`...

Quando um Controller ou Serviço precisa enviar algo, salvar um JSON ou consultar a sessão, ele **não** pergunta *"qual classe concreta existe?"*. Ele apenas pede a **tomada** no construtor:

```php
// ✅ Desacoplado (DIP na veia): pede a tomada, não o fabricante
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

O `CircuitBreaker` não faz ideia se o `$jsonStore` grava em arquivo local com `flock`, em memória (durante um teste do PHPUnit) ou em um serviço remoto. Ele só sabe que o plugue encaixado ali obedece ao contrato `JsonStoreInterface`.

---

## 3. O Almoxarifado Central: Como Funciona o `Container` (`src/Core/Container/Container.php`)

Se ninguém fica dando `new` espalhado pelo código, **quem fabrica os objetos e entrega o plugue certo para cada tomada?**

É o **`Container` de Injeção de Dependências (DI)** — o **Almoxarifado Central** do Domain System. Em apenas **152 linhas de PHP 8.2 puro** (sem nenhuma biblioteca externa!), ele coordena todo o ecossistema usando 3 estruturas internas:

```php
class Container implements ContainerInterface
{
    private array $bindings = [];   // Catálogo de receitas: "para a tomada X, fabrique Y"
    private array $instances = [];  // Estoque já montado (Singletons prontos para reuso)
    private array $resolving = [];  // Prancheta de montagem ativa (anti-loop circular)
}
```

```mermaid
flowchart LR
    C["Controller ou Servico"] -->|"pede Interface"| CT["Almoxarifado Central - Container"]
    CT -->|"1. Ja montado"| INST["Singleton em cache"]
    CT -->|"2. Receita registrada"| BIND["Executa Closure do Provider"]
    CT -->|"3. Sem receita"| AUTO["autowire via Reflection"]
    INST -->|"devolve plugue"| C
    BIND -->|"devolve plugue"| C
    AUTO -->|"devolve plugue"| C
```

### `bind()` vs. `singleton()` — Fábrica Nova ou Peça Única?

O Almoxarifado oferece duas formas de registrar uma receita:

1. **`$container->bind($tomada, $fabrica)` (Transiente):**  
   Toda vez que alguém pedir `$container->make($tomada)`, o Almoxarifado fabrica uma **instância nova em folha**. Ideal para objetos leves e descartáveis com estado próprio por operação.
2. **`$container->singleton($tomada, $fabrica)` (Instância Única — Lazy Loading):**  
   Na **primeira** vez que alguém pedir aquela tomada, o Almoxarifado executa a fábrica, guarda o objeto pronto em `$this->instances[$abstract]` e devolve sempre a **mesma instância** nas chamadas seguintes:

```php
// src/Core/Container/Container.php (linhas 27-41)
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

Repare no detalhe de performance (**Lazy Loading**): registrar 30 singletons no boot custa quase **0 ms e 0 bytes de RAM**, porque a Closure só é executada se aquela requisição realmente precisar do serviço!

---

## 4. O Eletricista Chefe: `CoreServiceProvider` (`src/Core/Providers/CoreServiceProvider.php`)

Durante o nascimento da Rainha (`Application`), ela chama o **`CoreServiceProvider::register()`** para conectar todas as tomadas vitais do núcleo no Almoxarifado antes de qualquer plugin acordar:

```php
// src/Core/Providers/CoreServiceProvider.php (trechos reais)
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

### Como Trocar uma Implementação Sem Mexer em 1 Linha do Motor Principal?

Veja a mágica acontecendo em produção no **Domain System**:

1. **Banco de Dados (SQLite ↔ MySQL):**  
   O `CoreServiceProvider` lê o `DB_DSN` do `.env`. Localmente no XAMPP, encaixa `sqlite:database.sqlite`; na Hostinger, encaixa `mysql:host=...`. Nenhum Controller, Repository ou Plugin precisa saber qual banco está por baixo — todos consomem `DatabaseConnectionInterface`.
2. **E-mail Transacional (`PhpMailSender` ↔ `DomainMail`):**  
   Por padrão, o núcleo funciona com envio básico. Quando você ativa o plugin **DomainMail**, ele registra o driver SMTP autenticado no barramento (`core.mailer`). Automaticamente, o `DomainCommerce` e o `DomainDrop` passam a disparar e-mails via SMTP da Hostinger sem alterar uma única linha do código deles!
3. **API do AliExpress ↔ `Dropship Sandbox`:**  
   No `DomainDrop`, a fábrica de `AliExpressApiClientInterface` consulta o filtro `domain_drop.resolve_api_client`. Quando você liga o plugin **Dropship Sandbox**, ele pluga um cliente simulado na mesma tomada — permitindo testar checkout e despacho ponta a ponta sem gastar 1 centavo real!

---

## 5. A Mágica da Montagem Automática: `autowire()` com Reflection

E se um Controller novo (por exemplo, `ManualAdminController`) não foi registrado manualmente em nenhum Provider, mas declara no construtor:

```php
public function __construct(
    ManualRepositoryInterface $repo,
    SessionManagerInterface $session
) { ... }
```

Quando o Roteador chama `$container->make(ManualAdminController::class)`, o Almoxarifado aciona o método privado **`autowire()`**:
1. Usa `ReflectionClass` do PHP 8.2 para inspecionar os parâmetros do `__construct()`;
2. Para cada parâmetro tipado (inclusive **Union Types** do PHP 8, como `DatabaseConnectionInterface|PDO`!), chama recursivamente `$this->make(...)`;
3. Se um parâmetro for opcional (`isDefaultValueAvailable()`), usa o valor padrão em vez de quebrar;
4. Entrega o Controller montado e pronto para trabalhar!

---

## 🔍 A Lupa de Auditoria: 4 Achados Reais no Almoxarifado

Inspecionando `src/Core/Container/Container.php` linha por linha, quatro mecanismos de engenharia (e uma atenção importante) merecem destaque:

### 🔎 Achado 1: Blindagem Contra Dependência Circular (`$this->resolving`)
Se a Classe `A` pede a Classe `B` no construtor, e a Classe `B` pede a Classe `A`, um Container ingênuo entra em recursão infinita até estourar o limite de memória do PHP (*Fatal error: Allowed memory size exhausted*).

O Container do Domain System mantém a pilha ativa `$this->resolving[$abstract] = true` com limpeza garantida em `finally`:

```php
// src/Core/Container/Container.php (linhas 54-56)
if (isset($this->resolving[$abstract])) {
    throw new Exception("Circular dependency detected while resolving [{$abstract}].");
}
```
Em vez de travar o servidor, ele aborta na hora com uma exceção limpa e rastreável (coberta pela suíte de testes do Kernel!).

### 🔎 Achado 2: Suporte Nativo a Union Types do PHP 8 (`ReflectionUnionType`)
Em `Container.php` (linhas 126–138), o `autowire()` trata tanto `ReflectionNamedType` quanto `ReflectionUnionType`. Isso permite que um repositório declare `DatabaseConnectionInterface|PDO $db` — resolvendo automaticamente `DatabaseConnectionInterface` em produção e aceitando `PDO` puro em testes unitários isolados!

### 🔎 Achado 3: Resolução Polimórfica de Interfaces (`is_subclass_of`)
Nas linhas 70–76 de `Container.php`, se alguém pedir uma interface que não foi registrada diretamente pelo nome exato, o Container varre as chaves já vinculadas buscando uma subclasse ou sub-interface compatível (`is_subclass_of($boundKey, $abstract)`). Isso evita falhas bobas quando um plugin registra uma classe concreta que já implementa um contrato base.

### 🔎 Achado 4 (Ponto de Atenção): O Comportamento de `has()` para Classes Concretas
Observe a linha 46 de `Container.php`:

```php
public function has(string $abstract): bool
{
    return isset($this->bindings[$abstract]) || isset($this->instances[$abstract]) || class_exists($abstract);
}
```

Por causa do `|| class_exists($abstract)`, `$container->has(MinhaClasse::class)` retorna `true` **mesmo que ela não tenha sido registrada manualmente**, porque o `autowire()` consegue construí-la.  
**Regra prática para desenvolvedores de plugins:** ao checar se um serviço opcional existe no Container antes de chamar `make()`, **teste sempre pela Interface** (ex.: `$container->has(NotificationManagerInterface::class)`), nunca pela classe concreta — pois `class_exists()` retorna `false` para interfaces não registradas!

---

## 📌 Resumo em Uma Frase

> *"Quando o seu código pede uma **Tomada (`Contract`)** ao **Almoxarifado (`Container`)** em vez de soldar um `new` na parede, trocar SQLite por MySQL, e-mail nativo por SMTP ou produção por Sandbox deixa de ser uma cirurgia de risco e vira simplesmente trocar um plugue."*

---

> ⬅️ **Capítulo Anterior:** [Capítulo 03 — A Rainha da Colmeia](03-a-rainha-da-colmeia.md)  
> ➡️ **Próximo Capítulo:** [Capítulo 05 — O Despertar da Colmeia (`boot()`, Plugins e Feromônios)](05-o-despertar-da-colmeia.md)
