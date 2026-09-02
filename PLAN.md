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

**On this extension's minimal message surface:** `i18n/en.json` has
exactly one real message key (`mcp-desc`, the `Special:Version`
description), already mirrored 1:1 in `qqq.json`. This is deliberate,
not incomplete: nearly everything else a caller sees — tool names,
tool/parameter descriptions, JSON-RPC error text — is MCP protocol
content consumed by an LLM client, not wiki UI chrome rendered to a
human visitor, so `wfMessage()`'s translation machinery doesn't apply to
it the way it would to a normal extension's interface strings. `mcp-desc`
is the one genuine exception, since `Special:Version` *is* rendered wiki
UI. See `docs/superpowers/specs/2026-08-31-phase6-gallery-release-design.md`
§3.3 for the full reasoning.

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

**2026-08-31 correction:** the "writes impossible" cons item above stated
intent, not enforcement — Phase 3's `WriteTool` gate
(`ToolsCallMethod::handle()`) checked only `Authority::isRegistered()`,
which a registered user's ordinary cookie session satisfies just as well
as Route B or Route C's explicit credentials. Route A was therefore
capable of writes all along for any logged-in user, with no CSRF
protection: `McpPostHandler` never overrides `Handler::
requireSafeAgainstCsrf()` (framework default `false`), and Route B's
custom bearer token isn't a registered `SessionProvider` the framework
gate could safely apply to anyway (flipping it on would reject every
Route B request before this extension's own auth logic even runs — see
`docs/superpowers/specs/2026-08-31-phase6-gallery-release-design.md`
§3.1 for the full analysis). Fixed by re-establishing this section's
original intent explicitly in code: `AuthenticationOutcome` now carries
an `isExplicitlyAuthenticated` flag alongside the `Authority`, `false`
for both of Route A's fallback paths and `true` for Route B/C, and
`ToolsCallMethod`'s `WriteTool` gate requires it. Route A stays exactly
as capable for reads as this section always intended — only the
accidental write capability is closed.

### Route B — static bearer via a shared secret (shipped 0.5.0; installs without Extension:OAuth only)

A single shared secret (`$wgMcpBearerToken`) mapped to one configured service
account (`$wgMcpServiceUsername`). Simple, no OAuth machinery, works on any
MediaWiki install. **Live-verified working on installs without
`Extension:OAuth`** (this project's own unit/integration suite exercises it
with no OAuth extension present at all). **Does not work on this wiki** — see
Route C below for why, and `docs/superpowers/specs/2026-08-25-oauth-route-c-design.md`
for the full account. `McpPostHandler` auto-detects via
`ExtensionRegistry::isLoaded('OAuth')` and uses this route only when the
extension isn't loaded; `$wgMcpBearerToken` is otherwise inert.

- **Pros:** trivial server side; enables writes; no OAuth machinery; keeps
  working for any operator who installs this extension on a wiki without
  `Extension:OAuth`.
- **Cons:** one shared credential, so no per-user attribution. Anthropic's
  request-headers beta (letting Claude itself send a custom `Authorization`
  header from its connector UI) turned out unnecessary to chase further —
  operators can set the header via any client capable of custom headers, and
  this wiki's own situation made Route C the priority instead.

### Route C — proper OAuth 2.1 via Extension:OAuth (Phase 3, shipping 0.5.5 → verify as 0.6.0)

This wiki already has Extension:OAuth 1.1.0, which provides the hard parts:
`/rest.php/oauth2/authorize`, `/rest.php/oauth2/access_token`,
authorization-code grant, PKCE (S256), public clients, refresh tokens, and
`/rest.php/oauth2/resource/profile`. Bearer tokens it issues authenticate
`rest.php` requests, so the MCP route gets a real `Authority` — and per-user:
whichever wiki user authorizes the consumer acts as themselves, not a shared
service account.

**Why this is now Route C's role rather than a fallback:** live testing found
that `Extension:OAuth`'s `SessionProvider` intercepts *any*
`Authorization: Bearer` header — including Route B's unrelated shared secret —
and on failing to validate it as a real OAuth2 token, still installs itself as
the active session provider with `getAllowedUserRights()` returning `[]`. That
MediaWiki core mechanism caps *every* permission check for the whole request
(not just the ambient session user) to that empty set, which is why Route B's
correctly-matched bearer token and correctly-permissioned service account
still got refused — see the Phase 3 section above for the full root-cause
trail. The two schemes cannot coexist on one wiki; on any wiki with
`Extension:OAuth` loaded, Route C must be used instead of Route B.

What Extension:OAuth does **not** provide, and this extension adds:

1. `/.well-known/oauth-protected-resource` (RFC 9728) — a REST route, built
   dynamically from `$wgServer`/`$wgScriptPath` config rather than a static
   file, so it can't drift from the real endpoint URL.
