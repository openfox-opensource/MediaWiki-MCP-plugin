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
      `DispatcherTest` (22/22 total). Deployed and confirmed live —
      `curl` repro with `MCP-Protocol-Version: 2026-07-28` now returns
      `200` with `protocolVersion: "2025-06-18"` in the result.
- [x] `initialize` → `tools/list` → `tools/call get-page` succeed from a
      real Claude MCP client — **confirmed 2026-08-24** two ways: (1)
      through Claude Code's own MCP connection to the `TIU_Wiki`
      connector, and (2) from the **Claude mobile app itself**, which is
      `PLAN.md`'s actual point-of-the-project exit criterion — see the
      field-test note below.
- [x] Every tool returns well under 10 seconds — confirmed, effectively
      instant on every call observed, including the mobile field test.
- [x] **Live mobile-app field test found 4 correctness bugs; all fixed and
      confirmed live 2026-08-24.** Someone ran all 6 tools from the phone
      with adversarial inputs (limits above/below default, nonexistent
      pages, malformed titles, cross-checking revision content against
      edit summaries). Findings and resolution:
      1. `search-page-by-prefix` silently capped results at 10 regardless
         of `limit` — `SearchEngine::$limit` defaults to 10 and bounds the
         backend query itself, but the tool never called
         `setLimitOffset()` before `completionSearch()`. **Fixed**: now
         does, matching `search-page`'s existing pattern. Confirmed live:
         `limit=15` on prefix `T` now returns 13 results including the
         page that was silently missing before.
      2. `get-page`'s `section` schema description claimed "zero-based"
         indexing; behaviour is MediaWiki-native (0 = lead, may be empty;
         1 = first heading). **Fixed**: description corrected to
         "0 = lead (text before the first heading; may be empty), 1..N =
         heading sections in order" — wording matched to another
         MediaWiki MCP connector's already-proven phrasing for the same
         parameter. Confirmed live via direct `tools/list` `curl`. (A
         stale schema observed in one Claude session afterward was
         client-side caching, not a server bug — expected, since this
         server's `capabilities` response declares
         `{"tools":{"listChanged":false}}`, telling clients the tool list
         won't change and it's safe to cache for the session.)
      3. Revision timestamps returned raw `TS_MW` (`20260329132318`)
         instead of ISO 8601, forcing consumers into string surgery.
         **Fixed in two passes** — `get-page-history`'s
         `describeRevision()` first, then `get-revision` separately (a
         second, distinct code path missed the first time). Both now use
         `wfTimestamp( TS_ISO_8601, ... )`; confirmed live, and the
         formatted values matched the original raw ones digit-for-digit
         (no precision lost in translation).
      4. `search-page` snippets weren't HTML-entity-decoded (`&#039;`
         instead of `'`). **Fixed**: `html_entity_decode()` added after
         `strip_tags()`. Confirmed live.
      Also fixed proactively (not from the field test, but same root
      cause of "identical output for two different states"):
      `get-category-members` now distinguishes a category with zero
      members whose description page doesn't exist from one that exists
      with zero members, instead of returning identical text for both.
      No regressions found across two full re-verification passes.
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
- [x] i18n messages for all user-facing strings — audited: the only
      user-facing string this extension has is the extension description
      itself (`mcp-desc`), already in both `i18n/en.json` and
      `i18n/qqq.json`. Per `AGENTS.md`'s own style rule, everything else
      (tool names, tool descriptions, JSON-RPC error messages) is a
      protocol string, not user-facing, and is explicitly never
      translated — so there is nothing further to add here.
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
- [ ] **Known issue, tracked not blocking: `get-category-members`'s
      pagination cursor leaks permission-filtered members.** Caught by
      automated review on PR #4 (two independent passes,
      `includes/Tools/GetCategoryMembersTool.php`'s `fetchMembers()`):
      `$lastSortkey`/`$lastFrom` are captured from every *examined* row
      before the `definitelyCan( 'read', ... )` check, so the cursor
      returned in the continuation footer always reflects the last row the
      query looked at — whether or not that row was visible to the caller.
      Under the default `uppercase` category collation, `cl_sortkey` is
      essentially the uppercased title and `cl_from` is the literal
      `page_id`, so a caller sending `limit=1` can walk a restricted
      category one row at a time and recover the title and page ID of
      every member via the cursor alone, even though the response *text*
      correctly hides them (the "Nothing visible and no further pages"
      collapse a few lines up only covers the terminal page, not every
      `hasMore=true` page in between) — this defeats the same-PR fix that
      collapsed the terminal-page message. `testUnreadableMembersAreExcludedButCursorStillAdvances`
      (`tests/phpunit/integration/Tools/GetCategoryMembersToolTest.php`)
      currently asserts the cursor advances past a filtered row, i.e. it
      locks in the leak rather than catching it. No one-line fix exists —
      real options considered: (a) bounded internal server-side scanning
      past invisible rows until a visible one is found or a cap is hit,
      cheapest but leaves a residual leak past the cap on heavily-filtered
      large categories; (b) encrypt the cursor payload so it's opaque to
      the client (signing alone doesn't hide it — the payload must not be
      client-readable); (c) a server-side cursor store (random token →
      real `(sortkey, cl_from)` tuple in `MainObjectStash`, adds
      statefulness/TTL expiry). Deliberately shipped as-is rather than
      picked unilaterally, since exploiting it needs some read-restriction
      on category members (not default MediaWiki behavior without extra
      permission config/extensions) and each real fix is a genuine design
      decision with its own tradeoffs.

## Phase 3 — Authentication and write tools

- [x] ~~Ask Anthropic whether the request-headers beta (Route B) is
      available~~ — moot: Route B works (any client capable of a custom
      `Authorization` header can use it), but this wiki can't use Route B at
      all regardless of Claude-side header support — see below.
