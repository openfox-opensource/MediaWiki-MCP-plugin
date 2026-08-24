# TODO

Tracking checklist derived from [`PLAN.md`](PLAN.md). Keep phase order —
each phase's exit criteria gate the next.

## Phase 0 — Host reality check

See [`phase0/README.md`](phase0/README.md) for deploy/test/cleanup steps for
each item below.

- [x] Deploy `phase0/probe.php` to the docroot and confirm a JSON POST
      round-trips through 20i's ModSecurity WAF — **confirmed 2026-08-23**:
      `200 OK`, body echoed intact, not blocked. **Phase 1 is a go.**
- [x] Record actual `max_execution_time`, `memory_limit`, `post_max_size`
      (from `probe.php`'s response) here and in `PLAN.md`'s constraints table
      — `max_execution_time=300s`, `memory_limit=128M`, `post_max_size=128M`,
      `upload_max_filesize=128M`
- [x] Deploy `phase0/.well-known/test.json` and confirm it's served from
      the docroot — **confirmed 2026-08-23**: `200 OK`, content intact
- [x] Confirm `php maintenance/update.php` can be run (SSH or scheduled task)
      — **assumed OK**: other extensions have been installed on this host
      before, which requires it to work. Not independently re-verified this
      session. ⚠️ **Re-check it actually runs before deploying Extension:Mcp**
      (`extension.json` schema changes need it) — see
      [Deployment](#deployment) below.
- [ ] **Delete `probe.php` and `.well-known/test.json` from the live
      docroot** now that results are recorded — `probe.php` has no auth
- [x] Confirm whether Composer is available on the host — confirmed available
      over SSH. **Known caveat:** web-served PHP (PHP-FPM) can run under a
      different `PATH`/environment than an SSH shell, so SSH-confirmed
      Composer does not guarantee `exec()`/`system()` from a web request
      could reach it. Doesn't block anything here — per `AGENTS.md`, Composer
      is dev-tooling only and is never invoked at runtime by the extension
      or from a web-served script.

## Phase 1 — Read-only MCP endpoint, no auth

- [x] Extension skeleton (`extension.json`, autoloading, i18n) — done
- [x] JSON-RPC dispatcher (`includes/Protocol/`) — `Dispatcher`, `ErrorCode`,
      `RpcException`, `ProtocolVersion`, and `Methods/{Initialize,ToolsList,
      ToolsCall}Method`
- [x] `McpPostHandler` (`includes/Rest/`) — POST only; GET → 405 is handled
      automatically by MediaWiki's REST router (only a POST route is
      registered for `/mcp/v0`)
- [x] `initialize`, `notifications/initialized`, `ping`, `tools/list`, `tools/call`
- [x] Tools: `get-page`, `search-page`, `search-page-by-prefix`,
      `get-page-history`, `get-revision`, `get-category-members`
- [x] Register route at `/mcp/v0`
- [x] API usage checked against a real MediaWiki 1.43 (REL1_43) checkout in
      the gitignored `mediawiki-core/` — found and fixed 3 real bugs:
      `Category` and `TextContent` are namespaced (`MediaWiki\Category\
      Category`, `MediaWiki\Content\TextContent`), not global as first
      written (a BC `class_alias` masked this rather than erroring, so it
      would have worked but shouldn't rely on a deprecated alias); and
      `Handler::parseBodyData()`'s real signature is
      `parseBodyData( RequestInterface $request ): ?array`, not
      `parseBodyData( $contentType )` as AGENTS.md's shorthand suggested —
      the original override's mismatched return type would have fataled at
      class-load time. Everything else checked out: `SearchEngineFactory`/
      `SearchEngine`/`SearchResult`/`SearchSuggestion` stayed global,
      `RestRoutes`' `class`+`services` shape matches core's own
      `coreRoutes.json`, `Content::getSection()`, `RevisionLookup`,
      `RevisionRecord::getContent/getUser/getComment`, `TitleFactory`, and
      `Authority::definitelyCan` all matched what was assumed. Source
      reading only, not a live request — see the next item.
- [x] `composer test` (phpcs + lint) and PHPUnit unit tests both run
      locally now — `mediawiki-core/vendor/` populated via `composer
      install`, see `DEV-SETUP.md`. Not the same as the item below: this is
      local test-framework execution (no real wiki content, no HTTP, no
      WAF), not a live deployment.
- [ ] Run `php maintenance/update.php` on the host to register the route,
      then `npx @modelcontextprotocol/inspector --cli <url> --method
      tools/list` from a dev machine — **still not run against a live
      MediaWiki install.**
- [ ] `initialize` → `tools/list` → `tools/call get-page` succeed from the
      Claude mobile app
- [ ] Every tool returns well under 10 seconds
- [x] Origin allowlist (`$wgMcpAllowedOrigins`, default empty — any present
      Origin is rejected, absent Origin always allowed) — pulled forward
      from Phase 2 since it's a required protocol/security rule, not
      hardening; struck from the Phase 2 list below

## Phase 2 — Hardening

- [x] Rate limiting — per-IP fixed window via `MainObjectStash`, configurable
      via `$wgMcpRateLimit`/`$wgMcpRateLimitWindow` (default 60/60s; 0
      disables it). Does not use core's `$wgRateLimits`/`RateLimiter` — see
      the design-decisions note in
      `docs/superpowers/plans/2026-08-24-phase2-hardening.md` for why.
- [x] Response-size caps and pagination — `get-category-members` now
      supports real cursor-based pagination via a direct `categorylinks`
      query; the other five tools already had byte/limit caps (see
      `GetPageTool::MAX_BYTES`, `SearchPageTool::MAX_LIMIT`, etc.) predating
      this phase.
- [x] Structured logging to a dedicated channel — every MCP request logs one
      `info`-level line to the `Mcp` channel (`LoggerFactory::getInstance(
      'Mcp' )`) with method, tool name, error status, client IP, and
      duration. Not yet routed anywhere by default — an operator wanting
      these persisted must set `$wgDebugLogGroups['Mcp']` in
      `LocalSettings.php` (standard MediaWiki logging config, not something
      this extension can set for them).
- [x] ~~`Cache-Control: no-store` on all MCP responses~~ — done in Phase 1
- [x] ~~Origin allowlist (no `Origin` → allow; present + unrecognised → 403)~~
      — done in Phase 1, see above
- [ ] i18n messages for all user-facing strings
- [x] ~~phpcs clean (`composer test`)~~ — done in Phase 1; green as of the
      Phase 1 code (parallel-lint + minus-x + phpcs, 17/17 files). Re-run
      after any future change — this box doesn't stay checked for free.
- [x] ~~PHPUnit coverage of the dispatcher's error paths (`-32700`, `-32600`,
      `-32601`, `-32602`, `-32603`)~~ — done in Phase 1:
      `tests/phpunit/unit/Protocol/DispatcherTest.php`, 14 tests, verified
      passing (15/15 including PHPUnit's `@covers`-validity check) against
      the real MediaWiki test runner — see `DEV-SETUP.md`. Covers
      `-32600`/`-32601`/`-32602` via `Dispatcher::dispatch()`'s own
      branches; `-32700` (parse error) and the batch-array rejection
      happen in `McpPostHandler::decodeBody()` instead (it receives the
      raw body, `Dispatcher` receives an already-decoded array) and are
      NOT yet covered — that needs an integration test instantiating the
      handler, not a unit test of the dispatcher alone. `-32603` (internal
      error) is never actually thrown anywhere in the code as it stands —
      nothing currently generates it, so there's nothing to test yet.
- [x] A 10,000-page category does not blow `memory_limit` — was already true
      of the pre-existing `Category::getMembers( $limit )` call (bounded SQL
      `LIMIT`); Task 1's direct-query replacement preserves the same
      `LIMIT ($limit + 1)` bound.

## Phase 3 — Authentication and write tools

- [ ] Ask Anthropic whether the request-headers beta (Route B) is available
- [ ] If Route B unavailable, implement Route C:
  - [ ] `/.well-known/oauth-protected-resource` (RFC 9728)
  - [ ] `/.well-known/oauth-authorization-server` (RFC 8414)
  - [ ] `401` + `WWW-Authenticate` challenge
  - [ ] Manually-registered OAuth consumer via
        `Special:OAuthConsumerRegistration/propose/oauth2`
- [ ] `update-page`, `create-page` tools with `needsWriteAccess()`
- [ ] Anonymous request to a write tool is refused
- [ ] Authenticated edit appears in page history with correct attribution

## Phase 4 — Optional

- [ ] Retire the Podman container
- [ ] `resources/*` for exposing wiki pages as MCP resources
- [ ] `prompts/*` for TIU-specific templates
- [ ] Consider publishing the extension

## Open questions (settle before Phase 1)

- [x] Does 20i's WAF pass JSON-RPC POST bodies to `/rest.php/mcp/v0`?
      — Probed against `probe.php` in the docroot (not the real route yet,
      since that doesn't exist until Phase 1 code lands); passed cleanly.
      Re-confirm against the actual `/rest.php/mcp/v0` route once it's
      registered, in case the WAF treats `rest.php` differently.
- [ ] Is the request-headers beta available on the Claude plan in use?
- [ ] Restrict the endpoint to content namespaces, or allowlist in config?
- [ ] Per-user attribution for edits, or a single service identity?

## Deployment

Pre-deploy checklist, run before shipping any change that lands on the live
host (not just the first deploy):

- [ ] **Re-verify `php maintenance/update.php` actually runs** on this host
      before deploying Extension:Mcp. Currently only assumed OK, on the
      basis that prior extensions required it — see Phase 0 above. This
      extension changes `extension.json`'s schema (routes, config), which
      needs `update.php` to register.
- [ ] Confirm `phase0/probe.php` and `phase0/.well-known/test.json` have
      been deleted from the live docroot (flagged in Phase 0 above; not yet
      confirmed done).
