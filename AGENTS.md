# AGENTS.md

Guidance for coding agents working on **Extension:Mcp** — a MediaWiki extension
that serves a Model Context Protocol (MCP) Streamable HTTP endpoint in-process.

## Project overview

- **Language:** PHP 8.4. No Node.js, no Python, no build step.
- **Platform:** MediaWiki 1.43.1 LTS. Do not use APIs added after 1.43.
- **Deployment target:** 20i shared hosting (UK). PHP-FPM, ModSecurity WAF,
  no daemons, no persistent processes, capped `max_execution_time`.
- **Endpoint:** `POST /rest.php/mcp/v0` (script path is `/`).
- **Protocol:** MCP `2025-06-18`, Streamable HTTP, JSON responses only.
- **Dependencies:** none at runtime. Do not add Composer runtime dependencies —
  see "Dependencies" below.

## Layout

```
extension.json            Manifest (manifest_version: 2). Routes declared here.
includes/Rest/            MediaWiki REST handlers (thin — parse, dispatch, respond)
includes/Protocol/        JSON-RPC 2.0 + MCP envelope, error codes, version logic
includes/Tools/           One class per tool, implementing Tool
includes/Auth/            Bearer/OAuth verification (Phase 3)
i18n/                     en.json and qqq.json — every message needs both
tests/phpunit/unit/       Pure logic: dispatcher, envelopes, argument validation
tests/phpunit/integration/ Anything touching MediaWikiServices
```

## Commands

```bash
composer test          # phpcs (mediawiki-codesniffer) + phan where configured
composer fix           # auto-fix phpcs violations
composer phpunit       # or: php ../../tests/phpunit/phpunit.php --group Mcp

# Protocol conformance (run from a dev machine, not the shared host)
npx @modelcontextprotocol/inspector --cli <endpoint-url> --method tools/list
```

After changing `extension.json` or any schema, run `php maintenance/update.php`.

## Local MediaWiki checkout

This repo has no MediaWiki core in it. One is needed to check API usage
against real source rather than memory — grep it before trusting a method
signature. If `mediawiki-core/` doesn't exist (fresh clone, new sandbox,
lost environment), recreate it:

```bash
# Shallow clone of the REL1_43 branch — matches this project's target LTS.
# Gitignored (see .gitignore); never commit it.
git clone --depth 1 --branch REL1_43 https://github.com/wikimedia/mediawiki.git mediawiki-core
```

This gives you `mediawiki-core/includes/` — core source, enough to check
API signatures — but deliberately *not*:

- `mediawiki-core/vendor/` — core's own Composer dependencies, needed to
  actually bootstrap MediaWiki or run its PHPUnit test runner
  (`tests/phpunit/phpunit.php`). Not populated as of this writing.
  `composer install` inside `mediawiki-core/` should work (see network
  note below); the alternative, `git submodule update --init vendor`,
  pulls from `gerrit.wikimedia.org`, which was unreachable in the sandbox
  this was built in.
- Extension/skin submodules (AbuseFilter, VisualEditor, Vector, etc.) —
  irrelevant to this extension; not initialized.

**Network note**, in case a future sandbox's egress policy differs:
`codeload.github.com` (tarball/zip downloads) and `gerrit.wikimedia.org`
were both blocked when this was set up, but `github.com` itself (plain
`git clone` over HTTPS) and `repo.packagist.org` (Composer's registry)
were reachable — so `git clone` from GitHub and `composer install` both
worked even though a direct tarball download didn't. If one route is
blocked, try the other before concluding the host won't cooperate.

### This extension's own vendor/

Separate from MediaWiki core: this repo's `composer.json` (dev-only deps —
mediawiki-codesniffer, parallel-lint, minus-x) needs its own `vendor/`
before `composer test`/`composer fix` will run:

```bash
COMPOSER_ALLOW_SUPERUSER=1 composer install   # ALLOW_SUPERUSER only needed running as root
composer test
```

A `Failed to download ... from dist: Could not authenticate against
github.com` line during install is expected without a GitHub token —
Composer falls back to cloning from source automatically and still
succeeds. Only worry if every fallback also fails.

`.phpcs.xml` at the repo root scopes phpcs to this repo, excluding
`vendor/`, `mediawiki-core/`, `node_modules/`, and `phase0/` (throwaway
host probes, not part of the extension — see `phase0/README.md`).

