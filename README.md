# Extension:Mcp

A MediaWiki extension that serves a [Model Context Protocol](https://modelcontextprotocol.io/)
(MCP) Streamable HTTP endpoint in-process — no Node.js, no container, no
always-on process. Built so `rest.php/mcp/v0` can be added directly as a
Claude custom connector, including from the mobile apps.

**Status:** Phases 0–3 complete and live-verified; Phase 4.5 is
live-verified as of 0.8.0, and six of Phase 4's own tools remain
deliberately unverified as of that tag (see below). Read-only tools
(`get-page`, `search-page`,
`search-page-by-prefix`, `get-page-history`, `get-revision`,
`get-category-members`) are deployed and working against a real MediaWiki
1.43 site, confirmed end-to-end from the Claude mobile app. Hardening (rate
limiting, response caps and pagination, structured logging, Origin
allowlist, `Cache-Control: no-store`) has shipped and is unit/integration
tested. Phase 3's write tools (`create-page`/`update-page`) and two
authentication routes have shipped: Route B (a shared bearer token mapped
to one configured service account) is unit/integration tested and
live-verified **on installs without `Extension:OAuth`**; Route C (full
OAuth 2.1, per-user attribution, using an already-installed
`Extension:OAuth`) is live-verified as of 0.6.0 — a full authorization-code
+ PKCE flow, conflict detection, and both write tools confirmed end-to-end
against a real wiki via Claude's connector, attributing edits to the
authorizing user rather than a shared service account — needed because
Route B and `Extension:OAuth` cannot coexist on the same wiki — see
[`PLAN.md`](PLAN.md#5-authentication-strategy) for why. Phase 4 brings the
tool count from 8 to 16, adding `get-site-info`, `get-pages`,
`get-recent-changes`, `get-links-here`, `compare-pages`, `parse-wikitext`,
`whoami`, and the write tool `move-page` — unit/integration tested, phpcs
clean, and partially confirmed live (`get-site-info`, `parse-wikitext`'s
anonymous-caller path, `whoami`'s anonymous-request response); six of
these tools — `get-pages`, `get-recent-changes`, `get-links-here`,
`compare-pages`, `parse-wikitext`'s template-rendering, and `move-page`
— were deliberately left unverified when `v0.8.0` was tagged (an
explicit operator decision, not an oversight — see `TODO.md`'s Phase 4
section) and still are. Phase
4.5 is live-verified as of 0.8.0: the tool count moves from 16 to 24, the
read-only file tools `get-file` and `get-file-data`, plus the write
tools `delete-page` and `undelete-page`, are fully implemented,
unit/integration tested, and confirmed against a real wiki;
`upload-file`, `upload-file-from-url`, `update-file`, and
`update-file-from-url` are registered for API-discovery parity but are
not yet implemented — calling any of them returns an error result. See
`CHANGELOG.md`'s `[0.8.0]` entry and `TODO.md`'s "0.7.0 → 0.8.0" /
"0.7.5 → 0.8.0" manual verification checklists for what was confirmed
and what's still open. Phase 5 is live-verified as of 0.10.0, adding
three new JSON-RPC method
pairs alongside the existing 24 tools (the tool count itself is
unchanged): `resources/list`/`resources/read` expose wiki pages as
browsable MCP resources — `resources/list` filtered by
`$wgMcpResourceFilters`, extensible per-page via a
`{{#mcpresource:TagName}}` parser function any wiki editor can add to opt
a page in without touching config; `resources/read` is unaffected by the
filter and serves any page the requesting user can read;
`skills/list`/`skills/get` serve three bundled best-practice guides
(searching before fetching, editing large pages efficiently, write-tool
safety) per the draft `io.modelcontextprotocol/skills` extension SEP; and
`prompts/list`/`prompts/get` serve two hardcoded prompts
(`summarize-page`, `research-topic`) as a stub, with no wiki-authoring
mechanism yet. Confirmed live against a real wiki 2026-08-31 — tagging a
page with `{{#mcpresource:}}` correctly surfaces it in `resources/list`
and `resources/read`, `skills/list` serves all three bundled skills, and
`prompts/list`/`prompts/get` return correct, correctly-templated results
(see `TODO.md`'s Phase 5 manual verification checklist for the full
results, including an anonymous write-tool regression check that found
no issues). See [`PLAN.md`](PLAN.md) for the full
design and phased delivery plan, and [`TODO.md`](TODO.md) for the
detailed, checked-off exit criteria per phase.

## Requirements

- MediaWiki 1.43.1 LTS
- PHP 8.4
- No runtime Composer dependencies (see [`AGENTS.md`](AGENTS.md#hard-constraints--violating-these-breaks-production))

## Installation

There is no Wikimedia extension registry listing yet, so install manually.

1. **Get the code.** Either:
   - Download the `Mcp-<version>.zip` asset from the
     [Releases page](https://github.com/EvoGamer/MediaWiki-MCP-plugin/releases)
     and unzip it, or
   - Clone the repository directly:
     ```bash
     git clone https://github.com/EvoGamer/MediaWiki-MCP-plugin.git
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
| `$wgMcpRateLimit` | `60` | Maximum MCP requests allowed per `$wgMcpRateLimitWindow` seconds, per client IP. Set to `0` to disable rate limiting. |
| `$wgMcpRateLimitWindow` | `60` | Time window, in seconds, over which `$wgMcpRateLimit` is enforced. |
| `$wgMcpBearerToken` | `""` (disabled) | Shared-secret bearer token for Route B authentication. When set, requests carrying `Authorization: Bearer <token>` matching this value are attributed to `$wgMcpServiceUsername` and may call write tools (`create-page`, `update-page`, `move-page`, `delete-page`, `undelete-page`). Requests without this header stay anonymous and read-only, unaffected. Never commit a real value — set it in `LocalSettings.php`. When `Extension:OAuth` is loaded, this setting is inert: Route C (OAuth) is used automatically instead, since the two schemes cannot share the `Authorization: Bearer` header — see the Route B/Route C explanation in `PLAN.md` §5. |
| `$wgMcpServiceUsername` | `""` | Wiki username that authenticated bearer requests act as. Must name an existing registered account. Required for `$wgMcpBearerToken` to have any effect. |
| `$wgMcpVerboseErrors` | `false` | When `true`, every rejection (origin, rate limit, body size, authentication failure, malformed request) includes a stable numbered reason and detail in its error message — see `PLAN.md` §5 and the Route C design spec for the full taxonomy. **Off by default and meant to stay off in production** — these are error responses on a public endpoint, and verbose detail can reveal infrastructure information (rate-limit thresholds, exact configuration problems) to any caller, including anonymous or malicious ones. Enable only for controlled debugging. |
| `$wgMcpGetPageDefaultMaxBytes` | `20000` | Default byte cap on `get-page`'s returned wikitext when a call omits `maxBytes`. This is a tool safety limit, not a MediaWiki restriction (`$wgMaxArticleSize` defaults to 2048 KiB) — raise it if your wiki's callers routinely need more than 20KB back without passing `maxBytes` explicitly. |
| `$wgMcpGetPageMaxBytesCeiling` | `100000` | Hard ceiling on `get-page`'s `maxBytes` override — a single call cannot request more than this regardless of `$wgMcpGetPageDefaultMaxBytes`. |
| `$wgMcpEditSummarySignature` | `"via MCP"` | Tag appended to every write tool's edit summary/reason (`create-page`, `update-page`, `move-page`, `delete-page`, `undelete-page`) — e.g. a caller-supplied `"Fixed typo"` becomes `"Fixed typo (via MCP)"`, and a tool's own default becomes `"Created via MCP"`. Set to `""` to disable the signature entirely: a caller-supplied summary is used as-is, and each tool's default becomes just the bare verb (e.g. `"Created"`). |
| `$wgMcpResourceFilters` | `["MCP Resource"]` | Controls which pages `resources/list` exposes for browsing/discovery (`resources/read` is unaffected — a direct URI read still serves any page the requesting user can read, filter or not). Each entry is one of: `"**"` (every readable page, any namespace), `"*"` (every page in a content namespace), `"NamespaceName:*"` (every page in that specific namespace), or any other string (a tag name — pages carrying `{{#mcpresource:TagName}}` with a matching name). A page qualifies if it matches any entry. |

No `LocalSettings.php` fragments, tokens, or OAuth client secrets belong in
this repository. Route C (full OAuth 2.1, per-user attribution) is
live-verified as of 0.6.0, using this wiki's already-installed
`Extension:OAuth` — see `PLAN.md` §5 and `TODO.md`'s Phase 3 section for its
status and why Route B alone isn't sufficient here.

## Releases

Tags follow an odd/even cadence, and **both are tagged and released** —
tagging is what triggers the zip build this project's own deployment relies
on, not a reward reserved for verified code. Even minor versions (`0.4.x`,
`0.6.x`, ...) mark a phase's live-tested, verified state; odd minor versions
(`0.3.x`, `0.5.x`, ...) mark a phase's code-complete-but-not-yet-live-verified
state and are tagged/released as **beta** — usable, but not yet confirmed
against a real deployment; treat an odd-minor release accordingly if you're
consuming this extension rather than developing it. Within an odd
(not-yet-verified) minor, a patch bump (e.g. `0.5.0` → `0.5.5`) can mark a
substantive addition to that same not-yet-verified phase, not just a
hotfix — `0.5.5` is Route C's OAuth support, added after `0.5.0`'s Route B
turned out incompatible with this particular wiki. On an even
(already-verified) minor, patch releases are reserved for hotfixes only.
That said, this is a minor-level convention: an individual patch under an
odd minor can itself end up live-verified before that minor's own
live-verified companion ships (see `0.7.6`/`0.7.7` in `CHANGELOG.md`) —
each release's own `(beta)`/`(live-verified)` label in `CHANGELOG.md` is
authoritative. Pushing a tag triggers
[`.github/workflows/release.yml`](.github/workflows/release.yml), which zips
the extension and publishes it as a GitHub Release.

## License

BSD-3-Clause — see [`LICENSE`](LICENSE).
