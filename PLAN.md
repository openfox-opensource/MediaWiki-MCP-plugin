# Extension:Mcp — Implementation Plan

An MCP Streamable HTTP endpoint served in-process by MediaWiki, so that
`wiki.example` is usable as a Claude connector from the web and
mobile apps, with no Node.js, no container, and no laptop involved.

**Status:** planning. Nothing built yet.
**Target host:** 20i shared hosting (UK), MediaWiki 1.43.1 LTS, PHP 8.4.24 (fpm-fcgi).

---

## 1. The problem in one paragraph

The ProfessionalWiki Node.js MCP server works fine, but it runs on a laptop.
Claude on a phone cannot spawn a local process, and neither can claude.ai, so
`mcp-remote`-style proxying — the usual escape hatch for self-hosters — is
unavailable. The endpoint must therefore be *remote*: a publicly reachable
HTTPS URL that Claude connects to directly. The wiki is already a publicly
reachable HTTPS PHP application. Putting the MCP endpoint inside it removes the
second process entirely, which on shared hosting is not merely elegant but
mandatory, since 20i does not permit daemons.

## 2. Constraints, and what each one forecloses

| Constraint | Verified? | Consequence for the design |
|---|---|---|
| No Node.js on 20i shared hosting | Yes — 20i docs | ProfessionalWiki server cannot be hosted here. |
| No long-running daemons on 20i shared | Yes — 20i docs | No ReactPHP/Swoole/Amp. Request-scoped PHP only. |
| MediaWiki 1.43 buffers REST responses before emission | Yes | **No SSE.** Single JSON response per POST. |
| ModSecurity WAF in front of the site | **Yes — probed 2026-08-23.** A JSON-RPC-shaped POST to `probe.php` in the docroot returned `200` with the body echoed intact; not blocked. | No WAF whitelist needed. Phase 1 unblocked. |
| `max_execution_time` capped on shared plans | **Yes — probed 2026-08-23: `300s`.** `memory_limit=128M`, `post_max_size=128M`, `upload_max_filesize=128M`. More generous than assumed. | Still keep every tool fast and paginated — the client-side ~60s ceiling below is the binding constraint, not this. |
| Claude request timeout ≈ 60 s to first byte | Yes | Paginate aggressively; this is now the tighter of the two limits. |
| Composer availability on the host | Yes, over SSH — web-PHP (PHP-FPM) may run under a different `PATH`, so this doesn't guarantee `exec()` from a web request could reach it | Ship the extension dependency-free so it doesn't matter either way. |
| Wiki content is publicly readable | Yes — verified anonymously | Read-only tools leak nothing new. Auth deferrable. |
| Site is fronted by a CDN (StackCDN) | Yes — probed 2026-08-23, `x-provided-by: StackCDN`, `x-cdn-cache-status: MISS` | The CDN passed the POST and its `Cache-Control: no-store` response header through untouched. Section 4's "send `no-store` on every MCP response" requirement is confirmed sufficient — no extra CDN-bypass config needed. |

### On upgrading MediaWiki

**Build on 1.43 now; plan a 1.47 migration for 2027.**

- 1.43 is the current LTS, supported until **December 2027**.
- 1.44, 1.45 and 1.46 are one-year non-LTS releases carrying breaking internal
  API changes. Skip them.
- **1.47 is the next LTS, expected around December 2026** — roughly four months
  out — and will be supported for about three years from release.
- Nothing in any later release adds response streaming or OAuth discovery
  metadata, so no upgrade unblocks anything in this plan.

The one-year LTS overlap means there is no deadline pressure: ship on 1.43, then
migrate at leisure during 2027. To keep that migration cheap, confine all
MediaWiki coupling to `includes/Rest/` and avoid APIs already deprecated in 1.43
(notably `getBodyValidator()`), which may well be removed by 1.47.

**PHP note:** stay on **8.4**. 1.43.0 originally declared PHP >=8.1 and <8.4,
so 8.4 was out of range at release; the branch has since had 8.4 (and some 8.5)
fixes backported, and MediaWiki CI has tested merges against 8.3/8.4/8.5 since
around April 2026. 8.4 on 1.43.x is therefore sound today.

Do **not** move to 8.5 for this project. Nothing in 8.5 assists a JSON-RPC
dispatcher, and it is the least-tested PHP version against an older LTS branch —
an unnecessary extra variable while debugging Phase 0 WAF behaviour. Change the
runtime, if ever, only after the endpoint is working.

## 3. Architecture

```
Claude (web / iOS / Android)
        │  HTTPS POST, JSON-RPC 2.0 body
        ▼
  20i edge  ─── ModSecurity (probe this!)
        ▼
  /rest.php/mcp/v0        ← MediaWiki REST route, registered by Extension:Mcp
        ▼
  McpPostHandler (MediaWiki\Rest\Handler)
        ▼
  Dispatcher  →  ToolRegistry  →  Tool implementations
                                        ▼
                          MediaWikiServices (in-process):
                          RevisionLookup, SearchEngineFactory,
                          WikiPageFactory, ParserOutputAccess…
```

No HTTP hop to `api.php`. No credentials to store. Tools call MediaWiki's own
service layer directly and inherit its permission model.