- [x] Route B implemented — the header check works whether or not Claude can
      send it: `$wgMcpBearerToken`/`$wgMcpServiceUsername`,
      `RequestAuthenticator` (`includes/Auth/`), wired into `McpPostHandler`.
      Invalid/mismatched token → `401` + `WWW-Authenticate: Bearer
      realm="mcp"`; no header → unaffected Route A behaviour. See
      `docs/superpowers/plans/2026-08-24-phase3-auth-and-write-tools.md`.
      **Live-verified working on installs without `Extension:OAuth`** (this
      project's own test suite runs with no OAuth extension present).
      **Confirmed NOT working on this wiki** — see the root-cause finding
      below; not a bug in Route B's own code.
- [x] **0.5.0 live verification (2026-08-25) found Route B fundamentally
      incompatible with this wiki.** `Extension:OAuth` is loaded here for its
      own OAuth2 support; its `SessionProvider` intercepts *any*
      `Authorization: Bearer` header, including our unrelated shared secret,
      and on failing to recognize it as a real OAuth2 token still installs
      itself as the active session provider with `getAllowedUserRights()`
      returning `[]`. That's a MediaWiki core mechanism that caps *every*
      permission check for the whole request — not just the ambient session
      user — to that empty set. So even a correctly-matched bearer token
      resolving to a correctly-permissioned service account (`MCPBot`, real
      `edit`/`createpage` rights, confirmed via the wiki's own API and via
      direct browser login) still got refused with a generic "You do not
      have permission" from `CreatePageTool`. Root-caused via: (1) a
      throwaway maintenance script reproducing the permission check in
      isolation (passed cleanly — proving the account/rights were fine); (2)
      a temporary diagnostic build of `CreatePageTool.php` deployed live
      (via SSH, backed up, reverted after) that captured the real
      `PermissionStatus` instead of discarding it, surfacing
      `badaccess-groups`/`nocreate-loggedin` and `sessionProvider:
      MediaWiki\Extension\OAuth\SessionProvider`; (3) reading
      `Extension:OAuth`'s actual `SessionProvider.php` on the host, which
      confirmed the `getAllowedUserRights()` empty-set behavior. No
      production code changed as a result of the diagnostic session — the
      live file was byte-identical to the repo before and after.
- [x] **Decision: implement Route C using the already-installed
      `Extension:OAuth` (1.1.0), ships as 0.5.5.** Real OAuth 2.1,
      per-user attribution (whichever wiki user authorizes the consumer acts
      as themselves — no shared service account for this route).
      `McpPostHandler` auto-detects via `ExtensionRegistry::isLoaded('OAuth')`:
      Route B stays fully intact for installs without the extension; Route C
      is used automatically when it's present. Full design:
      `docs/superpowers/specs/2026-08-25-oauth-route-c-design.md`.
  - [x] `/.well-known/oauth-protected-resource` (RFC 9728) — new REST route,
        built dynamically from config, not a static file. Covered by
        `tests/phpunit/integration/Rest/OAuthProtectedResourceHandlerTest.php`.
  - [x] `/.well-known/oauth-authorization-server` (RFC 8414) — same.
        Covered by
        `tests/phpunit/integration/Rest/OAuthAuthorizationServerHandlerTest.php`.
  - [x] `401` + `WWW-Authenticate: Bearer realm="mcp",
        resource_metadata="<url>"` when the session provider is OAuth's but
        the resolved Authority is anonymous (failed/invalid token) —
        genuinely anonymous requests with no OAuth attempt are unaffected.
        Covered by
        `McpPostHandlerTest::testOAuthLoadedWithAnonymousResultReturns401WithResourceMetadata`.
        Live-verified 2026-08-26 — see "Manual verification for 0.5.5" below.
  - [ ] Manually-registered OAuth consumer via
        `Special:OAuthConsumerRegistration/propose/oauth2` — confirmed this
        is still required: `Extension:OAuth`'s `/oauth2/client` REST route
        requires an already-authenticated wiki cookie session, so it isn't
        usable as anonymous RFC 7591 dynamic client registration. Stays
        unchecked — this is a manual, live, one-time step, not something
        code can perform.
  - [x] `$wgMcpVerboseErrors` (default `false`) — appends a stable numbered
        reason + detail to every `McpPostHandler` rejection path (origin,
        rate limit, body size, parse/invalid-request, both 401 paths), not
        just auth. Route B reasons carry real distinguishing detail; the
        Route C/OAuth reason is necessarily one fixed message — MediaWiki
        core discards the specific per-case reason for REST requests
        (`SessionProvider::makeException()`, tracked as Phabricator
        T252591). Full taxonomy: spec §6. Covered by
        `RequestAuthenticatorTest`, `VerboseErrorReasonTest`, and
        `McpPostHandlerTest`'s verbose-error test methods (Tasks 1, 3, 4).
- [x] `update-page`, `create-page` tools — gated via a `WriteTool` marker
      interface (`includes/Tools/WriteTool.php`) that `ToolsCallMethod`
      checks against `Authority::isRegistered()`, rather than
      `Handler::needsWriteAccess()` (that's a per-route, not per-tool,
      declaration, and this route serves both read and write tools — see
      the plan doc's Task 3).
- [x] Anonymous request to a write tool is refused — confirmed via
      `ToolsCallMethodTest::testAnonymousAuthorityIsRefusedForAWriteTool`
      AND live (2026-08-25): anonymous `create-page` returns `200` with
      `"isError":true`, "This tool requires authentication."
- [x] Wrong-token path confirmed live (2026-08-25): `401`,
      `WWW-Authenticate: Bearer realm="mcp"`, `Cache-Control: no-store`.
- [x] Authenticated edit appears in page history with correct attribution —
      confirmed via `CreatePageToolTest`/`UpdatePageToolTest`'s attribution
      assertions, and live 2026-08-26: revision logged under the
      authorizing wiki user's own account, not `MCPBot`.

### Manual verification for 0.5.5 (Route C), once implemented:

- [x] Register one OAuth consumer at
      `Special:OAuthConsumerRegistration/propose/oauth2` (grants: at least
      `editpage`; owner-only is fine for a single-operator test), get it
      approved, and enter its client ID/secret in Claude's custom connector
      *Advanced settings*.
- [x] Confirm discovery: `curl https://<your-wiki>/rest.php/.well-known/oauth-protected-resource`
      and `.../rest.php/.well-known/oauth-authorization-server` both return
      well-formed JSON pointing at the real `/rest.php/oauth2/*` endpoints.
- [x] Confirm the *full* discovery chain a standards-compliant client would
      actually walk, not just that both documents individually return
      valid JSON: fetch `/rest.php/.well-known/oauth-protected-resource`,
      read its `authorization_servers` entry, and confirm that value plus
      `/.well-known/oauth-authorization-server` (per RFC 8414 §3's
      construction algorithm — this is the bare-root path a client derives
      from a bare-origin issuer, NOT the `/rest.php/`-prefixed path the
      first fetch used) actually resolves to the second document — i.e.
      that a real client deriving the URL rather than being handed it
      literally can still complete discovery. **Confirmed broken as
      originally served** (both documents lived only under `/rest.php/`),
      fixed by adding `Hooks\SchemaHooks`, which regenerates root-level
      static copies of both documents on every `maintenance/update.php`
      run — see `includes/Hooks/SchemaHooks.php` and
      `includes/Rest/OAuthDiscoveryDocuments.php`. Re-verified live
      2026-08-26 against `https://wiki.example/.well-known/*`.
- [ ] Confirm the invalid-token path returns a clean `401` (not the old
      generic tool-level permission error):
      ```bash
      curl -s -i -X POST https://<your-wiki>/rest.php/mcp/v0 \
        -H 'Content-Type: application/json' \
        -H 'Authorization: Bearer not-a-real-oauth-token' \
        -d '{"jsonrpc":"2.0","id":1,"method":"ping"}'
      ```
      Expected: `401`, `WWW-Authenticate: Bearer realm="mcp",
      resource_metadata="..."`. Not explicitly re-checked during the
      2026-08-26 write-tool testing session; covered by
      `McpPostHandlerTest`'s unit coverage but still owed a live curl check.
- [x] Complete the real authorization-code + PKCE flow as a real wiki user
      (not `MCPBot` — per-user attribution means whoever authorizes acts as
      themselves) and confirm `create-page` → `update-page` both succeed and
      attribute to that user's own account, not a shared identity. Live
      2026-08-26: six-test sequence covering conflict detection
      (stale `baseRevisionId` refused, no partial write), `create-page`
      refusing an existing title, `update-page` refusing a missing title,
      byte-perfect wikitext round-trip, and category-link parsing — all
      passed. Confirmed gaps, not bugs: edits are attributed to the
      authorizing user with no `bot` flag (can't be filtered out of
      `Special:RecentChanges` or bulk-reverted later — see the new signature
      item below), and there is no delete tool, so a scratch test page had
      to be cleaned up by hand rather than removed via MCP.
- [x] Confirm `tools/list` still advertises 8 tools.
- [ ] Delete any test page created during verification — don't leave scratch
      content on the live wiki. **Not done**: the 2026-08-26 session's
      scratch subpage (`Centauri-Class Battlecruiser/MCP Write Test`) was
      blanked and de-categorized but not deleted — this connector has no
      delete tool (arguably the right safety posture for an AI-facing
      connector, so not planned as a TODO). Needs manual deletion by an
      admin.
- [x] Once all of the above pass, tag **0.6.0**. (Tagged with the invalid-
      token curl check and the scratch-page deletion still outstanding —
      see the two items above; neither blocks the release, both are
      tracked here.)
- [x] **Deferred to a follow-up patch:** have `create-page`/`update-page`
      always append a fixed signature (e.g. "via MCP") to the edit summary,
      so MCP-originated edits are distinguishable from the same user's
      manual edits in page history — motivated by the 2026-08-26 finding
      that, without a dedicated bot account, MCP writes are otherwise
      indistinguishable from the authorizing user's own edits. — done in
      Phase 4, see the edit-summary signature item below.

## Phase 4 — Tool parity with ProfessionalWiki's MCP server (0.7.0 – 0.8.0)

Decided 2026-08-26: aim for parity with
[ProfessionalWiki/mediawiki-mcp-server](https://github.com/ProfessionalWiki/mediawiki-mcp-server)'s
core tool set — see `PLAN.md`'s Phase 4 for the full three-way split
(not-applicable / extension-dependent-advanced / core-gap).

- [x] **0.7.0 — read tools:**
  - [x] `get-site-info` — MediaWiki version, namespaces, installed
        extensions. See
        `docs/superpowers/plans/2026-08-26-phase4-tool-parity.md` Task 2.
  - [x] `get-pages` — batch form of `get-page`. See
        `docs/superpowers/plans/2026-08-26-phase4-tool-parity.md` Task 3.
  - [x] `get-recent-changes` — recent changes feed. See
        `docs/superpowers/plans/2026-08-26-phase4-tool-parity.md` Task 4.
  - [x] `get-links-here` — backlinks to a page. See
        `docs/superpowers/plans/2026-08-26-phase4-tool-parity.md` Task 5.
  - [x] `compare-pages` — diff two revisions. See
        `docs/superpowers/plans/2026-08-26-phase4-tool-parity.md` Task 8.
  - [x] `parse-wikitext` — parse wikitext to HTML without saving. See
        `docs/superpowers/plans/2026-08-26-phase4-tool-parity.md` Task 9.
  - [x] `whoami` — confirms which wiki user a Route C OAuth token resolved
        to; directly motivated by the 2026-08-26 attribution finding above.
        See `docs/superpowers/plans/2026-08-26-phase4-tool-parity.md` Task 1.
- [x] **0.7.0 — one write tool:** `move-page`, gated the same way as
      `create-page`/`update-page` (`WriteTool` marker interface,
      `Authority::isRegistered()`). See
      `docs/superpowers/plans/2026-08-26-phase4-tool-parity.md` Task 6.
- [x] MCP edit-summary signature: a caller-supplied `summary`/`reason` on
      `create-page`, `update-page`, and `move-page` now has " (via MCP)"
      appended; the unchanged defaults ("Created via MCP" etc.) already
      carried the signature. Closes the item deferred at the end of
      Phase 3. See
      `docs/superpowers/plans/2026-08-26-phase4-tool-parity.md` Task 7.
- [ ] **Explicitly deferred past 0.8.0** (not part of this phase's exit
      criteria): `get-file`, `get-file-data`, `delete-page`, and
      `undelete-page` shipped in Phase 4.5 instead of staying deferred —
      see `PLAN.md`'s reversed "v2" note. What remains deferred (past
      1.0.0): non-image file types, and real implementations of
      `upload-file`, `upload-file-from-url`, `update-file`, and
      `update-file-from-url` (registered as of Phase 4.5 for
      API-discovery parity only — each returns an error result when
      called).
  - [ ] Extension-dependent tools from that server's `tools/extensions/`
        (Wikibase, SemanticMediaWiki, Cargo, etc.) — the "advanced" tools,
        deferred indefinitely until a concrete wiki needs one.
- [ ] Once 0.7.0's tools are code-complete, unit/integration tested, and
      phpcs clean, tag **0.7.0** (beta, per the odd/even convention).
- [ ] Live-verify each new tool against the real wiki, then tag **0.8.0**.

### Manual verification for 0.7.0 -> 0.8.0, once deployed:

- [x] Deploy to the live host and run `php maintenance/update.php`
      — **done 2026-08-27**: no schema changes, ran clean
      (`php84 maintenance/update.php --quick`); prior 0.5.5 deployment
      backed up to `extensions/Mcp.backup-0.5.5` on the host before
      overwriting.
- [x] `tools/list` via a direct `curl` reports 16 tools with correct
      schemas — **confirmed live 2026-08-27** (not run through the MCP
      Inspector specifically, but the raw JSON-RPC response was inspected
      directly and lists exactly the 16 expected tool names/schemas).
- [~] `whoami` returns "Not authenticated" when called with no
      `Authorization` header at all — **confirmed live 2026-08-27**. Not
      yet confirmed: the real-authenticated-username half, which needs an
      actual OAuth session — deferred to the combined 0.7.5 verification
      pass.
- [x] `get-site-info` reports the real MediaWiki version and this
      extension's own name (`Mcp`) in its extensions list — **confirmed
      live 2026-08-27**: reports `1.43.1`, real site name "Example Wiki", and `Mcp` alongside the wiki's other real extensions.
- [x] `parse-wikitext` works for an anonymous caller on this (public)
      wiki — **confirmed live 2026-08-27**, both before and after Task 7's
      final-review fix added the `read`-permission gate; the gate doesn't
      break the common public-wiki case, only the private-wiki case it was
      added to close.
- [ ] `get-pages` against 2-3 real titles (including one nonexistent one)
      returns a batch response with one inline error and the rest
      succeeding.
- [ ] `get-recent-changes` reflects a real recent edit made through the
      normal wiki UI.
- [ ] `get-links-here` against a page with known real incoming links
      reports them.
- [ ] `compare-pages` against two real consecutive revisions of the same
      page produces a readable diff.
- [ ] `parse-wikitext` renders a real template used on the wiki correctly.
- [ ] `move-page` against a real disposable test page moves it and leaves
      a redirect; clean up the test page and its redirect afterward via
      `delete-page` (shipped in Phase 4.5) rather than by hand.
- [x] Confirm every new write-tool edit summary/move reason carries
      "(via MCP)" when a custom one is supplied, exactly as designed in
      Task 7 — not just the defaults. **Confirmed live 2026-08-30** — same
      manual verification as the identical Phase 4.5 checklist item
      above; the behavior is shared code (`EditSummarySignature`), not
      duplicated per phase.
- [x] **`v0.8.0` tagged 2026-08-30, deliberately with the six items above
      still open** — explicit operator decision, not an oversight: none
      of `get-pages`, `get-recent-changes`, `get-links-here`,
      `compare-pages`, `parse-wikitext`-template-rendering, or `move-page`
      came up in this session's live testing (which focused on the
      file/delete/section/search tools), and the operator chose to tag
      anyway rather than block on a fresh verification pass over 0.7.0-era
      tools that were already unit/integration tested at the time. Still
      tracked here as real follow-up debt, not resolved by the tag.

## Phase 4.5 — Delete/undelete and file tools (0.7.5)

Decided 2026-08-27: reverse `PLAN.md`'s prior "deletion is deliberately out
of scope" posture as an explicit, deliberate choice — the wiki operator
now wants delete/undelete parity, gated by the same `Authority`/`WriteTool`
checks every other write tool already uses — and add the remaining
file-tool surface (`get-file`, `get-file-data`, plus four not-implemented
upload/update stubs for API-discovery parity). See
`docs/superpowers/plans/2026-08-27-phase4.5-delete-and-file-tools.md` for
the full plan.

- [x] **0.7.5 — not-implemented file-transfer stub tools:** `upload-file`,
      `upload-file-from-url`, `update-file`, `update-file-from-url` —
      registered for API-discovery parity with ProfessionalWiki's MCP
      server, each returning an error result when called. See
      `docs/superpowers/plans/2026-08-27-phase4.5-delete-and-file-tools.md`
      Task 1.
- [x] **0.7.5 — file read tools:**
  - [x] `get-file` — file metadata via `RepoGroup::findFile()`. See
        `docs/superpowers/plans/2026-08-27-phase4.5-delete-and-file-tools.md`
        Task 2.
  - [x] `get-file-data` — image content, the first tool in this codebase
        to return non-text content (`ToolResult::image()`). See
        `docs/superpowers/plans/2026-08-27-phase4.5-delete-and-file-tools.md`
        Task 3.
- [x] **0.7.5 — two write tools:** `delete-page` and `undelete-page`,
      gated the same way as `create-page`/`update-page`/`move-page`
      (`WriteTool` marker interface, `Authority`/`DeletePageFactory`/
      `UndeletePageFactory`). See
      `docs/superpowers/plans/2026-08-27-phase4.5-delete-and-file-tools.md`
      Tasks 4 and 5.
- [x] Documentation, the real tools/list-through-the-handler regression
      test updated to expect 24 tools, and the version bump to 0.7.5. See
      `docs/superpowers/plans/2026-08-27-phase4.5-delete-and-file-tools.md`
      Task 6.
- [ ] Once 0.7.5's tools are code-complete, unit/integration tested, and
      phpcs clean, tag **0.7.5** (beta, per the odd/even convention).
- [ ] Live-verify each new tool against the real wiki, then tag **0.8.0**
      (folded into the same combined verification pass as Phase 4's,
      since both are still awaiting their first live deployment).

### Manual verification for 0.7.5 -> 0.8.0, once deployed:

- [x] Deploy to the live host and run `php maintenance/update.php` —
      **done 2026-08-30**: previous live `extensions/Mcp` (0.7.0) backed up
      to `extensions/Mcp.backup-0.7.0` on the host, new tree shipped via
      `git archive super | ssh ... | tar -x` (tracked files only — the
      gitignored `docs/CREDENTIALS.md`, `mediawiki-core/`, and `vendor/`
      never touched the docroot), `php84 maintenance/update.php --quick`
      run by the operator (the sandboxed session's auto-mode classifier
      refused to run this one command itself). Live `extension.json` now
      reads `0.7.5`.
- [x] `tools/list` via a direct `curl` reports 24 tools with correct
      schemas — **confirmed live 2026-08-30**, all 24 names present
      including `delete-page`, `undelete-page`, `get-file`,
      `get-file-data`, and the four not-implemented stubs.
- [x] `get-file` against a real, existing file page returns accurate
      metadata — **confirmed live 2026-08-30** against
      `File:Alpha Centauri Logo.png`: 1631118 bytes, `image/png`,
      1408x768, correct upload timestamp.
- [x] `get-file-data` against a real image file returns viewable image
      content the client can render inline — **confirmed live
      2026-08-30** via direct `curl` against the same file: a
      `type: "image"` content block came back (not a text/error block),
      `isError: false`. Not yet confirmed through an actual MCP client's
      rendering, only that the server produced a well-formed image block.
- [x] **Bonus, not on the original list**: `get-page`'s new `maxBytes`
      cap and `update-page`'s new `section`/`mode` params shipped in the
      same 0.7.5 merge as the Phase 4.5 tools above — verified alongside
      them, live 2026-08-30, against the real 28625-byte `Timeline` page:
      default call truncates at 20000 bytes with the
      `[Content truncated to 20000 bytes]` marker; `maxBytes: 100000`
      returns the full page untruncated; `maxBytes: 500000` (above the
      100000 ceiling) is cleanly refused with
      `"maxBytes" cannot exceed 100000.` rather than silently clamped.
      `update-page`'s section/mode params not yet live-tested — needs
      authentication, see below.
- [x] **Bonus finding**: anonymous calls to `delete-page`, `undelete-page`,
      and the not-implemented file stubs (`upload-file` etc.) all return
      `"This tool requires authentication."` rather than reaching their
      own `execute()` — confirmed live 2026-08-30. This means a stub's own
      "Not implemented yet…" text is only reachable by an *authenticated*
      caller; anonymously, the `WriteTool` gate in `ToolsCallMethod`
      answers first for all eight write tools alike. Not a bug (still a
      clear, well-formed error either way), but worth knowing before
      trusting the item below as fully checked from an anonymous probe
      alone.
- [x] `delete-page` against a real disposable test page deletes it, then
      `undelete-page` restores it — confirm the page and its history are
      genuinely gone and genuinely restored, not just API-success
      responses. **Confirmed live 2026-08-30**, via the reconnected
      TIU_Wiki connector (authenticated, real OAuth session): `undelete-
      page` restored all four revisions (1113–1116) of a scratch page with
      history intact after `delete-page` removed it. Scratch page and its
      `MCP Move Test` subpage both cleaned up afterward via `delete-page`
      itself — the first Phase 3/4.5 verification session that didn't
      leave scratch content for manual cleanup.
- [x] `update-page`'s new `section`/`mode`/`removeSubsections` — not on
      the original checklist, but blocked alongside the items above and
      now confirmed live 2026-08-30 through the same authenticated
      session, on a fresh scratch page with real sections/subsections:
  - [x] The exact coercion trap flagged during schema review — a JSON-RPC
        client serializing `section` as the *string* `"4"` rather than an
        integer — is accepted and edits the right section (confirmed
        against ProfessionalWiki's Docker server rejecting the identical
        string 100% of the time against its `anyOf: [integer, "new"]`
        schema; this server's plain-integer-with-numeric-string-tolerance
        design, from the 428fee6 review fix, is the reason it doesn't).
  - [x] `mode: "append"` lands correctly.
  - [x] `removeSubsections`'s guard fires correctly and its error message
        names the at-risk subsections by title (e.g. "Section 1 (Alpha)
        currently has 2 nested subsections: Alpha One, Alpha Two...");
        passing the flag then completes the edit as intended, confirmed
        via diff.
  - [x] **Real-world payoff, not just a synthetic test**: used `section`
        to fix the stray-blank-line-at-a-section-boundary issue on the
        live 28625-byte `Timeline` page (the same page that motivated
        `maxBytes` in the first place) by replacing just section 2 — a
        5KB call instead of resending all 28KB. Result hashes
        byte-identical to the intended target. `Timeline` went from
        completely uneditable before this release to routinely editable
        in one call.
- [x] Confirm every new write-tool edit summary/reason carries
      "(via MCP)" when a custom one is supplied, exactly as designed in
      Phase 4 — not just the defaults. **Confirmed live 2026-08-30**
      (manual check). Follow-up: making the signature configurable — see
      the new item below.
- [x] Confirm calling any of `upload-file`, `upload-file-from-url`,
      `update-file`, `update-file-from-url` returns a clear
      not-implemented error rather than a silent failure or crash.
      **Confirmed live 2026-08-30**, both anonymous (auth-required) and
      authenticated (the real "Not implemented yet…" text).
- [x] **Two bugs surfaced by live testing over the actual MCP connector**
      (not caught by curl, since neither is visible from a raw JSON-RPC
      call in isolation) — **found and fixed 2026-08-30**:
  - [x] `serverInfo.version` in the `initialize` response was a hardcoded
        literal `'0.1.0'` in `InitializeMethod`, never wired to
        `extension.json`'s real `version` — it had been reporting `0.1.0`
        regardless of the actual deployed version since Phase 1. Fixed by
        threading a `serverVersion` string through
        `McpPostHandler` → `Dispatcher` → `InitializeMethod`'s
        constructors (same pattern as the existing
        `negotiatedProtocolVersion`/`oauthExtensionLoaded` params),
        resolved once in `McpPostHandler`'s constructor via
        `ExtensionRegistry::getInstance()->getAllThings()['Mcp']['version']`.
        Kept `InitializeMethod` itself free of any MediaWiki service
        dependency (a first attempt called `ExtensionRegistry` directly
        inside it, which broke `DispatcherTest`/unit-test coverage of that
        class — MediaWiki's unit-test harness hard-disables
        `ExtensionRegistry` access by design; only integration tests may
        touch it). New coverage:
        `DispatcherTest::testInitializeReportsTheServerVersionItWasConstructedWith`,
        `McpPostHandlerTest::testInitializeReportsTheConfiguredServerVersionNotAHardcodedOne`.
  - [x] Every tool now carries an `annotations` object in `tools/list`
        (`readOnlyHint`, and for write tools `destructiveHint`/
        `idempotentHint`, plus `openWorldHint` on every tool) per the MCP
        spec's `ToolAnnotations`, so clients can distinguish read-only
        tools from destructive ones without guessing from the
        description text. `readOnlyHint` is derived from the same
        `WriteTool` marker interface `ToolsCallMethod` already gates on;
        `destructiveHint`/`idempotentHint` are omitted entirely for read
        tools (meaningless when `readOnlyHint` is true, per spec) and
        default to the spec's own write-tool defaults
        (`destructiveHint: true`, `idempotentHint: false`) except for
        `create-page`, `move-page`, `undelete-page`, `upload-file`, and
        `upload-file-from-url` — none of which can destroy pre-existing
        data the way `update-page`/`delete-page`/`update-file`/
        `update-file-from-url` can. `openWorldHint` is `false` for every
        tool except `upload-file-from-url`/`update-file-from-url` (the
        only two that fetch an arbitrary caller-supplied URL rather than
        only ever touching the configured wiki). New coverage:
        `McpPostHandlerTest::testToolsListAnnotatesEveryToolWithReadOnlyAndOpenWorldHints`.
      Both fixed on `super`, tagged 0.7.6, and deployed live 2026-08-30
      (no schema/route changes, so `maintenance/update.php` wasn't needed
      this time) — confirmed via curl: `initialize` reports
      `serverInfo.version: "0.7.6"`, and `tools/list` carries the
      documented annotations on all 24 tools.
- [x] **Root-caused, 2026-08-30: why authentication looked stale
      immediately after this deploy.** Not transitory, and not an auth
      bug — the already-connected MCP client (TIU_Wiki) had cached the
      pre-deploy 16-tool list and kept using it until manually
      reconnected. This server declares `capabilities.tools.listChanged:
      false`, which tells a spec-compliant client the tool list is
      static for the life of the session and safe to cache indefinitely
      (see the Phase 1 field-test note above, where this was already
      identified as deliberate). Flipping that to `true` was considered
      and **rejected**: doing so would promise a `notifications/
      tools/list_changed` push this server can never actually send —
      `AGENTS.md`'s hard constraint #1 is "No SSE, no streaming, no
      long-lived connections... every request is one POST in, one JSON
      object out," so there is no channel to push an unsolicited
      notification down, session or no session. Advertising
      `listChanged: true` without the ability to honour it would be
      worse than the current honest `false` — a spec-compliant client
      might wait indefinitely for a notification that structurally
      cannot arrive. The real, permanent fix: **manually reconnect (or
      start a fresh session with) any MCP client after deploying a
      change that adds/removes/renames a tool** — added as a step below
      and should be treated as a standing part of every future deploy,
      not just this one. A second, independent live-testing session
      hit the same friction after the 0.7.6 deploy and re-proposed
      `listChanged: true` — asked directly whether that would at least
      let a client *pull* a fresh list without a full reconnect: no,
      confirmed — `listChanged` only ever governs whether the server
      pushes a notification; it doesn't gate or trigger a client's own
      `tools/list` calls, which are unauthenticated, ordinary requests a
      client can make at any time regardless of this flag's value. The
      reconnect requirement stays a client-side (TIU_Wiki) concern, not
      something this server's capabilities object can influence either
      way. Decision unchanged: stays `false`.
- [x] **`$wgMcpEditSummarySignature`, requested 2026-08-30 after live
      verification confirmed the existing hardcoded "(via MCP)" tag
      works** — makes the tag operator-configurable (e.g. `"via
      Claude"`) or disable-able entirely (empty string), rather than
      hardcoded per tool. New `includes/Tools/EditSummarySignature.php`
      value object (`append()`/`defaultFor()`/`describeDefault()`),
      injected into all five write tools (`create-page`, `update-page`,
      `move-page`, `delete-page`, `undelete-page`) from a single
      `McpPostHandler`-resolved instance; each tool's schema description
      for its summary/reason parameter now reflects the configured
      signature too, not just its runtime behavior. New coverage:
      `EditSummarySignatureTest` (unit) and
      `McpPostHandlerTest::testEditSummarySignatureConfigFlowsThroughToWriteToolSchemas`.
- [x] **`search-page` near-title-match, scoped and implemented 2026-08-30**
      (was logged as an optional idea, then scoped same-session): on the
      first page of results (`offset === 0`), `search-page` now also
      checks `MediaWiki\Search\TitleMatcher::getNearMatch()` (the same
      mechanism behind `srwhat=nearmatch` and the wiki's own search-box
      "go" behaviour) and lists that page first if the caller can read
      it, deduplicated against the full-text results below it. Bonus fix
      found while implementing: the tool previously returned a hard
      "Search is currently unavailable" error whenever the full-text
      backend was unavailable (e.g. SQLite without an FTS-backed
      `searchindex` table) even when a near-match existed — near-match is
      independent of the full-text backend, so it's no longer gated on it
      being up; the error is now reserved for when *neither* mechanism
      finds anything. Required adding `TitleMatcher` to the `/mcp/v0`
      route's injected `services` in `extension.json` (no schema/DB
      change, so no `maintenance/update.php` needed for this one either).
      New coverage: `tests/phpunit/integration/Tools/SearchPageToolTest.php`
      (previously had zero dedicated test coverage of any kind) —
      including a discovered environment quirk worth remembering:
      SQLite reporting the FTS3 *module* as compiled in
      (`getFulltextSearchModule()`) is not the same as this test DB's
      `searchindex` table actually being FTS-backed
      (`SearchSqlite::fulltextSearchSupported()` checks the table's own
      schema) — the dev sandbox here has the former but not the latter,
      so full-text-dependent test assertions must probe `searchText()`
      directly rather than infer availability from the module name.
- [x] `v0.8.0` tagged 2026-08-30 — see the matching entry in Phase 4's
      manual-verification section above for the (deliberate, tracked) gap
      this was tagged alongside.

## Phase 5 — Resources, skills, and a prompts stub (0.9.0 – 0.10.0)

Decided 2026-08-30, once this phase was scoped in detail: instead of the
`resources/*`-then-`prompts/*` split originally sketched below (one
namespace per minor version), all three new JSON-RPC method pairs ship
together as a single 0.9.0 — see
`docs/superpowers/specs/2026-08-30-phase5-resources-skills-prompts-design.md`
for the design and
`docs/superpowers/plans/2026-08-30-phase5-resources-skills-prompts.md` for
the eleven-task breakdown referenced below. The tool count is **unchanged**
by this whole phase (still 24) — these are new JSON-RPC *methods*, not new
tools.

- [x] **0.9.0 — `resources/*`:** expose wiki pages as MCP resources
      (read-only, distinct from the `get-page` tool — lets a client browse
      rather than call a tool per page).
  - [x] `ResourceContent`/`ResourceProvider`/`ResourceRegistry` — the read
        primitives `resources/list`/`resources/read` dispatch through. See
        Task 1.
  - [x] `ResourceFilterParser` — parses each `$wgMcpResourceFilters` entry
        (`"**"`, `"*"`, `"NamespaceName:*"`, or a tag name) into a page
        query. See Task 2.
  - [x] `WikiPageResourceProvider` — lists/reads `page://` resources
        filtered by `$wgMcpResourceFilters`. See Task 3.
  - [x] `resources/list` + `resources/read` wired end-to-end through
        `Dispatcher`/`McpPostHandler`. See Task 4.
  - [x] `{{#mcpresource:TagName}}` parser function — lets any wiki editor
        opt a page into the tag-based filter without touching config,
        defaulting to the tag "MCP Resource" when no name is given. See
        Task 5.
- [x] **0.9.0 — skills (`skill://` URIs, draft
      `io.modelcontextprotocol/skills` extension SEP):**
  - [x] `Skill` value object, hand-rolled frontmatter parsing,
        `SkillRegistry` — scans `skills/*/SKILL.md` at construction. See
        Task 6.
  - [x] Three bundled best-practice guides — `search-before-fetch`,
        `efficient-editing`, `write-tool-safety` — plus
        `SkillResourceProvider` so they're also readable via
        `resources/read`. See Task 7.
  - [x] `skills/list` + `skills/get` wired end-to-end. See Task 8.
- [x] **0.9.0 — `prompts/*` stub:** two hardcoded prompts
      (`summarize-page`, `research-topic`), no wiki-authoring mechanism —
      unlike `resources/*`'s page tagging and `skills/*`'s bundled
      directory, this phase does **not** add a `Prompts:` namespace or any
      other way for a wiki editor to author their own prompts; that stays
      deferred, exact design TBD if a future phase revisits it.
  - [x] `Prompt` interface, `PromptRegistry`, and the two stub prompt
        implementations. See Task 9.
  - [x] `prompts/list` + `prompts/get` wired end-to-end. See Task 10.
- [x] `initialize`'s `capabilities` now advertises `resources`, `prompts`,
      and the `io.modelcontextprotocol/skills` extension alongside the
      existing `tools` capability, plus an `instructions` field pointing a
      client at `skills/list`. Version bumped to 0.9.0. See Task 11.
- [x] Once 0.9.0's methods are code-complete, unit/integration tested, and
      phpcs clean, tag **0.9.0** (beta, per the odd/even convention). —
      confirmed 2026-08-31: `composer phpunit` (185/185), `composer
      phpunit:integration` (154, 1 known skip — see the Phase 4 full-text
      note above), and `composer test` (lint + minus-x + phpcs) all clean.
      Tagged `v0.9.0` at `50b3c1b`.
- [ ] Live-verify each new method against the real wiki, then tag
      **0.10.0**.
- [x] Retire the Podman container (the pre-extension way of connecting
      Claude Code to this wiki) once the above make it fully redundant. —
      disconnected and disabled 2026-08-31 (config kept around in case a
      future client needs it for a non-OAuth fallback). Its now-stale
      connector entry surfaced during this phase's live testing as a
      client-side echo — see the resolved note above.

### Manual verification for 0.9.0 -> 0.10.0, once deployed:

- [x] Deploy to the live host and run `php maintenance/update.php` — this
      phase *does* need it, unlike some past phases' pure-code changes:
      `i18n/Mcp.magic.php` registers a new magic word (`mcpresource`) via
      `ExtensionMessagesFiles`, and magic words come from the localisation
      cache, which isn't rebuilt until `update.php` runs. (`extension.json`'s
      new `Hooks`/`HookHandlers` entries for `ParserFirstCallInit` load on
      their own, like any other hook registration — it's specifically the
      magic word that forces this.) — **deployed 2026-08-31**: extension
      tree synced to `public_html/wiki/1.43/extensions/Mcp` via
      `tar`-over-`ssh` (no `rsync` client available locally; the prior
      deploy method of a plain file drop, not a git checkout, was
      unchanged), `extension.json` confirmed reading `0.9.0` live,
      `maintenance/update.php --quick` ran clean with no errors.
- [x] `tools/list` via a direct `curl` still reports the same 24 tools,
      unaffected by this phase. — confirmed 2026-08-31.
- [x] `resources/list` against the real wiki, under `$wgMcpResourceFilters`'s
      default `["MCP Resource"]`, returns only pages carrying
      `{{#mcpresource:}}` (or explicitly `{{#mcpresource:MCP Resource}}`) —
      `"MCP Resource"` is a tag name, not a content-namespace wildcard, so
      an untagged wiki will correctly show an empty list here. To see
      untagged content-namespace pages instead, set `$wgMcpResourceFilters`
      to include `"*"` or `"**"`. — confirmed 2026-08-31: returns `[]`, no
      page tagged yet (expected).
- [x] Add `{{#mcpresource:}}` to a real page and confirm it appears in
      `resources/list` (and is fetchable via `resources/read`) once the
      page is saved — the magic word itself needs `update.php` (see the
      first item above), but each individual page's tagging doesn't. —
      confirmed live 2026-08-31 via a real OAuth-authenticated write from
      a connected Claude session: created `Sandbox/MCP Resource Test`
      (revision 1118) with a bare `{{#mcpresource:}}`, confirmed it
      renders to nothing (a registration marker, not a renderer — verified
      against a control using an unregistered parser function, which
      passes through as literal text instead), then confirmed via direct
      JSON-RPC that it's the sole entry in `resources/list` and that
      `resources/read` returns its wikitext byte-identical to the saved
      source. Note the two different channels involved: step 2's
      `create-page` went through the real OAuth-authenticated connector
      (`whoami` confirmed `EvoGamer`, user ID 1); steps 3–7
      (`resources/list`/`read`, `prompts/list`/`get`) went through raw
      unauthenticated JSON-RPC `curl` from outside any connector (no
      `Authorization` header, no cookie — confirmed by calling `whoami`
      over that same channel and getting "Not authenticated (anonymous
      request)"), because the tested chat client doesn't surface MCP
      resources/prompts at all (see the prompts bullet below). So
      everything reported for `resources/*`/`prompts/*` in this exercise
      was under an anonymous `Authority`, not the OAuth grant. Also
      confirmed: anonymous `resources/list` and `resources/read` calls
      are correctly gated by `Authority::definitelyCan( 'read', $title )`
      in both `WikiPageResourceProvider::list()` and `::read()`
      (`includes/Resources/WikiPageResourceProvider.php:60,110`) — a
      restricted page would be filtered/denied the same way MediaWiki's
      own web UI would deny an anonymous visitor. This wiki has no
      read-restricted page to test against, so that specific claim is
      verified by code inspection, not by a live restricted-page probe —
      low priority to close further since it only matters once a
      restricted page also carries `{{#mcpresource:}}`. Kept as a
      permanent smoke-test fixture rather than deleted — it's the one
      real page proving `resources/list` does anything at all.
      `resources/templates/list` returns `-32601` (Method not found) —
      this is a legitimate optional MCP method this server never
      implements, not a bug; noted here so it isn't mistaken for one
      later.
- [x] **Anonymous write-tool regression check** (prompted by the above —
      not a pre-existing checklist item, added because the anonymous
      channel above turned out to reach `tools/list` too, and it lists
      all 24 tools including every write tool). Confirmed live
      2026-08-31: anonymous `tools/call` against all 5 live write tools
      (`create-page`, `update-page`, `delete-page`, `move-page`,
      `undelete-page`) and all 4 file-upload stubs was rejected with
      `"This tool requires authentication."` in every case. Auth is
      checked *before* existence: `delete-page`/`move-page`/`update-page`/
      `undelete-page` against nonexistent titles still returned the auth
      error rather than "page not found", so an anonymous caller can't
      use a write tool to probe whether a title exists. A forged
      `Authorization: Bearer` token got a flat `401` for both a write
      tool and `whoami` — no fallback to anonymous. Recent changes shows
      only the one legitimate edit (revision 1118) from this whole
      exercise; no anonymous write landed. No regression from Phase 4.5/5.
      Separately noted: the `401` (bad/forged token) response body is
      MediaWiki's own REST error shape (`createHttpError()`,
      `includes/Rest/McpPostHandler.php:354`), not a JSON-RPC envelope —
      this is the same, pre-existing, deliberate shape used for every
      HTTP-level rejection in this handler (400s included), not something
      Phase 5 changed or a bug to fix; a strict JSON-RPC-only client could
      choke on it, but that's an existing, known characteristic of Route
      B/C's auth-failure path, not new here.