2. `/.well-known/oauth-authorization-server` (RFC 8414) — same approach,
   pointing at the two `oauth2/*` endpoints above, advertising
   `"code_challenge_methods_supported": ["S256"]`.
3. A `401` response carrying `WWW-Authenticate: Bearer realm="mcp",
   resource_metadata="<url>"` pointing at document 1. Fires specifically when
   the session provider is OAuth's but the resolved Authority is anonymous —
   i.e. a failed/invalid OAuth2 token — so a bad token gets a clean 401
   instead of a confusing tool-level permission error. A genuinely anonymous
   request with no OAuth attempt at all is unaffected: Route A's existing
   behavior (anonymous reads work, anonymous writes get refused at the tool
   level) stays exactly as it is.
4. **Dynamic Client Registration (RFC 7591) is absent** — confirmed by
   reading `Extension:OAuth`'s `RestRoutes`: its `/oauth2/client` endpoint
   requires an already-authenticated wiki *cookie* session (it's the REST
   form of `Special:OAuthConsumerRegistration/propose`), so it can't be
   called anonymously by a client the way RFC 7591 envisions. Sidestep it as
   originally planned: register one consumer manually at
   `Special:OAuthConsumerRegistration/propose/oauth2` and enter its client
   ID/secret in Claude's *Advanced settings*.

Verify early that 20i serves `/.well-known/` from your docroot; some hosts
intercept that path for ACME validation.

**Never** accept a Claude-supplied token and forward it to another API without
validating it was issued for this server — the spec forbids token passthrough.
Derive `Authority` from the token's user and run every tool as that user (this
now happens automatically: `Extension:OAuth`'s own `SessionProvider` already
resolves `$this->getAuthority()` to the correct per-user identity before our
code runs).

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
Both set `needsWriteAccess()` and go through `Authority` permission checks
and `$wgRateLimits`. `move-page` is planned for Phase 4 (tool parity).
Deletion was initially deliberately out of scope — see Phase 3's "Manual
verification" notes in `TODO.md` for the live-testing finding that
motivated that call — but was reversed as an explicit decision in Phase
4.5: `delete-page`/`undelete-page` ship gated by the same
`Authority`/`WriteTool` checks as every other write tool, with no
additional safety net beyond that — see
`docs/superpowers/plans/2026-08-27-phase4.5-delete-and-file-tools.md`.

