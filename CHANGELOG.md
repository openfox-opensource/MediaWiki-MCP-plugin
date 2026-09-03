# Changelog

All notable changes to this project are documented here, one entry per
git tag. Format loosely follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

Versioning follows this project's own odd/even convention (see
[`README.md`](README.md#releases)): even minor versions are
**live-verified** against a real wiki; odd minor versions are
**code-complete betas** — usable, but not yet confirmed against a real
deployment. Both are tagged and released. This is a minor-level
convention, though: an individual patch under an odd minor may itself be
live-verified (e.g. `0.7.6`/`0.7.7`) — each entry's own `(beta)`/
`(live-verified)` label is authoritative.

## [Unreleased]

Phase 6 (gallery release prep) — see
[`docs/superpowers/specs/2026-08-31-phase6-gallery-release-design.md`](docs/superpowers/specs/2026-08-31-phase6-gallery-release-design.md).

### Security
- Route A's ambient/cookie session can no longer authorize a write tool
  (`create-page`, `update-page`, `delete-page`, `move-page`,
  `undelete-page`) — Route B (a shared bearer token) or Route C (OAuth) is
  now required. This closes a design gap (Route A was never intended to
  authorize writes), not a previously-exploitable browser CSRF hole: the
  existing Origin allowlist (`$wgMcpAllowedOrigins` defaults to `[]`,
  rejecting any cross-site request that carries an `Origin` header) and
  the endpoint's JSON-only content-type requirement already blocked
  classic browser CSRF here. Treat this as a defense-in-depth
  correction.

### Changed
- CI now also runs the full PHPUnit unit and integration suites (a new
  `phpunit` job in `.github/workflows/test.yml`), not just lint/phpcs —
  revising Phase 6's own earlier decision to leave them out. A shallow
  `mediawiki-core` (REL1_43) checkout is cloned fresh per run; Composer's
  package-download cache is cached across runs (keyed on
  `mediawiki-core/composer.json`) since that project doesn't commit a
  `composer.lock`, so the slow/flaky part was always the network fetch,
  not the dependency resolve itself.

## [0.4.0] - 2026-08-24 (live-verified)

Phase 2: hardening.

### Added
- Per-IP rate limiting (`$wgMcpRateLimit`/`$wgMcpRateLimitWindow`, fixed
  window via `MainObjectStash`).
- Cursor-based pagination for `get-category-members` via a direct
  `categorylinks` query.
- Structured logging to a dedicated `Mcp` channel (method, tool name,
  error status, client IP, duration per request).

### Known issues
- `get-category-members`'s pagination cursor can leak the title and page
  ID of permission-filtered category members one row at a time, even
  though the response text itself correctly hides them — the response
  text is safe, the cursor isn't. Requires an unusual setup (read
  restrictions on category members) to exploit. Tracked, not yet fixed —
  see `TODO.md`'s Phase 2 section for the considered fixes and why none
  was picked unilaterally.

## [0.5.0] - 2026-08-25 (beta)

Phase 3: Route B authentication and the first write tools.

### Added
- `create-page` and `update-page` write tools.
- Route B: a shared bearer token (`$wgMcpBearerToken`) mapped to one
  configured service account (`$wgMcpServiceUsername`).

Code-complete; not yet live-tested at this tag (see `v0.5.5` and
`v0.6.0` below for what changed once it was).

## [0.5.5] - 2026-08-26 (beta)

### Added
- Route C: full OAuth 2.1 support via an already-installed
  `Extension:OAuth`, auto-detected — takes over from Route B when
  present, since the two schemes can't share the `Authorization: Bearer`
  header.
- Verbose error reporting (`$wgMcpVerboseErrors`) — off by default.

## [0.6.0] - 2026-08-26 (live-verified)

### Verified
- Route C (OAuth 2.1) confirmed end-to-end against a real wiki: a full
  authorization-code + PKCE flow, conflict detection, and both write
  tools, attributing edits to the authorizing user rather than a shared
  service account.

## [0.7.0] - 2026-08-27 (beta)

Phase 4: tool parity, bringing the tool count from 8 to 16.

### Added
- `get-site-info`, `get-pages`, `get-recent-changes`, `get-links-here`,
  `compare-pages`, `parse-wikitext`, `whoami`.
- `move-page` write tool.

Code-complete, unit/integration tested, phpcs clean; live verification
pending (see `v0.8.0`).

