# Extension:Mcp

A MediaWiki extension that serves a [Model Context Protocol](https://modelcontextprotocol.io/)
(MCP) Streamable HTTP endpoint in-process — no Node.js, no container, no
always-on process. Built so `rest.php/mcp/v0` can be added directly as a
Claude custom connector, including from the mobile apps.

## What it does

- **24 tools.** Reads: `get-page`, `search-page`, `search-page-by-prefix`,
  `get-page-history`, `get-revision`, `get-category-members`,
  `get-site-info`, `get-pages`, `get-recent-changes`, `get-links-here`,
  `compare-pages`, `parse-wikitext`, `whoami`, `get-file`, `get-file-data`.
  Writes: `create-page`, `update-page`, `move-page`, `delete-page`,
  `undelete-page`. Four file tools (`upload-file`, `upload-file-from-url`,
  `update-file`, `update-file-from-url`) are registered for
  API-discovery parity but not yet implemented — calling any of them
  returns an error.
- **`resources/list` / `resources/read`** expose wiki pages as browsable
  MCP resources. `resources/list` is filtered by `$wgMcpResourceFilters`;
  editors can opt a page in with `{{#mcpresource:TagName}}` without
  touching config. `resources/read` serves any page the requesting user
  can read, filter or not.
- **`skills/list` / `skills/get`** serve three bundled best-practice
  guides (searching before fetching, editing large pages efficiently,
  write-tool safety).
- **`prompts/list` / `prompts/get`** serve two starter prompts
  (`summarize-page`, `research-topic`).
- **Two authentication routes** for write access — a shared bearer token
  (Route B) or full OAuth 2.1 per-user attribution via an already-installed
  `Extension:OAuth` (Route C, auto-detected). Anonymous callers stay
  read-only. See [Configuration](#configuration) and
  [`PLAN.md`](PLAN.md#5-authentication-strategy) for why the two routes
  can't coexist on the same wiki.
- **Hardening built in:** rate limiting, response size caps and
  pagination, structured logging, an `Origin` allowlist, and
  `Cache-Control: no-store` on responses.

See [`CHANGELOG.md`](CHANGELOG.md) for release history and
[`PLAN.md`](PLAN.md) for the architecture and design decisions.

## Requirements

- MediaWiki 1.43.1 LTS
- PHP 8.4
- No runtime Composer dependencies (see [`AGENTS.md`](AGENTS.md#hard-constraints--violating-these-breaks-production))

## Installation

There is no Wikimedia extension registry listing yet, so install manually.

1. **Get the code.** Either:
   - Download the `Mcp-<version>.zip` asset from the
     [Releases page](https://github.com/EvoGame/MediaWiki-MCP-plugin/releases)
     and unzip it, or
   - Clone the repository directly:
     ```bash
     git clone https://github.com/EvoGame/MediaWiki-MCP-plugin.git
     ```
2. **Place it in `extensions/Mcp/`.** Either way, the result should be a
   directory named `Mcp` (not `MediaWiki-MCP-plugin`) inside your
   MediaWiki installation's `extensions/` directory, containing
   `extension.json` at its root:
   ```
   extensions/Mcp/extension.json
   extensions/Mcp/includes/
   extensions/Mcp/i18n/
   ```
3. **Enable it** by adding this line to `LocalSettings.php`:
   ```php
   wfLoadExtension( 'Mcp' );
   ```
4. **Run the update script** so MediaWiki picks up the new route and
   config (required any time `extension.json` changes, including the
   first install):
   ```bash
   php maintenance/update.php
   ```
5. **Verify it's live** — `initialize` and `tools/list` should round-trip
   against `rest.php/mcp/v0`:
   ```bash
   npx @modelcontextprotocol/inspector --cli https://<your-wiki>/rest.php/mcp/v0 \
     --transport http --method tools/list
   ```
6. **Set up authentication for write access** (optional — skip this if
   you only need read-only tools). A fresh install is read-only until
   you configure one of:
   - **Route C (recommended if your wiki already has `Extension:OAuth`
     installed)** — auto-detected, no extra config needed here; see
     [Configuration](#configuration) below for the OAuth-specific notes.
   - **Route B** — set `$wgMcpBearerToken` and `$wgMcpServiceUsername`
     in `LocalSettings.php` (see the [Configuration](#configuration)
     table for both).
7. **Add it as a Claude custom connector** using that same URL
   (`https://<your-wiki>/rest.php/mcp/v0`).

No `LocalSettings.php` fragments, tokens, or secrets ship with the
extension or belong in this repository — see [Configuration](#configuration)
below for what's actually available to set.

## Layout

```
extension.json              Manifest. Routes declared here.
includes/Rest/              MediaWiki REST handlers
includes/Protocol/          JSON-RPC 2.0 + MCP envelope, error codes, version logic
includes/Tools/             One class per tool
includes/Auth/              Bearer/OAuth verification
includes/Resources/         Read primitives and WikiPageResourceProvider, resources/*
includes/Skills/            Bundled skills/* content loader
includes/Prompts/           Static prompts/* stub
skills/                     Bundled SKILL.md content served via skills/* and resources/read
i18n/                       en.json / qqq.json
tests/phpunit/unit/         Pure logic tests
tests/phpunit/integration/  Tests touching MediaWikiServices
```

## Development

```bash
composer install
composer test    # phpcs + lint
composer fix      # auto-fix phpcs violations
```

See [`AGENTS.md`](AGENTS.md) for coding-agent guidance, hard constraints, and
MediaWiki 1.43 API notes; [`DEV-SETUP.md`](DEV-SETUP.md) for getting a local
MediaWiki core checkout and this extension's tooling running; and
[`PLAN.md`](PLAN.md) for the architecture, protocol decisions, and phased
delivery plan.

## Configuration

All config is optional — every setting below has a safe default and none
require secrets. Set any of these in `LocalSettings.php` after
`wfLoadExtension( 'Mcp' )`:

| Setting | Default | Purpose |
| --- | --- | --- |
| `$wgMcpAllowedOrigins` | `[]` | Origins allowed to send a *present* `Origin` header to the MCP endpoint. Requests with no `Origin` header (the normal server-to-server case) are always allowed; a present `Origin` not in this list is rejected with `403`. |
| `$wgRateLimits['mcp']` | `[ 'ip-all' => [ 60, 60 ] ]` | Core rate limit for MCP requests, per client IP, checked before authentication. Raise it with `$wgRateLimits['mcp']['ip-all'] = [ 600, 60 ];`. Trusted addresses can go in `$wgRateLimitsExcludedIPs`. Replaces the former `$wgMcpRateLimit` and `$wgMcpRateLimitWindow`. |
| `$wgMcpBearerToken` | `""` (disabled) | Shared-secret bearer token for Route B authentication. When set, requests carrying `Authorization: Bearer <token>` matching this value are attributed to `$wgMcpServiceUsername` and may call write tools (`create-page`, `update-page`, `move-page`, `delete-page`, `undelete-page`). Requests without this header stay anonymous and read-only, unaffected. Never commit a real value — set it in `LocalSettings.php`. When `Extension:OAuth` is loaded, this setting is inert: Route C (OAuth) is used automatically instead, since the two schemes cannot share the `Authorization: Bearer` header — see the Route B/Route C explanation in `PLAN.md` §5. |
| `$wgMcpServiceUsername` | `""` | Wiki username that authenticated bearer requests act as. Must name an existing registered account. Required for `$wgMcpBearerToken` to have any effect. |
| `$wgMcpVerboseErrors` | `false` | When `true`, every rejection (origin, rate limit, body size, authentication failure, malformed request) includes a stable numbered reason and detail in its error message — see `PLAN.md` §5 and the Route C design spec for the full taxonomy. **Off by default and meant to stay off in production** — these are error responses on a public endpoint, and verbose detail can reveal infrastructure information (rate-limit thresholds, exact configuration problems) to any caller, including anonymous or malicious ones. Enable only for controlled debugging. |
| `$wgMcpGetPageDefaultMaxBytes` | `20000` | Default byte cap on `get-page`'s returned wikitext when a call omits `maxBytes`. This is a tool safety limit, not a MediaWiki restriction (`$wgMaxArticleSize` defaults to 2048 KiB) — raise it if your wiki's callers routinely need more than 20KB back without passing `maxBytes` explicitly. |
| `$wgMcpGetPageMaxBytesCeiling` | `100000` | Hard ceiling on `get-page`'s `maxBytes` override — a single call cannot request more than this regardless of `$wgMcpGetPageDefaultMaxBytes`. |
| `$wgMcpEditSummarySignature` | `"via MCP"` | Tag appended to every write tool's edit summary/reason (`create-page`, `update-page`, `move-page`, `delete-page`, `undelete-page`) — e.g. a caller-supplied `"Fixed typo"` becomes `"Fixed typo (via MCP)"`, and a tool's own default becomes `"Created via MCP"`. Set to `""` to disable the signature entirely: a caller-supplied summary is used as-is, and each tool's default becomes just the bare verb (e.g. `"Created"`). |
| `$wgMcpResourceFilters` | `["MCP Resource"]` | Controls which pages `resources/list` exposes for browsing/discovery (`resources/read` is unaffected — a direct URI read still serves any page the requesting user can read, filter or not). Each entry is one of: `"**"` (every readable page, any namespace), `"*"` (every page in a content namespace), `"NamespaceName:*"` (every page in that specific namespace), or any other string (a tag name — pages carrying `{{#mcpresource:TagName}}` with a matching name). A page qualifies if it matches any entry. |

No `LocalSettings.php` fragments, tokens, or OAuth client secrets belong in
this repository. See [`PLAN.md`](PLAN.md#5-authentication-strategy) for why
Route B and Route C (via `Extension:OAuth`) can't coexist on the same wiki.

Set `$wgMcpWriteDiscoveryFiles = false;` to skip static discovery files during
updates when another component serves metadata at the site root.

## Extension hooks

Each hook has an interface in `MediaWiki\Extension\Mcp\Hooks`
(`McpResolveIsolatedToolsHook`, `McpAuthorizeRequestHook`, `McpRegisterToolsHook`).
Implement them from a `HookHandlers` entry in extension.json.

`McpResolveIsolatedTools( ?string $authorization, ?ToolRegistry &$tools )`
runs before built-in authentication. Leave the registry null for normal
dispatch. Returning false denies the request. Assigning a registry selects
an isolated tools-only endpoint and replaces built-in authentication and
McpAuthorizeRequest for that request. The extension must authenticate clients
and enforce its own access policy. Isolated tools receive the ambient session
Authority and must not rely on it. Keep them read-only. Never log the
Authorization value.

`McpAuthorizeRequest( Authority $authority, ?ToolRegistry &$tools, ToolRegistry $registry )`
runs after McpRegisterTools. `$registry` holds the tools the request would
otherwise get. Assign a registry to `$tools` to limit the request to those
tools and disable other capabilities; it may reuse tools from `$registry`.
Return false to deny the entire request, including resource and prompt methods:
an anonymous caller gets HTTP 401 with `WWW-Authenticate` (naming the OAuth
metadata when Extension:OAuth is loaded), so MCP clients can log in; a
logged-in caller gets 403. Without handlers, authorization is unchanged.

`McpRegisterTools` runs after the built-in tools are registered and before
dispatch, for every request that is not isolated. Both `tools/list` and
`tools/call` use the resulting registry. It also receives the caller's Authority.

Register a handler with the signature
`onMcpRegisterTools( ToolRegistry &$registry, Authority $authority ): void`.
Call `$registry->register( $tool )` to add a tool. Registering an existing name
replaces that tool. To filter tools, assign a new registry to `$registry`
containing the tools you want to keep. The hook is non-abortable.

## Releases

Tags follow an odd/even minor-version convention, and **both are tagged and
released** — tagging is what triggers the zip build, not a reward reserved
for verified code. Even minor versions (`0.4.x`, `0.6.x`, ...) are
live-verified against a real wiki; odd minor versions (`0.3.x`, `0.5.x`,
...) are code-complete **betas** — usable, but not yet confirmed against a
real deployment. Treat an odd-minor release accordingly if you're
consuming this extension rather than developing it; each release's own
`(beta)`/`(live-verified)` label in [`CHANGELOG.md`](CHANGELOG.md) is
authoritative. Pushing a tag triggers
[`.github/workflows/release.yml`](.github/workflows/release.yml), which zips
the extension and publishes it as a GitHub Release.

## License

BSD-3-Clause — see [`LICENSE`](LICENSE).
