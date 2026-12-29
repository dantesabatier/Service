# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Code Quality Commands

The dev tools are declared in `require-dev`. Always run the project's own `vendor/bin` binaries, never the global Composer ones, which do not load this project's autoload:

```bash
# Tests
php vendor/bin/phpunit                  # full suite (config: phpunit.xml)

# Static analysis
php vendor/bin/psalm --show-info=false

# Automated refactoring
php vendor/bin/rector --dry-run         # check
php vendor/bin/rector                   # apply
```

The framework has a PHPUnit suite under `tests/` (`tests/Unit`, `tests/Integration`). Both directories pass in full (`php vendor/bin/phpunit tests/Unit`, `php vendor/bin/phpunit tests/Integration`).

## Architecture

`sabatier/service` is the application and HTTP layer of the PHP 8.5+ Sabatier SDK. The complete SDK is formed by Foundation, CoreData and Service. Most Service source files live flat in `src/`. The exceptions are `src/MCP/`, a self-contained subsystem with its own subdirectories (`Tools/`, `Response/`, `Schema/`), `src/Jobs/`, which holds the scheduled-job base class and its resolver/registry, and `src/OAuth/`, the authorization server an MCP client connects through: its discovery documents, `/authorize`, `/token`, `/revoke` and `/connections`.

### The `$data` pattern

A responder never constructs a `Response` directly in the normal case. It **provides data** and lets the framework build the response from it.

- **GET responders** — override the `$data` property hook. The framework reads it once, lazily, and passes the result through the transformer chain declared on `#[Endpoint]`.
- **Action responders** — define `#[Action]` methods that perform their work and assign `$this->data = ...` before returning. The framework then passes `$this->data` through the transformer chain declared on `#[Action]`.
- **Override `$response` only** when you need full control: custom status codes with no body, streaming responses (`StreamResponse`), or PersistentSpace-level behavior.

Do **not** introduce a `$response` override when overriding `$data` is sufficient.

### Responder Chain

`Application` is the singleton root of the responder chain (`Application::shared()`). Every request is routed through `FirstResponderResolver`, which maps the incoming URL to a `Responder` subclass via `#[Endpoint]` and `#[Action]` attributes:

- **`#[Endpoint("/path", transformers: [...])]`** — marks a class as serving GET; the class-level route.
- **`#[Action(method: HTTPRequestMethod::patch, transformers: [...])]`** — marks a method as handling a mutation (POST/PATCH/DELETE).
- **`#[Outlet]`** — on `ViewController` properties; reflects data into view templates automatically.

`ViewController` extends `Responder` and adds a view rendering lifecycle (`viewWillLoad` / `viewDidLoad`).