**v3 (tool parity with [ProfessionalWiki/mediawiki-mcp-server](https://github.com/ProfessionalWiki/mediawiki-mcp-server),
Phase 4):** that server is the de facto reference MCP implementation for
MediaWiki, and parity with its core (non-extension-dependent) tool set is a
deliberate goal — see Phase 4 below for the read/write split and what's
excluded as not applicable to this extension's architecture.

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

Route B (shared bearer token) and `update-page`/`create-page` shipped as
0.5.0 — code-complete, unit/integration tested, but **live verification found
Route B fundamentally incompatible with this wiki**: `Extension:OAuth` is
loaded here for its own OAuth2 support, and its `SessionProvider` intercepts
*any* `Authorization: Bearer` header, regardless of whether the token is a
real OAuth2 access token. On a validation failure it still installs itself as
the active session provider with empty `getAllowedUserRights()` — a MediaWiki
core mechanism that caps *every* permission check for the whole request, not
just the ambient session user, to that empty set. So our own bearer token
never reaches `RequestAuthenticator` in a meaningful way that matters: even
once matched, MCPBot's real, correct group rights (`edit`, `createpage`) get
silently zeroed out by OAuth's failed-token session. Root-caused 2026-08-25
via live instrumentation (a temporary diagnostic build of `CreatePageTool`,
reverted) plus reading `Extension:OAuth`'s actual `SessionProvider.php` on the
host. See `docs/superpowers/specs/2026-08-25-oauth-route-c-design.md` for the
full design.

**Decision:** rather than fight the header collision, use the wiki's
already-installed `Extension:OAuth` (1.1.0) as Route C — real OAuth 2.1,
per-user attribution (whichever wiki user authorizes the consumer acts as
themselves; no single shared service account), reusing the extension's
existing `/rest.php/oauth2/{authorize,access_token,resource}` endpoints. Our
own two `.well-known` discovery documents and the `401`/`WWW-Authenticate`
challenge still need building — `Extension:OAuth` 1.1.0 doesn't serve RFC
8414/9728 discovery itself (confirmed by reading its `extension.json`'s
`RestRoutes`). `McpPostHandler` auto-detects which route applies via
`ExtensionRegistry::isLoaded('OAuth')`: Route B stays fully intact and
documented for installs *without* `Extension:OAuth`; on installs *with* it,
`$wgMcpBearerToken` becomes inert and the ambient OAuth-resolved Authority is
used directly, with a `401` on a detected failed-OAuth-token request (session
provider is OAuth's, but the resolved Authority is anonymous).

**Versioning:** this OAuth work ships as **0.5.5** (code-complete, not yet
live-verified — an odd point release, since 0.5.0 already claimed the odd
minor slot and its own live verification failed). Once the real
`/oauth2/authorize` → `/oauth2/access_token` → MCP round trip is verified live
against this wiki, tag **0.6.0**.

**Exit criteria:** an anonymous request to a write tool is refused; a real
OAuth-authenticated user edits as themselves and appears in the wiki's
history with correct attribution; a request bearing an invalid OAuth2 token
gets a clean `401` rather than a confusing tool-level permission error.

### Phase 4 — Tool parity with ProfessionalWiki's MCP server (0.7.0 – 0.8.0)

`ProfessionalWiki/mediawiki-mcp-server` is the de facto reference MCP
implementation for MediaWiki, and closing the gap with its core tool set is
a deliberate goal, decided 2026-08-26. Its tool set splits three ways:

- **Not applicable to this extension's architecture:** `add-wiki`,
  `remove-wiki`, `list-wikis`, `oauth-status`, `oauth-logout`. That server is
  a multi-wiki *client* that authenticates outward to wikis it connects to;
  this extension is the opposite — an in-process extension that *is* the
  wiki and *is* the OAuth resource server (Route C). No analog needed.
- **Extension-dependent ("advanced"), explicitly deferred past this phase:**
  everything under its `tools/extensions/` directory — Wikibase,
  SemanticMediaWiki, Cargo, and similar tools that only make sense when that
  specific optional MediaWiki extension is installed. Revisit once this
  phase's core parity work is done and there's a concrete wiki that needs
  one of these.
- **Core gap this phase closes:**
  - **0.7.0 — read tools:** `get-site-info`, `get-pages` (batch form of
    `get-page`), `get-recent-changes`, `get-links-here`, `compare-pages`,
    `parse-wikitext`, `whoami` (confirms which wiki user a Route C OAuth
    token resolved to — directly useful after the attribution findings in
    Phase 3's live testing). All read-only, same shape and permission model
    as the existing six read tools.
  - **0.7.0 — one write tool:** `move-page`, gated the same way as
    `create-page`/`update-page` (`WriteTool` marker interface,
    `Authority::isRegistered()`).
  - **Explicitly deferred past 0.8.0, scoped later:** file tools
    (`get-file`, `get-file-data`, `upload-file`, `upload-file-from-url`,
    `update-file`, `update-file-from-url` — binary handling over MCP is a
    materially bigger scope than the rest of this phase) and
    `delete-page`/`undelete-page`, both originally deferred here. `get-file`,
    `get-file-data`, `delete-page`, and `undelete-page` shipped in Phase 4.5
    instead of staying deferred — see the reversed "v2" note above. What
    remains deferred (past 1.0.0): non-image file types, and real
    implementations of `upload-file`, `upload-file-from-url`, `update-file`,
    and `update-file-from-url` (registered as of Phase 4.5 for
    API-discovery parity only — each returns an error result when called).

**Versioning:** 0.7.0 code-complete (odd, beta) → live-verify against the
real wiki → 0.8.0 (even), per the existing convention.

### Phase 5 — Resources and prompts (0.9.0 – 0.10.0)

- **0.9.0 — `resources/*`:** expose wiki pages as MCP resources (read-only,
  distinct from the `get-page` tool — lets a client browse/subscribe rather
  than call a tool per page).
- **0.10.0 — `prompts/*`:** define a `Prompts:` namespace in the wiki itself,
  so wiki editors (not just extension developers) can author reusable prompt
  templates as ordinary wiki pages; the extension surfaces them via MCP's
  `prompts/list`/`prompts/get`. Exact page-to-template mapping and templating
  syntax TBD when this phase is scoped in detail.
- Retire the Podman container (the pre-extension way of connecting Claude
  Code to this wiki) once the above make it fully redundant.

Each of these is its own code-complete-then-live-verified pair under the
existing odd/even convention (e.g. 0.9.0 code-complete → verify → next even
tag), scoped in detail when Phase 4 (0.8.0) is done. Version numbers here are
provisional — they shift if Phase 4 ends up split across more than one
odd/even pair.

### Phase 6 — Gallery release (1.0.0)

Prepare and publish the extension to the MediaWiki extension gallery
(`https://www.mediawiki.org/wiki/Special:ExtensionDistributor` / the
extension registry) as **1.0.0** — the first release meant for operators
other than this wiki. Needs: a proper `README.md` install/config story
independent of this specific host, a real version of `LICENSE`/`i18n`
completeness check, and confirming the extension's behavior (especially
Route B vs Route C auto-detection) makes sense on a wiki this project's
author doesn't control.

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