- [x] `skills/list` visible via a direct `curl`, listing all three bundled
      skills (`search-before-fetch`, `efficient-editing`,
      `write-tool-safety`) with real descriptions. — confirmed 2026-08-31.
- [x] A real client (Claude Code) shows the two stub prompts
      (`summarize-page`, `research-topic`) as slash commands. — partially
      confirmed 2026-08-31: the tested client (a connected Claude chat
      session) only surfaces MCP *tools*, not `resources`/`prompts` — no
      slash-command UI at all for this connector type, so literal
      slash-command rendering stayed unverified through that client.
      Fell back to direct JSON-RPC against the same live endpoint instead:
      `prompts/list` returns both prompts with correct
      name/description/argument schema, and `prompts/get` for both
      (`{"title":"Sandbox/MCP Resource Test"}` and `{"topic":"Kheled"}`)
      returns a correctly-templated single user message with the argument
      properly substituted and quote-escaped. Protocol-level behavior is
      proven correct; whether a given client's UI renders that as an
      actual slash command is a client capability outside this
      extension's control, not something further code changes here can
      affect. Not re-tested against Claude Code itself (would need an
      interactive OAuth authorization to add this connector to a Claude
      Code session) — reopen this specific sub-check if that's ever done
      and it disagrees with the JSON-RPC result above.