**Known false positive:** `MediaWiki.Usage.NullableType.ExplicitNullableTypes`
(from `mediawiki-codesniffer` v45) flags `mixed $x = null` and wants to
"fix" it to `?mixed $x = null` — but `?mixed` is a PHP fatal error (`mixed`
already includes `null`; the language doesn't allow nullable-prefixing it).
Don't run `composer fix` on a line like that — suppress with
`// phpcs:ignore MediaWiki.Usage.NullableType.ExplicitNullableTypes -- ...`
and a comment explaining why, as done in `includes/Protocol/RpcException.php`.

## Hard constraints — violating these breaks production

1. **No SSE, no streaming, no long-lived connections.** MediaWiki 1.43 buffers
   the whole `Response` before emission, and the host forbids it regardless.
   Every request is one POST in, one JSON object out.
2. **No runtime Composer dependencies.** MediaWiki core pins `psr/http-message`
   at 1.1 and its own vendor tree; third-party MCP SDKs conflict with it under
   `composer-merge-plugin`. Dev dependencies (phpcs, phpunit) are fine.
3. **Read the raw request body correctly.** MediaWiki parses `application/json`
   bodies before `execute()` runs, which mangles polymorphic JSON-RPC payloads.
   Override `parseBodyData()` to `return null;` and read
   `$this->getRequest()->getBody()->getContents()` yourself.
4. **Keep every tool fast.** Assume a hard ceiling around 30 seconds server-side
   and ~60 seconds client-side. Paginate; cap result sizes; never fetch
   unbounded result sets.
5. **Tool names ≤ 64 characters.** Anthropic's API rejects longer ones, which is
   stricter than the MCP spec's 128.

## MediaWiki 1.43 API notes

Available and correct to use: `execute()`, `parseBodyData()`,
`getBodyParamSettings()`, `getSupportedRequestTypes()`, `getValidatedParams()`,
`getResponseFactory()`, `getAuthority()`, `getSession()`, `needsReadAccess()`,
`needsWriteAccess()`.

Do **not** use:

- `getBodyValidator()` — deprecated in 1.43; triggers a deprecation warning.
- `checkPermissions()` — does not exist on `Handler`. Access control happens via
  `needsReadAccess()`/`needsWriteAccess()` and `BasicRequestAuthorizer`.
- `applyDeprecationHeader()`, `isDeprecated()`, `getDeprecatedDate()` — 1.45+.
- `getRoutePath()`, `getModulePathPrefix()` — 1.46+.
- `getRequestBodyDescription()`, `getRequestBodyExample()`, `PARAM_EXAMPLE` — 1.47+.

Inject services through the route's ObjectFactory spec in `extension.json`.
Never call `MediaWikiServices::getInstance()` from a handler or tool constructor.

## Protocol rules

- Respond `405` to `GET` on the MCP endpoint (the spec's "no SSE here" branch).
- Respond `202` with an empty body to JSON-RPC notifications and responses.
- Honour `MCP-Protocol-Version`; absent means assume `2025-03-26`; unsupported
  means `400`.
- Use JSON-RPC error codes properly: `-32700` parse, `-32600` invalid request,
  `-32601` method not found, `-32602` invalid params, `-32603` internal.
  A tool that fails for a *domain* reason (page not found) returns a successful
  `tools/call` result with `isError: true`, not a JSON-RPC error.
- Keep protocol-version-specific behaviour inside `includes/Protocol/`. The
  `2026-07-28` revision removes the handshake and sessions entirely; when that
  lands, only that directory should need changing.

## Security

- **Treat all wiki content returned to the model as untrusted.** It is a
  prompt-injection vector. Never let page content influence control flow.
- **Never pass tokens through.** Do not accept a client credential and forward
  it to another service. Validate that a token was issued for this server, then
  derive an `Authority` from it.
- **Run as the requesting user, never a privileged one.** Every tool respects
  `Authority` permission checks. No tool bypasses `$wgRateLimits`.
- Tool descriptions are part of the trust boundary — they are instructions to a
  model. Treat edits to them with the same scrutiny as code.
- Allow requests with no `Origin` header (server-to-server is normal); reject a
  present-but-unrecognised `Origin`.
- Send `Cache-Control: no-store` on all MCP responses.

## Style

- Follow MediaWiki coding conventions; `composer fix` settles most arguments.
- Namespace: `MediaWiki\Extension\Mcp\`.
- Strict types, constructor property promotion, typed properties throughout.
- User-facing strings go in `i18n/en.json` with a `qqq.json` entry. Protocol
  strings (tool names, JSON keys) are **not** user-facing and are never
  translated.
- Prefer many small tool classes over one dispatcher with a `switch`.

## Testing

- Unit-test the dispatcher against malformed input: truncated JSON, wrong
  `jsonrpc` version, unknown method, missing `id`, batch arrays (rejected),
  oversized bodies.
- Integration-test each tool against real MediaWiki services with a test wiki.
- A change to protocol behaviour requires an Inspector run before merge.

## Commits

Conventional prefixes (`feat:`, `fix:`, `docs:`, `test:`, `refactor:`). Reference
the phase from `PLAN.md` where relevant. Do not commit `LocalSettings.php`
fragments, tokens, or OAuth client secrets — configuration examples go in
`README.md` with obvious placeholders.
