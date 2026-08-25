# Route C (OAuth 2.1) Design — 0.5.5

**Status:** approved design, not yet implemented. See `TODO.md`'s Phase 3
section for the live checklist and `PLAN.md` §5/§7 for how this fits the
project's overall authentication strategy and phased delivery plan.

## 1. Problem

0.5.0 shipped Route B (`$wgMcpBearerToken`/`$wgMcpServiceUsername`, a shared
secret mapped to one service account) and the `create-page`/`update-page`
write tools, unit/integration tested. Live verification against
`wiki.example` on 2026-08-25 found Route B **does not work on this
wiki**, despite the token matching and the mapped service account
(`MCPBot`) genuinely holding the required `edit`/`createpage` rights
(confirmed via the wiki's own `action=query&list=users` API and via a
successful manual browser login and edit).

### Root cause

This wiki has `Extension:OAuth` (1.1.0) loaded for its own OAuth2 support.
`Extension\OAuth\SessionProvider::provideSessionInfo()` inspects every
incoming request via `ResourceServer::isOAuth2Request( $request )`, which
matches on the mere presence of an `Authorization: Bearer` header — not on
whether the token is actually a valid OAuth2 access token. Once matched, it
attempts to verify the token as an OAuth2 access token; our Route B token is
not one, so verification throws and `provideSessionInfo()` returns a
"bogus" `SessionInfo` (the class's own docblock: "we want to make sure to
fail the request when OAuth headers are present but invalid, this takes the
somewhat unusual step of returning a bogus SessionInfo and then hooking
`ApiBeforeMain` to throw a fatal exception after MediaWiki is ready to
handle it"). That planned fatal only fires under the classic `action=api.php`
entry point (via the `ApiBeforeMain` hook); it does not fire for a REST
route like ours, so execution continues with this bogus session actually
installed as the active one.

`SessionProvider::getAllowedUserRights( SessionBackend $backend )` returns
`$data['rights']` from the session's provider metadata, or `[]` if that
metadata is absent — which it is, for the bogus session. This is not an
OAuth-specific check on "the OAuth user's rights" — `getAllowedUserRights()`
is a MediaWiki **core** `SessionProvider` mechanism
(`MediaWiki\Session\SessionProvider`) that, when a provider defines it,
intersects the *effective rights of any user checked during the request*
with that provider's returned set, for as long as that provider's session is
the active one. So the empty-array return degrades permission checks for the
**entire request** — not just the ambient/session user MediaWiki resolves for
`RequestContext::getMain()`, but also our own explicitly-constructed `MCPBot`
`Authority` (built via `UserFactory::newFromName()` inside
`RequestAuthenticator`), because `PermissionManager`'s checks run against
whatever the active session's rights ceiling is, regardless of which `User`
object is being evaluated.

This was confirmed via three independent pieces of evidence (2026-08-25,
approved by the site operator before any live changes):

1. A throwaway maintenance script (`php maintenance/McpDebugAuth.php`,
   deleted after use) that resolved `MCPBot` via `UserFactory::newFromName()`
   exactly as `RequestAuthenticator` does, and called
   `authorizeWrite( 'edit', ..., $status )` directly — outside of any real
   HTTP request context. Result: `true`, no block, no rate limit, no
   messages. This proved the account and its rights were fine in isolation.
2. A temporary diagnostic build of `CreatePageTool.php` (backed up before
   deploying, reverted immediately after — the live file was verified
   byte-identical to the pre-diagnostic version afterward) that passed a
   real `PermissionStatus` into `authorizeWrite()` instead of discarding it,
   and included its contents in the tool's error response. Live result:
   `messages: ["badaccess-groups", "nocreate-loggedin"]`,
   `sessionProvider: "MediaWiki\\Extension\\OAuth\\SessionProvider"`,
   `ambientMainUserIsAnon: true`. `nocreate-loggedin` is set only by
   `PermissionManager::checkQuickPermissions()`'s `action === 'create'`
   branch, when `userHasRight( $user, 'createpage' )` is false — a
   direct, hook-free rights check, which only makes sense if the effective
   rights available during this specific request were capped below what
   `MCPBot`'s own groups grant.
3. Reading `Extension:OAuth`'s actual `SessionProvider.php` on the host (not
   present in this repo's local `mediawiki-core/` checkout, since it's a
   separate extension) confirmed the exact mechanism in the paragraph above.

No production code was changed by this investigation. The instrumented
`CreatePageTool.php` was deployed via SSH, exercised, and reverted from a
backup within the same session; checksums were verified equal afterward.

### Why Route B can't simply be "fixed"

The collision happens in MediaWiki's own request bootstrap, before
`McpPostHandler::execute()` ever runs — `SessionManager` establishes the
active session (and therefore the active `getAllowedUserRights()` ceiling)
for *every* registered `SessionProvider`, independent of whether our
extension's code ever reads the header itself. There is no way for
`RequestAuthenticator` to "get to the header first." The two schemes
structurally cannot share the `Authorization: Bearer` header namespace on a
wiki with `Extension:OAuth` loaded.

