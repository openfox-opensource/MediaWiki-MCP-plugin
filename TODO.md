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

- [ ] Extension skeleton (`extension.json`, autoloading, i18n) — done
- [ ] JSON-RPC dispatcher (`includes/Protocol/`)
- [ ] `McpPostHandler` (`includes/Rest/`) — POST only, GET → 405
- [ ] `initialize`, `notifications/initialized`, `ping`, `tools/list`, `tools/call`
- [ ] Tools: `get-page`, `search-page`, `search-page-by-prefix`,
      `get-page-history`, `get-revision`, `get-category-members`
- [ ] Register route at `/mcp/v0`
- [ ] `npx @modelcontextprotocol/inspector --cli <url> --method tools/list` passes
- [ ] `initialize` → `tools/list` → `tools/call get-page` succeed from the
      Claude mobile app
- [ ] Every tool returns well under 10 seconds

## Phase 2 — Hardening

- [ ] Rate limiting
- [ ] Response-size caps and pagination
- [ ] Structured logging to a dedicated channel
- [ ] `Cache-Control: no-store` on all MCP responses
- [ ] Origin allowlist (no `Origin` → allow; present + unrecognised → 403)
- [ ] i18n messages for all user-facing strings
- [ ] phpcs clean (`composer test`)
- [ ] PHPUnit coverage of the dispatcher's error paths (`-32700`, `-32600`,
      `-32601`, `-32602`, `-32603`)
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
