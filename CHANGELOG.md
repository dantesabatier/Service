# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project aims
to follow [Semantic Versioning](https://semver.org/spec/v2.0.0.html) from 1.0.0
onward.

## [Unreleased]

## [1.22.1] - 2026-12-29

### Fixed

- An `own` scope on the entity of the users reaches only the account of whoever asks. An account declares no `#[Owner]`, and a row without an owner is open to everybody, so with `User:update:own` anybody could change the account of anybody else.

## [1.22.0] - 2026-12-29

### Changed

- **Breaking.** `Request::$queryParameters` and `Request::$parameters` carry the values of the query as they were sent. They were escaped for HTML, so code that prints one in a page has to escape it now, as it already had to with the values of the body. The names are decoded too: `filter%5Bname%5D` is now `filter[name]`. Foundation 1.5.0 is required.

### Fixed

- A `GET` on an entity finds rows by a value with an apostrophe, a quote, an ampersand or an angle bracket. `/Customer?name=O'Brien` searched for `O&#039;Brien` and found nothing.

## [1.21.1] - 2026-12-29

### Fixed

- `OpenAIClient` sends each message back with the `phase` OpenAI gave it. It was dropped, so a comment the model made between tools could pass for its final answer and end a long run early.

## [1.21.0] - 2026-12-29

### Added

- `/connections` lets a signed-in user see the MCP clients connected to their account and end any of them. The only way was to change the password, which ended them all. See *Seeing and ending connections* in MCP.md.
- `MCP_OAUTH_ENABLED=false` turns off the connection through OAuth and leaves `/mcp` to the tokens the application issues. The default is `true`.
- `OAuth\AuthorizationController::authenticate()` can be overridden to ask for more than a password at `/authorize`, such as a second factor. See *Asking for more than a password* in MCP.md.

### Changed

- **Breaking.** `OAuthStore` has a new method, `grants()`, which returns the grants of a user. An application with a store of its own has to implement it; the three of the framework already do.
- **Breaking.** A refresh token is accepted for 30 seconds after it is replaced. A client that lost the answer, or renewed twice at once, was disconnected. In exchange, a stolen token used within those seconds goes unnoticed.

### Fixed

- An entity named `Token`, `Authorize` or `Revoke` is served again in an application with OAuth enabled. Paths ignore case, so `/token` took the place of `/Token`; the OAuth paths are now matched with their case.
- A failed summary is not requested again too soon after a long question. Its size was estimated above the real one, and `LLMConversationCompactor` took the wait for one written under a higher limit and ignored it. A question heavier than a quarter of the limit does not cancel the wait either: it was summarized, and paid for, on every retry.

### Security

- **Breaking.** `/mcp` no longer offers OAuth when `JWT_ISSUER` or `MCP_TOKEN_AUDIENCE` is an `http` address outside `localhost`, `127.0.0.1` or `[::1]`, because the password of `/authorize` travelled unencrypted. Change both to `https`. Tokens issued by hand keep working.
- A disabled account loses access at once. Its access token kept opening the API, `/mcp` included, until it expired, because the check trusted what the token said when it was issued.

## [1.20.6] - 2026-12-29

### Added

- `LLMConversationCompaction::$failureReason` says why a conversation could not be summarized. The failure was silent.
- `LLMConversationCompaction::$deferredTokens`, which `LLMConversationCompactor::compact()` accepts back as its last argument. After a summary that came empty, cut short or refused, or an error the provider would repeat, no request is made until the context grows by a quarter of the limit. The application has to store it; without it, a failed summary is requested and paid for again on every message.

### Fixed

- `LLMConversationCompactor` adds to `contextTokens` an estimate of the messages after the last answer. A long question, an image or the result of an approved call was not counted, so the conversation could pass the limit without being summarized.

## [1.20.5] - 2026-12-29

### Added

- `OpenAIClient` speaks the OpenAI Responses API. OpenAI's reasoning models refuse tools through Chat Completions, which `StandardLLMClient` uses, so an agent could not run on them.
- The `predicate_syntax` guide teaches how to filter by a to-many relationship, with an example of `ANY`, `ALL`, `NONE`, `@count`, `@sum` and `SUBQUERY`. It named none of them, so a model had to guess.

### Changed

- Requires CoreData 1.3.0, which answers the relationship predicates the `predicate_syntax` guide teaches.

### Fixed

- A result of `fetch` or `group_by` that reaches `fetchLimit` is no longer presented as final: the `summary` says there may be more rows, so a model does not report the limit as the total.
- The example `group_by` gives for `havingPredicate` works: it repeats the expression, `sum:(%K) > %d`. It named the computed property instead, which is not a property of the entity, so a model that followed it got an error.

## [1.20.4] - 2026-12-28

### Added

- `LLMRun::$contextTokens`, the input and output tokens of the last turn of a run, reviews and subagents excluded. It tells about how much of the context window the conversation takes, which the totals of the run cannot, since they add up every turn. It is `0` when no turn was answered or the provider reports no usage.
- `LLMAgent::run()` accepts an `LLMConversationSummary`, which it sends in place of the oldest messages of the conversation. The history it receives stays complete, so the tools the conversation loaded are still available, and a subagent never receives the summary. A summary that does not end where a turn ends is ignored and every message is sent.
- `LLMConversationCompactor` writes that summary. Before a run, it checks the context against a limit the application sets and, past it, summarizes the oldest turns with one request, starting from the previous summary. The answer is an `LLMConversationCompaction`, with the summary to use and the tokens it took. A provider failure keeps the previous summary.
- `LLMMessage::opensTurn()` and `LLMConversationSummary::matches()` tell where a history can be cut.

## [1.20.3] - 2026-12-28

### Added

- An application can replace the page of `/authorize` with its own. `OAuth\AuthorizationController` is no longer final: a subclass in `src/ViewControllers/`, with the same `#[Endpoint]`, is rendered from the application's `Resources/Authorize.php` and keeps the verification of the client, the sign-in and its limit of attempts, and the security headers. See *Replacing the page* in MCP.md.

## [1.20.2] - 2026-12-28

### Fixed

- The home page is the same on every request, so a browser that already has it gets a `304` again. Its styles are allowed by their hash instead of a nonce.
- The home page fits a long application name on a phone, and an application whose `Info.plist` declares no name gets a title instead of an empty one.

## [1.20.1] - 2026-12-28

### Changed

- The home page and `/authorize` are light, in neutral colors that fit any application. The home page shows only what belongs to the application: its name, that it is running, its version and its copyright. It no longer describes the SDK, it answers in Spanish or English, and it leaves out what `Info.plist` does not declare. As before, a responder of the application at `/` replaces it.

### Fixed

- The home page keeps its styles in an application that sets `SECURITY_CSP`. It is served with a policy of its own that allows them, as `/authorize` is.

## [1.20.0] - 2026-12-28

### Added

- `/mcp` can be discovered by a client that connects through OAuth. With `JWT_PRIVATE_KEY`, a `JWT_ISSUER` without a path and an `MCP_TOKEN_AUDIENCE` that is the URL of the endpoint, `/.well-known/oauth-protected-resource` (also with the `/mcp` suffix) and `/.well-known/oauth-authorization-server` answer without credentials, and the `401` of `/mcp` names the first in `resource_metadata`. An audience that is only a label leaves everything as it was.
- `/authorize` is where a user signs in and lets an MCP client connect. It verifies the client, shows its name and where it returns, and gives it a code that is valid once and for 60 seconds. It is served under the same configuration as the metadata, calls `didLogin()` as `/login` does, and needs nothing in the application's own frontend.
- `/token` exchanges that code for an access token that opens `/mcp` alone and lasts `JWT_VALIDITY_TIME_INTERVAL`, plus a refresh token that is replaced on each use. The client stays connected while it renews at least every 30 days, and until the password changes, the account is disabled or a refresh token already replaced is presented. `/logout` does not disconnect it. `/revoke` does.
- `MCP_OAUTH_CLIENT_HOSTS` lists the hosts whose applications may connect. The default is `claude.ai,chatgpt.com,opencode.ai`.
- `Application::$oauthStore` keeps what users grant to those clients. The default, `APCuOAuthStore`, disconnects them when PHP restarts; `RedisOAuthStore` keeps them and is shared by several servers.
- `#[Endpoint]` can be repeated to serve one responder at several paths.
- `ViewController::$renderer` can be overridden to render one controller with a renderer other than `ViewController::$rendererClass`.

### Security

- **Breaking.** With `MCP_TOKEN_AUDIENCE` set, a token carrying that audience opens `/mcp` and nothing else. It was also accepted by the rest of the API, and by `/login` and `/refresh`, which exchanged it for a token without audience. A client that uses its MCP token on another endpoint needs one issued without the audience. Nothing changes while the variable is unset.

### Fixed

- `update` can clear a value: a field sent as `null` inside `values` reaches the row. The clients of `LLMAgent` dropped it when reading the call, so the model was told that something had been done that had not. An argument that is itself `null` is still one left out.
- `create` and `update` accept `values` written as the JSON text of an object, which some models send, and refuse anything else with a message that lets the model correct it.
- The audience is required on `/mcp` alone, not on every path that begins that way: `/mcp/Order` or `/mcpReports` no longer refuse a token of the application.
- `/mcp` answers a notification with `202` and no body, and the end of a session with `204` and no body, as the protocol asks. Both carried an empty JSON-RPC envelope, which made Codex give up right after connecting, without any tool.
- The home page of the framework is rendered in an application that sets `ViewController::$rendererClass`. Its template was handed to that renderer, which could not find it.
- `/mcp` answers `GET` with `405`: it offers no event stream. It answered `200` with a parse error.
- A user without roles is answered with `403` where the endpoint requires a permission, and can sign in. The query for their permissions failed, and `/login` and every protected endpoint answered `500`.

## [1.19.4] - 2026-12-24

### Fixed

- The refusal that names the evaluator that rejected a request is translated. The name was put in the sentence before looking it up, so its translation was never found. It needs Foundation 1.4.1, which answers in the language of the application.

## [1.19.3] - 2026-12-24

### Changed

- `describe_model` marks `"computed": true` the attributes the system writes on every save, and gives the `min`, `max`, `minLength`, `maxLength` and `pattern` a value must meet. A derived attribute is marked on its own; one that its class recalculates in `willSave()` is marked with `"computed": true` in `mcp_vocabulary.json`.
- `create` and `update` refuse, before anything is saved, a value for a computed attribute, a value of another type, which the store would have turned into a different one (`"1,200"` into 1, `"false"` into true), and the `objectID` of a related row that does not exist.
- The rule that asks to confirm a write is now one, rule 5 of the base instructions, and yields to what the application's own instructions say.

### Fixed

- `update` no longer erases attributes that were not sent. The row was loaded with only the fields being written, so a `willSave()` that read or assigned any other found it empty and stored that over the value in the database. The related rows it changes are loaded whole too. The answer still carries only what was written.

## [1.19.2] - 2026-12-24

### Fixed

- Five messages that always came out in English are translated into Spanish: the two an MCP tool answers with when the user is not authenticated or may not act on an entity, and the protocol errors for a header mismatch, a missing client capability and an unsupported version.

## [1.19.1] - 2026-12-22

### Fixed

- `TranscriptionClient` sends `$language` to `gpt-transcribe` as `languages[]`, the field that model takes in place of `language`.

## [1.19.0] - 2026-12-22

### Added

- `LLMToolCall::$argumentsError` says why the arguments a model wrote could not be read. A custom loop sees it on a call that carries no arguments; the runtime answers that call with this text and never executes it.
- `LLMRun::$closingAnswer` is what the model could answer when the run used up its turns, tool calls or subagent launches. `LLMRunStopReason::allowsClosingAnswer()` tells which endings may have one.
- `LLMClient::$bindsThinkingToTools` tells an agent run that the provider rejects earlier thinking once the tools change, and `LLMMessage::withoutThinking()` returns a message without it. Only `AnthropicClient` declares it.
- `LLMTurn::$contentBlocks` and `LLMMessage::$contentBlocks` keep what Anthropic sent in a turn that carries thinking, in its order.

### Changed

- **Breaking.** A run stopped by `iterationCap`, `toolCallLimit` or `subagentCallLimit` takes one more turn to answer with what it found, instead of ending on a tool result. The stop reason is the same and `isComplete` is still `false`, but the last message is now an answer: an application that retries by sending the stored history again must not do so when `closingAnswer` is present. The turn does not count toward `maxIterations`; it does spend the token budgets and the deadline.
- A subagent that reaches one of those limits hands the agent that launched it what it had found, marked as unfinished, instead of an error with no content.
- A tool call left without a result, as when the run stopped before reaching it, is sent to the provider with one that says no result was received. An application that appends `LLMRun::$messages` to its history can continue the conversation without closing those calls itself. `LLMRun::$toolCallResults` still reports them with a `null` content.
- The predicate guide `describe_model` returns says that `NOT` goes before the whole comparison, `NOT %K IN %@`, with an example. Models wrote SQL's `%K NOT IN %@`, which is rejected.
- The same guide says that an attribute with no value is matched with `%K = nil`, never `IS NULL`, and that a negated comparison leaves those rows out, with an example of each.
- The same guide no longer recommends `BETWEEN` for dates. A date without a time is midnight, so the range left out the rest of its last day; the guide now asks for `>=` the first day and `<` the day after the last one.
- `RetrievalAugmentedLLMContextAssembler` marks the same documents with the same boundary token on every turn, so retrieving them again no longer changes the prompt. A document still cannot learn or compute its own token.

### Fixed

- A tool call whose predicate or computed property had more or fewer arguments than placeholders ran anyway, ignoring the extra ones or comparing with `nil`, and answered with the wrong rows. It is now rejected with both counts, so the model can correct it.
- An agent that read something, changed it and read it again was given the first answer and told not to ask again. A state-changing tool call now discards the answers kept by its run, and by the runs that launched it when it comes from a subagent.
- A tool call that finished after `timeLimit` was reported to the model and the caller as failed, although its change was already saved, which invited a retry that repeated it. Its real result is now recorded and the run then stops on `deadline`. The trace reports it as `executed` or `failed`; `deadlineExceeded` is left for a call that produced no result.
- Malformed JSON in the arguments of a tool call ended the run as a `providerFailure`. The model now receives it as an error it can correct, and so do arguments that are not an object. Empty arguments are taken as none.
- An agent with `toolDiscovery` failed with `Invalid signature in thinking block` on recent Anthropic models when it loaded a tool after thinking. The run now leaves out the thinking written before its tools changed.
- `AnthropicClient` moved every thinking block to the start of its turn and dropped redacted ones when sending the turn back, which the API can reject.

## [1.18.1] - 2026-12-22

### Fixed

- A model turn with neither text nor tool calls ended the run as `done` with an empty answer, as when Ollama drops a malformed tool call. The run now stops on a retryable `providerFailure` that says so in `failureReason`, and the empty message stays out of `LLMRun::$messages`.

## [1.18.0] - 2026-12-22

### Added

- `LLMMessage::$isCorrection` marks a user message that sends a rejected answer back to the model. Context assembly keeps it in the turn it corrects: `WindowedLLMContextAssembler` never drops the question while keeping the correction, and `RetrievalAugmentedLLMContextAssembler` still retrieves for the question. It defaults to `false`.
- `LLMAgentSession::review()` performs a provider turn that stays out of the run's history, for a loop that has the answer reviewed before accepting it. It spends the shared token budget and deadline but no iteration, and its tool calls cannot be executed. `LLMModelTurnStartedEvent`, `LLMModelTurnFinishedEvent` and `LLMModelTurnFailedEvent` report it with `isReview`.
- `LLMAgentSession::rejectConclusion()` sends the model's latest answer back with a correction. The model sees both on its next turn; the finished `LLMRun` contains neither, though it counts their tokens.
- `VerifyingLLMAgentLoop` has every answer of another loop reviewed before it concludes the run, and sends a rejected one back up to `maxCorrections` times. Its default `EvidenceLLMRunVerifier` asks the model whether the answer covers the request and is supported by what the run saw, with no rule per case or domain; an application replaces it with its own `LLMRunVerifier`. Nothing is reviewed unless an agent is given this loop: each review costs a provider turn.
- `LLMAgentSession::$context` is what the latest turn sent to the model, after truncation and retrieval.
- `LLMAgentLoopOutcome::$failureReason` lets a loop say what kept it from completing; it reaches the caller as `LLMRun::$failureReason`.

### Changed

- **Breaking.** `LLMRunStopReason` has a new case, `verificationFailed`, for a run whose answer never passed its review. A `match` over the enum without a `default` must add it.
- **Breaking.** `LLMAgentSession` declares `review()`, `rejectConclusion()` and `$context`. Only a class that implements the interface has to add them; a loop that uses the session is unaffected.
- **Breaking.** The agent and the MCP client report a misuse of their API with `InternalInconsistencyException`, as the rest of the framework does, instead of `LogicException`, `InvalidArgumentException`, `RuntimeException` or `UnexpectedValueException`. The reason now reaches the response in production and a model whose tool caused it. Code that catches the previous types must be updated.
- The MCP tools tell the model what to correct where they answered only "Not found" or "Conflict": which row is not available, which `objectID` already exists, and the values `resultType` accepts. `PATCH`, `DELETE` and `POST` answer with the same reasons over HTTP.

### Fixed

- A tool call naming an attribute the entity does not have ended the agent's run without the model learning why. It is now returned as a correctable failure that names the attribute.
- A tool call naming an entity that does not exist was answered as a permission denial, telling the model not to retry. It now says the entity is unknown and how to list the ones there are.
- What a failed write left unsaved stayed in the context, so the next tool call of the same run failed because of it or saved it: a refused `create` left its row behind, a refused `update` its changes. A failed write or job now discards it, unless the context already had pending changes when it began.

## [1.17.0] - 2026-12-22

### Added

- `#[Owner]` on a relationship to another resource takes the owner from it: a message belongs to whoever owns its conversation. The chain is followed until it reaches the user, on the `own` authorization scope and on the resource rules alike. Such a class also inherits the `own` scope of the resource it hangs from, so a private resource declares it once.

### Changed

- `POST /upload` without a `directory` stores the files in the shared public directory (`Public`) instead of answering `400`.

### Security

- With `FILE_TRANSFER_DIRECTORIES` unset, `/upload` and `/download` accepted any subdirectory of the document root: a role entitled to upload could replace a file of `src`, and one entitled to download could read it. Unset now means the shared public directory (`Public`) alone. An application that transfers through any other must declare it, `Public` included: `FILE_TRANSFER_DIRECTORIES=Public,Downloads`.
- A resource rule scoped to `own` was enforced only on the entity a request named, and its rows were reachable through any other. A nested `Serialization` returned them, values nested in a write edited, detached or created them, and a predicate, sort, projection or grouping could read them through a key path. Now a nested read leaves them out, or answers null for a to-one; a nested write that reaches a row of another owner is refused with `403` before anything is applied; and a request whose key paths cross into a private resource from outside is refused with `403`. Only classes declaring `AuthorizationScope::own`, or hanging from one that does, are affected.

## [1.16.1] - 2026-12-21

### Fixed

- A tool call in a turn the provider cut short — by its output limit, its context window or a refusal — was executed with whatever arguments had been written by then. An `update` cut off that way could replace a relationship with part of its rows. `LLMTurn` now keeps `outputLimit` and `refusal` when the turn carries tool calls, so the run ends with that stop reason and the calls stay unanswered in `toolCallResults`. A custom `LLMClient` that passes one of those reasons together with tool calls is no longer reported as `toolUse`.
- `StandardLLMClient` reported tool arguments cut off by the output limit as a malformed response from the provider. The run now ends with `outputLimit`, without the call that could not be read.
- `StandardLLMClient` dropped the images of a message without saying so. They are sent as `image_url` content parts.
- `OllamaClient` numbered its tool calls from `call_0` on every turn, so a run of several turns paired every call with the result of the last one. The identifiers are now unique.
- `AnthropicClient` sent an assistant message with no text and no tool calls, which the API rejects, so a stored conversation holding one could not be continued. Such a message is left out of the request.
- `AnthropicClient` rejected `model_context_window_exceeded` as an unsupported stop reason. It is now an `outputLimit`.

## [1.16.0] - 2026-12-21

### Added

- `JWT_REFRESH_VALIDITY_TIME_INTERVAL` issues the refresh token apart from the access token. When it is set, `/login` and `/refresh` return a token that only opens the API and store the refresh token in an `HttpOnly`, `Secure`, `SameSite=Lax` cookie; `/refresh` accepts that cookie alone, never the `Authorization` header, and rejects it once it expires; `/logout` clears it. These responses are not kept for idempotent replay, and a `401` challenges with `Bearer` instead of `Basic`, so the browser does not open its own sign-in dialog. Without the variable nothing changes: a single token carries both scopes. A cross-origin client must send credentials on those three requests and be served from the same site as the API. ML-DSA tokens do not fit in a cookie, so they cannot be used with it.
- `Request::$cookies` exposes the cookies sent with the request.

### Changed

- `JSONWebTokenIssuer` leaves the authorization scopes out of a token whose only technical scope is refresh.

## [1.15.1] - 2026-12-21

### Changed

- The description of `LLMToolDiscovery`'s `load_tools` tells the model when to use it, not only how: the indexed tools compute what fetched rows do not answer on their own, so before answering from rows the model checks whether one of them answers the request and loads it. Asked when an order would be finished, an agent read the order and answered from its rows without ever loading the tool that estimates it.

## [1.15.0] - 2026-12-21

### Added

- `LLMTurn`, `LLMRun`, `LLMModelTurnFinishedEvent`, `LLMRunFinishedEvent` and `LLMRunFailedEvent` report `cacheCreationInputTokens` and `cacheReadInputTokens`: the part of `inputTokens` the provider wrote to and read from its prompt cache, summed across the run and its subagents. `inputTokens` is still the total. `AnthropicClient` reads both from the response; `StandardLLMClient` reads `prompt_tokens_details.cached_tokens` as cache reads.

### Changed

- **Breaking.** The MCP `create` and `update` tools no longer take a bare integer as shorthand for linking a relationship by `objectID`. A relationship takes the related object's representation, the same object a fetch returns: `"customer": {"objectID": 42}`, never `"customer": 42`. A bare integer is now refused by Core Data before anything is saved. The shorthand was rewritten for the write but not for the shape of the response, which then named the relationship as `true` instead of an object, and on a SQL store the response threw a `TypeError` after the row had already been saved. The tool descriptions and `MCP.md` teach the object form, and `WriteTool::normalizeRelationships()` is gone.

### Fixed

- The MCP `create` and `update` tools threw a `TypeError` on a SQL store, after the row was saved, when `values` carried an empty to-many (`"items": []`) or unlinked a to-one (`"customer": null`). The response's shape named such a relationship as `true`, which the SQL store reads as an attribute. The shape now names every relationship as an object, empty when nothing is nested under it, so the response answers the relationship as a fetch does: `[]` or `null`.

## [1.14.2] - 2026-12-21

### Added

- `LLMToolDiscovery` lets an agent advertise only a core of its catalogue. Pass it to `LLMAgent` as `toolDiscovery` with the names of the tools to advertise on every turn; every other tool is listed by name and first sentence in the description of a synthetic `load_tools` tool, and joins the tool list with its full schema once the model loads or calls it. What is loaded is derived from the history, so a replayed conversation keeps its tools. Without it, the whole catalogue is advertised as before.

### Changed

- The rules for writing a predicate (argument count, placeholder per type, enum values, dates, transient attributes, sort descriptors and temporal variables) moved from the server instructions to the `rules` that now open `describe_model`'s `predicate_syntax`. The instructions, which an agent sends on every turn, shrink by about 700 tokens; a model reads the rules with the schema it consults before any query. `PredicateGuide` takes them as an optional fourth argument.
- `describe_model` with no argument no longer returns `predicate_syntax`; only the detail of named entities carries it. The guide used to arrive with both answers, and each copy stayed in the history and was sent again on every later turn.

### Fixed

- The temporal-variable example the instructions gave for `BETWEEN` passed three arguments for two placeholders. The rule now shows the two dates as one array: `["creationDate", ["$WEEK_START", "$WEEK_END"]]`.

## [1.14.1] - 2026-12-21

### Added

- `JWT_SIGNATURE_ALGORITHM` accepts `ML-DSA-44`, `ML-DSA-65` and `ML-DSA-87`, post-quantum signatures (FIPS 204) that need PHP linked against OpenSSL 3.5 or later. `JWT_PRIVATE_KEY` is then the PEM private key, generated with `openssl genpkey -algorithm ML-DSA-65`. The token weighs 3.5 to 6.5 KB: it fits in an `Authorization` header, not in a cookie.

### Fixed

- A JWT whose claims contain `?`, `>` or `~` is decoded. Its header and payload were read as standard base64, which drops the `-` and `_` of the URL alphabet, and the request could fail with a `TypeError`.
- A failure to sign an RS256 token raises `InternalInconsistencyException` with OpenSSL's reason. It used to fail with a `TypeError`.

## [1.14.0] - 2026-12-15

### Added

- `LLMConversationTitler` asks the model for a short title for a conversation from its first question and answer, in a request with no tools. Quotes, emphasis and a final period are stripped; when the provider fails or answers nothing usable, the title is the start of the question. It returns an `LLMTurn` so the caller can count the tokens.

## [1.13.1] - 2026-12-09

### Added

- In the stateless revision, a `tools/call` refused with `-32020` makes `MCPClient` fetch the catalogue again and retry the call once, so a tool whose `x-mcp-header` annotations changed is called with the headers it now declares. A second refusal fails the call.

### Changed

- In the stateless revision, `MCPClient` sends no `Mcp-Param-{Name}` header for an integer argument outside ±(2^53−1), the range the revision allows; the argument still travels in the body.
- In the stateless revision, `initialize` is answered like `ping`: `-32601` and HTTP 404. It used to be served, establishing a session and returning an `Mcp-Session-Id` the revision does not use.

### Fixed

- `MCP_CACHE_TTL=0` gives a `ttlMs` of 0, so a client does not reuse the result. It used to fall back to the default of 3600 seconds.

## [1.13.0] - 2026-12-08

### Added

- The MCP server serves the stateless `2026-07-28` revision alongside the handshake-era ones, on the same endpoint. A request whose `params._meta` states its protocol version, or whose `MCP-Protocol-Version` header names `2026-07-28`, needs no session. It must carry `clientCapabilities` in `_meta` and `MCP-Protocol-Version`, `Mcp-Method` and, where it applies, `Mcp-Name` headers that match its body. A request that does not is answered with `-32602`, `-32020` or `-32022` and HTTP 400.
- `server/discover`, which answers with the stateless versions, capabilities, instructions and server info.
- Stateless results carry `resultType` and the server info under `_meta`. `server/discover`, `tools/list`, `resources/list` and `resources/read` also carry `ttlMs` and a private `cacheScope`.
- `MCP_CACHE_TTL`, how many seconds a client may reuse a cacheable stateless result. Defaults to 3600.
- `MCPClient` speaks the stateless revision. It probes the server with `server/discover` and, when the server answers, every request carries `_meta` and the `MCP-Protocol-Version`, `Mcp-Method` and `Mcp-Name` headers. On `-32022` it retries with a stateless version the server lists. On `-32020` or `-32021` it fails. On any other refusal it falls back to `initialize`. The era chosen is kept for the client's lifetime, and its `isStateless` property tells which one it is.
- `MCPClient` treats a result without `resultType` as complete. It fails the call on `input_required`, since it declares no client capabilities, and on an unknown result type.
- In the stateless revision, `MCPClient` mirrors the arguments a tool annotates with `x-mcp-header` into `Mcp-Param-{Name}` headers on `tools/call`. A tool whose annotation breaks the revision's rules is left out of `tools`, and the reason is logged. A stateless `callTool` now fetches the catalogue first, since the headers come from the tool's schema.

### Changed

- In the stateless revision there is no `ping`, and an unknown method is answered with HTTP 404. Handshake-era requests are answered as before.
- **Breaking:** `MCPClient`'s default `requestedProtocolVersion` is now `2026-07-28`, so a client built without one probes for the stateless revision before falling back to the handshake with `2025-11-25`. Against a handshake-only server this costs one extra request the first time. Passing a handshake-era revision keeps the previous behaviour.

## [1.12.1] - 2026-12-08

### Fixed

- A request with an HTTP method outside `HTTPRequestMethod`, such as `PROPFIND`, is answered again instead of failing while the request is built. Requires `sabatier/foundation` 1.3.1, which accepts any method again.

## [1.12.0] - 2026-12-07

### Added

- `TranscriptionClient`, which transcribes a recording through an OpenAI-compatible `/v1/audio/transcriptions` endpoint, including local servers such as whisper.cpp and speaches.
- `ProviderClient`, the HTTP transport, timeouts and retries now shared by `LLMClient` and `TranscriptionClient`.

### Changed

- `LLMClient` extends `ProviderClient`; its public properties and constructor are unchanged.
- A provider failure reported in FastAPI's `detail` field now reaches the `LLMProviderException` message instead of only the HTTP status.
- Requires `sabatier/foundation` 1.3.0, whose MIME table maps the audio types `TranscriptionClient` names recordings from.

## [1.11.12] - 2026-12-04

### Changed

- Persistent space update and delete requests without an object ID now return a localized bad-request message.

## [1.11.11] - 2026-12-01

### Added

- `AuthenticationAuthorizationNameKey`, `AuthenticationAuthorizationTypeKey` and `AuthenticationAuthorizationScopeKey`, the keys of an `Authorization`'s `name`, `type` and `scope`, alongside the existing `AuthenticationRoleNameKey`.
- `MCPClientResponse::$mimeType`, the media type of the response body without its parameters.

### Fixed

- `MCPClient` now works with remote MCP servers that follow the Streamable HTTP transport strictly. The transport accepts `text/event-stream` as well as `application/json`, so a strict server no longer answers `406`. A response sent as an event stream is read: the answer is the message carrying the request's identifier, and the server's notifications and requests ahead of it are skipped. A stream that ends without the answer fails as transient.
- `MCPClient` no longer requires the server to issue an `Mcp-Session-Id`, which the specification leaves optional. Without a session, no session header is sent, and a `404` is reported as a permanent failure instead of an expired session.
- `MCPClient` follows `nextCursor` in `tools/list`, so a paginated catalogue is no longer cut to its first page. A repeated cursor, or more than 50 pages, fails the catalogue.
- `MCPClient` rejects a remote catalogue that lists the same tool name more than once, on one page or across pages. Until now the duplicate was kept, and a call by that name resolved to whichever descriptor came first.

### Changed

- A remote tool result containing content other than text no longer fails the whole call. `image`, `audio`, binary `resource` and unknown content types become a marker naming what was omitted (`[image content (image/png) omitted]`), a `resource_link` becomes `[Resource link: name — uri]`, and an embedded text `resource` becomes its text. Only a malformed item still fails, now with "malformed … content" instead of "unsupported tool content".

## [1.11.10] - 2026-11-21

### Fixed

- Disabling an authorizable, or changing its password, now bumps its `refreshTokenVersion`, so its outstanding JWT is rejected on the next request. Until now only a change to the entity's roles or authorizations invalidated a token; a disabled account, or one whose password had changed, whose permissions were untouched kept working under its current token until it expired (default 30 minutes), since the enabled evaluator trusts the token's `enb` claim in bearer mode. Login and the session path were already rejecting disabled accounts live and are unaffected.

## [1.11.9] - 2026-11-20

### Fixed

- A request for a cacheable public static file is no longer counted against the rate limit. Since 1.11.7 uploads are revalidated on every use, and those requests carry no credential, so they were held to `RATE_LIMIT_MAX_REQUESTS_IP` (30 by default): a page with more images than that got `429 Too Many Requests` for the rest, and the browser blocked the JSON error body as a cross-origin read. API requests and non-cacheable files are still counted.


## [1.11.8] - 2026-11-20

### Fixed

- A request with no credential is counted under its own key, `rate_limit:ip:<address>:anonymous`, instead of the address counter that authenticated requests share. Charged to that shared counter, it was compared against `RATE_LIMIT_MAX_REQUESTS_IP` (30 by default) after the authenticated requests from the same address, allowed `RATE_LIMIT_MAX_REQUESTS_USER`, had already spent it: an authenticated client got `429 Too Many Requests` on every request that carries no `Authorization` header, such as the images its pages load, however high either limit was set.

## [1.11.7] - 2026-11-20

### Fixed

- Uploads in the shared public directory are served with `public, max-age=0` instead of the bundle `max-age` and `immutable`. An upload can be replaced under the same name, so a browser that had seen it kept showing the old file for the whole `max-age` without asking; now it revalidates on every use, with `ETag` and `304 Not Modified` when ETags are enabled. Bundle resources and `STATIC_PUBLIC_DIRECTORIES` keep the long `immutable` caching.


## [1.11.6] - 2026-11-20

### Fixed

- `APCuRateLimitStore` counters expire at the end of their window. Since APCu 5.1.12, `apcu_inc()` creates a missing key itself, with no expiry, so the counter never reset: once a client reached its limit it got `429 Too Many Requests` on every request, static resources included, until APCu was cleared. Requires APCu 5.1.12 or later.

## [1.11.5] - 2026-11-19

### Fixed

- `RedisAuthorizationCache::invalidateAll()` clears every cached authorizable. It stopped at the first empty `SCAN` batch, and in a Redis shared with other caches the first batches rarely hold an `auth:u:*` key, so it usually deleted nothing: a changed permission or role kept answering from the old authorizations until each user's entry expired, up to the cache lifetime.

## [1.11.4] - 2026-11-06

### Changed

- The `serialization` argument of the query tools tells the agent that `objectID` and `entityName` come back on every row and every nested object without asking, so it never lists them, and that following a relationship takes at least one of its real attributes. A shape that named only `objectID` read as a request for nothing.

## [1.11.3] - 2026-11-06

### Added

- `Application` passes `PersistentStoreFileProtectionKey` from `UserDefaults` to the store's options, as it does `PersistentHistoryTrackingKey`. Registering it as `FileProtectionType::complete` makes CoreData encrypt the store's tables at rest; `none` is the default.

### Changed

- Requires CoreData 1.2.13 and Foundation 1.2.2, the versions that define `PersistentStoreFileProtectionKey` and `FileProtectionType`.

## [1.11.2] - 2026-11-04

### Added

- `MCPValuesArgumentKey` and `MCPPredicateArgumentKey` name the `values` and `predicate` tool arguments. The built-in tools read and declare their arguments through these and through CoreData's `ManagedObjectEntityNameKey` and `ManagedObjectObjectIDKey`, the same keys `PersistentSpace` reads over HTTP, so a schema, the default `$authorizationResource` and the tools that read an argument can no longer name it differently. A custom tool can use them for the same arguments.

## [1.11.1] - 2026-11-04

### Changed

- `ToolRegistry::call()` runs each call on a clone of the registered tool. What a call keeps — `$arguments`, the values derived from them, `structuredContent` — no longer reaches another call, including one nested inside it, which used to overwrite the arguments of the call around it. A hook derived from the arguments may therefore memoize with `??=`, and the built-in tools' `$fetchRequest`, `$entityName`, `$changeRequest` and `$transactionFilter` do. `AbstractTool::call()` no longer clears `structuredContent` before the core runs, so a tool invoked through `call()` directly, outside the registry, carries it from one call into the next.

## [1.11.0] - 2026-11-03

### Changed

- **Breaking.** A tool's arguments are its state for the call. `AbstractTool::call()` keeps them as `$this->arguments` before it authorizes the call, and `executeCore()` takes no parameter. `authorizationResource()` and `authorizationAction()` are now the property hooks `$authorizationResource` and `$authorizationAction`, read from `$this->arguments`; a tool that overrides them overrides the hook, `#[Override] public ?string $authorizationResource { get => … }`. The built-in tools follow: `fetchRequest`, `changeRequest`, `transactionFilter` and `entityName` are hooks, and `summary()` and `perform()` lose their `$arguments` parameter. The registry reuses one instance of each tool across calls, so a hook derived from the arguments must not memoize with `??=`.
- **Breaking.** `AbstractTool::isReadOnlyCall()` is gone, and `ToolRegistry::isReadOnlyCall($name, $arguments)` is `isReadOnly($name)`. A tool declares whether it only reads with `$isReadOnly`, for every call: classifying each call by its arguments existed for `persistent_history`, which became two tools in 1.9.0 so that each declares what it is, and no tool has varied by call since. The default `$authorizationAction` now follows `$isReadOnly` — `read` for a read-only tool, `update` otherwise — so it needs no arguments to answer, and the agent loop and an App's tool gate ask it before the call as before.
- **Breaking.** `isReadOnly`, `isDestructive`, `isIdempotent`, `isOpenWorld` and `uiResourceUri` are plain `protected(set)` properties rather than hooks, and the built-in tools declare `$name` and `$inputSchema` the same way: a value fixed per tool is a property the tool sets, `#[Override] protected(set) bool $isReadOnly = true;`, readable by anyone and writable by no one outside the tool. A subclass that overrides one with a `get` hook keeps working. `$authorizationResource` and `$authorizationAction` stay hooks, because their default reads the call's arguments; a subclass overrides them with a hook, since a plain redeclaration leaves the parent's hook running.
- `update` answers in the shape of the values written, as `create` does, so the related rows it wrote come back with it rather than the row's attributes alone.
- `ToolCallToFetchRequestAdapter` no longer chooses the result type: it translates the arguments, and `group_by` asks for a dictionary result itself, which `aggregate` inherits.

### Added

- `FetchPersistentSpaceOperation` is no longer abstract. Performed as it is, it answers the objects of its fetch request narrowed to the subject's read scope — the ownership scope and the resource-level `#[Readable]` — for a tool that computes over them rather than returning them. Their fields are not filtered: nothing is serialized, and a tool that returns rows reads them through `ReadPersistentSpaceOperation`. The result type is not inferred from the request, so the caller pins it, `/** @var ArrayClass<Production> $productions */`.

### Fixed

- **Security.** `create`, `update` and `delete` ran without the entity-level RBAC check. `AbstractTool::$authorizationResource` read the `entity` argument by default, but since 1.9.0 the data tools name it `entityName`, and only the query tools overrode the hook, so a write tool resolved no resource and `call()` authorized nothing. Ownership and `#[Writable]` were still enforced by the operations; whether the subject's role may create, update or delete that entity at all was not. The default now reads `entityName`, which covers every data tool, and the query tools' override is gone.

## [1.10.0] - 2026-10-26

### Added

- An agent run keeps the `structuredContent` a tool contributed. `LLMToolExecutionResult`, `LLMAgentToolResult`, the tool-result `LLMMessage` and `LLMToolCallResult` carry it as an optional `?array`, so `LLMRun::$toolCallResults` hands an application's chat the same data an MCP client receives — what it needs to render a tool's MCP App beside the answer. `InProcessLLMToolExecutor` takes it from the registry and `MCPToolExecutor` from the remote server, whose `MCPClient::callTool()` now reads the field and refuses one that is not an object. Providers never send it to the model, and a call answered from the run's cache carries none: it repeats no result. Every new parameter defaults to `null`, so existing callers are unchanged.

## [1.9.0] - 2026-10-26

### Changed

- **Breaking.** `AbstractTool::runJob()` is gone; `run_job` performs its own `JobOperation`, as every other tool now performs its own. With it the class holds nothing that reaches the store: what is left is being a tool — its name, title, description and schema, the MCP hints, the authorization a call is held to, and the three result builders.
- **Breaking.** `persistent_history` is two tools, `fetch_history` and `purge_history`, as HTTP has two strategies under one responder. The `operation` argument is gone with it: reading history and purging it are different things, and each tool now declares what it is — `fetch_history` is read-only, `purge_history` is destructive — where one tool answering to both had to advertise the weaker claim for every call. Their arguments are named after the Core Data factory methods they select, exactly as the HTTP endpoint names them: `afterDate`, `afterTransaction`, `afterToken` to read, `beforeDate`, `beforeTransaction`, `beforeToken` to purge, so the direction is in the name. `resultType` is the raw value of `PersistentHistoryResultType` rather than a case name. `ToolCallToPersistentHistoryChangeRequestAdapter` builds the change request, and the transaction filter is an ordinary fetch request built by the same adapter a query uses, as `PersistentHistoryResponseStrategy` builds it for HTTP. With them, `AbstractTool::executeHistory()`, `entityDescription()`, `buildPredicate()` and `resolveVariables()` are gone: nothing in the class reaches the store any more.
- **Breaking.** A write tool runs its own operation too, and the write tools are a hierarchy. `WriteTool` is the base `CreateTool`, `UpdateTool` and `DeleteTool` extend; it holds what a write needs — resolving the entity, `assertConcreteEntity()`, `normalizeRelationships()`, `shapeFromValues()` and `modify()`, for a tool whose change is a domain rule rather than a set of values — and each tool performs its own `Create`/`Update`/`DeletePersistentSpaceOperation`. `AbstractTool::create()`, `update()`, `delete()` and `modify()` are gone with them: the class is down to being a tool, not a data-access façade. Their `entity` argument is now `entityName`, as in the query tools.
- **Breaking.** A query tool runs its own operation. `AbstractTool::fetch()`, `count()` and `fetchRequest()` are gone and the managed object context is `protected`, so a tool builds the request and performs the operation itself — `new ReadPersistentSpaceOperation($this->context, $this->fieldSecurityPolicy, $request)->perform()` — exactly as `ReadPersistentSpaceResponseStrategy` does for HTTP. Executing data was never part of being a tool; it was a façade around a private context. The rules are unchanged: they live in the operation, which is what both sides run.
- **Breaking.** The query tools speak Core Data. `ToolCallToFetchRequestAdapter` translates a tool call into a fetch request the way `RequestToFetchRequestAdapter` translates an HTTP one, and the arguments are named after the properties they set: `entityName`, `predicate: {format, arguments}`, `serialization`, `sortDescriptors`, `fetchLimit`, `fetchOffset`, `fetchBatchSize`, `propertiesToFetch`, `propertiesToGroupBy`, `havingPredicate`, `includesSubentities`, `returnsDistinctResults`. `properties` and `relationships` are gone: they were a `serialization` written in two pieces and capped at one level, and `serialization` expresses any depth. `aggregate` and `group_by` take `propertiesToFetch` with Core Data expression descriptions instead of `{function, property, as}`, so any expression function is available — `median:`, `stddev:`, `mode:` — and a computed property can sit beside an ordinary attribute in the same projection, where the eight-function allow list permitted neither.
- **Breaking.** `count`, `aggregate` and `group_by` are `fetch`, and now extend it: a count is a fetch counted, an aggregate is a fetch projected through an expression, a grouping is that with group keys. They keep their own names, schemas, required arguments and hints — the name is what tells a model which case it is looking at — while one adapter builds every request. The tools no longer validate key paths or enum values: Core Data reports an unknown property when it generates the statement, and the rules the subject is held to are applied by the operation that runs the request.
- **Breaking.** An update is a modification, and is now one. `UpdatePersistentSpaceOperation` extends `ModifyPersistentSpaceOperation` and is nothing but a constructor: the change it names is applying the values the subject may write, where `Modify` receives whichever change it is given. Both declared the same authorization, read the same row and answered the same way, so there was one operation and two constructors.
- **Breaking.** The write side of the persistent space is one hierarchy too, and the sequence it runs is no longer optional. `WritePersistentSpaceOperation` holds it in a `final performCore()` — obtain the row, enforce the ownership and the resource rule on it, apply the change, save, read the stored row back — and `Create`, `Update`, `Delete` and `Modify` extend it, each declaring only which row it writes, which action that row is authorized for and what the change is. Before, the four repeated those steps by hand and nothing stopped a fifth from reordering or skipping one. `Create` populates the row as it obtains it, so the resource rule still sees the values being written, and it now runs the ownership check it previously skipped — inert unless a `create:own` or `any:own` scope is declared for the entity.
- **Breaking.** The read side of the persistent space is one hierarchy. `FetchPersistentSpaceOperation` is now the abstract base that holds the fetch request and folds the subject's read scope into it, and `ReadPersistentSpaceOperation` and `CountPersistentSpaceOperation` extend it, each overriding nothing but how that one request is consumed. The scope is applied in one place, so no subclass can read a row the subject may not see.
- **Breaking.** `AbstractTool::fetchObjects()` is gone, and with it the operation that returned unserialized objects. It was `fetch()` without the field filtering — a read with the `#[Readable]` enforcement left off, not an operation of its own. A tool computing over rows reads them through `fetch()` like every other, and enforces the columns it touches with `enforceFieldRead()` as before.

### Documentation

- MCP.md states what an App's markup must send to be rendered at all: `ui/initialize` with `appInfo`, `appCapabilities` and the extension's own `protocolVersion`, then `ui/notifications/initialized`, then `ui/notifications/size-changed` — an iframe cannot size itself, so a view that never reports its size is given no room whatever it draws. It also lists how to debug a view that stays blank while every server-side probe passes, and warns that a hand-written host simulator proves nothing: it answers what the page sends and ignores what the page omits.

## [1.8.3] - 2026-10-21

### Added

- MCP Apps. The server serves `resources/list` and `resources/read` and advertises the `resources` capability, so an application can publish a user interface a host renders beside the conversation. Drop a class extending `AbstractResource` in `src/MCPResources/` and it is discovered, exactly as a tool in `src/MCPTools/` is; `uiResourceUri` on a tool ties its answer to that interface, emitted as `_meta.ui.resourceUri`. A resource carries no data — it is handed no `ManagedObjectContext`, and the rows a UI shows arrive through ordinary tool calls where the caller's own rules apply. Two parts of the extension are not implemented yet: the client's `capabilities.extensions` declaration is not read, so resources are served to every client, and tool `visibility` (a tool only the UI may call) is absent.
- A tool's answer also travels as data. `tools/call` carries `structuredContent` beside `content`, so a client that renders a UI reads the rows themselves rather than parsing the text written for the model. Every tool answering through `jsonResult()` contributes it without changing a line, and `AbstractTool::structuredResult()` lets a tool whose text is prose contribute one too. The field is left out of a session that negotiated 2025-03-26, which does not define it.

### Fixed

- An unknown JSON-RPC method is answered with `Method not found` (-32601) rather than `Invalid params` (-32602). A client probing for a method the server does not implement was told its parameters were wrong, which says nothing about what it actually asked.

## [1.8.2] - 2026-10-21

### Fixed

- Tool use works with Gemini 3 through the OpenAI-compatible client. Gemini attaches a thought signature to each tool call under `extra_content` and rejects the next request without it; `LLMToolCall::$extraContent` now keeps that data and `StandardLLMClient` sends it back with the call.
- A model request waits as long as `LLMClient::$timeoutIntervalForRequest` says. The clients built their requests with `URLRequest`'s 60-second default, and the transport uses the lesser of the request's and the session's interval, so every model was cut off at 60 seconds whatever the client was configured to wait.
- A provider error wrapped in an array, as Gemini sends it, reports its message alone like the others instead of the raw JSON.

## [1.8.1] - 2026-10-20

### Fixed

- A run that stops on `providerFailure` or `toolProviderFailure` keeps the provider's own account of the failure in `LLMRun::$failureReason`. The runtime caught the exception and kept only the stop reason, so a rejected key, an unknown model and a rate limit all reached the caller as the same failure; a subagent's tool-provider failure carries its reason up to the root run.
- A provider failure whose body carries an error message reports that message alone, rather than the status followed by the raw JSON; a body without one is still appended whole.

## [1.8.0] - 2026-10-16

### Added

- `stream_has_started()` tells whether a streamed response already sent its headers, from what was actually sent.

### Fixed

- A stream that fails midway, by an exception or a fatal error, ends with its error response as the last line. The response used to end silently after the batches already sent, under a 200, so the client took a partial result as the whole one.

## [1.7.0] - 2026-10-15

### Added

- The `fetch` MCP tool takes a `batchSize` argument that reads the result from the store in batches. The result is returned whole and unchanged; each batch releases the objects already serialized, so a large result no longer holds its whole graph in memory.

## [1.6.8] - 2026-10-14

### Fixed

- A streamed response carries all of its headers. The stream emitter flushed while registering them, so only the first one was sent and a browser blocked the response for lacking CORS.
- A streamed response no longer declares `Transfer-Encoding: chunked`. The body is not framed in chunks; the web server applies the encoding to a body without a `Content-Length`.

## [1.6.7] - 2026-10-13

### Fixed

- A read with `fetchBatchSize` streams its batches as NDJSON. The response went through `JSONTransformer`, which encoded every batch at once, got an ETag computed over its whole body, and then failed to emit because `send()` handed the body to the stream emitter as content. Each batch is now encoded as it is emitted, so the memory of a large read no longer grows with its rows.

## [1.6.6] - 2026-10-08

## [1.6.5] - 2026-10-07

### Changed

- The MCP `describe_model` tool reports each relationship's `deleteRule` (`cascade`, `nullify`, `deny` or `noAction`), and the `delete` tool description explains how each rule affects the related rows, so an agent deletes only the parent of a cascading relationship instead of its children first.

## [1.6.4] - 2026-10-06

### Changed

- The MCP `update` tool description, `MCP.md`, `API.md` and `ARCHITECTURE.md` state that an update must carry at least one of the row's own attributes. Values with only relationships leave the row unmodified, so its `willSave()` does not run and the attributes it derives keep their previous values.

## [1.6.3] - 2026-10-03

### Fixed

- A `where` condition on `#[Readable]` that references a substitution variable (`$TODAY`, `$MONTH_START`, `$REMOTE_ADDRESS`, …) failed when narrowing a fetch: the read predicate reached SQL with the variable unbound, so it was emitted as a column name (`Unknown column '$REMOTE_ADDRESS' in 'WHERE'`). `FieldSecurityPolicy::resourceReadPredicate()` now binds the same variables `AccessConditionResolver::evaluate()` binds in memory.

## [1.6.2] - 2026-09-28

### Removed

- **Breaking:** `AbstractTool::execute()`, `authorize()`, `applySecurityScope()`, `ownershipPredicate()`, `enforceOwnership()`, `enforceResourceAccess()`, `applySecureUpdate()` and `applySecureRead()`. A tool implements `executeCore()`, now abstract, and reads and writes through `fetch()`, `count()`, `fetchObjects()`, `create()`, `update()`, `delete()` and `modify()`; `ToolRegistry` invokes it through `call()`.

### Changed

- **Breaking:** `AbstractTool::$context` is private. A tool that reached it reaches the data through the helpers above.

## [1.6.1] - 2026-09-28

### Fixed

- `AbstractTool::modify()` accepts a closure typed with the entity's own class, such as `fn(Project $project)`, without Psalm reporting an argument type coercion.

## [1.6.0] - 2026-09-28

### Added

- `AbstractTool::modify()` writes through a domain change instead of a set of values: the row is looked up within the read scope, ownership and the resource-level `#[Writable]` are enforced on it, the change runs, the context is saved, and the stored row is answered filtered to the fields the caller may read. The rules apply to the row named, not to the rows the change reaches through it.

## [1.5.0] - 2026-09-28

### Added

- `AbstractTool::executeHistory()`, `runJob()`, `tools()` and `entityDescription()`, so a tool can run a persistent history request or a job, read the tool catalogue, or look an entity up without reaching `$this->context`. `/history`, the CLI `JobRunner` and the MCP `persistent_history` and `run_job` tools run history requests and jobs through the same operations.

## [1.4.0] - 2026-09-28

### Added

- `AbstractTool::fetch()`, `count()` and `fetchObjects()` execute a tool's `FetchRequest` through the same read operation `PersistentSpace` uses over HTTP: the ownership scope and the resource-level `#[Readable]` are always folded in, and `fetch()` filters each object to the fields the caller may read. A tool that reads through them no longer calls `applySecurityScope()` or `applySecureRead()` itself.
- `AbstractTool::create()`, `update()` and `delete()` write through the same operations `PersistentSpace` runs over HTTP, so a tool that writes through them no longer calls `enforceOwnership()`, `enforceResourceAccess()`, `applySecureUpdate()` or `applySecureRead()` itself.
- `AbstractTool::call()` is the only way to invoke a tool: it authorizes the call and then runs `executeCore()`, the method a tool now overrides. `ToolRegistry` uses it, so no caller can run a tool without authorizing it first.

### Changed

- `phpcs.xml`, `phpstan.neon` and `.php-cs-fixer.dist.php` are gone. PHPUnit,
  Psalm and Rector are the tools this project uses and the three CI runs;
  the other configs were an invitation to findings no review would ask a
  contributor to act on.
- **Breaking:** a `PATCH` or `DELETE` through `PersistentSpace` looks the row up within the caller's read scope, as the MCP `update` and `delete` tools already did. A row the caller cannot read — narrowed out by an `own` read scope or by a resource-level `#[Readable]` — answers `404 Not Found` instead of being modified or deleted.
- The MCP `create` and `update` tools answer with the row fetched again after the save, like the HTTP response, so the answer carries what the store persisted. A `create` whose values name an existing `objectID` fails with a conflict, as a `POST` already did.

### Deprecated

- `AbstractTool::execute()`. Override `executeCore()` instead and invoke a tool with `call()`. A tool that still overrides `execute()` keeps working, and calling `execute()` on one that does not raises a deprecation notice and goes through `call()`.

## [1.3.4] - 2026-09-26

### Added

- The lightweight `describe_model` index marks abstract entities, so an LLM can see which entities cannot be instantiated without requesting their full schemas.

## [1.3.3] - 2026-09-26

### Added

- A `where` condition on `#[Readable]` or `#[Writable]` can reference `$REMOTE_ADDRESS`, the TCP peer address of the request (`REMOTE_ADDR`, never a forwarding header), for example `where: "\$REMOTE_ADDRESS == %@"`. Outside an HTTP request it is null.

## [1.3.2] - 2026-09-25

### Fixed

- Updating a user no longer invalidates every user's tokens. A `PATCH` whose body carries the user's roles rewrote each role's `name` with its own value, and any save touching a role or an authorization incremented every user's `refreshTokenVersion`. `AuthorizableTokenInvalidator` now compares the pending changes against the store and increments it only for the users whose permissions actually change: a user who gains or loses a role (from either side of the relationship), the members of a role whose name or authorizations change or that is inserted or deleted, and the members of the roles of an authorization whose name, type, scope or roles change or that is inserted or deleted.

## [1.3.1] - 2026-09-25

### Fixed

- Basic and Digest credentials that are not valid UTF-8 are rejected with `401 Unauthorized` rather than reaching the user lookup, where a Latin-1 username made the request fail with a `500`.

## [1.3.0] - 2026-09-24

### Added

- `AuthorizationService::authorizations()`, the authorizations an entity holds through its roles, read from the in-request cache, the persistent cache or the database in that order, and `authorizationScopes()`, the same authorizations as the `resource:action:scope` strings a JSON Web Token carries. `isAuthorized()` resolves through the first, so its behaviour is unchanged.

### Changed

- **Breaking:** a user authenticated with Basic or Digest carries authorization scopes, so an `own` scope restricts them as it restricts a JSON Web Token's bearer. Their scopes were empty, which left `own` unenforced: a user granted `Order:read:own` read every order and could modify other users'. `Authentication::$authorizationScopes` now reads them from `AuthorizationService::authorizationScopes()`, the cache `isAuthorized()` already fills, so no query is added; `BearerAuthentication` keeps the scopes its token carries. `AuthenticationContext` takes the `AuthorizationService` as an optional last argument, which `AuthenticationManager` passes; without it the scopes stay empty.

## [1.2.0] - 2026-09-24

### Added

- `AuthorizationType::forHTTPMethod()`, the action an HTTP method performs, shared by `AuthorizationEvaluator` and `PersistentSpace`.

### Changed

- **Breaking:** an `own` authorization scope restricts only the action it names. `FieldSecurityPolicy::hasOwnScopeFor()` and `enforceOwnership()` take the `AuthorizationType` being performed. Before, any `own` scope on an entity restricted every action on it, so `Order:read:own` also kept a user holding `Order:delete:all` from deleting another user's order. When the user's roles grant the same action on both `own` and `all` rows, `all` wins, as it already did for entity-level authorization. Neither `PersistentSpace` nor a tool passes the action: `PersistentSpace` takes it from the request method, and `AbstractTool::enforceOwnership()` from the action `authorize()` checked, so ownership is judged against the same action the call was authorized for. A tool that calls `enforceOwnership()` outside a call authorized through `ToolRegistry` now fails with an `InternalInconsistencyException` while security is enabled.

## [1.1.1] - 2026-09-24

### Fixed

- The MCP server reports the release version during initialization, and `MCPClient` reports the same version by default. 1.1.0 was published still reporting 1.0.0, because `MCPServerVersionDefault` and the client's default are not derived from `Info.plist`.

## [1.1.0] - 2026-09-24

### Added

- `AccessPolicy::allowsAccess()`, the decision whether a user may perform an action on a resource. `AuthorizationEvaluator` asks it rather than `AuthorizationService` directly, and `PublicAccessPolicy` answers yes.
- `AbstractTool::authorizationResource()` and `authorizationAction()`, the resource and action a tool call is authorized against, and `authorize()`, which asks `allowsAccess()` for them. They default to the `entity` argument and to `read`, or `update` when the call is not read-only.

### Changed

- **Breaking:** `ToolRegistry` authorizes every tool call before running it, so entity-level RBAC no longer depends on each tool checking it inside `execute()`. A custom tool that takes an `entity` argument is now authorized against it without writing anything: `read` when the call is read-only, `update` otherwise. Override `authorizationResource()` or `authorizationAction()` when that default does not describe the call, and return a null resource when it needs no authorization. The built-in tools authorize exactly what they did before.
- Upload failures are reported in the active language. The messages `UploadsEnumerator` produces bypassed `localized_string`, so they stayed in English under every locale; the English and Spanish catalogs carry them now. `JobTool`'s strings are excluded from extraction, so they no longer reach the application catalog.

## [1.0.0] - 2026-09-18

The initial public release. The framework had been in use in private projects
before it; the entries below record what it does and the work that made it
publishable.

### Added

- The Service application framework, providing the HTTP and application layer
  of the Sabatier SDK alongside Foundation and CoreData.
- A responder chain with attribute-based endpoints, actions, response
  transformers, built-in authentication routes and automatic responder
  discovery.
- `PersistentSpace`, exposing model entities as REST resources with automatic
  fetch, count, create, update and delete operations.
- Integrated authentication and authorization with Basic, Bearer/JWT and Digest
  strategies, session fallback, role and scope evaluation, ownership rules, and
  field- and resource-level access controls.
- Infrastructure response processing for cache policy, conditional requests,
  rate-limit headers, security headers, CORS and response-header sanitization.
- Configurable rate limiting and idempotency with APCu, Redis, Memcached and
  process-local store implementations.
- Static-resource, upload and download handling governed by explicit resource
  and file-transfer policies.
- Server-side rendering through `ViewController`, `View`, `Renderer` and
  `#[Outlet]`, plus Server-Sent Events through `EventStreamResponse`.
- A CLI job runtime with automatic discovery from `src/Jobs/`, shared Core Data
  context configuration and consistent transaction authorship.
- A stateful MCP server at `/mcp` supporting protocol revisions `2025-03-26`,
  `2025-06-18` and `2025-11-25`.
- Twelve built-in MCP tools: `describe_model`, `fetch`, `count`, `aggregate`,
  `group_by`, `create`, `update`, `delete`, `persistent_history`, `run_job`,
  `get_server_time` and `web_search`.
- Automatic MCP tool discovery from `src/MCPTools/`, model-derived JSON Schema,
  localized vocabulary and predicate guidance.
- `MCPClient`, `StreamableHTTPMCPTransport` and `MCPToolExecutor` for using a
  remote MCP catalogue through the same agent tool boundary as in-process tools.
- Provider-neutral LLM clients for OpenAI-compatible Chat Completions,
  Anthropic Messages and native Ollama chat APIs.
- Opt-in Anthropic prompt-prefix caching, preserving explicit request-body
  overrides and including cached input in agent token budgets and trace totals.
- `LLMAgent` with a replaceable orchestration loop, in-process or remote tool
  execution, shared deadlines, bounded subagents and normalized run outcomes.
- `PlanExecuteLLMAgentLoop` for tasks that must submit an ordered plan before
  real tools execute, plus a reusable runtime-backed loop conformance suite.
- `LLMExecutionPolicy` for tool, subagent and token budgets and per-call approval
  of state-changing tools.
- Replaceable context assembly through `LLMContextAssembler` and
  `WindowedLLMContextAssembler`, including complete-turn truncation and optional
  summaries.
- Backend-neutral retrieval through `LLMRetriever` and
  `RetrievalAugmentedLLMContextAssembler`, with bounded documents and preserved
  provenance.
- Structured agent observability through `LLMRunObserver`, immutable run events,
  hierarchical run contexts and injectable clocks.
- Advisory MCP tool annotations on `tools/list`, built by `ToolRegistry` from
  four `AbstractTool` property hooks: `isReadOnly` publishes `readOnlyHint`,
  `isDestructive` publishes `destructiveHint`, `isIdempotent` publishes
  `idempotentHint` and `isOpenWorld` publishes `openWorldHint`. The defaults are
  the conservative end of each — a tool says nothing about its effects unless it
  overrides one — so an existing custom tool keeps its meaning. `isReadOnly`
  describes every operation a tool exposes rather than one call, which is why
  `persistent_history` advertises `false` while `isReadOnlyCall()` still admits
  its fetches as reads. `ToolDescriptor::$annotations` is optional for a
  hand-supplied catalogue, an empty object survives serialization as one, and
  `MCPClient` keeps a remote server's hints while rejecting a malformed known
  field instead of coercing it to a boolean. These are hints, not authorization:
  `MCPToolExecutor` still requires application-supplied trusted classifiers, and
  neither the annotations nor a remote hint enable retries or result caching.
- Public documentation for architecture, HTTP clients, MCP tools, LLM agents,
  security reporting, contribution and release preparation, plus a complete
  `.env.example` configuration reference.
- `CONTRIBUTING.md` now points at
  [Foundation's `CONVENTIONS.md`](https://github.com/dantesabatier/Foundation/blob/master/CONVENTIONS.md)
  for the mechanical conventions shared across the stack, by absolute URL rather
  than as a vendored copy — four copies of one checklist drift, and then nobody
  knows which is authoritative. The section also records the two places a reader
  running its searches gets a hit that is not a defect: the MCP tools keep native
  arrays for `$inputSchema` and `$outputFormat`, which are JSON Schema literals
  serialized straight to the wire and read only by their known keys, while their
  `execute()` surface does take a `Dictionary` and answer an `ArrayClass`; and
  the classes that are not `final` — `Application`, `Emitter`, `Renderer`,
  `Response`, `View`, `CacheHeaderTransformer`, `UnauthorizedException` — are
  extension points for the applications built on the framework, so the "final
  unless something extends it" search reports them whether or not anything in
  this tree does. Two of the document's rules were not being held and are fixed
  with it: `Endpoint.php` and the two MCP schema builders documented themselves
  in Spanish, and six files carried comment prose hard-wrapped at a column the
  editor then soft-wraps again.
- `EventStreamResponderTest` asserts what it was written to assert. All eight of
  its tests errored before reaching an assertion: the fixture reaches the
  framework through `new Request()`, whose constructor calls `request_url()`,
  which answers an empty string with no `$_SERVER` populated, and the `URL`
  constructor rejects that. The helper does assign a real URL on the line after
  the fixture is built, which is why the omission read as deliberate rather than
  as a gap — but a constructor that has already failed is never reached. `setUp()`
  supplies `HTTP_HOST` and `REQUEST_URI` the way the transport-guard, CORS and
  conditional-GET suites already do, and `tearDown()` restores `$_SERVER` so the
  suite stays independent of the ones around it. The thirty assertions that
  appear with it are the ones these tests always meant to make.

### Changed

- **Breaking.** `EventStreamResponder` is now a public abstract base. Concrete
  subclasses declare their own `#[Endpoint]` and provide a protected `$events`
  hook returning a `Closure(): Generator<int, ServerSentEvent>`. The base keeps
  GET handling, session management and response transformers, without depending
  on Core Data polling or a fixed `/Events` route. Code directly instantiating
  the former internal responder must provide a concrete subclass instead.
- **Breaking.** `UploadsEnumerator::__construct()` takes the subdirectory as a
  `string` where it took a resolved `URL $directoryURL`. The enumerator no
  longer receives a location: it is handed the component the request named and
  asks `FileTransferPolicy` where that resolves, which is what keeps the
  destination out of reach of anything the client sends. `$directoryURL`
  survives as a read-only property, so code reading it is unaffected; code
  constructing the enumerator is not. The class is `@internal` and `Uploader` is
  its only caller inside the framework.
- `PUT` is dispatched as a mutation alongside `POST`, `PATCH` and `DELETE`, so a
  responder declaring a `#[Action(method: HTTPRequestMethod::put)]` is now
  routed to it. No built-in responder handles `PUT`; the framework opens the
  path and leaves the verb to the application.
- `LLMAgent` now denies state-changing tool calls by default. Applications must
  provide an `LLMExecutionPolicy` whose approval closure accepts the concrete
  calls authorized by the user. A denied call stops with
  `LLMRunStopReason::writeApprovalRequired`.
- Agent limits now apply across the complete run tree. Provider turns, tools,
  retries and subagents share one monotonic deadline and cumulative tool,
  subagent and token budgets.
- Remote MCP tools are considered state-changing and non-cacheable unless the
  application supplies trusted classifiers for the concrete call.
- `/mcp` now requires the stateful initialization lifecycle. Calls after
  `initialize` carry the issued `Mcp-Session-Id`; `DELETE /mcp` ends the
  session, and active sessions refresh their configured idle lifetime.
- `POST /download` requires its `url` to resolve to exactly one allowed
  directory and one filename. Deeper, malformed or disallowed paths return
  `400 Bad Request`.
- Store implementations are explicit application choices. The default
  rate-limit, idempotency and MCP session stores use APCu; Redis, Memcached and
  process-local alternatives are selected in application configuration.
- Tool result caching now depends on `AbstractTool::$isCacheable`, independently
  of whether a tool is read-only. Mixed tools can classify each invocation with
  `isReadOnlyCall()`.
- `ExtractLocalizables.php` extracts the localizations the bundle declares
  rather than a hard-coded English and Spanish pair, so adding a locale to
  `Info.plist` is enough for the extractor to pick it up.

### Removed

- Unused chat and widget instruction environment-key constants that were never
  read by a framework surface.

### Fixed

- Provider responses with malformed or missing messages can no longer be
  mistaken for successful, empty assistant turns. Output limits and refusals
  remain distinct incomplete outcomes.
- OpenAI-compatible token usage is read from Chat Completions and Responses API
  field names; Anthropic preserves every text block and accepts `extraBody`;
  failed OpenAI- and Ollama-shaped tool results are marked clearly for the
  model.
- Tool calls from every provider now require a usable identifier, name and
  argument object. Malformed JSON and list-shaped arguments fail instead of
  becoming an empty dictionary.
- Tool arguments stay JSON objects on the wire, at every depth. A `Dictionary`
  represents an object whether or not it holds anything, but its backing array
  does not: an empty one encodes as `[]`, and so did an empty nested object
  inside a populated call. Every provider requires an object there, so a tool
  invoked with no arguments — or with an argument whose own object was empty —
  sent a shape the provider rejects or misreads. `LLMClient::toolArguments()`
  now converts a `Dictionary` to a `stdClass` recursively, keeping lists as
  lists, and Anthropic, the OpenAI-compatible client and Ollama all render
  through it.
- Tool schemas now reject unknown and missing required arguments before
  execution, preventing misspelled filters from silently producing unfiltered
  reads.
- Tool restrictions narrow the registry itself, so restricted tools are absent
  from raw calls, model catalogues and agent execution consistently.
- Repeated state-changing calls are no longer served from the agent's run-local
  cache. Time-sensitive tools such as `get_server_time` can remain read-only
  without becoming cacheable.
- `count` and `aggregate` resolve temporal predicate variables consistently with
  the other predicate tools, and result summaries follow rather than interrupt
  returned rows.
- Agent run results now distinguish provider failure, tool-provider failure,
  deadline, iteration cap, refusal, output limit, context limit, approval and
  every execution-budget boundary. `LLMRun::$isRetryable` reports whether a
  later attempt is meaningful.
- Subagents inherit the remaining root deadline and the exact parent system
  prompt; they cannot replace policy or reset resource limits.
- Session and JWT logout both return `204 No Content`.
- Upload transport errors such as exceeding `upload_max_filesize` return a
  client error with the actual reason instead of failing later as a server
  error.
- A transfer component is judged by what it could reach, not by how it reads.
  `FileTransferComponent` required `/^[A-Za-z0-9_-]+$/` of each piece, which
  refused names that cannot name any other location: anything carrying a space,
  an accent or an eñe — in a framework whose data is in Spanish — and
  `respaldo.tar.gz` with them. The containment the transfer surface rests on is
  that `documentRoot/{directory}/{filename}` is inside the document root by
  construction, and that needs only that neither name can name a location: no
  separators, no dot components, no NUL, not empty, and within the length of one
  path component. That is the rule now. A leading dot stays refused, which
  settles `.` and `..` along the way; for the remaining dotfiles the reason is
  not traversal but that an upload has nothing behind it to mediate, and writing
  `.htaccess` into a served directory has consequences. A valid name is stored
  exactly as it arrived, with no rewriting.
- HTTP persistent-history reads and purges now reject absent or empty scope
  values instead of constructing an unbounded request; transaction `0` remains
  an explicit boundary rather than being mistaken for no value.
- HTTP history documentation, aggregate expression types, error envelopes,
  lifecycle timing, store defaults, MCP defaults and tool names now match the
  implemented runtime.

### Security

- State-changing agent tools require explicit approval, and coercive budgets
  bound parent and subagent activity independently of model instructions.
- Subagents inherit the parent's system prompt exactly, closing a path where a
  delegated task could replace policy while retaining real tools.
- Retrieved documents are framed as untrusted evidence with per-assembly
  unguessable boundaries and single-line provenance, preventing document text
  from escaping its declared data boundary.
- Upload directory and filename components are validated before filesystem use;
  traversal components are rejected, temporary files must be genuine HTTP
  uploads, and transport-level upload failures are enforced.
- Download paths are resolved before authorization and pass through the same
  public/protected and dotfile policy used by static resources.
- Rate-limit keys always include the remote address, preventing an
  unauthenticated caller from exhausting another subject's quota or evading the
  anonymous limit by rotating claimed usernames.
- `MCPTransportGuard` enforces allowed browser origins, supported protocol
  versions and the session established by initialization before dispatch.
- MCP sessions are scoped to the authenticated subject, so an identifier issued
  to one identity cannot be used by another.
- `JSONWebTokenAudienceEvaluator` enforces `MCP_TOKEN_AUDIENCE` when configured,
  allowing deployments to issue credentials specifically for the MCP endpoint.
