# MCP Tools

The framework exposes the generated application's Core Data model to LLM agents as a JSON-RPC 2.0 tool catalogue at `/mcp`. The built-in data tools are derived from that model without programmer-written tool definitions. This document is the per-tool reference and the contract for optional custom tools.

For the transport, the JSON-RPC methods (`initialize`, `tools/list`, `tools/call`, `resources/list`, `resources/read`, …) and how the schema is built from the model, see [Section 12 of ARCHITECTURE.md](ARCHITECTURE.md#12-mcp-server).

## Protocol compatibility

The server is dual-era: the same endpoint serves the stateful, handshake-era revisions `2025-03-26`, `2025-06-18` and `2025-11-25`, and the stateless `2026-07-28` revision. See the [official 2026-07-28 release notes](https://blog.modelcontextprotocol.io/posts/2026-07-28/) for the lifecycle differences.

**Handshake era.** A client negotiates through `initialize`, receives an `Mcp-Session-Id` and carries it on every later request. A requested revision the server does not implement falls back to `2025-11-25`. `initialize` never negotiates `2026-07-28`, which every request states for itself.

**Stateless era.** A request is served statelessly when its `params._meta` states `io.modelcontextprotocol/protocolVersion`, or when its `MCP-Protocol-Version` header names `2026-07-28`. It carries no session: none is required, issued or read, and an `Mcp-Session-Id` it sends is ignored. Instead, every request must carry:

- `_meta` with `io.modelcontextprotocol/protocolVersion` and `io.modelcontextprotocol/clientCapabilities`, or it is answered with `-32602`.
- The `MCP-Protocol-Version` and `Mcp-Method` headers, plus `Mcp-Name` on `tools/call` (the tool name) and `resources/read` (the uri), each matching the body, or it is answered with `-32020`. A value sent as `=?base64?…?=` is decoded before the comparison.
- A version the server serves statelessly, or it is answered with `-32022`. The error's `data.supported` lists those versions and `data.requested` repeats the one asked for.

Each of these errors comes with HTTP `400`. A notification is not checked, because the revision leaves its headers undefined.

`server/discover` answers with the stateless versions, the capabilities, the instructions (including the caller's LLM context) and the server info. Every stateless result carries `resultType: "complete"` and the server info under `_meta["io.modelcontextprotocol/serverInfo"]`. The results of `server/discover`, `tools/list`, `resources/list` and `resources/read` also carry `ttlMs` and `cacheScope`:

- The scope is always `"private"`. The instructions include the caller's own context and the catalog may follow its authorization, so an answer is never safe to share between callers.
- The lifetime is `MCP_CACHE_TTL` seconds, one hour by default. `0` tells the client not to reuse the result.

`tools/call` includes `structuredContent` whenever the tool contributes one. There is no `initialize`, `notifications/initialized` or `ping`, and a method the server does not implement is answered with `-32601` and HTTP `404`.

The server deliberately leaves out `subscriptions/listen`, requests to the client through `input_required`, `logLevel` and the tasks extension: it emits no notifications and asks nothing of the client. It does not validate `x-mcp-header` parameters either, which the revision leaves optional for a server.

`MCPClient`, the client side that consumes remote servers, speaks both eras over Streamable HTTP. By default it first probes the server with `server/discover` in the stateless revision:

- **The server answers:** the client stays stateless. Every request carries the `_meta` fields and the `MCP-Protocol-Version`, `Mcp-Method` and `Mcp-Name` headers. A result that asks for client input through `input_required` fails the call.
- **The server answers `-32022`:** the client retries with a stateless version listed in `data.supported`, if it implements one.
- **The server refuses with `-32020` or `-32021`:** the call fails. The server is a stateless one that will not serve this client, so the handshake would not help.
- **Any other answer**, such as a `400` without a recognizable JSON-RPC error, a `404` or `Method not found`: the client falls back to `initialize` with `2025-11-25`.

In the stateless era the client also honours `x-mcp-header`. When a tool's input schema annotates a property with it, `tools/call` mirrors that argument into an `Mcp-Param-{Name}` header. A string is sent as it is, an integer in decimal and a boolean as `true` or `false`, a value a header cannot carry is base64-encoded, and an absent argument sends no header. A tool whose annotation breaks the revision's rules is left out of the catalogue, and the reason is logged with `error_log`. That covers an annotation outside the plain `properties` chain, a name that is not an HTTP token or that repeats another in any case, and a property that is not an integer, string or boolean. Because the headers come from the tool's schema, a stateless `callTool` fetches the catalogue first if it has not been fetched. An integer outside ±(2^53−1) sends no header either: the revision does not say what to do with one, and the server still reads it from the body. When a call is refused with `-32020`, the client fetches the catalogue again and retries the call once, since the tool's annotations may have changed; a second refusal fails the call.

The era chosen is kept for the client's lifetime. Passing a handshake-era `requestedProtocolVersion` skips the probe and requests that revision through `initialize`. It accepts answers sent as JSON or as an event stream, works with or without an `Mcp-Session-Id`, and follows `tools/list` pagination. It does not resume a stream with `Last-Event-ID`, and it does not answer requests a server sends inside one: it declares no client capabilities, so a server has no reason to ask it for sampling or elicitation. A tool result's content that is not text reaches the model as a marker naming what was omitted.

## Connecting a client

A user connects an MCP client the way they connect any other service: they give it the address of `/mcp`, the browser opens a page of the application where they sign in with their own username and password and approve the connection, and the client stays connected. Nothing is pasted into a configuration file, and the client acts with that user's permissions.

### What the application needs

Three environment variables, which may already be set. There is nothing to add to the frontend:

| Variable             | Value                                                                                                              |
|----------------------|--------------------------------------------------------------------------------------------------------------------|
| `JWT_PRIVATE_KEY`    | The key that signs the tokens.                                                                                     |
| `JWT_ISSUER`         | The address of the backend, without a path: `https://api.example.com`.                                             |
| `MCP_TOKEN_AUDIENCE` | The address of the endpoint, exactly as the user gives it to the client: `https://api.example.com/mcp`.            |

The two addresses have to use `https` anywhere but on `localhost`, because the user types a password on that page; with `http` the connection stays disabled. To check the configuration, open `/.well-known/oauth-protected-resource/mcp`: it answers a JSON document when the variables are right and `404` when they are not. The web server has to pass the `/.well-known/` paths to the application, as it does any other.

Two more things decide whether the connection works and lasts:

- **The user's role needs an authorization for `mcp`**, as it does for any endpoint. Without it the user can sign in, but every call is answered with `403`.
- **Where the connections are kept.** The default store is APCu, which loses them when PHP restarts, and every user has to connect again. An application with Redis assigns the other one in its delegate: `Application::shared()->oauthStore = new RedisOAuthStore();`. With several servers it is required.

`MCP_TOKEN_AUDIENCE` also closes the endpoint to tokens issued without that audience. Before setting it, reissue the long-lived tokens in use with the audience, the third argument of `JSONWebTokenIssuer::issue()`. Those tokens keep working beside the connections described here.

### From each client

| Client         | How                                                                                                       |
|----------------|-----------------------------------------------------------------------------------------------------------|
| Claude Code    | `claude mcp add --transport http example https://api.example.com/mcp`, then `claude mcp login example`    |
| Codex          | `codex mcp add example --url https://api.example.com/mcp`, then `codex mcp login example`                 |
| OpenCode       | `opencode mcp add example --url https://api.example.com/mcp`, then `opencode mcp auth example`            |
| Claude, ChatGPT | Add a custom connector with the address of the endpoint. They connect from their own servers, so the address has to be public: `localhost` works only with the three above. |

To accept only the tokens you issue yourself, set `MCP_OAUTH_ENABLED=false`. Clients already connected can no longer renew.

Only applications published by the hosts in `MCP_OAUTH_CLIENT_HOSTS` may connect, `claude.ai,chatgpt.com,opencode.ai` by default. The client identifies itself with the address of a document on one of those hosts, which the server reads over the network when the user connects. There is no dynamic registration: a client that offers nothing else cannot connect this way and still needs a token.

### Replacing the page

The page is neutral so that it fits any application. To give it the look of yours, extend the controller in `src/ViewControllers/` and write the template in `Resources/Authorize.php`:

```php
#[Endpoint(OAuthAuthorizationEndpointPath, [HTMLTransformer::class, NoCacheHeaderTransformer::class])]
final class AuthorizationController extends \Sabatier\Service\OAuth\AuthorizationController
{
}
```

The `#[Endpoint]` has to be repeated, because PHP does not inherit attributes. Everything else is inherited: verifying the client, signing in, the limit of attempts and the security headers.

Start from the framework's `Resources/Authorize.php`, which shows every value the template receives. Four things have to stay:

- **The form.** It posts every entry of `$fields` as a hidden input, plus `username` and `password`. The button that refuses sends `decision` with the value of `$denyDecision`.
- **The page without a form.** When `$fields` is null the client could not be verified: `$message` says why and there is nothing to submit.
- **`$clientHost`.** The client chooses the name in `$title`. The host is the part that was verified.
- **`$warning` and `$error`**, when they are not null.

The policy of the page allows one `<style>` carrying `$nonce`, and no scripts, images, fonts or `style` attributes.

### Asking for more than a password

The page verifies the username and the password on its own, so a second factor or a lockout that the application adds to its own sign-in does not apply here. Override `authenticate()` in the same subclass:

```php
#[Override]
protected function authenticate(string $username, string $password): ?Authorizable
{
    $user = parent::authenticate($username, $password);
    if ($user !== null && !$this->isCodeValid($user, (string)$this->request->parameters["otp"])) {
        $this->error = localized_string("The code is not correct.");
        return null;
    }
    return $user;
}
```

Add the `otp` field to the form of your template. Returning null refuses the sign-in and shows `$error`.

### Seeing and ending connections

`/connections` answers a signed-in user with the connections of their own account, whatever their role. It takes the token of the application, not the one of an MCP client.

| Request                               | Answer                                                                                      |
|---------------------------------------|---------------------------------------------------------------------------------------------|
| `GET /connections`                    | A list with the `identifier`, `name`, `client` and `date` of each connection.               |
| `DELETE /connections?identifier=…`    | Ends that one and answers with the ones that remain, or `404` when it is not the user's.    |

`date` is when the user gave access. It is missing, and `name` is empty, in connections made with Service 1.20.6 or earlier. In Redis, those appear in the list after their next renewal. The access token of a connection that was ended lives until it expires.

### How long it lasts

The access token lasts `JWT_VALIDITY_TIME_INTERVAL` and the client renews it on its own. The connection ends, and the client asks the user to sign in again, when:

- 30 days pass without the client renewing it.
- The user's password changes or the account is disabled. A disabled account loses `/mcp` at once; after a change of password, the access token already issued lives until it expires.
- The user ends it at `/connections`, or the client revokes it.
- A refresh token is presented more than 30 seconds after it was replaced.
- The client's host is taken out of `MCP_OAUTH_CLIENT_HOSTS`, or `MCP_TOKEN_AUDIENCE` changes.

Logging out of the application does not end it. A change of roles does not either: it applies from the next renewal.

### When a client does not connect

- **`403` on every call** — the role has no authorization for `mcp`.
- **"This server does not accept applications from …"** — the host is missing from `MCP_OAUTH_CLIENT_HOSTS`.
- **"The application could not be verified with …"** — the server could not read the client's document. It needs outgoing access to that host.
- **`429`** — discovery, sign-in and renewal carry no user, so they count against `RATE_LIMIT_MAX_REQUESTS_IP`, 30 a minute per address by default. Opening several clients at once from one address can exhaust it, as can hosted clients, whose users share addresses. Sign-in has a limit of its own: 10 attempts every 15 minutes for each username and address, successful ones included.

## Conventions

These hold across every tool:

- **Call `describe_model` first.** Attribute, relationship and enum names are model-specific — never assume them. `describe_model` with no argument returns a lightweight index of every entity; pass `entity` for the full detail of the ones you need.
- **The arguments are named after the properties they set.** A query tool's arguments are the properties of a Core Data `FetchRequest` — `entityName`, `predicate`, `serialization`, `sortDescriptors`, `fetchLimit`, `propertiesToFetch`, … — exactly as `?fetchRequest=` names them over HTTP, so there is nothing to map.
- **Predicates** are objects: `{"format": "%K == %@", "arguments": [...]}`, in the `NSPredicate` format-string syntax — `%K` for a key path, `%@` for a string or object, `%d` for an integer, `%f` for a float, one argument per placeholder in order; a call whose arguments do not match its placeholders is rejected. Key paths traverse relationships with dot notation (`customer.area.name`). Temporal tokens (`$TODAY`, `$WEEK_START`, …) in the arguments are resolved server-side.
- **Enum values** are integers. `describe_model` reports each enum's `cases` map (case name → integer); pass the integer.
- **A key path that does not exist is reported by Core Data** when the statement is generated; the tools do not validate key paths themselves.
- **An argument the schema does not declare is refused** before the tool runs, with the accepted names listed, as is a missing required one: `filter` where `predicate` was meant would otherwise fetch every row.
- **Security is enforced per call.** Because the request URL is always `/mcp`, the URL-driven guards that protect a regular REST endpoint never fire. `call()` authorizes the entity (RBAC), and the tool reads and writes through the persistent space operations HTTP runs, which apply the ownership scope, the resource-level `#[Readable]`/`#[Writable]` and the field-level `#[Writable]`, and filter each returned object to its readable fields. A denied write raises `ForbiddenException`.

---

## `describe_model`

Schema introspection. Should be called first, before any other tool.

| Parameter | Type            | Required | Description                                                                                                                                          |
|-----------|-----------------|----------|------------------------------------------------------------------------------------------------------------------------------------------------------|
| `entity`  | array of string | no       | Omit for a lightweight index of every entity. Pass an array of entity names for the full attributes, relationships and enum cases of those entities. |

**With no argument** it returns the index — every entity keyed by name under `entities`, each reduced to its class, label (`es`), aliases and the *counts* of its attributes and relationships — plus a `usage` line naming how to ask for detail. This always fits in a single tool result, however large the model.

**With `entity`** (one name or a list) it returns the full schema of just those entities: every attribute (type, nullability, enum cases, `computed` when the system writes it on every save, and the `min`, `max`, `minLength`, `maxLength` or `pattern` its value must meet), every relationship (target, cardinality, optionality, delete rule), plus the `predicate_syntax` guide. An unknown name errors with a hint to call `describe_model` with no argument for the entity list.

The `predicate_syntax` guide opens with `rules`: the argument count, the placeholder for each attribute type, enum values, where `NOT` goes, how to match an attribute with no value, dates, transient attributes, sort descriptors and the temporal variables. The server instructions do not repeat them. They are the part of the instructions only a query needs, so they arrive with the schema the model reads before writing one, instead of on every turn of every conversation. The index omits the guide: a query needs the detail of its entities anyway, and a guide in every answer would stay in the history and be sent again on every later turn. Its `examples` include how to filter by a to-many relationship: `ANY`, `ALL`, `NONE`, `@count`, `@sum` and `SUBQUERY`.

Pass `entity` as a real JSON array of strings — `["Order"]` for one, `["Order", "Customer"]` for several. Never send a *string that looks like* an array (`"[\"Order\"]"`): it is read as one entity name, and no entity is called that. A bare string (`"Order"`) is tolerated and treated as a one-element list, but the schema declares an array, so a strictly validating client will reject it — prefer the array form.

---

## `fetch`

Query rows with filtering, sorting, pagination and relationship projection.

| Parameter                | Type    | Required | Description                                                                                                                                                                                              |
|--------------------------|---------|----------|----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `entityName`             | string  | yes      | Entity name from the data model.                                                                                                                                                                         |
| `predicate`              | object  | no       | Filters the rows: `{"format": "%K == %@", "arguments": [...]}`.                                                                                                                                          |
| `serialization`          | object  | no       | The shape of each row, nested to any depth: `{"name": true, "customer": {"name": true, "area": {"name": true}}}`. `objectID` and `entityName` come back on every row and every nested object without asking: never list them, and to follow a relationship name at least one of its real attributes. Omit to return every attribute. |
| `sortDescriptors`        | array   | no       | Sort order: `[{"key": "creationDate", "ascending": false}]`. `ascending` defaults to `true`.                                                                                                             |
| `fetchLimit`             | integer | no       | Maximum rows. Omit to return all matching rows.                                                                                                                                                          |
| `fetchOffset`            | integer | no       | Row offset.                                                                                                                                                                                              |
| `fetchBatchSize`         | integer | no       | Rows faulted in per batch.                                                                                                                                                                               |
| `includesSubentities`    | boolean | no       | Whether a fetch on an abstract entity includes the rows of its concrete sub-entities. `true` by default.                                                                                                |
| `returnsDistinctResults` | boolean | no       | Whether duplicate rows are collapsed.                                                                                                                                                                    |

Returns `{"rowCount": N, "results": [ … ], "summary": "…"}`. Each object is filtered to the fields the caller may read as it is accessed. The `summary` comes last and ends with a note that the result is final — it is not a signal to retry. When the rows reach `fetchLimit` it says instead that there may be more and that `count` gives the total.

---

## `count`

Count matching rows.

| Parameter             | Type    | Required | Description                                                                                              |
|-----------------------|---------|----------|----------------------------------------------------------------------------------------------------------|
| `entityName`          | string  | yes      | Entity name from the data model.                                                                         |
| `predicate`           | object  | no       | Filters the rows: `{"format": "%K == %@", "arguments": [...]}`.                                          |
| `includesSubentities` | boolean | no       | Whether a count on an abstract entity includes the rows of its concrete sub-entities. `true` by default. |

Returns `{"entityName": …, "count": N}`.

---

## `aggregate`

Compute over the whole of the matching rows. Takes every `fetch` argument plus:

| Parameter           | Type  | Required | Description                                                                                                                                                                                                                                                                                                       |
|---------------------|-------|----------|-------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `propertiesToFetch` | array | yes      | What the result holds: an attribute name, or a computed property `{"name": "revenue", "expression": {"format": "sum:(%K)", "arguments": ["total"]}, "resultType": 2}`. Any Core Data expression function — `sum:`, `average:`, `min:`, `max:`, `count:`, `median:`, `mode:`, `stddev:`. `resultType` is the attribute type of the result: `2` integer, `4` double. |

The request asks for a dictionary result. Returns `{"entityName": …, "results": { … }, "summary": "…"}`, with the single row the computation produced.

---

## `group_by`

`GROUP BY` with computed properties per group, `HAVING`, sorting and pagination. Takes every `aggregate` argument plus:

| Parameter             | Type   | Required | Description                                                                                                                                                                          |
|-----------------------|--------|----------|--------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `propertiesToGroupBy` | array  | yes      | Attribute names to group by, e.g. `["creationDate"]`. Every grouped key path must also appear in `propertiesToFetch`.                                                                |
| `havingPredicate`     | object | no       | Filters the groups after aggregating. Repeat the expression of the computed property, not its name: `{"format": "sum:(%K) > %d", "arguments": ["total", 1000]}`. Filter raw rows with `predicate` instead. |

The request asks for a dictionary result, one row per group. Returns `{"rowCount": N, "results": [ … ], "summary": "…"}`, whose `summary` also says when the groups reach `fetchLimit`.

A dictionary row is not a serialized object, so the field-level `#[Readable]` does not filter what `aggregate` and `group_by` compute; the rows they compute over are still narrowed by the ownership scope and the resource-level `#[Readable]`.

---

## `create`

Insert a row, and the graph of related rows nested in its values.

| Parameter    | Type   | Required | Description                                                                                                                                                                                                                                                                                                                                                                            |
|--------------|--------|----------|----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `entityName` | string | yes      | Concrete entity name from the data model.                                                                                                                                                                                                                                                                                                                                              |
| `values`     | object | yes      | Attribute name → value, and relationship name → the related object, nested to any depth. A nested object with no `objectID` is created; one carrying an `objectID` is the existing row, and the fields alongside it update it. A relationship always takes the object's representation, the same object a fetch returns (`"customer": {"objectID": 42}`), never a bare `objectID`. When a relationship targets an abstract entity, each nested object names its concrete sub-entity with `entityName`. |

Rejects an abstract entity — a concrete sub-entity must be named instead. Nothing is saved when a value is of another type than its attribute, is sent for a `computed` one, or names a related row that does not exist: the error lists what to correct. `update` refuses the same. Resource-level `#[Writable]` is enforced *after* the values are populated, so a `where` condition reading the new row's own values sees what is being written; the field-level `#[Writable]` discards the fields the caller may not write. Saves, then returns the created row serialized to the shape of the values that were written, filtered to the fields the caller may read.

---

## `update`

Update a row by `objectID`.

| Parameter    | Type    | Required | Description                                                                                                                                                  |
|--------------|---------|----------|--------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `entityName` | string  | yes      | Entity name from the data model.                                                                                                                             |
| `objectID`   | integer | yes      | The row to update.                                                                                                                                           |
| `values`     | object  | yes      | Only the fields to change; anything omitted is left as it is. Relationships take the same shape as in `create`. Sending a to-many **replaces** its contents. |

`values` must include at least one of the row's own attributes, even at its current value. Values that carry only relationships write the related rows but leave the row itself unmodified: it never reaches the context's updated objects, so its `willSave()` does not run and the attributes it derives from those relationships keep their previous values.

The row is located within the caller's read scope, so a row the caller may not read is reported as not found rather than disclosed. Ownership and resource-level write access are then enforced. Saves only when the write actually changed something (`hasChanges`). Returns the stored row serialized to the shape of the values that were written, as `create` does, filtered to the fields the caller may read.

---

## `delete`

Delete a row by `objectID`.

| Parameter    | Type    | Required | Description                                                                        |
|--------------|---------|----------|------------------------------------------------------------------------------------|
| `entityName` | string  | yes      | Entity name from the data model.                                                   |
| `objectID`   | integer | yes      | The row to delete; the rows related to it follow each relationship's `deleteRule`. |

Same scoped lookup, ownership and resource-level write enforcement as `update`. Deletes and saves. Returns `{"deleted": <objectID>}`.

The related rows follow the `deleteRule` that `describe_model` reports on each relationship: `cascade` deletes them in the same save, so a client deletes only the parent; `nullify` unlinks them; `deny` refuses the deletion while any remain; `noAction` does nothing to them, leaving the outcome to the store's foreign key. The tool description tells the agent to read the rules before deleting rather than deleting children one by one.

---

## `fetch_history` / `purge_history`

Read or purge the Core Data persistent history change log — the MCP counterpart of the two `/history` strategies. Only meaningful when persistent history tracking is enabled for the store. Both are authorized against the `history` resource: `fetch_history` with read rights, `purge_history` with delete rights.

| Parameter                                          | Tool            | Type                      | Description                                                                                                                                                            |
|----------------------------------------------------|-----------------|---------------------------|------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `afterDate` / `afterTransaction` / `afterToken`    | `fetch_history` | string / integer / object | The scope: history after an ISO 8601 date, a transaction number, or a token (a map of store identifier → token number).                                                |
| `beforeDate` / `beforeTransaction` / `beforeToken` | `purge_history` | string / integer / object | The scope: history before a date, a transaction number, or a token.                                                                                                    |
| `entityName`                                       | both            | string                    | The history entity `predicate` filters on: `PersistentHistoryTransaction` (reach changes through `"ANY changes.changeType = %d"`) or `PersistentHistoryChange`.        |
| `predicate`                                        | both            | object                    | Filters the history in scope by the chosen entity's properties — `author`, `contextName`, `bundleID`, `changes.changeType`.                                            |
| `resultType`                                       | `fetch_history` | integer                   | The raw value of `PersistentHistoryResultType`: `0` statusOnly, `1` objectIDs, `2` count, `3` transactionsOnly, `4` changesOnly, `5` transactionsAndChanges (default). |

A scope is required, and only the first one present is used — date, then transaction, then token; the others are ignored, so send exactly the one you mean. **Purge is destructive** and permanently removes history. `purge_history` returns `{"purged": true}`; `fetch_history` returns the history shaped by `resultType`, a status or a count under the key HTTP reports it under.

---

## `run_job`

Run a named domain job in the current request — the MCP surface over the same job catalogue the CLI entry point (`JobRunner`) matches its command-line argument against. A job is an application `Job` subclass discovered from `src/Jobs/`, not a data-model operation.

| Parameter | Type   | Required | Description                                                                                          |
|-----------|--------|----------|------------------------------------------------------------------------------------------------------|
| `job`     | string | yes      | Name of the job to run. Matches the job's class short name unless the job overrides its `name` hook. |

The job runs against the request context, and its changes are saved in the same transaction boundary the CRUD tools keep. An unknown name comes back as a correctable failure listing the available jobs; a job that throws propagates its fault out of the registry funnel. Running a job is a coarse action that may read or write, so authorization is enforced per call against the `Jobs` resource with `AuthorizationType::any` — seed a `Jobs` permission of type `any` on the roles allowed to invoke jobs. Returns `{"status": "completed", "job": <name>}`.

---

## `get_server_time`

Returns the server's current date and time. The generic counterpart to the data tools: it answers "what time is it now?" without relying on the timestamp of the prompt, which an agent needs to reason about schedules, deadlines and date-relative predicates.

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| *(none)*  |      |          |             |

Returns the server's local time in its configured timezone:

```json
{
  "iso8601": "2026-08-09T14:30:00-05:00",
  "unix": 1786303800,
  "timezone": "America/Mexico_City",
  "weekday": "Sunday",
  "date": "2026-08-09",
  "time": "14:30:00"
}
```

`unix` is the absolute timestamp, so the model can derive any other zone. Reads no entities and enforces no row- or column-level security.

---

## `web_search`

Searches the web — the generic counterpart to the data tools for questions the persisted model cannot answer. Results come back as an `answer` (when the provider returns one) plus a bounded list of `results`.

The tool is provider-agnostic and **built in**: the framework ships the `WebSearchTool` (name, schema, argument validation) in `src/MCP/Tools/` and the provider machinery in `src/Search/` — `WebSearchProvider` (abstract), `TavilySearchProvider`, `WebSearchResult` — and the application picks the backing provider through its environment. `WebSearchProvider::provider()` resolves the identifier in `WEB_SEARCH_PROVIDER` (default `tavily`) to a concrete provider and hands it the `WEB_SEARCH_API_KEY` from the same source; no subclassing is required. This is the only environment-driven provider selection in the framework — the `LLMClient` backing an agent is constructed in code and injected into `LLMAgent`, with its model, endpoint and key as constructor arguments.

| Parameter    | Type    | Required | Description                                            |
|--------------|---------|----------|--------------------------------------------------------|
| `query`      | string  | yes      | The web search query, in natural language.             |
| `maxResults` | integer | no       | Maximum number of results to return (1–10, default 5). |

The Tavily provider reads its key from the `WEB_SEARCH_API_KEY` environment variable; a provider without its key fails the call with a message telling the model the tool is not configured. Returns:

```json
{
  "query": "...",
  "answer": "...",
  "results": [
    {"title": "...", "url": "...", "content": "..."}
  ]
}
```

`content` is truncated to keep the token cost of the tool result sane. Reads no entities and enforces no row- or column-level security; it is an outbound network call on behalf of the authenticated MCP caller.

---

## Tool annotations

`tools/list` includes advisory `annotations` built by `ToolRegistry` from each `AbstractTool`:

| Property        | MCP field         | Default |
|-----------------|-------------------|---------|
| `isReadOnly`    | `readOnlyHint`    | `false` |
| `isDestructive` | `destructiveHint` | `true`  |
| `isIdempotent`  | `idempotentHint`  | `false` |
| `isOpenWorld`   | `openWorldHint`   | `true`  |

These are plain properties, `protected(set)` so only the tool sets them: override one with the value the implementation can guarantee, `#[Override] protected(set) bool $isReadOnly = true;`. `isReadOnly` describes **every** call the tool accepts, and it is also what the agent's write approval and an App's tool gate ask: a tool that reads and writes is two tools, as `fetch_history` and `purge_history` are.

Destructive includes overwriting, not just deleting. `create` can update existing objects inside a submitted graph, so it keeps the conservative destructive default. Idempotence concerns repeated effects, not identical results or cacheability; neither `isIdempotent` nor remote hints enable retries or result caching. The destructive and idempotent hints are meaningful for writing tools; their defaults do not make a read-only tool destructive.

Built-in data tools and the server clock declare a closed domain (`isOpenWorld = false`). Web search and arbitrary app jobs retain the open-world default. Custom tools inherit the conservative defaults, so existing apps remain compatible; a tool limited to its application's data can override `isOpenWorld` to `false`.

`ToolDescriptor::$annotations` is optional for manually supplied catalogues. Missing annotations stay absent; explicit `false` values and an empty object survive serialization. `MCPClient` retains remote hints and rejects malformed known fields without coercing strings to booleans. Provider formatters send only their tool schema fields, not MCP annotations.

These are [MCP hints, not authorization](https://modelcontextprotocol.io/specification/2025-11-25/schema#toolannotations). `MCPToolExecutor` still requires application-supplied trusted classifiers for read approval and caching. Local authorization and the agent's write-approval policy remain unchanged.

## Custom Tools

Drop a class extending `AbstractTool` in the application's `src/MCPTools/` directory and the framework discovers it at startup — no registration step. The constructor receives the `ManagedObjectContext` and the `ModelDescriptor`; the subclass supplies three members:

```php
final class MyTool extends AbstractTool
{
    protected(set) string $name = "my_tool";
    protected(set) array $inputSchema = ["type" => "object", "properties" => [ /* … */ ], "required" => [ /* … */ ]];

    protected function executeCore(): ArrayClass
    {
        // … read $this->arguments, build the result, then wrap it …
        return $this->jsonResult($data);
    }
}
```

`ToolRegistry` invokes a tool only through the final `call()`, which keeps the call's arguments as `$this->arguments`, authorizes the call and then runs `executeCore()`, the one abstract method. A value derived from the arguments is a property hook reading `$this->arguments`, and it may memoize with `??=`: the registry runs each call on a clone of the registered tool, so nothing a call keeps — its arguments, its derived values, its `structuredContent` — reaches another call, a nested one included. A value that does not depend on the call — `$name`, `$inputSchema`, the annotation flags — is a plain `protected(set)` property. `$authorizationResource` and `$authorizationAction` are hooks in `AbstractTool` and are overridden with a hook: redeclared as a plain property, the parent's hook still runs and the value is silently ignored.

`AbstractTool` gives a tool:

- `$this->arguments`, `$this->context`, `$this->fieldSecurityPolicy` and `$this->user` — the call's arguments, the managed object context, the policy the operations apply, and the authenticated subject.
- `$authorizationResource` / `$authorizationAction` — the resource and action `call()` authorizes before `executeCore()`: the `entityName` argument and `read` (or `update` when the tool is not read-only) by default. Override the hook when the tool does not fit; a null resource needs no authorization.
- `enforceEntityAuthorization(string $resource, AuthorizationType $action)` — for a tool that reads several entities, on each entity beyond the one `call()` authorized.
- `jsonResult(mixed $data)`, `textResult(string $text)` and `structuredResult(ArrayClass $content, array $data)` — the content returned to the caller.

**Reading and writing — through the operations**

The URL is always `/mcp`, so the endpoint guards never fire. A tool reads and writes by performing the same operations HTTP performs, and the rules are theirs; a tool that reads the context directly reads rows the caller is not entitled to.

| Operation                                                                                                                     | Use it…                                                                                                                                                                                                                                           |
|-------------------------------------------------------------------------------------------------------------------------------|---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `ReadPersistentSpaceOperation`                                                                                                | to return rows — the `own` scope and the resource-level `#[Readable]` narrow which rows, and each object is filtered to the fields the caller may read as it is accessed.                                                                       |
| `CountPersistentSpaceOperation`                                                                                               | to count the rows of the same scope.                                                                                                                                                                                                              |
| `FetchPersistentSpaceOperation`                                                                                               | to compute over objects rather than return them — the same row scope, the fields unfiltered because nothing is serialized. Pin the result type: `/** @var ArrayClass<Production> $productions */`.                                              |
| `CreatePersistentSpaceOperation` / `UpdatePersistentSpaceOperation` / `DeletePersistentSpaceOperation` / `ModifyPersistentSpaceOperation` | to write — the row is looked up within the read scope, `#[Owner]` and the resource-level `#[Writable]` are enforced, the values are filtered by the field-level `#[Writable]`, and the stored row is answered filtered to the fields the caller may read. `Modify` takes a domain change as a closure instead of values. |
| `PersistentHistoryOperation` / `JobOperation`                                                                                 | to run a persistent history request or a job, as `/history` and the CLI do.                                                                                                                                                                     |

The field-level `#[Readable]` filters what a returned row carries. A dictionary result or a value computed over objects is not a serialized row, so it is not filtered, and a tool does not check the key paths of its predicate either.

## Structured results

A tool's answer travels twice: `content` is the text the model reads, and `structuredContent` is the same answer as data, for a client that renders it. Every tool answering through `jsonResult()` contributes it already — the payload passed there is kept as the call's structured content while it is serialized, so no tool needed changing.

A tool whose text is prose rather than the serialization of its data contributes one explicitly:

```php
return $this->structuredResult($this->textResult("Widget \"$title\" saved."), ["objectID" => $identifier]);
```

Two rules the framework applies on its own:

- A payload that serializes to a JSON **array** is left out. `structuredContent` is defined as an object. A tool answering with a list wraps it in one — `{"rowCount": 12, "results": [...]}`, which is what `fetch` and `group_by` already do.
- The field is omitted entirely for a session that negotiated `2025-03-26`, which does not define it. A tool never has to ask which revision it is answering.

The payload is taken from the serialization, not from the argument, so a `Dictionary`, an `ArrayClass` or a managed object all answer with the shape the client is sent — a tool does not have to flatten anything by hand.

**The text still has to stand on its own.** A client that renders no UI receives `content` and nothing else, so `structuredContent` is an addition for a UI, never a substitute for an answer the model can read. A tool that moves its real answer into the payload and leaves `content` a stub degrades to saying nothing on every client that does not render it.

## MCP Apps (resources)

An App is a user interface a host renders beside the conversation. It is published as a **resource**: markup with a `ui://` uri and the `text/html;profile=mcp-app` media type, which the host reads with `resources/read`. The framework serves `resources/list` and `resources/read`, and advertises the `resources` capability during the handshake.

Drop a class extending `AbstractResource` in the application's `src/MCPResources/` directory and the framework discovers it — no registration step, exactly as with a tool:

```php
final class DashboardResource extends AbstractResource
{
    #[Override]
    public string $uri { get => "ui://dashboard/main"; }

    #[Override]
    public string $filename { get => "dashboard.html"; }

    #[Override]
    public ?array $ui {
        get => ["csp" => ["connectDomains" => [], "resourceDomains" => []], "prefersBorder" => true];
    }
}
```

`dashboard.html` sits in the application's `Resources/` directory beside the vocabulary files, and the class takes no constructor arguments — `ResourceResolver` instantiates it with `new $class()`.

Only `uri` and `filename` are abstract; everything else has a default.

- **`uri`** — the identifier the host reads by, and the key the registry holds. A caller's uri is only ever matched against those keys, so it never reaches the filesystem and cannot be steered at one. The scheme is `ui://` by convention; the framework treats the whole string as opaque.
- **`filename`** — the markup in the bundle that owns the class, resolved through `Bundle::url()` and localizable like any other bundle resource. A single-file page with its script inline, since a host fetches nothing else on the page's behalf. A filename missing from the bundle fails loudly, naming the file and the class: it is a packaging fault, not something a caller can correct by asking differently.
- **`ui`** — the `_meta.ui` declaration the host reads before rendering: `csp` (`connectDomains`, `resourceDomains`, `frameDomains`, `baseUriDomains`), `permissions`, `domain`, `prefersBorder`. Return `null` to leave `_meta` off entirely, which a host reads as its defaults.
- **`name`** — the uri's last segment (`main`, above).
- **`title`** and **`description`** — looked up in the bundle's `mcp_vocabulary.json` under the resource's `name`, through the same `ToolVocabulary` that localizes a tool's title, and therefore under that file's **`"tools"`** section — the mechanism is shared, so the section name is the tools one even for a resource. An entry that is absent leaves the title as the name and the description empty; override either member to fix it in code instead.
- **`mimeType`** — `text/html;profile=mcp-app`. Override only to publish something that is not an App.

Tie a tool to the App that renders its answer with `uiResourceUri`, which `tools/list` emits as `_meta.ui.resourceUri`:

```php
public ?string $uiResourceUri { get => "ui://dashboard/main"; }
```

That is a declaration for the host, not a restriction the server enforces: the tool stays callable by a model with no UI in sight, and keeps answering text as it always did.

The specification requires the uri to name a resource that exists on this server, but the framework does not check it — a typo surfaces as a host that renders nothing. Read the value back from `resources/list` after wiring one up, and keep the uri in one place when a tool and its resource are written together.

### What the page has to do to be rendered at all

The page and the host speak JSON-RPC 2.0 over `postMessage` — no SDK required, though `@modelcontextprotocol/sdk` saves hand-rolling it. Three things are **mandatory**, and a page missing any of them is read as text while every server-side probe still looks correct. This is the part that costs an afternoon:

1. **`ui/initialize` carries real parameters.** `appInfo` (a `name` and `version` of the page's own), `appCapabilities`, and `protocolVersion` — the extension's revision, `"2026-01-26"`, which is **not** the one the server negotiated on `/mcp`. Sending `{}` leaves the host nothing to negotiate.
2. **`ui/notifications/initialized`** follows the initialize result.
3. **`ui/notifications/size-changed`** reports `{width, height}`. An iframe cannot size itself: without this the host gives the view no room, so a page that renders perfectly still shows nothing. Send it once after initializing and again whenever the content reflows — a `ResizeObserver` on the root, with the last reported size remembered so an unchanged size sends nothing.

The host then pushes the data: `ui/notifications/tool-result`, whose `params` is the whole `CallToolResult` — `content`, `structuredContent` and `_meta`. There is no way to ask for it; it arrives when the tool finishes.

### How the data reaches the UI

The markup is served once and holds no rows. The page asks for them the way any other client does — a `tools/call` the host forwards on its behalf — and reads the answer from `structuredContent`:

1. The host reads the resource and renders the markup in a sandboxed iframe.
2. The page sends a `tools/call` to the host over the same bridge.
3. The host forwards it to `/mcp` as an ordinary `tools/call`, carrying the connection's credentials.
4. `AbstractTool::call()` authorizes it and the tool answers; the page reads `structuredContent`, the model reads `content`.

Step 3 is the whole security argument: the UI is a caller like any other, and gets exactly what that caller is entitled to. A tool reached from the UI needs no special casing — and must not be given any.

### Debugging a view that will not render

Every check below can pass while the view stays blank, because none of them cover the page's own handshake. Work from the server outwards and stop at the first thing missing:

- `initialize` answers with `resources` among its capabilities; `resources/list` returns the `ui://` uri; `tools/list` carries `_meta.ui.resourceUri`; `tools/call` carries `structuredContent`. A probe with `curl` settles all four.
- The host's log is the next witness. It records the client's own `capabilities.extensions["io.modelcontextprotocol/ui"]` declaration, and whether it asked for `resources/read` before the `tools/call` — a host only reads the resource when it intends to render it, so that pair in the log means everything above it worked and the remaining fault is inside the page.
- Then the three mandatory messages above. **A hand-written host simulator does not test them**: it answers whatever the page happens to send and ignores what the page fails to send, so it confirms the author's reading of the protocol rather than the protocol. Use a real host.

### A resource carries no data

**This is the rule, not a convention: a resource is a template, and the rows come from tools.**

`AbstractResource` is handed no `ManagedObjectContext`, which is what keeps this true rather than merely advised. Data reaches the UI through ordinary `tools/call` requests — through the host, with the connection's own credentials — so `AbstractTool::call()` applies RBAC, ownership and the row- and field-level rules exactly as it does for any other caller. Markup that embedded rows would answer them to anyone who can read the resource, with `FieldSecurityPolicy` never consulted.

The iframe's CSP is applied by the host from `_meta.ui.csp`; `SecurityHeadersTransformer` plays no part, because the markup travels inside the JSON-RPC body rather than as an HTTP response of its own.

### What this implementation does not do yet

The extension is opt-in: a host declares it in `initialize` under `capabilities.extensions["io.modelcontextprotocol/ui"]`, with the `mimeTypes` it renders. Two consequences, both deliberate omissions rather than oversights:

- **The server does not read that declaration.** It serves `resources/list`, `resources/read` and `_meta.ui.resourceUri` to every client, including one that renders no UI. Nothing breaks — a client that did not ask for the extension ignores the resources and the `_meta` — but the specification's advice to register UI-enabled tools only for a host that announced support is not followed, and a tool cannot ask whether it is answering a host that renders.
- **Tool `visibility` is not implemented.** The specification lets a tool be marked `["app"]` so only the UI may call it — paging, refreshing — and lets a host reject an app call to a tool whose visibility excludes it. Every tool here is visible to both the model and the UI.

Both wait for an App in production to justify them. See [SEP-1865](https://modelcontextprotocol.io/seps/1865-mcp-apps-interactive-user-interfaces-for-mcp) and the [ext-apps specification](https://github.com/modelcontextprotocol/ext-apps/blob/main/specification/2026-01-26/apps.mdx) for the full extension.
