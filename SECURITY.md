# Security Policy

## Supported versions

Security fixes land on `master` and ship in the next release of the current
minor line. Only that line is supported.

| Version                | Supported |
|------------------------|-----------|
| Latest `1.x` minor     | yes       |
| Earlier `1.x` minors   | no        |
| Before 1.0             | no        |

Earlier minor lines receive no backports: upgrading within `1.x` is the
supported path. Versions not listed in this table do not receive security
fixes.

## Reporting a vulnerability

**Do not open a public issue for a security problem.** Report it privately, by
either route:

- **GitHub** — [Report a vulnerability](https://github.com/dantesabatier/Service/security/advisories/new)
  through the repository's private advisory form.
- **Email** — `dantesabatier@me.com`, with `SECURITY` in the subject.

Include as much of the following as is available:

- The affected version or commit and, if known, the SDK layer involved.
- The deployment assumptions and steps required to reproduce the issue.
- The security impact and what an attacker can gain.
- A minimal proof of concept, relevant logs or traces, with secrets and
  personal data removed.

A proof of concept helps, but do not delay a report to build one. Do not send
credentials, private keys, production data or other secrets.

## Response process

You can expect an acknowledgement within 5 calendar days and an assessment
with a planned fix date within 14 calendar days. The maintainer will coordinate
the fix, release and public advisory with the reporter. Credit is included in
the advisory unless the reporter prefers to remain anonymous.

Please allow the fix to ship before disclosing the issue publicly. If a report
receives no acknowledgement within 30 days, the reporter may disclose it.

## Scope

Service sits between untrusted requests and an application's data, so the
following are in scope and treated as vulnerabilities rather than
misconfiguration:

- **Authentication and tokens** — forging or replaying a JWT, bypassing
  signature verification, confusing one signing algorithm for another, or
  defeating the Basic/Bearer/Digest strategies.
- **OAuth connections** — obtaining a code or a token at `/authorize` or
  `/token` without the user approving it, having either sent to an address the
  client did not declare, passing as another application on the consent page,
  exchanging a code twice, or a refresh token once 30 seconds have passed since
  it was replaced, keeping access after the password changes, the account is
  disabled or the connection is revoked, or seeing or ending the connections of
  another user at `/connections`. So is using a token issued for `/mcp` on any
  other endpoint. Three things are by design: a refresh token already replaced
  is accepted for those 30 seconds, `/logout` does not end a connection, and an
  access token already issued stays valid until it expires
  (`JWT_VALIDITY_TIME_INTERVAL`) after its connection is revoked. An application that runs on the user's own device
  cannot prove its identity, because any program there can present the same
  document; the consent page says so, and that alone is not a vulnerability.
- **Authorization** — reaching data outside the roles or scopes a subject
  holds, or past the evaluator chain, including via the `/refresh` action.
- **Field- and resource-level security** — reading a row that `#[Readable]`
  excludes, reading a field it excludes from a returned record, or writing one
  that `#[Writable]` denies, by any route: `PersistentSpace`, a custom
  responder, or an MCP tool call. A dictionary result (`resultType` `2`,
  `aggregate`, `group_by`) and a value a tool computes over objects are not
  records: field-level `#[Readable]` does not filter them, and a field read
  through one is not a vulnerability. Their rows are still narrowed by the
  ownership scope and the resource-level `#[Readable]`, and reading a row
  outside that scope through them is.
- **MCP resources** — reaching application data through `resources/read`. A
  resource is markup carrying no data, and the rows a UI shows arrive through
  ordinary tool calls under the caller's own rules; a resource that answers
  rows of its own bypasses `FieldSecurityPolicy` entirely and is a
  vulnerability, not a design choice.
- **Ownership** — mutating or deleting a row owned by another subject, whether
  `#[Owner]` is enforced by `OwnershipService` or by a rule declaring
  `AuthorizationScope::own`.
- **Request handling** — path traversal through the static-resource or upload
  paths, injection through a predicate, key path or `FetchRequest` accepted
  from a request, or bypassing rate limiting or idempotency.
- **Response pipeline** — leaking internal headers, another subject's cached
  response, or a security header the policy said to send.

Out of scope: vulnerabilities in an application built on the framework rather
than in the framework itself, findings that require an already-compromised
server or a modified deployment, denial of service through sheer request
volume, and reports produced solely by a scanner with no demonstrated impact.

## Cross-project reports

[Foundation](https://github.com/dantesabatier/Foundation) and
[CoreData](https://github.com/dantesabatier/CoreData) have their own
repositories. Report a vulnerability against the layer that owns it when that
is clear. If an issue crosses SDK layers, or its owner is uncertain, use either
private Service reporting route above; it will be triaged and routed without
requiring a second report.