## [0.7.5] - 2026-08-30 (beta)

Phase 4.5: bringing the tool count from 16 to 24.

### Added
- `delete-page`, `undelete-page` write tools.
- `get-file`, `get-file-data` read-only file tools.
- `update-page` section/mode support; configurable `get-page` byte cap.
- `upload-file`, `upload-file-from-url`, `update-file`,
  `update-file-from-url` registered for API-discovery parity — not yet
  implemented, calling any of them returns an error result.

## [0.7.6] - 2026-08-30 (live-verified)

### Fixed
- `serverInfo.version` now reports the actual configured version instead
  of a hardcoded one.

### Added
- MCP tool annotations (`readOnlyHint`/`destructiveHint`/
  `idempotentHint`/`openWorldHint`) on every tool.

## [0.7.7] - 2026-08-30 (live-verified)

### Added
- `$wgMcpEditSummarySignature` — configurable tag appended to every
  write tool's edit summary/reason.
- `search-page` near-title match via `TitleMatcher::getNearMatch()`.

## [0.8.0] - 2026-08-30 (live-verified)

Rollup tag: Phase 4.5 (`delete-page`/`undelete-page`, file read tools,
`update-page` section/mode, `get-page` `maxBytes`) plus the `0.7.6`/
`0.7.7` follow-ups above — all confirmed live. Six Phase 4 read tools
(`get-pages`, `get-recent-changes`, `get-links-here`, `compare-pages`,
`parse-wikitext`'s template-rendering, `move-page`) were deliberately
left unverified at tag time — a recorded operator decision, not an
oversight — and still are; see `TODO.md`'s Phase 4 section for the open
checklist.

## [0.9.0] - 2026-08-31 (beta)

Phase 5: `resources/*`, `skills/*`, and a `prompts/*` stub. Tool count
unchanged at 24 — these are new JSON-RPC *methods*, not new tools.

### Added
- `resources/list`/`resources/read` — browse wiki pages as MCP
  resources, filtered by `$wgMcpResourceFilters`.
- `{{#mcpresource:TagName}}` parser function — lets any wiki editor opt
  a page into the tag-based resource filter without touching config.
- `skills/list`/`skills/get` — three bundled best-practice guides
  (`search-before-fetch`, `efficient-editing`, `write-tool-safety`) per
  the draft `io.modelcontextprotocol/skills` extension SEP.
- `prompts/list`/`prompts/get` — two stub prompts (`summarize-page`,
  `research-topic`), hardcoded, no wiki-authoring mechanism yet.
- `initialize` now advertises `resources`/`prompts`/skills capabilities
  and an `instructions` field.

Code-complete, unit/integration tested, phpcs clean; live verification
pending (see `v0.10.0`).

## [0.10.0] - 2026-08-31 (live-verified)

### Verified
- `{{#mcpresource:}}` tagging, `resources/list`/`resources/read`,
  `skills/list`, and `prompts/list`/`prompts/get` all confirmed against
  a real wiki — including via direct JSON-RPC where the tested client's
  own UI didn't surface MCP resources/prompts at all, to distinguish a
  client-support gap from a server bug.
- Anonymous write-tool regression check: all 5 write tools and 4
  file-upload stubs correctly reject unauthenticated calls, with auth
  checked *before* existence (no page-existence disclosure to
  unauthenticated callers), and a forged bearer token rejected outright
  with no anonymous fallback.

## Before 0.4.0 — 2026-08-23 to 2026-08-24

Phases 0-1: initial read-only MCP endpoint. Not separately tagged.

### Added
- The MCP JSON-RPC endpoint itself (`POST /rest.php/mcp/v0`), with
  `initialize`, `tools/list`, `tools/call`, `ping`.
- Six read-only tools: `get-page`, `search-page`,
  `search-page-by-prefix`, `get-page-history`, `get-revision`,
  `get-category-members`.

### Fixed
- `initialize` now negotiates its protocol version from the request
  body (per spec) instead of hard-failing on an unrecognized
  `MCP-Protocol-Version` header — this was breaking Claude's connector
  handshake before the fix.
- Four correctness bugs found via a live mobile-app field test:
  `search-page-by-prefix` ignoring `limit` above 10; `get-page`'s
  section-index documentation; revision timestamps returned in raw
  `TS_MW` instead of ISO 8601; `search-page` snippets not
  HTML-entity-decoded.
