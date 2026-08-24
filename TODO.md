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
- [x] **Delete `probe.php` from the live docroot** now that results are
      recorded — `probe.php` had no auth. **Done 2026-08-24.**
      `.well-known/test.json` deliberately left in place (harmless static
      JSON, no auth surface, may be reused for Phase 3's `.well-known/`
      reachability needs).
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
- [x] Run `php maintenance/update.php` on the host to register the route,
      then `npx @modelcontextprotocol/inspector --cli <url> --method
      tools/list` from a dev machine — **done 2026-08-24**: `update.php`
      ran clean (no schema changes, sanity-checked extension load);
      Inspector `tools/list` against `https://wiki.example/
      rest.php/mcp/v0` returned all 6 tools with correct schemas
      (`--transport http`, not `streamable-http` — the Inspector CLI's
      flag name doesn't match the spec's transport name). `tools/call
      get-page` against a real page also verified working end-to-end.
- [x] Found and fixed during live verification: `initialize` negotiated
      its protocol version from the `MCP-Protocol-Version` *header* only,
      hard-failing with `400` on any value outside
      `['2025-03-26','2025-06-18']`. Claude's connector backend sends
      `MCP-Protocol-Version: 2026-07-28` on its very first request (ahead
      of what this server implements), which 400'd and made Claude's
      client fall back to failed OAuth discovery instead of proceeding
      unauthenticated — surfacing as a "couldn't register with sign-in
      service" error when adding the connector. Root-caused via host
      access-log correlation (Anthropic backend IPs, UA `python-httpx`)
      and reproduced directly with `curl` before fixing. Fix: `initialize`
      now negotiates from its own request body's `protocolVersion` (per
      spec) via `ProtocolVersion::negotiateForInitialize()`, echoing a
      supported value or falling back to this server's latest — never a
      hard failure. The header-based `negotiate()` still applies to all
      other (post-handshake) methods. New coverage:
      `tests/phpunit/unit/Protocol/ProtocolVersionTest.php` (7 tests,
      including the exact `2026-07-28` case), verified passing against
      the real MediaWiki test runner alongside the existing
      `DispatcherTest` (22/22 total). Fix pushed — see PR #2. **Not yet
      deployed to the live host**; the original `curl` repro (see PR)
      needs re-running post-deploy to confirm before retrying the
      connector-add flow.
- [x] `initialize` → `tools/list` → `tools/call get-page` succeed from a
      real Claude MCP client — **confirmed 2026-08-24**: connector added
      successfully post-fix (`curl` repro re-run clean first — see above);
      `get-page` on "Main Page" returned real live wikitext through
      Claude Code's own MCP connection to the `TIU_Wiki` connector.
      **Not yet independently confirmed from the Claude mobile app
      specifically**, which `PLAN.md` calls out as the actual point of
      the project ("test it explicitly") — same protocol path, but still
      worth a direct check before calling this fully closed.
- [x] Every tool returns well under 10 seconds — confirmed, `get-page`
      above returned effectively instantly.
- [x] Origin allowlist (`$wgMcpAllowedOrigins`, default empty — any present
      Origin is rejected, absent Origin always allowed) — pulled forward
      from Phase 2 since it's a required protocol/security rule, not
      hardening; struck from the Phase 2 list below

## Phase 2 — Hardening

- [ ] Rate limiting
- [ ] Response-size caps and pagination
- [ ] Structured logging to a dedicated channel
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
- [ ] A 10,000-page category does not blow `memory_limit`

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
      **Re-confirmed against the actual `/rest.php/mcp/v0` route
      2026-08-24**: `200 OK` with a valid JSON-RPC response. Not blocked.
- [ ] Is the request-headers beta available on the Claude plan in use?
- [ ] Restrict the endpoint to content namespaces, or allowlist in config?
- [ ] Per-user attribution for edits, or a single service identity?

## Deployment

Pre-deploy checklist, run before shipping any change that lands on the live
host (not just the first deploy):

- [x] **Re-verify `php maintenance/update.php` actually runs** on this host
      before deploying Extension:Mcp — **confirmed 2026-08-24**: ran clean
      against the live host, `Mcp` loaded without error. Previously only
      assumed OK, on the basis that prior extensions required it — see
      Phase 0 above. This extension changes `extension.json`'s schema
      (routes, config), which needs `update.php` to register.
- [x] Confirm `phase0/probe.php` has been deleted from the live docroot
      — **done 2026-08-24**. `phase0/.well-known/test.json` deliberately
      kept (harmless, no auth surface); not applicable here.