## 2. Decision

Implement Route C using the wiki's already-installed `Extension:OAuth`
(1.1.0) rather than working around the collision. This also resolves
PLAN.md's open question #4 (per-user vs. shared-service attribution) in
favor of **per-user**: whichever wiki user completes the OAuth authorization
flow acts as themselves for MCP write tools, with no separate service
account concept for this route.

Route B is **not removed**. It remains the correct, working, tested
mechanism for any MediaWiki install of this extension that does *not* have
`Extension:OAuth` loaded — that's the common case for a generic install,
and this wiki's specific collision is not evidence Route B's own code is
wrong. `McpPostHandler` auto-detects which route applies per-request via
`ExtensionRegistry::getInstance()->isLoaded( 'OAuth' )`: the two schemes are
mutually exclusive *per wiki*, chosen automatically, never both active for
the same request.

## 3. Architecture

### 3.1 Authentication flow

`McpPostHandler::execute()`'s existing line:

```php
$authority = $this->requestAuthenticator->authenticate( $bearerHeader, $this->getAuthority() );
```

becomes:

```php
$authority = ExtensionRegistry::getInstance()->isLoaded( 'OAuth' )
    ? $this->resolveOAuthAuthority()
    : $this->requestAuthenticator->authenticate( $bearerHeader, $this->getAuthority() );
```

`resolveOAuthAuthority()` (new private method on `McpPostHandler`):

```php
private function resolveOAuthAuthority(): ?Authority {
    $authority = $this->getAuthority();
    $provider = $this->getSession()->getProvider();

    $isOAuthSession = class_exists( '\MediaWiki\Extension\OAuth\SessionProvider' )
        && $provider instanceof \MediaWiki\Extension\OAuth\SessionProvider;

    if ( $isOAuthSession && !$authority->isRegistered() ) {
        // OAuth's own SessionProvider is active but resolved no real user —
        // a failed/invalid/expired OAuth2 token. Signal the caller to 401,
        // rather than let a degraded-rights anonymous session fall through
        // to a confusing tool-level permission error.
        return null;
    }

    // Either a real OAuth-authenticated user, or a genuinely anonymous
    // request with no OAuth attempt at all — Route A behaviour applies
    // unchanged in the latter case (reads work, writes get refused at the
    // WriteTool/isRegistered() gate that already exists).
    return $authority;
}
```

`null` is already `McpPostHandler`'s existing signal for "authentication
failed" — the caller code path is unchanged from Route B's:

```php
if ( $authority === null ) {
    $response = $this->httpErrorResponse( 401, 'Invalid bearer token' );
    $response->setHeader( 'WWW-Authenticate', 'Bearer realm="mcp"' );
    return $response;
}
```

The `401` body message ("Invalid bearer token") and the `WWW-Authenticate`
header both need a small, route-agnostic update — see §3.3.

**No changes needed to `RequestAuthenticator`, `CreatePageTool`,
`UpdatePageTool`, or the `WriteTool` gating in `ToolsCallMethod`.** All of
them already operate purely on "an `Authority`," never on which route
produced it. This is the payoff of `authorizeWrite()`/`isRegistered()` being
the only things tools and the dispatcher touch.

`class_exists()` guards the reference to `Extension:OAuth`'s class so this
extension keeps loading correctly (and Route B keeps working) on any install
that doesn't have `Extension:OAuth` present at all — `isLoaded('OAuth')`
already short-circuits `resolveOAuthAuthority()` from ever being called in
that case, but the `class_exists()` guard is what keeps the *file* free of a
hard class reference to an optional dependency.

### 3.2 Discovery endpoints (new)

Confirmed by reading `Extension:OAuth`'s `extension.json`: it registers
`/oauth2/{authorize,access_token,resource/{type},client,client/{client_key}/reset_secret}`
but no `.well-known` discovery documents. This extension adds two new REST
routes:

**`GET /.well-known/oauth-protected-resource`** (RFC 9728) — new handler,
e.g. `includes/Rest/OAuthProtectedResourceHandler.php`. Built dynamically
from `MainConfig` (`$wgServer`, `$wgScriptPath`), not a static file:

```json
{
  "resource": "https://<wiki>/rest.php/mcp/v0",
  "authorization_servers": ["https://<wiki>"]
}
```

**`GET /.well-known/oauth-authorization-server`** (RFC 8414) — new handler,
e.g. `includes/Rest/OAuthAuthorizationServerHandler.php`. Also
config-driven:

```json
{
  "issuer": "https://<wiki>",
  "authorization_endpoint": "https://<wiki>/rest.php/oauth2/authorize",
  "token_endpoint": "https://<wiki>/rest.php/oauth2/access_token",
  "code_challenge_methods_supported": ["S256"],
  "response_types_supported": ["code"],
  "grant_types_supported": ["authorization_code", "refresh_token"]
}
```