Custom responders are **auto-discovered** from `src/Responders/` and `src/ViewControllers/` and prepended to the chain ahead of built-in responders. Custom MCP tools are auto-discovered from `src/MCPTools/`, MCP resources (an App's user interface) from `src/MCPResources/`, and background jobs from `src/Jobs/`.

### Scheduled Jobs (CLI)

A CLI entry point parallel to the responder chain — for cron and one-shot provisioning — sharing the Core Data stack and delegate but not HTTP. A job is a `final` class extending `Sabatier\Service\Jobs\Job`:

- **`run(ManagedObjectContext $context): void`** — the only abstract member. The context is pre-configured; the job never calls `save()`/`reset()` (the entry point owns the transaction boundary, exactly as a responder does not).
- **`name`** — a concrete property hook defaulting to `class_name(static::class)`, the registry key the CLI resolves its argument against. This mirrors `AbstractTool::name` and `#[Endpoint]`'s default path. Override only to decouple the key from the class name.
- **`log(string $message)`** — a concrete `protected` helper (`error_log` with a `[date] [name]` prefix). Use `$this->log(...)`, including as a pipe target `… |> $this->log(...)`.

Discovery mirrors the MCP tool mechanism: `JobResolver` scans `src/Jobs/`, reconstructing each FQCN as `App\Jobs\{basename}` — the same hardcoded `App\` prefix `ToolResolver` uses, and unlike `FirstResponderResolver`, which derives the namespace from the delegate. `JobRegistry` keys the resolved `Dictionary<Job>` by `name`. No manifest, no registration — dropping a `Job` subclass in `src/Jobs/` makes it runnable. Because the CLI only matches its argument against the registry keys (never instantiating from raw input), an unknown name cannot run.

**`JobRunner::run()`** is the CLI run loop, the counterpart to `Application::run()` — it boots the delegate, resolves the argument against the registry, runs the job through `JobOperation` (`transactionAuthor` stamped, `save` only if `hasChanges`) with `reset` in `finally`, and `exit`s. The MCP `run_job` tool runs a job through the same `JobOperation`. Both are `: never`. A project's `cli.php` is one line — `new JobRunner()->run();` — as thin as `index.php`. `transactionAuthor` is the `JobRunner` constructor argument (default `"system"`).

Do **not** add job bootstrap (`save`/`reset`, container boot) inside a job — that belongs to `JobRunner`.

### PersistentSpace

`PersistentSpace` handles all standard CRUD for Core Data entities with no custom responder needed. It activates (`$isFirstResponder = true`) when the URL's last path component matches a registered entity name. It handles `GET`, `POST`, `PATCH`, and `DELETE` automatically, including field-level security and ownership scoping.

Do **not** create a custom responder for an entity just to expose basic CRUD — PersistentSpace already does it.

For `PATCH` and `DELETE`, the request must provide `objectID` (the `ManagedObjectObjectIDKey` constant) — in the body, or in the query string for keys the body omits (the body is authoritative on collision). For `GET`, query parameters become equality predicates; or pass a full `FetchRequest` as a base64-encoded JSON via `?fetchRequest=`.

### PersistentHistoryResponder

`PersistentHistoryResponder` is a built-in responder registered at `/history`. It exposes the Core Data persistent history API over HTTP and is always active — no custom responder needed.

It is only meaningful when persistent history tracking is enabled for the store. That option is controlled by `PersistentHistoryTrackingKey` in `UserDefaults` and applied automatically by `Application` when configuring `PersistentStoreDescriptions`.

**Allowed methods:** `GET` and `DELETE`.

#### GET — fetch history

Returns a JSON body with the history result. The result set must be scoped by a non-empty value for at least one of three query parameters; if none is provided, or every supplied scope is empty, the responder returns `400 Bad Request`.

| Parameter          | Type        | Description                                                                                    |
|--------------------|-------------|------------------------------------------------------------------------------------------------|
| `afterDate`        | date string | Transactions after this date                                                                   |
| `afterTransaction` | int         | Transactions after this transaction number                                                     |
| `afterToken`       | base64 JSON | Transactions after the given token                                                             |
| `resultType`       | int         | `PersistentHistoryResultType` raw value                                                        |
| `fetchRequest`     | base64 JSON | Filter by `PersistentHistoryTransaction` properties (e.g. `author`, `contextName`, `bundleID`) |

#### DELETE — purge history

Removes history from the store. Responds with `204 No Content`. The purge must be scoped by a non-empty value for at least one of three query parameters; if none is provided, or every supplied scope is empty, the responder returns `400 Bad Request`.

| Parameter           | Type        | Description                                                                                                               |
|---------------------|-------------|---------------------------------------------------------------------------------------------------------------------------|
| `beforeDate`        | date string | Purge transactions before this date                                                                                       |
| `beforeTransaction` | int         | Purge transactions before this number                                                                                     |
| `beforeToken`       | base64 JSON | Purge transactions before the given token                                                                                 |
| `fetchRequest`      | base64 JSON | Scope which transactions to purge by `PersistentHistoryTransaction` properties (e.g. `author`, `contextName`, `bundleID`) |

Tokens are passed as base64-encoded JSON, decoded via `PersistentHistoryToken`. The adapter (`PersistentHistoryChangeRequestAdapter`) is `@internal` and translates request parameters into a `PersistentHistoryChangeRequest` before execution. Both `/history` strategies and the MCP `persistent_history` tool execute it through `PersistentHistoryOperation`.

### Response Pipeline

Every response goes through two pipelines in sequence:

1. **User pipeline** — the transformers declared on `#[Endpoint]` or `#[Action]` (e.g. `JSONTransformer`, `NoCacheHeaderTransformer`). Determined per-responder.
2. **Infrastructure pipeline** — always runs, regardless of the responder: `CacheHeaderTransformer`, `ConditionalGetTransformer`, `RateLimitHeaderTransformer`, `SecurityHeadersTransformer`, `CORSResponseTransformer`.

Because `SecurityHeadersTransformer` is part of the infrastructure pipeline, it runs on **every** response automatically — including `ErrorResponder`, `EventStreamResponder`, and `PersistentSpace`. You do not need to add it to your own transformer list.

Key user-pipeline transformers:

- `JSONTransformer` / `HTMLTransformer` — serialization
- `NoCacheHeaderTransformer` — disables caching for the user pipeline leg
- `DownloadResponseTransformer` — sets `Content-Disposition: attachment`
- `ResponseHeaderSanitizerTransformer` — strips internal headers before sending

`ResponseTransformerContext` carries the request and all active policies into the transformer chain.

### Policies

All policies are configured on `Application` and inherited by each `Responder` via lazy property hooks:

| Property                 | Type                    | Purpose                                                                    |
|--------------------------|-------------------------|----------------------------------------------------------------------------|
| `$corsPolicy`            | `CORSPolicy`            | Allowed origins, methods, headers                                          |
| `$accessPolicy`          | `AccessPolicy`          | Access control; override with `DefaultAccessPolicy` / `PublicAccessPolicy` |
| `$securityHeadersPolicy` | `SecurityHeadersPolicy` | Security response headers                                                  |
| `$cachePolicy`           | `HTTPCachePolicy`       | ETag generation, Cache-Control defaults                                    |
| `$rateLimitPolicy`       | `RateLimitPolicy`       | Rate limiting; backends: APCu, Redis, Memcached, InMemory                  |
| `$idempotencyPolicy`     | `IdempotencyPolicy`     | Replay protection for POST/PATCH; same backends                            |

### Security & Auth

The framework auto-selects its auth mode from the environment:
- **JWT mode** — when `JWT_PRIVATE_KEY` env var is set; stateless, uses `JSONWebTokenService`.
- **Session fallback** — default for stateful/browser apps.

Authentication strategies: `BasicAuthentication`, `BearerAuthentication`, `DigestAuthentication`.
JWT codec strategies: `JSONWebTokenHS256EncoderStrategy`, `JSONWebTokenRS256DecoderStrategy`, `JSONWebTokenMLDSA65EncoderStrategy` (and the HS256, RS256 and ML-DSA-44/65/87 variants).

Access control flows through `AccessEvaluatorChain` → `AccessPolicy` → `AuthorizationService` → `AuthorizationCache`.

The default evaluator chain (AND short-circuit) is:
`SessionAuthenticationEvaluator` → `AuthenticationEvaluator` → `JSONWebTokenScopeEvaluator(access)` → `JSONWebTokenAccessTimeEvaluator` → `JSONWebTokenEnabledEvaluator` → `JSONWebTokenVersionEvaluator` → `JSONWebTokenAudienceEvaluator` → `AuthorizationEvaluator`

The `/refresh` action uses a shorter chain that accepts only the refresh-scoped token: `AuthenticationEvaluator` → `JSONWebTokenScopeEvaluator(refresh)` → `JSONWebTokenRefreshTimeEvaluator` → `JSONWebTokenEnabledEvaluator` → `JSONWebTokenVersionEvaluator` → `JSONWebTokenAudienceEvaluator`. It skips the session and authorization evaluators. A token carrying the `MCP_TOKEN_AUDIENCE` audience opens `/mcp` and nothing else, `/login` and `/refresh` included.

With `JWT_REFRESH_VALIDITY_TIME_INTERVAL` set, `login` and `refresh` issue two tokens: an access-scoped one in the body and a refresh-scoped one in the `refreshToken` cookie (`RefreshTokenCookie`, written by `RefreshTokenCookieTransformer`). `/refresh` then reads the cookie and ignores the `Authorization` header, and its chain uses `JSONWebTokenAccessTimeEvaluator`, so an expired refresh token is rejected. Without the variable a single token carries both scopes and can be renewed after it expires.

Field-level security is declared with `#[Readable]` and `#[Writable]` attributes on managed object properties. `FieldSecurityFilter` applies them at read and write time with a static reflection cache. `#[Owner]` marks the ownership field; `OwnershipService` enforces it on PATCH and DELETE.

#### Resource-level `#[Readable]` / `#[Writable]`

Both attributes also target a **class**, where they gate the row rather than a field. `ResourceRule` resolves them and `FieldSecurityPolicy` applies all three of their arguments — `by` roles, `where` condition and `scope`:

- **Read** — `resourceReadPredicate()` returns a predicate to AND-fold into the fetch. A subject the rule excludes gets `FALSEPREDICATE`, so a listing omits every row and a read by id yields nothing. Never a 403: the rows stay indistinguishable from absent ones, and the predicate composes with everything else narrowing the fetch.
- **Write** — `enforceResourceAccess()` throws `ForbiddenException`. A write names the row it targets, so denying it cannot be expressed as an empty result.

The asymmetry is deliberate; do **not** "fix" the read side to throw.

A rule declaring `AuthorizationScope::own` narrows to the subject's own rows, independently of the request's `own` token scope — the attribute is a second, declarative source of the same restriction, and the two are allowed to overlap. When that restriction cannot be expressed (no authenticated subject, or the class declares no `#[Owner]`) it **closes**: no rows on read, denial on write.

That last point is intentionally asymmetric to `OwnershipService`/`enforceOwnership`, which treat a missing owner as nothing to enforce and pass. That permissive default is what keeps `#[Owner]` from being mandatory everywhere, and it stays. But a rule that explicitly asks for `own` must not accept a row nobody owns — do not unify the two behaviours.

`#[Owner]` may name another resource instead of the user; `OwnerResolver::getOwnerKeyPath()` follows the chain (`note.thread.user`) and the class inherits the `own` scope of what it hangs from, never its roles or its condition. An `own`-scoped resource is private however a request reaches it, which is what `PrivateResourceGuard` adds to the policy: it filters nested rows on read, refuses nested values before they are applied, and refuses key paths that cross into the resource from outside. Declaring an owner alone does not make a resource private.

#### MCP tools and row-level rules

An MCP request URL is always `/mcp`, so none of the URL-driven guards protecting a regular endpoint apply. Entity-level RBAC is enforced by `AbstractTool::call()` — the only entry `ToolRegistry` uses — before `executeCore()`, against the `AbstractTool::$authorizationResource` and `$authorizationAction` hooks — the `entityName` argument and `read`/`update` by default — through `AccessPolicy::allowsAccess()`, the same decision `AuthorizationEvaluator` asks for HTTP. One resource per call, as in HTTP. Row- and field-level rules belong to the persistent space operations, and a tool reads and writes by performing them; a tool that reads the context directly reads rows the caller is not entitled to:

- **`ReadPersistentSpaceOperation` / `CountPersistentSpaceOperation` / `FetchPersistentSpaceOperation`** — the reads. `FieldSecurityPolicy::applyReadScope()` folds in the ownership scope and the resource-level `#[Readable]`. `Read` filters each object to its readable fields as it is accessed, so a batched fetch stays batched; `Fetch` performed as it is returns the objects of that scope unfiltered, for a tool that computes over them rather than returning them.
- **`Create` / `Update` / `Delete` / `ModifyPersistentSpaceOperation`** — the writes, the same ones `PersistentSpace` runs: the row is looked up within the read scope, so a write never reaches a row its read would not see, then `enforceOwnership` for the operation's own action, `enforceResourceAccess` (after populating the object on create, so a `where` sees the values being written) and `applySecureUpdate`, and the answer is the stored row filtered by `applySecureRead`. `Modify` runs the same sequence for a domain change passed as a closure instead of values.

The field-level `#[Readable]` filters what a returned row carries, nothing more: a dictionary result or a value computed over objects is not filtered, and a tool does not check the key paths of its predicate for them. Do **not** add per-field read checks to a tool. The one check on key paths is by row, and `applyReadScope()` already makes it: they cannot cross into a private resource.

This applies to custom tools in an application's `src/MCPTools/` exactly as it does to the built-in ones.

#### MCP resources carry no data

An MCP App's user interface is a resource in `src/MCPResources/`: markup with a `ui://` uri, read through `resources/read`. **A resource is a template and must never embed rows.** The data a UI shows arrives through ordinary `tools/call` requests, where `AbstractTool::call()` applies RBAC, ownership and the row- and field-level rules for the caller making them. Markup that carried rows would hand them to anyone who can read the resource, with `FieldSecurityPolicy` never consulted.

`AbstractResource` is therefore constructed with **no `ManagedObjectContext`** — unlike `AbstractTool`, which needs one to query. That omission is the guardrail; do not add the context to make a resource "convenient", and do not render one through `ViewController`'s template machinery, whose `#[Outlet]` reflection exists to put data into a template.

The markup carries its own obligations, and skipping one leaves the server looking correct while the view renders as text: `ui/initialize` must carry `appInfo`, `appCapabilities` and `protocolVersion` (the extension's revision, not the one `/mcp` negotiated), then `ui/notifications/initialized`, then **`ui/notifications/size-changed`** — an iframe cannot size itself, so a view that never reports its size is given no room whatever it draws. Do **not** validate a view against a hand-written host simulator: it answers what the page sends and ignores what the page omits, so it confirms the author's reading of the protocol instead of the protocol. See MCP.md for the sequence and how to debug a view that will not render.

A tool names the App that renders its answer with `uiResourceUri`, emitted as `_meta.ui.resourceUri`. A tool's own answer also travels as `structuredContent` for that UI to read — contributed automatically by `jsonResult()`, or explicitly with `structuredResult()` when the text is prose. Do **not** reach for a mutable `$this->data` hook to carry it: `structuredContent` is the call's own state, kept on the clone of the tool the registry runs it on.

`structuredContent` is an addition, never a replacement: a client that renders no UI receives `content` alone, so a tool that moves its real answer into the payload and leaves the text a stub answers nothing at all on most clients. The negotiation the extension defines (`capabilities.extensions["io.modelcontextprotocol/ui"]`) is **not** read, and tool `visibility` is not implemented — both deliberately out of scope until an App in production needs them, so do not assume a tool can tell whether a UI is rendering it.

### Property Hooks

The codebase uses PHP 8.5 property hooks throughout for lazy initialization:

```php
private(set) SomeService $service {
    get => $this->service ??= new SomeService(...);
}
```

Do **not** convert these to constructor injection or traditional getters — this is a deliberate architectural pattern.

An MCP tool follows the same pattern for its call's state. `AbstractTool::call()` keeps the call's arguments as `$this->arguments`, as `SQLStoreRequestContext` keeps its `$connection`, and what a tool derives from them — `$fetchRequest`, `$entityName`, `$authorizationResource` — is a hook reading `$this->arguments`. `ToolRegistry::call()` runs each call on a clone of the registered tool, so such a hook may memoize with `??=`: the clone lives for one call, and a nested call runs on a clone of its own. A tool invoked through `call()` directly, outside the registry, does not get that isolation. Whether a call only reads is `$isReadOnly`, declared by the tool for every call and read before `call()` assigns the arguments; the default `$authorizationAction` follows from it. Do **not** reintroduce a per-call classification: a tool that reads and writes is two tools.

Not everything on a tool is a hook. A value fixed per tool — `$name`, `$inputSchema`, `$isReadOnly` and the other annotation flags — is a plain `protected(set)` property the subclass redeclares with its value (no `public`: the get visibility is already public). A property that is a hook in the parent — `$authorizationResource`, `$authorizationAction`, `$isCacheable` — is overridden with a hook: redeclared as a plain property, PHP keeps running the parent's hook and silently ignores the value.

### Abstract bases requiring annotations

Abstract classes used as polymporphic bases (`ResponseTransformer`, etc.) must carry both:
```php
/** @psalm-consistent-constructor */
/** @phpstan-consistent-constructor */
```

## Code Style Rules

- **No `?? null` or `?? ""` with `Dictionary`** — `Dictionary::offsetGet` already returns `null` for missing keys. Read keys directly: `$dict["key"]` or `(string)$dict["key"]`.
- **Short array syntax** — always `[]`, never `array()`.
- **PSR-12** with strict params (`declare(strict_types=1)` in all files).
- **Transformer chains** — compact style, minimal line breaks; match the surrounding code.
- **No constructor property promotion** — skipped in Rector config by design.
- **No `readonly` property conversion** — also skipped in Rector.
- **Double quotes** — always use `"string"`, never `'string'`. Prefer interpolation over concatenation: `"$var:"` instead of `$var . ":"`. Use curly braces only when necessary (e.g. `"{$obj->prop}"`, `"{$arr['key']}"`)

## Releasing

`Info.plist` carries the released version, and nothing derives it from the git tag. When a release is cut, `CFBundleShortVersionString` becomes the tagged version with no prefix (`1.0.1`, never `v1.0.1`) and `CFBundleVersion` — the build number — is incremented. The **tag itself is named `v1.0.1`**, with the prefix: the bundle string and the tag name differ by exactly that `v`. `composer.json` declares no `version`: Packagist reads the tag.

`CHANGELOG.md` is written as the change is made, under `## [Unreleased]`, when a consumer would notice it — behaviour, a signature, a default, a message they read. Tagging renames that section and opens an empty one; it does not gather entries.

The full policy, and what else runs before a tag, is in [Foundation's VERSIONING.md](https://github.com/dantesabatier/Foundation/blob/master/VERSIONING.md).
