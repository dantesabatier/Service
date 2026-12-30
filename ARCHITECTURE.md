# Service Framework — Architecture Guide

This document describes the internal architecture of the Service framework: how requests are received, routed, secured, and answered; how persistence integrates into that pipeline; and how the built-in subsystems — REST automation, MCP, event streaming, and server-side rendering — fit together.

Service is the application layer of the Sabatier SDK, alongside Foundation and CoreData. This guide begins at the generated application boundary: Singularity owns model and project generation, while Service owns execution and the extension points available after generation.

---

## Table of Contents

1. [Design Philosophy](#1-design-philosophy)
2. [Application Lifecycle](#2-application-lifecycle)
3. [Request Pipeline](#3-request-pipeline)
4. [The Responder Chain](#4-the-responder-chain)
5. [Routing: Endpoints and Actions](#5-routing-endpoints-and-actions)
6. [Built-in Responders](#6-built-in-responders)
7. [PersistentSpace — Automatic REST](#7-persistentspace--automatic-rest)
8. [The Response Pipeline](#8-the-response-pipeline)
9. [Security Architecture](#9-security-architecture)
10. [Rate Limiting and Idempotency](#10-rate-limiting-and-idempotency)
11. [CORS and Security Headers](#11-cors-and-security-headers)
12. [MCP Server](#12-mcp-server)
13. [Event Streaming](#13-event-streaming)
14. [Server-Side Rendering](#14-server-side-rendering)
15. [Scheduled Jobs](#15-scheduled-jobs)
16. [Application Delegate](#16-application-delegate)
17. [Environment Configuration Reference](#17-environment-configuration-reference)

---

## 1. Design Philosophy

Service is built on three convictions that shape every design decision.

**Convention over configuration, but configuration over magic.** The framework makes strong choices — request routing without tables, REST APIs without controllers, security without decorators — but every default is an explicit, named class that you can replace. There is no runtime reflection that hides what is happening.

**The model is the source of truth.** The Core Data schema drives everything: it generates the REST surface, the authorization query, the MCP tool catalogue, and the field-level access rules. You define the domain once; the framework derives the infrastructure from it.

**Security is structural.** Authentication, authorization, field-level access control, rate limiting, and idempotency are not middleware stacks you assemble. They live in the pipeline, run unconditionally on every request, and require an explicit decision to relax — not to enable.

---

## 2. Application Lifecycle

`Application` is a singleton (`Application::shared()`) that serves as both the root of the responder chain and the container for all shared services: the Core Data stack, authentication, authorization, policies, and session.

When `run()` is called, the application executes a fixed sequence of steps before any user code runs:

1. **Bootstrap** — discovers and initializes the application delegate; registers authentication strategies and JWT signing algorithms.
2. **Preflight** — if the request is a CORS preflight (`OPTIONS` with an `Origin` header), it is answered immediately and the pipeline exits.
3. **Application initialization** — notifies the delegate (`applicationWillFinishLaunching`), loads the Core Data persistent store, and registers a shutdown handler that catches fatal PHP errors and converts them to structured error responses.
4. **Rate limiting** — increments the counters for the current client and rejects the request with `429 Too Many Requests` once either is spent. Every counter is keyed on the remote address: this step runs before any credential is verified, so a claimed username is not something the key may rest on. See §10.
5. **Access enforcement** — resolves the first responder for the request and evaluates the full access evaluator chain. If the chain rejects the request, a `401 Unauthorized` or `403 Forbidden` response is emitted immediately.
6. **Transaction author** — wires the authenticated user's identity into the Core Data context so that persistent history records who performed every write.
7. **Response** — asks the first responder to produce its response and sends it.

Any uncaught `Throwable` at any step is caught and forwarded to `ErrorResponder`, which produces a structured JSON error response with the appropriate status code and, in development mode, the exception message.

---

## 3. Request Pipeline

```
Incoming HTTP request
        │
        ▼
   Preflight?  ──yes──▶  CORS response (exit)
        │ no
        ▼
   initializeApplication()
        │
        ▼
   enforceRateLimitIfNeeded()
        │
        ▼
   checkAccessPermissions()  ◀── resolves firstResponder (lazy)
        │
        ▼
   setTransactionAuthor()
        │
        ▼
   firstResponder→response
        │
        ├── user pipeline (transformers from #[Endpoint]/#[Action])
        └── infrastructure pipeline (cache, security headers, CORS, rate-limit headers)
        │
        ▼
   response→send()
```

The distinction between the user pipeline and the infrastructure pipeline is important: user transformers (JSON serialization, HTML rendering, download formatting) are declared per-endpoint and can vary; infrastructure transformers (`SecurityHeadersTransformer`, `CORSResponseTransformer`, `RateLimitHeaderTransformer`, `CacheHeaderTransformer`, `ConditionalGetTransformer`) run on every response regardless of the endpoint and cannot be removed.

---

## 4. The Responder Chain

The responder chain is an ordered linked list of `Responder` objects. The framework builds it once per request by concatenating the custom responders discovered from the application's source tree with a fixed sequence of built-in responders. The chain is headed by `AuthenticationManager`, which `Application` hands to `FirstResponderResolver` as the default responder, so the login, logout and refresh routes are matched before anything else claims the request:

```
[custom responders from src/Responders/ and src/ViewControllers/]
    → AuthenticationManager
    → PersistentSpace
    → PersistentHistoryResponder
    → ResourceManager
    → Preferences
    → Uploader
    → Downloader
    → MCPResponder
    → HomeController
```

The framework walks this chain and calls `isFirstResponder` on each node. The first node that returns `true` for the current request URL becomes the active responder. If no node matches, a `NotFoundException` is thrown.

Each responder holds a reference to the next one via `$nextResponder`. A responder that does not handle a request can forward it down the chain, and the chain itself is a first-class object that can be inspected.

`Responder` is the base class. It exposes:
- The current `Request` and `Session` as shared, lazily-initialised properties.
- The `ManagedObjectContext` (Core Data's view context) for data access.
- All active policies (`corsPolicy`, `cachePolicy`, `rateLimitPolicy`, etc.) inherited from `Application` via property hooks.
- The `$response` property, which executes the full response lifecycle: method validation, session management, idempotency, action dispatch, and pipeline execution.

---

## 5. Routing: Endpoints and Actions

Routing is entirely attribute-driven. There are no routing tables, route registrars, or configuration files.

**`#[Endpoint(path, transformers)]`** marks a class as a GET handler. The `path` is matched against the incoming URL. If omitted, the class name is used as the path. `transformers` is the ordered list of response transformer classes applied to every response from this endpoint.

**`#[Action(method, path, transformers)]`** marks a method as handling a mutating request (POST, PATCH, DELETE, PUT). No built-in responder declares a `PUT` action — the dispatch accepts the verb so an application can, and the framework itself never routes through it. The `path` defaults to `/{methodName}`. When a mutating request arrives, the framework calls the matching action method, which sets `$this->data` and `$this->statusCode` as side effects, then passes the response through the action's own transformer chain.

`ResponderResolution` handles the matching: it reads the `#[Endpoint]` and `#[Action]` attributes on the class at construction time, compares the URL path against the configured routes, and returns whether the responder claims the request and, if so, which action method to call.

The effect is that routing is co-located with the handler code. Every `Responder` subclass is self-describing: its route, the HTTP methods it accepts, and the transformers it applies are all visible in the class declaration.

---

## 6. Built-in Responders

These responders are always present in the chain, in this order of priority after custom responders:

**`PersistentHistoryResponder`** exposes the Core Data persistent history log at `/history`. It accepts `GET` (fetch transactions) and `DELETE` (purge transactions). Both verbs require a non-empty scoping parameter: fetch uses `afterDate`, `afterTransaction`, or `afterToken`; delete uses `beforeDate`, `beforeTransaction`, or `beforeToken`. Omitting the scope or sending only empty values returns `400 Bad Request`. When several are present, date takes precedence over transaction, which takes precedence over token. `GET` returns a JSON payload; `DELETE` returns `204 No Content`. Tokens are passed as base64-encoded JSON. This responder requires persistent history tracking to be enabled via `PersistentHistoryTrackingKey` in `UserDefaults`; `Application` sets that option automatically when configured. It overrides `$response` directly because `GET` and `DELETE` produce fundamentally different response shapes (body vs. bodyless) that cannot be unified through the `$data` hook.

**`ResourceManager`** serves static files. It delegates the decision to `StaticResourcePolicy`, which determines whether the URL maps to a physical file in a public directory and how it should be cached. The `StaticResourceDisposition` it returns carries a `maxAge` and an `immutable` flag, which `ResourceManager` emits through `StaticCacheHeaderTransformer` in the user pipeline — independently of the application's `HTTPCachePolicy` (which targets dynamic API responses). Public bundle resources (`Resources`, `vendor`, `node_modules`, …) get `public, max-age=N, immutable` with `N` defaulting to one year and overridable via `STATIC_RESOURCE_MAX_AGE`; optional browser files like `favicon.ico` and `robots.txt` get a shorter `public, max-age`; everything else gets `no-cache`. Extra public directories — typically a bundler's output directory such as Vite's `Build` or `dist` — are declared through the `STATIC_PUBLIC_DIRECTORIES` environment variable (comma-separated, relative to the bundle root); their fingerprinted contents are then served with the same long-lived `immutable` policy. Because the user pipeline writes `Cache-Control` first, the downstream `CacheHeaderTransformer` leaves it untouched. Only `GET` and `HEAD` are accepted.

**`Preferences`** exposes the application's `UserDefaults` store at `/Preferences`. `GET` returns the full key-value dictionary as JSON; `PATCH` merges the request body into the store through its `synchronize` action. This is always no-cache.

**`Uploader`** receives `multipart/form-data` uploads at `/upload`. The request names a subdirectory, never a path; without one the upload lands in `Public`, which is also the only directory accepted until the deployment lists its own in `FILE_TRANSFER_DIRECTORIES`; `FileTransferPolicy` resolves where each file lands and under what name, creates the directory if absent, moves each uploaded file from the PHP temporary location into place, and returns an array of the saved filenames. Both the subdirectory and each filename must be a single alphanumeric slug (`[A-Za-z0-9_-]`), stem and extension alike — a name that could describe another location is refused rather than adjusted, since storing a file under a name nobody asked for is harder to explain than a `400`. Existing files at the target path are silently replaced.

Two checks precede all of that. A file the transport itself rejected — over `upload_max_filesize`, arriving incomplete — is answered with `400` and the reason, rather than passing a size check with a size of zero and failing to move; and `is_uploaded_file()` confirms the temporary path was produced by this request's upload, so a `tmp_name` that names some other file on the server moves nothing.

Permissions default to `0777`, deliberately: a deployment whose writing and reading processes are different users cannot read back a stricter file, and what the endpoint serves is mediated by the responder chain rather than by the filesystem. Tighten it with `FILE_TRANSFER_FILE_PERMISSIONS` where the deployment allows. What may be uploaded is a question of authorization, not of file type — the endpoint sits behind the same RBAC every other responder does, and a role entitled to upload is trusted with what it uploads. `FILE_TRANSFER_ALLOWED_EXTENSIONS` is there for an application that wants to narrow that.

**`Downloader`** responds to `POST /download` with a file attachment. The request body contains the URL of the file to serve; its path is split into a directory and a filename, `FileTransferPolicy` resolves those two names against the document root, and the file is read, its MIME type and character encoding detected, and delivered with a `Content-Disposition: attachment` header. The POST method is used deliberately — the URL of the file to download is a parameter, not a path segment, which avoids exposing arbitrary file paths in GET URLs.

Only names travel to the policy, never a path, so nothing the request sends can describe a location outside the directory the policy chose — there is no path left to canonicalize or prefix-check. The location must be exactly one directory deep, matching the single level `Uploader` writes to. The default policy then asks `StaticResourcePolicy` about the resolved URL, so a download answers to the same rules a static request does rather than deciding on its own.

**`MCPResponder`** exposes the full Core Data model as an MCP tool server at `/mcp`. See [Section 12](#12-mcp-server).

**`HomeController`** is the chain's final fallback: it answers `GET /` with an HTML page rendered from a template, populated with the application name, version, and copyright from the main bundle's `Info.plist`. Its styles are inline, so it is served with a `Content-Security-Policy` of its own instead of the one in `SECURITY_CSP`.

---

## 7. PersistentSpace — Automatic REST

`PersistentSpace` is the framework's most powerful built-in responder. It activates whenever the last path component of the URL matches the name of a Core Data entity in the managed object model. No registration, no controller, no serializer — the entity's name in the schema is its URL.

For a model containing `User`, `Post`, and `Comment` entities, the framework automatically exposes:

```
GET    /User
POST   /User
PATCH  /User
DELETE /User
GET    /Post
...
```

Every endpoint is immediately functional, secured, and consistent.

### Read (GET)

Queries are expressed as URL parameters. There are two modes:

- **Simple filters**: each query parameter becomes a `field = value` predicate. Multiple parameters are AND-combined. Example: `GET /Post?status=published&authorID=42`.
- **Full fetch request**: a single `fetchRequest` parameter containing a base64-encoded JSON object that encodes the complete `FetchRequest` — predicates, sort descriptors, pagination, result type, projection and grouping. This is the mode used by rich clients and by the MCP tools.

Orthogonal to both is the `Serialization` header, which carries the response shape. `RequestToFetchRequestAdapter` builds the `FetchRequest` from the URL and then assigns the header's shape onto it, so the two compose rather than compete: the parameters select the rows, the header decides what each row carries. The header is the only channel for it over HTTP — the `fetchRequest` JSON has no `serialization` field.

When a user's authorization scope is `own`, the framework automatically appends an ownership predicate to the query, so users only see records they own — at the database level, not by post-filtering in PHP.

When `fetchBatchSize` is set on the fetch request, the response is streamed: records are serialised and flushed incrementally rather than accumulated in memory, which is important for large result sets.

### Projection: the client's query, without a query language

A client states the shape it wants and receives exactly that. The shape is a nested dictionary — an attribute mapped to `true`, a relationship mapped to a nested shape — and it nests to any depth. This is the capability a separate query layer is usually introduced to provide, and the framework reaches it without one: no schema language, no resolvers, no query runtime, and no second description of a model Core Data already describes.

The shape is not a filter over an assembled response. `FetchRequest::$serialization` **determines what is retrieved from the store**: `SQLGenerator` derives the SELECT column list from it, emits a JOIN for every relationship it names, and computes `needsDistinct` from its structure. An object graph three levels deep is one statement, not one query per record — the N+1 problem is absent by construction rather than solved by a batching layer.

Default and override meet in the same property. Left alone, `$serialization` derives itself from the entity: every serializable attribute, shaped by the model. Assigning the `Serialization` header's shape replaces that derivation. Lazily, in a property hook — so a request that asks for nothing pays for nothing.

Three properties follow from putting the shape in the fetch rather than beside it:

- **It composes with security at the top level.** `applyReadScope` narrows the fetch before it runs and `applySecureRead` filters what comes back, both against the entity being fetched. A shape asking for one of its restricted fields widens nothing. But both act on the root: `FieldSecurityFilter::filterByAttribute` resolves rules from `$this->resource::class` against first-level keys, so attributes reached through a nested relationship are returned unfiltered by `#[Readable]`. Depth is the boundary of that attribute. What does hold at any depth belongs to the model, not to Service: `ManagedObject::serializedProperties` wraps an attribute whose `PropertyDescription::$isSensitive` is set in a `SensitiveValue`, which serialises as its type's description rather than its value. A field reachable through a relationship is protected by that flag or not at all. Rows are another matter: those of a resource scoped to `own` are filtered at any depth by `PrivateResourceGuard`, which also refuses nested values and key paths that reach them.
- **It composes with the rest of the request.** Predicate, sort, pagination, ownership scoping and batching are unaffected by the shape, and it is unaffected by them. `fetchBatchSize` streams a projected graph as readily as a flat one.
- **It stays inside HTTP.** The shape rides a header on an ordinary `GET`, so the response stays cacheable and conditional. `ConditionalGetTransformer` hashes the projected body, so an `ETag` already distinguishes two shapes of the same rows and a repeated request answers `304`. A shared cache keyed on the URL alone would not: it needs `HTTP_CACHE_VARY` set to name the `Serialization` header. A single POSTed query endpoint forfeits the whole mechanism.

Applying the shape to the results is CoreData's work, not Service's. `SQLFetchRequestContext` calls `ManagedObject::serialized($serialization)` on each row, and `ManagedObjectSerializationPreparer` walks the graph from there, setting each reached object's serialization keys to what the shape asks of it. Three consequences are worth knowing before designing against it:

- **A shape grows where branches meet.** The graph can reach one object down two paths asking for different things — an author by email, the same user by name under a comment. The preparer merges the shapes rather than letting the second visit overwrite the first, so the object emits the union of both. An object's projection is therefore a property of the whole request, not of the branch that reached it first.
- **Cycles terminate by exhaustion, not by depth.** The walk stops at a visit that adds nothing to a shape already merged. A cycle's second lap contributes nothing and ends there, while a branch that still has something to add is followed even if the object was seen before. There is no depth counter to tune and no fixed limit to hit.
- **Unknown keys are dropped, not rejected.** `applySerializationShape` keeps only keys the entity defines. If none survives, it returns early and the object falls back to `defaultSerializationKeys` — a shape that is entirely misspelled is ignored, and the response is the full default representation rather than an error.

The MCP `fetch` tool exposes the same mechanism as a `serialization` argument, over the same `FetchRequest`. One projection engine, two transports — differing in validation: `FetchTool::validateShape` checks every key against the schema and fails with the list of valid names, which the HTTP header does not do.

### Mutations (POST, PATCH, DELETE)

- **POST** inserts a new object. If the body includes an `objectID`, a uniqueness check runs first; a conflict throws `409`. The framework calls `applySecureUpdate` on the new object before saving, which hashes passwords for `Authorizable` entities and strips fields the user is not allowed to write.
- **PATCH** fetches the object by `objectID` within the caller's read scope (a row the caller cannot read is `404`), enforces ownership for `update` and the resource-level `#[Writable]`, applies the secure write filter, and saves only if the context has actual changes (avoiding unnecessary writes). The body must carry at least one of the object's own attributes: changing only its relationships does not mark it as updated, so its `willSave()` does not run.
- **DELETE** fetches by `objectID` within the read scope, enforces ownership for `delete` and the resource-level `#[Writable]`, deletes, and returns `204 No Content`.

Every mutating operation re-fetches the object after saving and applies `applySecureRead` before returning it, so the response always reflects the committed state with fields filtered for the current user. Each is a `PersistentSpaceOperation` (`CreatePersistentSpaceOperation`, `UpdatePersistentSpaceOperation`, `DeletePersistentSpaceOperation`) that the MCP write tools run too.

### Field-Level Security

Field-level security is declared on the managed object class with two PHP attributes:

- **`#[Readable(by: ['admin'], scope: AuthorizationScope::all)]`** — controls which roles can see a field in API responses.
- **`#[Writable(by: ['admin', 'owner'], scope: AuthorizationScope::own)]`** — controls which roles can write a field.

`FieldSecurityFilter` reads these attributes by reflection (cached statically per class after the first access) and removes restricted fields from the payload. If a field's scope is `own`, the user must also be the record's owner to access it.

### Ownership

A single `#[Owner]` attribute on a managed object property designates it as the owner field. `OwnerResolver` discovers it by reflection (also cached), and `OwnershipService` checks equality between the current user and the field value. On a relationship to another resource the owner is that resource's, followed until it reaches the user, and the class inherits its `own` scope. A user that declares no `#[Owner]` owns itself, so `User:update:own` lets each person change their own account and nobody else's; reads of users are not narrowed by it. Ownership enforcement is applied on both reads (predicate injection) and writes (`enforceOwnership` throws `403` if the check fails). It applies to an action only when the authorization scopes restrict that action to `own` (`Order:read:own` narrows reads, not deletes), and a scope granting the same action on `all` rows wins. A JSON Web Token carries those scopes; a user authenticated with Basic or Digest reads the same ones from `AuthorizationService`'s cache.

---

## 8. The Response Pipeline

Every response passes through two sequential transformer pipelines managed by `ResponsePipeline`.

**User pipeline** — transformers declared in `#[Endpoint]` and `#[Action]` attributes. These shape the content of the response: `JSONTransformer` serialises the body to JSON and sets `Content-Type: application/json`; `HTMLTransformer` renders the body as an HTML string; `DownloadResponseTransformer` sets attachment headers; `NoCacheHeaderTransformer` disables client caching for volatile responses.

**Infrastructure pipeline** — five transformers that run unconditionally after the user pipeline on every response:

| Transformer                  | Responsibility                                                                     |
|------------------------------|------------------------------------------------------------------------------------|
| `CacheHeaderTransformer`     | Writes `ETag` and `Cache-Control` headers from `HTTPCachePolicy`                   |
| `ConditionalGetTransformer`  | Evaluates `If-None-Match` / `If-Modified-Since` and returns `304` when appropriate |
| `RateLimitHeaderTransformer` | Appends `X-RateLimit-Limit`, `X-RateLimit-Remaining`, `X-RateLimit-Reset`          |
| `SecurityHeadersTransformer` | Writes all security-related headers (CSP, HSTS, X-Frame-Options, etc.)             |
| `CORSResponseTransformer`    | Writes `Access-Control-*` headers if the request origin is permitted               |

`ResponseTransformerContext` is the shared object that carries the current request, all active policies, and the rate-limit state into every transformer. Transformers receive it at construction and read what they need from it.

`ErrorResponder` uses its own fixed pipeline — `JSONTransformer → ResponseHeaderSanitizerTransformer → RateLimitHeaderTransformer → SecurityHeadersTransformer → CORSResponseTransformer` — to ensure that error responses are always well-formed JSON with the same security headers as successful ones.

---

## 9. Security Architecture

Security is composed of several independent layers that each enforce a distinct concern. They are not middleware stacks — they are integrated into the framework's pipeline and run automatically.

### 9.1 Authentication

The framework detects the authentication scheme from the `Authorization` header and delegates to the matching strategy:

- **Basic** — decodes the `base64(username:password)` credential and verifies the password with `password_verify()` against the stored hash.
- **Bearer (JWT)** — decodes the JWT using the configured signing key, extracts the `sub` claim as the username, and trusts the token's validity (signature, expiry, and version are checked separately in the evaluator chain).
- **Digest** — implements RFC 7616 hash-response verification. Supports SHA-256, SHA-512-256, and MD5 algorithms.

All three strategies share a base class, `Authentication`, that lazily resolves the authenticated user entity from the database via `AuthenticationService`. The service scans the managed object model on first use to locate the entity class that implements the `Authorizable` interface, then fetches it by username with the minimum set of attributes needed for authentication.

Custom authentication strategies can be registered with `AuthenticationResolver::registerClass()`.

### 9.2 JWT

The JWT subsystem is a full implementation of the standard: header, payload, and signature are each typed objects. The signing algorithm is selected at runtime from the `JWTSignatureAlgorithmKey` environment variable (default: HS256). The ML-DSA levels are post-quantum signatures (FIPS 204) and need PHP linked against OpenSSL 3.5 or later; their tokens weigh 3.5 to 6.5 KB, too much for a cookie.

A token issued at login contains:

- Standard claims: `iss` (host), `sub` (username), `exp`, `nbf`, `iat`, `jti` (random 16-byte ID)
- **`enb`** — the user's `isEnabled` flag, embedded in the token so the evaluator chain can check it without a database round-trip
- **`ver`** — the user's `refreshTokenVersion` counter, used to invalidate all outstanding tokens when the user logs out or changes credentials
- **`scp`** — technical scopes: `access` and/or `refresh`, which govern which endpoints the token can be used with
- **`authz`** — authorization scopes, strings of the form `resource:action:scope` (e.g., `posts:read:all`, `comments:create:own`), pre-computed at login from the user's roles so that most authorization decisions can be made without a database query

JWT coder strategies follow the same plugin pattern as authentication strategies: `JSONWebTokenCoderStrategyFactory` maintains separate registries for encoders and decoders, and the correct strategy is selected by matching the algorithm.

### 9.3 Access Evaluator Chain

`AuthenticationManager::$isProtectedContentAvailable` evaluates a chain of `AccessEvaluator` implementations in AND-short-circuit order. The chain differs depending on the endpoint:

For normal requests, the chain is:

1. **`SessionAuthenticationEvaluator`** — if JWT is not configured, confirms the PHP session is active and marked as authenticated.
2. **`AuthenticationEvaluator`** — verifies the credential is valid (password match or valid JWT structure).
3. **`JSONWebTokenScopeEvaluator(access)`** — verifies the token carries the `access` technical scope.
4. **`JSONWebTokenAccessTimeEvaluator`** — verifies `nbf ≤ now ≤ exp`.
5. **`JSONWebTokenEnabledEvaluator`** — verifies the account is enabled now, whatever the `enb` claim of the token says.
6. **`JSONWebTokenVersionEvaluator`** — verifies the token's `ver` matches the user's current `refreshTokenVersion`. If the user has logged out or the token has been invalidated, this check fails.
7. **`JSONWebTokenAudienceEvaluator`** — verifies a bearer token presented to `/mcp` carries the audience `MCP_TOKEN_AUDIENCE` names, and that one carrying it is presented nowhere else. Inert while that variable is unset.
8. **`AuthorizationEvaluator`** — verifies the user has the required permission for the requested resource and HTTP method.

For refresh requests, the chain is shorter: `AuthenticationEvaluator` → `JSONWebTokenScopeEvaluator(refresh)` → `JSONWebTokenRefreshTimeEvaluator` → `JSONWebTokenEnabledEvaluator` → `JSONWebTokenVersionEvaluator` → `JSONWebTokenAudienceEvaluator`. It accepts only a refresh-scoped token that was not issued for MCP, and drops the session and authorization checks — a token refresh is not a resource access and does not require a resource permission.

`DefaultAccessPolicy` inspects which evaluator failed to decide between `401 Unauthorized` (authentication failure) and `403 Forbidden` (authorization failure). Any evaluator tagged as `AuthorizationAccessEvaluator` produces a 403; everything else produces a 401.

### 9.4 Role-Based Authorization

The authorization model has three dimensions:

- **Resource** — the name of the entity or endpoint being accessed (matched case-insensitively).
- **Action** — `read`, `create`, `update`, `delete`, or the wildcard `any`.
- **Scope** — `all` (access to every record) or `own` (access only to records owned by the user).

`AuthorizationService::isAuthorized()` resolves permissions in three layers, from fastest to slowest:

1. **Token scopes** — if the JWT's `authz` array already contains `resource:action` or `resource:any`, access is granted immediately.
2. **In-request cache** — the resolved authorization set for this user is stored in memory for the duration of the current request.
3. **Database** — `AuthorizationResolver` fetches `Authorization` objects whose `name` matches the resource, whose `type` matches the action or `any`, and whose `roles` overlap with the user's roles. Results populate both cache layers.

This layering means that a warm-cache user with a valid JWT authorizing the requested scope never touches the database for authorization. The database is only consulted on the first request of a session or on a cold cache miss.

### 9.5 Authentication Endpoints

`AuthenticationManager` is itself a responder in the chain that exposes three actions:

- **`POST /login`** — validates credentials, then either issues a JWT (if `JWTPrivateKey` is set) or starts a session with a regenerated ID (to prevent session fixation). Returns the user object and, in JWT mode, the token.
- **`POST /logout`** — in session mode, destroys the session. In JWT mode, increments the user's `refreshTokenVersion`, which immediately invalidates all outstanding tokens for that user.
- **`POST /refresh`** — issues a new JWT from a valid refresh-scoped token. The issued token carries fresh expiry and scope information.

### 9.6 Data at Rest

`Application` passes `PersistentStoreFileProtectionKey` from `UserDefaults` to the store's options, as it does `PersistentHistoryTrackingKey`; an application registers it in its delegate, `UserDefaults::standard()->register(new Dictionary([PersistentStoreFileProtectionKey => FileProtectionType::complete]))`. With `complete`, CoreData creates every table of the store with `ENCRYPTED=YES`, which MariaDB encrypts with the server's key management plugin, and refuses to open the store when no plugin is active; with `none`, the default, the tables are declared `ENCRYPTED=NO`. Changing the value migrates an existing store in either direction the next time it opens. Table encryption does not cover the redo log, the binary log or temporary files: those are encrypted through the server's own configuration.

---

## 10. Rate Limiting and Idempotency

### Rate Limiting

Rate limiting is enforced before the first responder is consulted, and therefore before any credential is verified. That ordering is deliberate: verifying costs a Core Data lookup and a bcrypt comparison, and a limiter that waits for them lets an unauthenticated caller spend both on every request. It also means the username reaching this step is the one the request *claims*, which cannot be what the counter rests on — keyed on the name alone, anyone could exhaust another subject's quota by asserting their username, or escape the address limit entirely by inventing a new name per request.

Every key therefore carries `REMOTE_ADDR`, the real TCP peer, which no request header can forge:

- `rate_limit:ip:<address>` is incremented for every request, and is what bounds the cost of the work still ahead.
- `rate_limit:ip:<address>:user:<claimed>` is incremented as well when the request names a subject, granting it the larger `RATE_LIMIT_MAX_REQUESTS_USER` allowance within that address.

A request that names a subject is held to the user allowance on both counters, so a legitimate client is not tied to the anonymous limit, while one rotating usernames gains nothing — the address counter is the same one either way. Clients sharing an egress address (behind a NAT or forward proxy) share the address counter. The reported quota describes whichever counter is closer to being spent, since that is the one the client will hit. The counter and TTL are stored in a configurable backend.

Available backends: APCu (default, shared memory within a single server), Redis, Memcached, and InMemory (process-scoped, for testing). The backend is configured by replacing `Application::$rateLimitStore`.

When the limit is exceeded, the framework throws `429 Too Many Requests` with a `Retry-After` header set to the remaining TTL of the current window. The `RateLimitHeaderTransformer` appends `X-RateLimit-Limit`, `X-RateLimit-Remaining`, and `X-RateLimit-Reset` to every response so clients can track their quota without waiting for a rejection.

### Idempotency

For `POST` and `PATCH` requests, the framework supports the `Idempotency-Key` header. The key is combined with the HTTP method, URL path, and user identity to form a composite cache key.

If the same key arrives while the first request is still processing, the framework returns `409 Conflict`. If the first request has completed, the cached response is replayed directly through the infrastructure transformer pipeline (so it still gets up-to-date security and rate-limit headers) without re-executing the action.

The same four backends (APCu, Redis, Memcached, InMemory) are available for idempotency storage.

---

## 11. CORS and Security Headers

### CORS

`CORSPolicy` is a value object built from environment variables at startup. It carries allowed origins, methods, headers, the `allowCredentials` flag, and the set of exposed headers.

Each responder narrows the global policy to its own capabilities: the effective allowed methods and headers are the intersection of the application-wide policy and the responder's declared `$allowedMethods` and `$allowedHeaders`. This means the `Access-Control-Allow-Methods` header on `/login` only lists the methods `AuthenticationManager` actually handles, not everything the application supports.

`CORSResponseTransformer` writes the `Access-Control-*` headers on every response for which the request's `Origin` is in the allowed set. Preflight (`OPTIONS`) requests are handled before the main pipeline even starts, by `PreflightResponder`.

### Security Headers

`SecurityHeadersPolicy` is another environment-driven value object. It holds values for six headers. Four have non-null defaults:

| Header                   | Default              |
|--------------------------|----------------------|
| `X-Content-Type-Options` | `nosniff`            |
| `X-Frame-Options`        | `SAMEORIGIN`         |
| `Referrer-Policy`        | configurable default |
| `Permissions-Policy`     | configurable default |

`Content-Security-Policy` and `Strict-Transport-Security` are `null` by default and must be configured explicitly — their values are application-specific. `SecurityHeadersTransformer` omits any header whose policy value is null, so partial configurations are valid.

The policy can be replaced programmatically in the application delegate:

```php
Application::shared()->securityHeadersPolicy = new SecurityHeadersPolicy(
    contentSecurityPolicy: "default-src 'self'",
    strictTransportSecurity: "max-age=31536000; includeSubDomains"
);
```

---

## 12. MCP Server

The MCP (Model Context Protocol) server exposes the application's data model as a JSON-RPC 2.0 tool catalogue that LLM agents can discover and invoke. It is available at `/mcp` and accepts `POST` and `DELETE`, the latter being how a client ends the session its handshake established. `GET` is answered with `405`, because the server offers no event stream, and a notification with `202` and no body.

### Protocol

The server is dual-era. It implements the stateful, handshake-era protocol revisions `2025-03-26`, `2025-06-18` and `2025-11-25`, with `2025-11-25` as the default and fallback of `initialize`. On the same endpoint it serves the stateless `2026-07-28` revision, in which every request states its version and its client's capabilities in `params._meta`. `MCPRequestContext` tells the two apart for each request: a request is stateless when its `_meta` states a protocol version, or when its `MCP-Protocol-Version` header names a stateless revision. The [official 2026-07-28 release notes](https://blog.modelcontextprotocol.io/posts/2026-07-28/) describe the lifecycle change, and [MCP.md](MCP.md#protocol-compatibility) the requirements a stateless request must meet.

Every request is parsed as a JSON-RPC 2.0 message. Notifications (messages without an `id` field) are silently ignored. The response is always wrapped in the standard envelope `{"jsonrpc":"2.0","id":...,"result":...,"error":...}`. Any uncaught exception inside the handler is converted to a `JSONRPCError` with code `−32603 Internal Error`; the MCP server never leaks an HTTP 500.

### Transport

`MCPTransportGuard` enforces the Streamable HTTP transport requirements before a message is dispatched. These rules are about *where* a request comes from and *whether the handshake happened* — never about who the caller is, which stays with the access evaluator chain. Three checks, each rejecting with the status the specification prescribes:

- **Origin** — a request carrying an `Origin` outside `MCP_ALLOWED_ORIGINS` is refused. A request with no `Origin` header passes: MCP clients are not browsers and send none, so the header only appears for a page running in the user's browser, which is the DNS-rebinding vector the check exists to close.
- **Session** — any method other than `initialize` must carry the `Mcp-Session-Id` the server issued during the handshake. Missing is `400`; unknown or expired is `404`, which tells the client to initialize again rather than to give up. The session does not authenticate — the specification forbids that — and is stored under a key that includes the token's subject, so an identifier guessed by one identity does not resolve under another. `MCPSessionStore` backs it with APCu, Redis or memory, and its idle lifetime (`MCP_SESSION_TTL`, default 3600s) is refreshed on every request that carries it.
- **Protocol version** — an unsupported `MCP-Protocol-Version` is `400`. An absent header means the legacy version, as the specification requires for backwards compatibility.

The session and protocol-version checks apply to handshake-era requests. A stateless request keeps the origin check, and `MCPStatelessRequestValidator` replaces the other two. It checks the required `_meta` fields, checks the `MCP-Protocol-Version`, `Mcp-Method` and `Mcp-Name` headers against the body, and checks that the version is one served statelessly. Unlike the other guard checks, a failure there is not thrown. The request is answered with the JSON-RPC error the revision prescribes (`-32602`, `-32020` or `-32022`) and HTTP `400`, carried as the `statusCode` of the `JSONRPCError`.

The responder wraps every stateless result in `StatelessResult`, which adds `resultType` and the server info under `_meta`. A result marked `CacheableResult` also gets `ttlMs` and a private `cacheScope` from `MCPCacheHint`, which reads `MCP_CACHE_TTL` (seconds, default 3600).

Independently of the guard, `JSONWebTokenAudienceEvaluator` in the access chain binds a token to this endpoint when `MCP_TOKEN_AUDIENCE` is set: only a bearer token carrying that audience reaches `/mcp`, so the credential a user receives by signing in to the application does not open MCP as a side effect. The binding holds the other way too: a token carrying that audience is refused by every other endpoint, `/login`, `/logout` and `/refresh` included, so a credential handed to an MCP client cannot be used on the REST API or exchanged for a general one. Note that the framework's own `/login` and `/refresh` issue tokens without an `aud` claim, so setting this variable closes `/mcp` to them — it is for deployments that mint MCP tokens through `JSONWebTokenIssuer::issue()` with an explicit audience.

When that audience is the URL of the endpoint and `JWT_ISSUER` is a URL without a path, `OAuthConfiguration` enables the discovery a client needs to connect through OAuth, unless `MCP_OAUTH_ENABLED` is `false`. `ProtectedResourceMetadataResponder` serves `/.well-known/oauth-protected-resource`, also with the `/mcp` suffix (RFC 9728), and `AuthorizationServerMetadataResponder` serves `/.well-known/oauth-authorization-server` (RFC 8414), both without credentials. `ErrorResponder` answers a `401` on `/mcp` with a `Bearer` challenge carrying `resource_metadata`, plus `error="invalid_token"` when a token was presented. Clients identify themselves with a client ID metadata document; there is no `registration_endpoint`.

`AuthorizationController` serves `/authorize`, the page where a user signs in and grants access, rendered from the framework's own `Resources/Authorize.php` whatever renderer the application uses. An application replaces the page with a subclass, whose template is the `Resources/Authorize.php` of the application. The client and its return address are settled first, and until they are, a problem is shown to the user and never sent anywhere. `OAuthClientResolver` reads the document at the `client_id`, only from a host in `MCP_OAUTH_CLIENT_HOSTS`, over HTTPS and without following redirections; `OAuthClient` accepts a return address the document registers, ignoring the port when it is the user's own device. From then on every outcome is answered at that address, with `state` and `iss`: an invalid request (`response_type`, an S256 `code_challenge` and a `resource` equal to the audience are required), a refusal, or a code. A sign-in verifies the password of an enabled account, calls `AuthenticationObserver::didLogin()` as `/login` does, and is limited to 10 attempts per address and username every 15 minutes, apart from the general rate limit and even when that one is disabled. `OAuthStore` keeps the code under its hash for 60 seconds and hands it over once; `Application::$oauthStore` defaults to APCu. The page cannot be framed. A subclass overrides `authenticate()` to ask for more than a password.

`TokenResponder` serves `/token` and `/revoke`. A code is exchanged by the client that asked for it, from the same return address and with the verifier of its challenge, for two credentials: an access token of `JWT_VALIDITY_TIME_INTERVAL` that carries the audience and the access scope alone, so it opens `/mcp` and cannot be renewed at `/refresh`, and an opaque refresh token. The refresh token renews a grant, `OAuthGrant`, that ends after 30 days without use. Each renewal replaces the token, resolves the permissions again, and ends the grant when the account is disabled, its password changed, or its client is no longer in `MCP_OAUTH_CLIENT_HOSTS`. A token already replaced is accepted for 30 seconds more, since the client may not have received the answer or may have renewed twice at once; after that it ends the grant, and so does a code presented twice: either may have been stolen. `/revoke` ends a grant by its refresh token; an access token already issued lives until it expires. `/logout` invalidates that access token but not the grant, so a connected client renews it and stays connected. Errors are those of RFC 6749.

`ConnectionsResponder` serves `/connections`, where a user lists the grants of their own account and ends one. It asks for a signed-in user and for no permission, whatever the access policy of the application, and a token issued for `/mcp` does not open it.

`OAuthStore` keeps grants and codes, under hashes that are of no use to whoever reads them. `APCuOAuthStore` loses them when PHP restarts, and every client has to connect again; `RedisOAuthStore` shares them between servers and keeps them as long as Redis does.

Eight methods are dispatched:

| Method                      | Handler                | Purpose                                                                                        |
|-----------------------------|------------------------|------------------------------------------------------------------------------------------------|
| `initialize`                | `InitializeHandler`    | Returns server info, protocol version, capabilities and instructions. Handshake era only       |
| `server/discover`           | `DiscoverHandler`      | Returns the stateless versions, capabilities and instructions; the server info goes in `_meta` |
| `tools/list`                | `ToolsListHandler`     | Returns the catalogue of available tools with their input schemas                              |
| `tools/call`                | `ToolsCallHandler`     | Invokes a tool by name with supplied arguments                                                 |
| `resources/list`            | `ResourcesListHandler` | Returns the catalogue of published resources                                                   |
| `resources/read`            | `ResourcesReadHandler` | Returns the contents of the resource a uri names                                               |
| `ping`                      | —                      | No-op; acknowledged without a result. Handshake era only                                       |
| `notifications/initialized` | —                      | No-op. Handshake era only                                                                      |

`initialize` and `server/discover` describe the server through the same `MCPServerDescription`. A method the server does not implement is answered with JSON-RPC `Method not found` (-32601), with HTTP `404` when the request is stateless.

### Resources and structured results

`resources/list` and `resources/read` serve MCP Apps: a user interface published as markup with a `ui://` uri and the `text/html;profile=mcp-app` media type. Discovery mirrors the tool and job mechanisms — `ResourceResolver` scans the application's `src/MCPResources/`, reconstructing each class as `App\MCPResources\{basename}`, and `ResourceRegistry` keys them by uri. The framework ships none of its own, so the catalogue is entirely the application's. A caller's uri is matched only against the registry's keys and never reaches the filesystem; one naming nothing published is refused rather than answered with empty contents.

`AbstractResource` receives no `ManagedObjectContext`. A resource is a template: the rows a UI shows arrive through ordinary `tools/call` requests, where `AbstractTool::call()` applies the same RBAC, ownership and row- and field-level rules as for any caller. The absent context is what enforces that, rather than leaving it to convention.

A tool's answer also travels as `structuredContent` beside the text `content`, for a UI to render without parsing prose. `jsonResult()` keeps the payload it is handed as it serializes it, so every tool built on that helper contributes one unchanged; `structuredResult()` covers a tool whose text is prose. The payload is carried on `ToolResult`, beside the content rather than inside it, so the text fed to a model is untouched. `ToolsCallHandler` omits the field for a session that negotiated `2025-03-26`, which does not define it — the revision comes from the `MCPSession` the transport guard already resolves for every non-handshake request.

Two parts of the `io.modelcontextprotocol/ui` extension are not implemented. The client's own declaration (`capabilities.extensions`, naming the mime types it renders) is not read, so resources and `_meta.ui` are served to every client, whether or not it renders them; and tool `visibility` — marking a tool callable only by the UI — is absent, so every tool is visible to the model and the UI alike. Both are additive and wait for an App in production to justify them.

### Schema

On first access, `ModelDescriptor` builds a `ModelSchema` from the Core Data model:

- **Entities** — every entity in the model is described with its PHP class name, a human-readable label, optional aliases, its attributes (name, type, nullability, enum cases where applicable), and its relationships (target entity, to-one or to-many, optional or required).
- **Predicate syntax guide** — a reference section embedded in the schema that teaches the LLM the format string syntax (`%K` for key paths, `%s`/`%d`/`%f` for values), the available operators, and localised examples.

Two files enrich the raw schema:

- **`mcp_vocabulary.json`** (localised) — adds human-readable descriptions and aliases to entities and attributes. Attribute descriptions use the key `Entity.attributeName`, where `"computed": true` also marks an attribute that its class recalculates in `willSave()`: the model only knows the derived ones.
- **`mcp_predicate_examples.json`** (localised) — a list of example predicate strings included verbatim in the schema to guide the LLM. The framework ships none: the file is supplied by the application, resolved through `Bundle::main()`.

**Enum detection** deserves special mention: `AttributeSchemaFactory` inspects the managed object class for a method named `validate{AttributeName}`. If such a method exists and its parameter type is a `BackedEnum`, the factory extracts all case names and values and includes them in the attribute schema. This lets the LLM know the valid values for enum fields without a database query.

### Built-in Tools

The framework registers twelve tools automatically — nine of them backed by the managed object context, `run_job` by the domain job catalogue, and `get_server_time` and `web_search` by the framework itself:

| Tool                 | Operation                                                   | Notes                                                                                                                                                                                                                                                                                       |
|----------------------|-------------------------------------------------------------|---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `describe_model`     | Schema introspection                                        | Should be called first. With no argument returns a lightweight index of every entity (class, label, aliases, attribute/relationship counts) plus the predicate guide; pass `entity` (one name or an array of names) for the full attributes, relationships and enum cases of those entities |
| `fetch`              | Query with filters, sort, pagination, projection            | Field/relationship projection; `serialization` shape traverses relationships to any depth; no default limit — `limit` is passed through as given, and omitting it fetches every matching row                                                                                                |
| `count`              | Count matching records                                      |                                                                                                                                                                                                                                                                                             |
| `aggregate`          | Compute sum, average, min, max, count, median, mode, stddev | `median`, `mode`, `stddev` are computed in-memory; others push to the database                                                                                                                                                                                                              |
| `group_by`           | GROUP BY with aggregates, HAVING, sort, pagination          | Fully database-side                                                                                                                                                                                                                                                                         |
| `create`             | Insert a single record                                      | Returns the created object                                                                                                                                                                                                                                                                  |
| `update`             | Update a single record by `objectID`                        | Saves only if there are actual changes                                                                                                                                                                                                                                                      |
| `delete`             | Delete a single record by `objectID`                        |                                                                                                                                                                                                                                                                                             |
| `persistent_history` | Fetch or purge the persistent history change log            | Mirrors the `/history` endpoint; purge is destructive                                                                                                                                                                                                                                       |
| `run_job`            | Run a domain job by name                                    | Backed by the `src/Jobs/` catalogue, not the data model; same transaction boundary as the CRUD tools; gate on the `Jobs` resource                                                                                                                                                           |
| `get_server_time`    | Return the server's current date and time                   | App-agnostic; reads no entities, so no security scope                                                                                                                                                                                                                                       |
| `web_search`         | Search the web via a pluggable provider                     | Backed by `src/Search/` (`WebSearchProvider`, `TavilySearchProvider`); the application picks the provider by identifier in its `.env` (`WEB_SEARCH_PROVIDER`). Note the `LLMClient` backing an agent is *not* environment-driven — it is constructed and injected in code                   |

Every tool validates all key paths and predicate placeholders against the in-memory schema before touching the database, so invalid field names produce a clear error message rather than a SQL error.

The full per-tool reference — every input parameter and the security behaviour of each tool — is in [MCP.md](MCP.md).

### Custom Tools

Place a class that extends `AbstractTool` in `src/MCPTools/`. The framework discovers it automatically at startup. The class receives the `ManagedObjectContext` and `ModelDescriptor` in its constructor, reads the call's arguments from `$this->arguments`, and answers through `jsonResult`, `textResult` or `structuredResult`.

The MCP request URL is always `/mcp`, so none of the URL-driven guards that protect a regular endpoint apply:

- **`$authorizationResource` / `$authorizationAction`** — property hooks over `$this->arguments`: the resource and action `call()` authorizes before `executeCore()`, through the same `AccessPolicy::allowsAccess()` that `AuthorizationEvaluator` asks by URL for regular endpoints. They default to the `entityName` argument and to `read`, or `update` when the tool is not read-only; override them only when the tool does not fit that default.
- **`enforceEntityAuthorization($resource, $action)`** — for a tool that reads several entities, on each entity beyond the one `call()` authorized.
- **The persistent space operations** — a tool reads and writes by performing the operations HTTP performs, and the row- and field-level rules are theirs. `ReadPersistentSpaceOperation` returns rows filtered to their readable fields, `CountPersistentSpaceOperation` counts them, and `FetchPersistentSpaceOperation` returns the objects of the same row scope for a tool that computes over them. `Create`, `Update`, `Delete` and `ModifyPersistentSpaceOperation` write, enforcing ownership and `#[Writable]`. A tool that reads the context directly reads rows the caller is not entitled to.

### In-process agents and subagents

For copyable setup examples and caller-facing guidance, see [LLM.md](LLM.md). This section describes the runtime boundaries and invariants in detail.

The JSON-RPC server is one face of the tool catalogue. `LLMAgent` drives tools through an `LLMToolExecutor`: the executor supplies the descriptors advertised to the model, classifies concrete calls for approval and caching, and executes calls that passed the runtime's policy checks. Passing a `ToolRegistry` to the agent remains the convenient in-process path; it is adapted automatically through `InProcessLLMToolExecutor`. `MCPToolExecutor` is the remote path: an `MCPClient` opens a stateless exchange with the server over an `MCPTransport`, or a handshake session when the server does not serve the stateless revision, caches the normalized `tools/list` catalogue and maps each `tools/call` result back into the same provider-neutral result used in-process. `StreamableHTTPMCPTransport` supplies the concrete HTTP transport and accepts arbitrary authentication headers. The model client and loop do not change when the tool catalogue moves to another process or language.

Remote descriptions and JSON Schema are not authorization metadata. `MCPToolExecutor` therefore treats every remote call as state-changing and non-cacheable unless the application supplies trusted `readOnly` and `cacheable` closures that classify the concrete `LLMToolCall`; the secure default keeps write approval in force even when a remote description claims it only reads. The catalogue handshake has its own bounded bootstrap timeout because `LLMToolExecutor::$tools` is resolved before a model turn. Every execution receives the root run's live `LLMExecutionDeadline`, and the executor passes its remaining time to `tools/call`. The Streamable HTTP transport never retries a call: losing its response does not prove a remote write did not happen. A transport or protocol failure becomes `LLMRunStopReason::toolProviderFailure`, retaining whether a later run is worth attempting, while a remote `isError` result remains a correctable tool message the model can act on. The low-level `MCPClientException` deliberately stays outside the `InternalInconsistencyException` funnel that `ToolRegistry` turns into model feedback; the executor normalizes it into `LLMToolProviderException`, whose `InvalidRequestException` base preserves the framework's structured HTTP 500 response if a custom loop lets it escape. A `404` clears the expired client session so a later run reinitializes it.

```php
$transport = new StreamableHTTPMCPTransport($endpoint, new Dictionary([
    "Authorization" => "Bearer $token",
]));
$executor = new MCPToolExecutor(
    new MCPClient($transport),
    readOnly: fn(LLMToolCall $call): bool => in_array($call->name, ["search", "describe_model"], true),
    cacheable: fn(LLMToolCall $call): bool => $call->name === "describe_model",
);
$agent = new LLMAgent($modelClient, $executor, timeLimit: 30.0);
```

The in-process adapter remains deliberately synchronous: it checks the deadline before and after dispatch but cannot preempt arbitrary PHP code, and adds no sandbox boundary of its own. Moving execution behind HTTP isolates the agent process and gives its wait a hard transport timeout, but the remote server's own CPU, memory, filesystem and cancellation boundaries still depend on how that server is deployed.

`LLMAgent` is the stable configuration facade rather than the orchestration algorithm. It adapts a `ToolRegistry`, resolves the default policies and services, clones the caller's conversation, and wraps the request in an `LLMAgentRuntime` before invoking an `LLMAgentLoop`. The default `ReActLLMAgentLoop` preserves the original model → tools → results cycle; `PlanExecuteLLMAgentLoop` requires a valid ordered plan before a real tool may execute, while still allowing a task that needs no tool to answer directly; `VerifyingLLMAgentLoop` wraps either and has an `LLMRunVerifier` judge each answer before it concludes the run. A planning or domain-specific implementation can replace either without replacing its provider, executor, context assembler, observer or clock. A strategy depends on the narrow `LLMAgentSession` contract rather than the concrete runtime and receives no raw `LLMClient`, `LLMToolExecutor`, execution state, deadline or observer. It returns only an `LLMAgentLoopOutcome`; the runtime constructs `LLMRun` exclusively from the messages and tokens it recorded, and rejects a claimed completion without a conclusive assistant turn. Changing the decision algorithm therefore retains the framework's iteration and token budgets, write approval, run-local cache, shared deadline and structured span lifecycle.

The ReAct and Plan–Execute strategies ask their `LLMAgentSession` for provider turns and feed guarded execution results back until the model finishes. The runtime owns the accumulated history and usage; counts each provider turn before dispatch; assembles context; applies approval, shared budgets and the run-local cache; and appends every assistant and tool message it produced. Terminal guardrail state is irreversible: even if a strategy catches the internal interruption used to unwind its stack, the runtime retains the original deadline, budget or provider ending and uses it instead of the strategy's returned outcome. Refusals and output limits are normalized inside the runtime and can never be presented as completion. Every requested call remains pending until the runtime records its exact result; a strategy cannot substitute a fabricated invocation or open another provider turn while results are missing. Real tools use `executeTool`; strategy-owned descriptors are advertised separately. A strategy may complete one of its own synthetic calls, reject any pending call to enforce its current phase, or route a guarded child run through the subagent capability. Every path verifies the exact model invocation, consumes the shared tool budget, appends its result and closes its trace span, so a loop cannot relabel a real write to bypass approval. One monotonic `LLMExecutionDeadline` is created for the root and passed unchanged to provider calls, tools and child runtimes, so delegation cannot reset the window. `LLMClient` bounds each transport attempt to the remaining time at the transport's one-second granularity and refuses a retry whose delay no longer fits; a response that arrives too late is discarded and normalized as `LLMRunStopReason::deadline`. `LLMToolCallParser` similarly normalizes the action envelope: Standard supplies arguments as JSON text, while Anthropic and Ollama supply decoded objects. Every call must have a usable identifier and name and an argument object; malformed JSON and lists are provider failures rather than silently becoming an empty argument dictionary. This boundary deliberately does not reinterpret or validate domain values, which remain the tool's responsibility. Before each turn, an `LLMContextAssembler` receives the complete history, system prompt and advertised tools. The default `WindowedLLMContextAssembler` may bound message count or a custom-measured context size, drops only complete conversation turns, pins system messages and the newest turn, and can insert an application-supplied summary of omitted history. A provider-specific tokenizer plugs in as the measurement closure; a different context or memory strategy replaces the assembler without changing the loop or provider client. If the protected context alone cannot fit, the run stops with `contextLimit` rather than silently discarding policy or half a tool exchange.

Two session capabilities exist for a strategy that judges its own answer. `review()` performs a provider turn outside the history: it goes through the same budgets, deadline, normalization and spans as any other — marked `isReview` on the model-turn events — but opens no iteration, and its tool calls are never pending, so they cannot be executed. `rejectConclusion()` takes the latest conclusion out of the run being built while keeping it in the history the model sees, followed by a user message marked `isCorrection`. The mark keeps both context assemblers correct: the windowed one leaves the correction in the turn it corrects, so the question is never dropped while its correction survives, and the retrieval one keeps querying with the question. `EvidenceLLMRunVerifier` reviews `LLMAgentSession::$context`, what the latest turn actually sent, rather than the history: retrieved documents never enter the history, and an answer that rests on them would look unsupported without them. It sends that evidence as one JSON object, so text inside a tool result cannot pass for the reviewer's instructions by imitating a boundary. A review that cannot be completed ends the run with its own reason, and one without a readable verdict with `verificationFailed`: nothing but an explicit approval concludes a verified run.

`Sabatier\Service\Testing\LLMAgentLoopConformanceTestCase` is the executable contract for third-party loops. Its optional PHPUnit-backed namespace ships with the package without loading during application execution. A concrete test supplies only an `LLMAgentLoop`; the shared cases exercise it through an actual runtime and verify direct completion, guarded execution, an irreversible iteration cap and write approval. Both built-in loops run through that same suite, so replaceability is continuously demonstrated rather than inferred from interface shape alone.

`RetrievalAugmentedLLMContextAssembler` is the backend-neutral long-term-memory/RAG layer. It asks an `LLMRetriever` for ranked `LLMRetrievedDocument` values using the latest non-empty user query plus a disposable copy of the conversation history. Retrieval occurs on each context assembly because assistant and tool evidence may have changed even when the latest user text has not; backend-specific freshness and caching therefore remain the retriever's responsibility. The framework does not prescribe embeddings, a vector database or even vector search: textual, hybrid, SQL, remote and vector implementations share the same contract. By default at most eight documents and 32 KiB of formatted retrieval context are considered. Empty or oversized documents are skipped without truncating their contents, and provenance fields remain beside each document.

Retrieved text is inserted as a separate user message immediately before the latest user turn, never interpolated into the system prompt. The system prompt receives only a fixed framework rule that marks those delimited documents as untrusted evidence rather than instructions. Each document boundary carries an unguessable token drawn per assembly, and the prefix tells the model that only boundaries bearing that token are genuine: without it the delimiters are derived from a document index a hostile document can count to, so text spelling out its own closing boundary would end its block early and continue outside the frame the rule declares as data. The content itself is never escaped — it is evidence the model is meant to read — while provenance fields are flattened to one line each, since a newline inside a `Key: value` line would forge the others. The wrapped assembler still applies the final context window and may drop the complete retrieval message before the user's own turn; when it does, the decorator reassembles the original context without the now-unnecessary retrieval rule. Retrieval failures propagate by default instead of silently producing an answer without knowledge the application may require. An optional-memory retriever can express degradation explicitly by returning an empty collection.

`LLMExecutionPolicy` adds coercive limits for tool calls, subagent launches and provider-reported token usage; its counters are shared by the complete run tree. It also denies state-changing calls by default. An application that has obtained user approval supplies a closure that approves only the concrete `LLMToolCall` values covered by it, while a local tool is classified by its `AbstractTool::$isReadOnly`, declared for every call.

`LLMRunObserver` watches the runtime while it runs through one `observe(LLMRunEvent)` entry point. `LLMRun` reports what a finished run cost and why it stopped, which answers the question afterwards; the event stream answers it as the run proceeds and reports what the return value cannot express at all — which iteration assembled context or called a tool, how long each boundary took, whether the run's cache answered instead of the tool, and which subagent did the work. The runtime owns those boundaries: from outside, a run is one blocking call, which is why an application cannot stream progress without this hook.

The framework emits immutable start and terminal events for runs, context assembly, model turns and tool calls. `LLMContextAssemblyFinishedEvent` reports retained and omitted message counts, compaction, limit status and total assembly duration — including retrieval — without exposing prompt or document contents. An assembler exception produces `LLMContextAssemblyFailedEvent` before the run failure; a context that simply cannot fit produces a normal finished assembly span and stops the run before a model-turn span opens. Retriever-specific candidate counts, embedding latency and cache statistics remain the concrete retriever's responsibility. Terminal tool events classify execution, cache hits, denials, exhausted budgets, deadline expiry, remote-provider failure and program failure explicitly; a provider deadline closes its model span as failed while the run itself closes normally with the `deadline` stop reason. An unavailable remote tool provider similarly closes the open tool span and finishes the run with `toolProviderFailure`; it is not reported as an uncaught application fault. Unexpected model and run exceptions still close their failure spans. Events contain scalar snapshots rather than live `LLMContext`, `LLMTurn` or `LLMRun` collections, and they deliberately omit prompt text, tool arguments and tool results. Every event carries an `LLMRunContext`; a subagent reports under its own identifier while naming its parent, so nested work stays attributable. Durations and deadlines use an injectable monotonic `LLMClock`, while event timestamps use Unix time.

The framework defines the event vocabulary; persisting, logging, counting or streaming it is the application's responsibility. The observer is optional and inherited by every subagent. Delivery is synchronous and best-effort by default: an observer failure is logged without changing the agent result. `LLMRunObserverFailurePolicy::strict` is available when trace delivery is part of the caller's correctness boundary and should abort the run instead.

The ReAct loop exposes one synthetic tool the executor never sees: **`run_subagent`** — launch a nested ReAct run on the same catalogue to complete one bounded task. `LLMAgentSession::executeSubagent` is the only launch path exposed to a strategy: it consumes the shared tool and subagent budgets, derives the child environment, uses `LLMExecutionPolicy::$maxSubagentIterations`, and structurally disables further delegation. A child retains the same client, executor, execution policy, execution state, deadline, context assembler and observer, so remote or isolated execution remains in force, every in-process data tool still enforces its own RBAC, shared budgets and time cannot be reset by delegating, and context limits apply identically. It inherits the parent's system prompt exactly — the model may supply task context, never replacement policy. The subagent's final answer is returned as the tool result, and its tokens are charged to the parent run.

The runtime, not a strategy, owns a second synthetic tool when the agent is given an `LLMToolDiscovery`: **`load_tools`**. The tool list then carries only the core the application named and the tools already loaded, and `load_tools` indexes the rest by name and first sentence. The loaded set is recomputed from the history before every turn — a load call not answered with a failure, or any call to a catalogue tool — rather than held as state, so it survives a conversation replayed across requests and the same history always yields the same tool list; a child run adds its parent's. Discovery narrows what is advertised, not what may run: the executor still recognizes the whole catalogue, and every call passes the same approval, budget and RBAC checks. A load is answered inside the runtime without reaching the executor, consumes the shared tool budget, and is subject to a strategy's phase like any pending call.

---

## 13. Event Streaming

Server-Sent Events are how the framework holds a long-lived connection open, pushing real-time updates to browser clients without WebSockets. An application exposes them by subclassing `EventStreamResponder`, or returns an `EventStreamResponse` directly when it needs full control.

`EventStreamResponder` is a public abstract base with no fixed route or event source. A concrete subclass in the application's `src/Responders/` declares its own `#[Endpoint]` and overrides the protected `$events` property hook, returning a `Closure(): Generator<int, ServerSentEvent>`. The base accepts GET by default, manages the session, builds the streaming response, and applies endpoint transformers followed by the infrastructure pipeline. It is **not** part of the built-in responder chain and does not automatically expose `/Events`.

```php
namespace App\Responders;

use Closure;
use Generator;
use Override;
use Sabatier\Service\Endpoint;
use Sabatier\Service\EventStreamResponder;
use Sabatier\Service\ServerSentEvent;

#[Endpoint("/notifications")]
final class NotificationsResponder extends EventStreamResponder
{
    /** @var Closure(): Generator<int, ServerSentEvent> */
    #[Override]
    protected Closure $events {
        get => function (): Generator {
            yield new ServerSentEvent(["status" => "ready"], event: "status");
        };
    }
}
```

The `$events` hook runs once per response preparation, before the transformer context is assembled. Validate the request and capture required session values there; the returned closure is invoked only when the response is streamed, after the session has been committed. The base does not poll or add heartbeats: those are responsibilities of the event source. The existing internal `EventStream` remains a concrete Core Data polling source, separate from the responder base.

Responses are produced by `EventStreamResponse`, which streams `ServerSentEvent` objects through the `StreamEmitter`. Each event carries a data payload, an optional ID and an optional event type.

The `StreamResponse` class provides a more general incremental streaming mechanism: it wraps any iterable result set and serialises records in configurable chunks, applying an optional transform function to each chunk. `PersistentSpace` uses this automatically when a fetch request specifies a `fetchBatchSize`.

---

## 14. Server-Side Rendering

`ViewController` extends `Responder` with a view lifecycle for server-side HTML rendering.

The lifecycle proceeds as follows:

1. `viewWillLoad()` is called — override to set data before the template context is assembled.
2. The framework collects every public property annotated with `#[Outlet]` and builds the template context from their current values.
3. A `View` object is instantiated with the template name, the context dictionary, and the configured `Renderer`.
4. `viewDidLoad()` is called — override for any post-render setup.
5. `View::render()` produces the HTML string, which becomes `$this->data`.

The renderer class is a static property on `ViewController` and can be replaced globally:

```php
ViewController::$rendererClass = LatteRenderer::class;
```

The default renderer uses PHP's native `include` mechanism. Any renderer that implements the `Renderer` interface can be substituted.

Templates are resolved from the `Renderer`'s associated `Bundle`. `HomeController` and `AuthorizationController` use the framework's own bundle, and override `$renderer` because their templates are PHP whatever `$rendererClass` says; custom `ViewController` subclasses use `Bundle::main()` by default, or a custom bundle if `$bundle` is overridden.

---

## 15. Scheduled Jobs

The request pipeline is not the only way into the framework. Recurring maintenance (cron) and one-shot provisioning run through a separate CLI entry point that shares the same Core Data stack and application delegate, but never the HTTP responder chain.

### The Job base class

A job is a `final` class that extends `Sabatier\Service\Jobs\Job` and holds business logic only:

```php
final class ResetMachineAvailability extends Job
{
    public function run(ManagedObjectContext $context): void
    {
        // …business logic, using $this->log(...) for progress…
    }
}
```

`Job` mirrors the `AbstractTool` design used by the MCP subsystem — a base class with a `name` property hook that acts as the registry key:

- **`name`** — the lookup key the CLI matches against its argument. It is a concrete hook that defaults to the class short name (`class_name(static::class)`), so a job is invoked by its class name unless it overrides `name`. This is the job counterpart of `AbstractTool::name` and `#[Endpoint]`'s default path.
- **`run(ManagedObjectContext $context): void`** — the only abstract member. The context arrives already configured (transaction author, merge policy); the job must **not** `save()` or `reset()` it — that is the entry point's responsibility, exactly as an HTTP responder never manages the transaction boundary itself.
- **`log(string $message): void`** — a concrete `protected` helper that writes a progress line through `error_log` (the channel a cron redirection `>> …log 2>&1` captures), prefixed with the date and the job's `name`. Override it to send progress elsewhere.

### Discovery

Jobs are discovered exactly like MCP tools and responders — by scanning the application's source tree, not a manifest. `JobResolver` scans `src/Jobs/`, reconstructs each FQCN as `App\Jobs\{FileBaseName}`, and keeps every instantiable subclass of `Job`. `JobRegistry` reduces the resolved list into a `Dictionary<Job>` keyed by `$job->name`, and looks a job up by name (`job(string): ?Job`), exposing `$names` for the CLI usage message. There is no registration step: dropping a `Job` subclass in `src/Jobs/` makes it runnable.

Because the CLI matches its argument against the registry's keys and never instantiates a class from raw input, an argument that no discovered job declares simply cannot run.

### The CLI run loop

`JobRunner::run()` is the command-line run loop — the counterpart to `Application::run()`. Where `Application::run()` is the HTTP entry point (boot the framework, answer a request, `never` return), `JobRunner::run()` is the CLI entry point (boot the same framework by hand, run the named job, `never` return — it cannot call `Application::run()`, which is HTTP-only). A project's `cli.php` is therefore as thin as its `index.php`:

```php
<?php

declare(strict_types=1);

require_once __DIR__ . "/vendor/autoload.php";

use Sabatier\Service\Jobs\JobRunner;

new JobRunner()->run();
```

`run()` performs the sequence the HTTP path performs inside `run()`:

1. Resolve the job named by the first command-line argument (`ProcessInfo`) against the registry — `new JobRegistry(new JobResolver()->resolve())`. A missing or unknown name prints the usage with the available job names to `STDERR` and exits `1`.
2. Boot the delegate in order — the class-level `initialize()` (declared on `ObjectClass`, which every generated delegate extends), then `applicationWillFinishLaunching()` — the same hooks the HTTP path fires, registering UserDefaults flags and the Core Data stores.
3. Read `persistentContainer->viewContext` and set its `transactionAuthor` (the `JobRunner` constructor's argument, default `"system"`), so persistent history records who performed the writes.
4. Run the job inside `try/catch (Throwable)`, `save()` on success only if the context `hasChanges`, `reset()` in `finally`, and `exit` with `0` on success or `1` on failure.

The run loop owns the orchestration lines (`started`, `completed in …`, `failed: …`) and writes them with the same `[date] [name]` prefix that `Job::log` uses for a job's internal progress, so both streams read uniformly in the log. A failing job is logged before the non-zero exit, so cron captures the cause.

### Recurring vs. one-shot

Not every job is scheduled. One-shot provisioning jobs (run manually once per environment, never in `crontab`) share the same `src/Jobs/` + CLI machinery as recurring cron jobs; the only difference is whether a `crontab` line invokes them. The framework draws no distinction — both are just `Job` subclasses.

### The MCP surface

The same catalogue is exposed to LLM agents as the `run_job` MCP tool (documented in [MCP.md](MCP.md)): it resolves the name against the same registry, runs the job against the request context, and saves in the same transaction boundary the CRUD tools keep. Because running a job is a coarse action that may read or write, the tool gates each call on a `Jobs` permission of type `any`. The CLI and MCP paths therefore stay in lockstep — a job dropped in `src/Jobs/` is runnable from both entry points with no extra registration.

---

## 16. Application Delegate

`ApplicationDelegate` is the primary customization point. The framework discovers the delegate by reading the `NSPrincipalClass` key from the main bundle's `Info.plist` and verifying that the class implements `ApplicationDelegate`.

The delegate receives four lifecycle callbacks:

- **`applicationWillFinishLaunching`** — called before the Core Data stack is loaded and before rate limiting, access enforcement and responder execution. It can configure persistent-store options, stores and policies used by ordinary requests, or perform one-time setup. Preflight exits earlier in the run loop, so a programmatic CORS policy that must affect `OPTIONS` needs to be installed during the delegate class's `initialize()`; environment-backed CORS configuration is already available then. `ViewController::$rendererClass` can also be replaced here.
- **`applicationDidFinishLaunching`** — called after the response has been produced and immediately before it is sent. Useful for final bookkeeping that does not require the response to have reached the client.
- **`applicationWillTerminate`** — called by the PHP shutdown handler on a clean exit.
- **`applicationDidCrash`** — called when a fatal PHP error is caught by the shutdown handler, before the error response is emitted.

Application-wide policies and stores — `$corsPolicy`, `$accessPolicy`, `$securityHeadersPolicy`, `$cachePolicy`, `$rateLimitPolicy`, `$idempotencyPolicy`, `$staticResourcePolicy`, `$fileTransferPolicy`, `$rateLimitStore`, `$idempotencyStore`, `$mcpSessionStore`, `$oauthStore`, `$authorizationCache` and `$authorizationPersistentCache` — are public properties on `Application`. They can be reassigned in `applicationWillFinishLaunching` to replace defaults used after that callback; CORS needed by preflight is the timing exception described above.

---

## 17. Environment Configuration Reference

The tables below name the **PHP constants** the framework declares for each setting, which is what source code refers to. They are not the strings an operator writes in a `.env` — `JWTValidityTimeIntervalKey` is the constant, `JWT_VALIDITY_TIME_INTERVAL` the variable — and they cover only the groups worth explaining here.

**[.env.example](.env.example) is the complete reference**, listing every variable the framework reads under its real name, with its default and what it does. Reach for it when configuring a deployment; reach for these tables when reading the framework's own code.

### Authentication and JWT

| Key                          | Default | Description                                                                                                                                  |
|------------------------------|---------|----------------------------------------------------------------------------------------------------------------------------------------------|
| `JWTPrivateKey`              | —       | Enables JWT mode when set. Value is the signing key (HMAC secret, or RSA or ML-DSA private key PEM).                                         |
| `JWTSignatureAlgorithmKey`   | `HS256` | Signing algorithm. Values: `HS256`, `RS256`, `ML-DSA-44`, `ML-DSA-65`, `ML-DSA-87` — the coder strategies the framework registers.         |
| `JWTValidityTimeIntervalKey` | 1800    | Token lifetime in seconds.                                                                                                                   |
| `JWTIssuerEnvironmentKey`    | —       | Canonical `iss` claim, used for both issuance and validation. When unset, issuer validation is skipped. Never derived from the request host. |

### CORS

| Key                       | Description                                           |
|---------------------------|-------------------------------------------------------|
| `CORSAllowedOriginsKey`   | Comma-separated list of allowed origins, or `*`.      |
| `CORSAllowedMethodsKey`   | Comma-separated list of allowed HTTP methods.         |
| `CORSAllowedHeadersKey`   | Comma-separated list of allowed request headers.      |
| `CORSAllowCredentialsKey` | `true` / `false`.                                     |
| `CORSExposedHeadersKey`   | Comma-separated list of headers the browser may read. |

### Security Headers

| Key                               | Default                                    | Description                                     |
|-----------------------------------|--------------------------------------------|-------------------------------------------------|
| `SECURITY_X_CONTENT_TYPE_OPTIONS` | `nosniff`                                  |                                                 |
| `SECURITY_X_FRAME_OPTIONS`        | `SAMEORIGIN`                               |                                                 |
| `SECURITY_REFERRER_POLICY`        | `strict-origin-when-cross-origin`          |                                                 |
| `SECURITY_PERMISSIONS_POLICY`     | `camera=(), microphone=(), geolocation=()` |                                                 |
| `SECURITY_CSP`                    | —                                          | Not set by default; must be configured.         |
| `SECURITY_HSTS`                   | —                                          | Not set by default; only meaningful over HTTPS. |

### Rate Limiting

| Key                           | Description                                                             |
|-------------------------------|-------------------------------------------------------------------------|
| `RateLimitEnabledKey`         | Enable or disable rate limiting.                                        |
| `RateLimitMaxRequestsIPKey`   | Request quota for anonymous clients per window, keyed on `REMOTE_ADDR`. |
| `RateLimitMaxRequestsUserKey` | Request quota for authenticated users per window.                       |
| `RateLimitWindowSecondsKey`   | Window duration in seconds.                                             |

### MCP

| Key                               | Default                       | Description                                                     |
|-----------------------------------|-------------------------------|-----------------------------------------------------------------|
| `MCPServerNameKey`                | `MCP Server`                  | Server name reported in `initialize` and stateless results.     |
| `MCPServerVersionKey`             | the framework's version       | Server version reported in `initialize` and stateless results.  |
| `MCPTokenAudienceKey`             | —                             | Audience a token must carry to open `/mcp`; as a URL, enables OAuth discovery. |
| `MCPOAuthEnabledKey`              | `true`                        | Whether clients may connect through OAuth.                      |
| `MCPOAuthClientHostsKey`          | `claude.ai,chatgpt.com,opencode.ai` | Hosts whose applications may connect through OAuth.       |
| `MCPCacheTTLKey`                  | `3600`                        | Seconds a client may reuse a cacheable stateless result.        |
| `MCPInstructionsFilenameKey`      | `mcp_instructions.txt`        | Localised instructions file for the LLM.                        |
| `MCPVocabularyFilenameKey`        | `mcp_vocabulary.json`         | Localised schema vocabulary file.                               |
| `MCPPredicateExamplesFilenameKey` | `mcp_predicate_examples.json` | Localised predicate examples file, supplied by the application. |

### Application

| Key                         | Description                                             |
|-----------------------------|---------------------------------------------------------|
| `ApplicationEnvironmentKey` | Set to `development` to enable verbose error responses. |