**Endpoint URL** (script path is `/`):
`https://wiki.example/rest.php/mcp/v0`

## 4. Protocol decisions

| Decision | Value | Rationale |
|---|---|---|
| Protocol version advertised | `2025-06-18` | Broadest current client support; JSON-only responses explicitly permitted. |
| Transport | Streamable HTTP, POST only | The only thing MW 1.43 can physically emit. |
| Response to POST | `Content-Type: application/json`, one JSON-RPC object | Spec-legal alternative to opening an SSE stream. |
| Response to GET | `405 Method Not Allowed` | Spec's explicit "no SSE stream at this endpoint" branch. |
| Sessions | None. No `Mcp-Session-Id` | Sessions are optional; statelessness matches PHP-FPM exactly. |
| Notifications / responses posted by client | `202 Accepted`, empty body | Required by spec. |
| `MCP-Protocol-Version` header | Honoured; unknown value → `400` | Assume `2025-03-26` if absent, per spec. |
| Batching | Not supported | Removed in 2025-06-18. |
| Methods implemented | `initialize`, `notifications/initialized`, `ping`, `tools/list`, `tools/call` | Minimum conformant set. Add `resources/*` later if wanted. |
| Cache headers | `Cache-Control: no-store` | Avoid any edge caching of tool results. |

**Origin handling.** A remote connector is server-to-server, so there is
normally no `Origin` header. Policy: allow requests with no `Origin`; reject
with `403` any request whose `Origin` is present and not on a configurable
allowlist. This preserves the spec's DNS-rebinding protection without breaking
the legitimate case.

**Forward compatibility.** `2026-07-28` removes the initialize handshake and
sessions entirely and adds `server/discover`. Structure the dispatcher so
protocol-version-specific behaviour lives in one place, not scattered through
the tool code.

## 5. Authentication strategy

Three viable routes, in the order they should be attempted. This is the part of
the project most likely to change under you, so build so that swapping routes is
a configuration change, not a rewrite.

### Route A — no auth, read-only (Phase 1 target)

The wiki is public. A read-only MCP endpoint therefore discloses nothing that
`curl` would not already return. Anthropic's connector docs list OAuth as
*optional* when adding a custom connector on Free/Pro/Max plans: enter the URL,
click Add.