- [x] Once all of the above pass, tag **0.10.0**. — see `v0.10.0` tag.

**Resolved, no action needed:** the test client also showed a second,
unrelated `mediawiki` MCP connector (27 tools incl.
`add-wiki`/`oauth-status`) — the old pre-extension Podman container's
connector entry, failing since the container was disabled. Follow-up with
the client confirmed this was a stale in-client server-list echo, not a
live registration — it clears on that client's next restart. Not this
repo's concern either way (client-side state, not server config).

## Phase 6 — Gallery release (1.0.0)

- [ ] Assess the whole codebase according to the official best practice at
      `https://www.mediawiki.org/wiki/Best_practices_for_extensions`
- [ ] Prepare and publish the extension to the MediaWiki extension gallery
      as **1.0.0** — the first release meant for operators other than this
      wiki.
- [ ] `README.md` install/config story independent of this specific host.
- [ ] `LICENSE`/`i18n` completeness check.
- [ ] Confirm the extension's behavior — especially Route B vs Route C
      auto-detection — makes sense on a wiki this project's author doesn't
      control.

## Open questions (settle before Phase 1)

- [x] Does 20i's WAF pass JSON-RPC POST bodies to `/rest.php/mcp/v0`?
      — Probed against `probe.php` in the docroot (not the real route yet,
      since that doesn't exist until Phase 1 code lands); passed cleanly.
      **Re-confirmed against the actual `/rest.php/mcp/v0` route
      2026-08-24**: `200 OK` with a valid JSON-RPC response. Not blocked.
- [x] ~~Is the request-headers beta available on the Claude plan in use?~~ —
      moot: this wiki uses Route C (OAuth) instead of Route B, for reasons
      unrelated to Claude-side header support — see Phase 3.
- [ ] Restrict the endpoint to content namespaces, or allowlist in config?
- [x] Per-user attribution for edits, or a single service identity? —
      **decided: per-user**, via Route C (whichever wiki user authorizes the
      OAuth consumer acts as themselves). Route B (installs without
      `Extension:OAuth`) keeps its single-service-identity model.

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
- [ ] **After any deploy that adds, removes, or renames a tool: manually
      reconnect every already-connected MCP client** (toggle the
      connector off/on, or start a fresh session) — added 2026-08-30
      after the tool count changed live and TIU_Wiki kept serving its
      stale pre-deploy 16-tool list until reconnected. This server
      cannot push `notifications/tools/list_changed` (no SSE/long-lived
      connections, see `AGENTS.md`'s hard constraints), so a connected
      client has no way to learn the list changed on its own — see the
      Phase 4.5 verification section above for the full root-cause.