Exact field list to be finalized against the MCP spec's OAuth discovery
requirements and RFC 8414's `REQUIRED`/`RECOMMENDED` fields during
implementation planning — the shape above is the minimum needed for a
spec-compliant client to complete the flow, not necessarily the final list.

Both routes are unauthenticated `GET`s (`needsReadAccess(): false`,
matching the MCP endpoint's own pattern), registered in `extension.json`'s
`RestRoutes` alongside the existing `/mcp/v0` entry.

### 3.3 401 challenge

"Invalid bearer token" is Route B's own wording and doesn't fit an OAuth2
token; the body message becomes the route-agnostic "Authentication failed"
for both the OAuth-failure branch and Route B's existing wrong-token branch.

The `WWW-Authenticate` header gains a `resource_metadata` parameter pointing
at §3.2's first document, so a spec-compliant client can self-bootstrap the
whole discovery chain from a single `401`:

```
WWW-Authenticate: Bearer realm="mcp", resource_metadata="https://<wiki>/.well-known/oauth-protected-resource"
```

This applies to both the new OAuth-failure 401 and Route B's existing
wrong-token 401 — since the two routes are mutually exclusive per wiki, a
client only ever sees whichever one is actually active, so sharing the same
response shape is a simplification, not a design fork.

### 3.4 Consumer registration

Unchanged from `PLAN.md`'s original Route C scoping, now confirmed rather
than assumed: `Extension:OAuth`'s `/oauth2/client` REST route
(`RequestClient` handler) requires an already-authenticated wiki **cookie**
session — it's the REST form of `Special:OAuthConsumerRegistration/propose`,
not anonymous RFC 7591 dynamic client registration. A human operator
registers one consumer manually via
`Special:OAuthConsumerRegistration/propose/oauth2` and enters the resulting
client ID/secret into Claude's custom connector "Advanced settings." This is
a one-time manual step per Claude account wanting to use write tools, not
something this extension's code needs to automate.

## 4. Error handling

| Scenario | Behavior |
|---|---|
| No `Authorization` header, `Extension:OAuth` loaded | `resolveOAuthAuthority()` returns the ambient (anonymous) `Authority` — Route A unchanged: reads work, writes refused at the tool level with the existing "requires authentication" message. |
| Valid OAuth2 token, `Extension:OAuth` loaded | OAuth's own `SessionProvider` resolves a real registered `Authority` before our code runs; `resolveOAuthAuthority()` returns it as-is. Write tools run `authorizeWrite()` against that real user's real permissions and the OAuth consumer's granted scopes. |
| Invalid/expired/garbage `Authorization: Bearer` value, `Extension:OAuth` loaded | OAuth's `SessionProvider` engages (matches on header presence, per §1), fails validation, installs a degraded-rights bogus session; `resolveOAuthAuthority()` detects `isOAuthSession && !isRegistered()` and returns `null` → clean `401` + `WWW-Authenticate` with `resource_metadata`. |
| `Extension:OAuth` not loaded | Route B's existing `RequestAuthenticator` path, entirely unchanged. |

All four rows are exercised by unit tests (see §5) using
`ExtensionRegistry`'s test-mode override for the "is OAuth loaded" branch,
so the suite doesn't need the real `Extension:OAuth` installed to cover the
logic — only the live manual-verification pass (`TODO.md`) needs the real
extension and a real consumer.

## 5. Testing

- **Unit:** `McpPostHandlerTest` gains cases for `resolveOAuthAuthority()`'s
  three branches (real OAuth user, failed-OAuth anonymous, OAuth not loaded
  falls through to the existing Route B tests unchanged) using
  `ExtensionRegistry::markLoaded()`/mocked `Session`/`SessionProvider` — no
  real `Extension:OAuth` needed in the test environment (matches this
  project's existing pattern of not vendoring `Extension:OAuth` locally).
- **Integration:** new tests for the two `.well-known` handlers' JSON shape
  and that they read from `MainConfig` rather than hardcoding a host.
- **Live (manual, this wiki only):** the full checklist in `TODO.md`'s
  "Manual verification for 0.5.5" section — register a real consumer,
  confirm discovery documents, confirm the invalid-token 401, complete a
  real authorization-code + PKCE round trip as a real (non-`MCPBot`) wiki
  user, confirm attribution, confirm `tools/list` still advertises 8 tools,
  clean up test content.

## 6. Out of scope for 0.5.5

- Route D / any further auth mechanism.
- Automating OAuth consumer registration (confirmed impossible without a
  wiki cookie session — see §3.4).
- Phase 4/5 work (`resources/*`, `prompts/*`, gallery release) — tracked
  separately in `PLAN.md`/`TODO.md`, not part of this spec.