- **Pros:** works today, zero auth code, immediately usable on phone and web.
- **Cons:** unauthenticated public endpoint invites abuse; no per-user identity;
  writes impossible. The org-managed Team/Enterprise connector flow reportedly
  assumes OAuth and may fail (anthropics/claude-ai-mcp#402) — irrelevant on an
  individual plan.
- **Mitigations:** hard rate limit per IP; strict result-size caps; read-only
  tools only; log every call.

### Route B — static bearer via Claude's request-headers beta

Anthropic documents a **Request headers** section in the Add custom connector
dialog accepting an allowlisted set of header names including `authorization`.
Enter `Bearer <token>` (scheme included — Claude sends the value verbatim).
Currently in beta and rolled out gradually; requires contacting Anthropic.

- **Pros:** trivial server side — compare against a secret in `LocalSettings.php`;
  enables writes; no OAuth machinery.
- **Cons:** availability not guaranteed to your account; one shared credential,
  so no per-user attribution.

### Route C — proper OAuth 2.1 via Extension:OAuth (Phase 3)

You already have Extension:OAuth 1.1.0, which provides the hard parts:
`/rest.php/oauth2/authorize`, `/rest.php/oauth2/access_token`,
authorization-code grant, PKCE (S256), public clients, refresh tokens, and
`/rest.php/oauth2/resource/profile`. Bearer tokens it issues authenticate
`rest.php` requests, so the MCP route gets a real `Authority`.

What it does **not** provide, and you must add:

1. `/.well-known/oauth-protected-resource` (RFC 9728) — static JSON or a REST route.
2. `/.well-known/oauth-authorization-server` (RFC 8414) — pointing at the two
   `oauth2/*` endpoints above, advertising `"code_challenge_methods_supported": ["S256"]`.
3. A `401` response carrying `WWW-Authenticate` with the resource-metadata URL.
4. **Dynamic Client Registration (RFC 7591) is absent** — sidestep it by
   registering one consumer at `Special:OAuthConsumerRegistration/propose/oauth2`
   and entering its client ID/secret in Claude's *Advanced settings*.

Verify early that 20i serves `/.well-known/` from your docroot; some hosts
intercept that path for ACME validation.

**Never** accept a Claude-supplied token and forward it to another API without
validating it was issued for this server — the spec forbids token passthrough.
Derive `Authority` from the token's user and run every tool as that user.

## 6. Tool surface

Keep it small. Claude's tool-selection accuracy degrades past roughly 30–50
tools, and long lists get truncated. Tool names must be ≤64 characters (an
Anthropic API limit, stricter than the spec's 128).

Mirror ProfessionalWiki's names where behaviour matches, so muscle memory and
existing prompts survive the migration.

**v1 (read-only):**

| Tool | Purpose | Notes |
|---|---|---|
| `get-page` | Fetch wikitext (and optionally rendered HTML) of a page | Hard cap on bytes; offer `section` param |
| `search-page` | Full-text search | Use `SearchEngineFactory`; paginate |
| `search-page-by-prefix` | Title prefix search | Cheap; good for disambiguation |
| `get-page-history` | Recent revisions of a page | Limit default 10 |
| `get-revision` | A specific revision by ID | |
| `get-category-members` | Pages in a category | Paginate |

**v2 (write, gated behind Route B or C):** `update-page`, `create-page`.
Both set `needsWriteAccess()` and go through `Authority` permission checks and
`$wgRateLimits`. Deletion and moves are deliberately out of scope.

Treat all page content returned to Claude as untrusted input — it is an obvious
prompt-injection vector, and your own wiki is the thing writing it.

## 7. Phased delivery

### Phase 0 — Host reality check (half a day, do this first)

Before writing a line of extension code, prove the host will cooperate.

1. Drop a throwaway `probe.php` in the docroot that echoes
   `file_get_contents('php://input')` as JSON. `curl -X POST` a JSON-RPC-shaped
   body at it. **If ModSecurity 403s it, everything downstream is moot** —
   contact 20i support for a whitelist before proceeding.
2. Record actual `max_execution_time`, `memory_limit`, and `post_max_size`.
3. Confirm a file at `/.well-known/test.json` is served (needed for Phase 3).
4. Confirm `php maintenance/update.php` can be run (SSH or scheduled task).
5. Confirm whether Composer is available. If not, dev tooling runs locally only.

**Exit criteria:** JSON POST round-trips through the WAF; limits documented.
**Met 2026-08-23** for items 1–3 and 5 (WAF pass-through, limits, `.well-known/`,
Composer). Item 4 (`maintenance/update.php`) assumed OK — other extensions
have been installed on this host before, which requires it to work — but
not independently re-verified this session. Re-check it actually runs
before deploying Extension:Mcp; see `TODO.md`'s Deployment checklist.

### Phase 1 — Read-only MCP endpoint, no auth (the useful milestone)

Build the extension skeleton, the JSON-RPC dispatcher, the five read tools, and
the GET-405 route. Register at `/mcp/v0`. Add to Claude as a custom connector by
URL alone.

**Exit criteria:**
- `npx @modelcontextprotocol/inspector --cli <url> --method tools/list` passes
  (run from the laptop, not the host).
- `initialize` → `tools/list` → `tools/call get-page` all succeed from the Claude
  **mobile app**. That is the whole point of the project; test it explicitly.
- Every tool returns in well under 10 seconds.

### Phase 2 — Hardening

Rate limiting, response-size caps and pagination, structured logging to a
dedicated channel, `Cache-Control: no-store`, Origin allowlist, i18n messages,
phpcs clean, PHPUnit coverage of the dispatcher's error paths.

**Exit criteria:** malformed input produces correct JSON-RPC error codes
(`-32700`, `-32600`, `-32601`, `-32602`, `-32603`) rather than PHP fatals; a
10,000-page category does not blow `memory_limit`.

### Phase 3 — Authentication and write tools

Attempt Route B first (ask Anthropic about the request-headers beta — it is a
day's work versus a fortnight). If unavailable, implement Route C: the two
`.well-known` documents, the `401`/`WWW-Authenticate` challenge, and a
manually-registered OAuth consumer. Then add `update-page` and `create-page`
running as the authenticated user.

**Exit criteria:** an anonymous request to a write tool is refused; an
authenticated one edits as the correct user and appears in the wiki's history
with that attribution.

### Phase 4 — Optional

Retire the Podman container. Consider `resources/*` for exposing wiki pages as
MCP resources, and `prompts/*` for TIU-specific templates. Consider publishing
the extension — nothing like it appears to exist, and MediaWiki operators will
want it.

## 8. Risk register

| Risk | Likelihood | Impact | Response |
|---|---|---|---|
| ModSecurity blocks JSON POSTs | Medium | Fatal | Phase 0 probe; support whitelist |
| Claude drops support for authless remote connectors | Medium | High | Keep Route B/C swappable from day one |
| Request-headers beta unavailable to your account | High | Medium | Fall back to Route C |
| Shared-host execution limit trips on a slow search | Medium | Medium | Cap result sizes; paginate; time-box tool bodies |
| 20i intercepts `/.well-known/` | Medium | Medium (Phase 3 only) | Verify in Phase 0; fall back to a REST route + rewrite |
| MCP spec revision churn | High | Low | Version-specific logic isolated in the dispatcher |
| Anthropic egress IPs blocked by 20i bot protection | Low | Fatal | Check access logs after first connect attempt |

## 9. Open questions to settle before Phase 1

1. Does 20i's WAF pass JSON-RPC POST bodies to `/rest.php/mcp/v0`? *(Phase 0)*
2. Is the request-headers beta available on your Claude plan? *(ask Anthropic)*
3. Should the endpoint expose Draft/private namespaces at all, or restrict
   itself to content namespaces? *(recommend: allowlist namespaces in config)*
4. Do you want per-user attribution for edits, or is a single service identity
   acceptable? *(determines Route B vs Route C)*
