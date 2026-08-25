# Phase 3 — Authentication and Write Tools Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let an authenticated caller create and update wiki pages through the
MCP endpoint, while every unauthenticated caller keeps the exact read-only
behaviour Phases 1–2 already shipped.

**Architecture:** A new `RequestAuthenticator` service turns a
`Authorization: Bearer <token>` header into the wiki's configured
service-account `Authority` (Route B from `PLAN.md` §5), or passes the
ordinary anonymous session `Authority` through unchanged when no header is
present. `McpPostHandler` calls it once per request instead of using
`$this->getAuthority()` directly. Two new tools, `create-page` and
`update-page`, implement a `WriteTool` marker interface; `ToolsCallMethod`
refuses to call any `WriteTool` unless the resolved `Authority` is
`isRegistered()` — true only for the Route B service account today, and,
with zero further changes to this code, for a real logged-in user once
Route C (OAuth, `PLAN.md` §5 Route C) lands later, since MediaWiki's own
session system would then already be supplying a registered `Authority` by
the time `McpPostHandler` calls `getAuthority()`.

**Tech Stack:** PHP 8.4, MediaWiki 1.43 LTS REST/`PageUpdater`/`Authority`
APIs, PHPUnit (unit + `@group Database` integration tests), no new runtime
dependencies.

**Spec:** [`PLAN.md`](../../../PLAN.md) (architecture, §5 Authentication
strategy, §6 Tool surface, §7 Phase 3), [`TODO.md`](../../../TODO.md)
(Phase 3 checklist), [`AGENTS.md`](../../../AGENTS.md) (hard constraints and
API notes this plan must not violate).

## Global Constraints

- PHP >= 8.4, MediaWiki >= 1.43.0 — do not use APIs added after 1.43
  (`AGENTS.md`).
- No runtime Composer dependencies; dev dependencies (phpcs, phpunit) only
  (`AGENTS.md`).
- No SSE, no streaming, no long-lived connections — every request is one
  POST in, one JSON object out (`AGENTS.md`).
- Tool names <= 64 characters (`AGENTS.md`; `create-page` and `update-page`
  both comfortably clear this).
- Never accept a client-supplied token and forward it elsewhere; derive an
  `Authority` from the token's own configured identity and run every tool as
  that `Authority`, never a privileged one (`PLAN.md` §5, `AGENTS.md`
  Security).
- Every tool must keep respecting `Authority` permission checks; no tool
  bypasses `$wgRateLimits` (`AGENTS.md` Security) — enforced here via
  `Authority::authorizeWrite()`, which is the permission-check method that
  actually records rate-limit hits, unlike `definitelyCan()`.
- Tool descriptions are part of the trust boundary; treat edits to them with
  the same scrutiny as code (`AGENTS.md` Security).
- Protocol-version-specific behaviour stays inside `includes/Protocol/`
  (`AGENTS.md`) — this plan adds no such behaviour, so nothing in
  `includes/Protocol/ProtocolVersion.php` changes.
- i18n: tool names/descriptions and JSON-RPC strings are protocol strings,
  never translated (`AGENTS.md` Style). This plan adds no new user-facing
  string, so `i18n/en.json` and `i18n/qqq.json` are unchanged — matching the
  precedent already recorded in `TODO.md`'s Phase 2 section.
- Commits use conventional prefixes and reference the phase
  (`AGENTS.md` Commits). Never commit `LocalSettings.php` fragments, tokens,
  or secrets.

## Scope note: Route B only, Route C deferred

`PLAN.md` §5 lists three auth routes and says to attempt them "in the order
they should be attempted": Route B (static bearer token) first, Route C
(full OAuth 2.1 via Extension:OAuth) only if Route B turns out unavailable.
`TODO.md`'s Phase 3 checklist still has its first item unchecked — "Ask
Anthropic whether the request-headers beta (Route B) is available" — which
is an external, non-code action nobody has taken yet.

This plan implements Route B plus the write tools it unlocks, and
deliberately **does not** implement Route C. Reasons:

1. Route B and Route C are independent subsystems (different auth
   mechanisms achieving the same `Authority`-resolution goal) — exactly the
   kind of split `writing-plans` calls for when a spec bundles more than one
   independent piece of work into one phase.
2. Route C requires the two `.well-known` RFC documents, a `401`/
   `WWW-Authenticate` challenge shaped differently from Route B's, and a
   manually-registered OAuth consumer (`PLAN.md` §5 Route C) — real design
   decisions of their own that are premature to lock in before knowing
   whether Route B's beta header support is even available on this Claude
   plan.
3. Route B's server-side code works regardless of that beta's
   availability — a MediaWiki-side bearer check is meaningful and testable
   today; it is only *Claude's ability to send the header* that depends on
   the beta. Shipping Route B now is not wasted work either way.
4. The write tools and the `WriteTool` gate this plan builds are
   auth-mechanism-agnostic (they key off `Authority::isRegistered()|`, not
   "was this a bearer request") — so Route C, whenever it lands, is a
   separate follow-up plan that changes nothing in `includes/Tools/` or
   `includes/Protocol/`.

If Route B's beta turns out unavailable, write a new
`docs/superpowers/plans/<date>-phase3-oauth.md` for Route C at that point;
nothing in this plan needs to be undone first.

---

## Task 1: `RequestAuthenticator` — Route B bearer-token resolution

**Files:**
- Create: `includes/Auth/RequestAuthenticator.php`
- Create: `includes/ServiceWiring.php`
- Modify: `extension.json`
- Test: `tests/phpunit/unit/Auth/RequestAuthenticatorTest.php`

**Interfaces:**
- Consumes: `Config::get( string $name ): mixed` (core), `UserFactory::newFromName( string $name ): ?User` (core), `User::isRegistered(): bool` (core, via the `Authority`/`UserIdentity` interfaces `User` implements).
- Produces: `RequestAuthenticator::authenticate( ?string $authorizationHeader, Authority $fallback ): ?Authority` — `$fallback` back unchanged when Route B is unconfigured or no header is present; the resolved service-account `Authority` when a valid bearer token is presented; `null` when a header is present but invalid (caller must treat this as "reject with 401", never as "fall back to anonymous"). Registered as the MediaWiki service `Mcp.RequestAuthenticator`, consumed by Task 2.

- [ ] **Step 1: Write the failing unit test**

Create `tests/phpunit/unit/Auth/RequestAuthenticatorTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Auth;

use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\Mcp\Auth\RequestAuthenticator;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Auth\RequestAuthenticator
 */
class RequestAuthenticatorTest extends MediaWikiUnitTestCase {

	private function newAuthenticator(
		string $token,
		string $serviceUsername,
		?UserFactory $userFactory = null
	): RequestAuthenticator {
		$config = new HashConfig( [
			'McpBearerToken' => $token,
			'McpServiceUsername' => $serviceUsername,
		] );
		return new RequestAuthenticator( $config, $userFactory ?? $this->createMock( UserFactory::class ) );
	}

	private function fallback(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Anonymous' ), [] );
	}

	public function testDisabledTokenAlwaysReturnsFallback(): void {
		$authenticator = $this->newAuthenticator( '', '' );
		$fallback = $this->fallback();

		$this->assertSame( $fallback, $authenticator->authenticate( 'Bearer anything', $fallback ) );
		$this->assertSame( $fallback, $authenticator->authenticate( null, $fallback ) );
	}

	public function testNoHeaderReturnsFallback(): void {
		$authenticator = $this->newAuthenticator( 'secret', 'McpBot' );
		$fallback = $this->fallback();

		$this->assertSame( $fallback, $authenticator->authenticate( null, $fallback ) );
		$this->assertSame( $fallback, $authenticator->authenticate( '', $fallback ) );
	}

	public function testMalformedHeaderIsRejected(): void {
		$authenticator = $this->newAuthenticator( 'secret', 'McpBot' );
		$this->assertNull( $authenticator->authenticate( 'secret', $this->fallback() ) );
		$this->assertNull( $authenticator->authenticate( 'Basic secret', $this->fallback() ) );
	}

	public function testWrongTokenIsRejected(): void {
		$authenticator = $this->newAuthenticator( 'secret', 'McpBot' );
		$this->assertNull( $authenticator->authenticate( 'Bearer wrong', $this->fallback() ) );
	}

	public function testCorrectTokenWithMisconfiguredServiceUsernameIsRejected(): void {
		$authenticator = $this->newAuthenticator( 'secret', '' );
		$this->assertNull( $authenticator->authenticate( 'Bearer secret', $this->fallback() ) );
	}

	public function testCorrectTokenWithUnknownServiceUserIsRejected(): void {
		$userFactory = $this->createMock( UserFactory::class );
		$userFactory->method( 'newFromName' )->willReturn( null );
		$authenticator = $this->newAuthenticator( 'secret', 'GhostUser', $userFactory );

		$this->assertNull( $authenticator->authenticate( 'Bearer secret', $this->fallback() ) );
	}

	public function testCorrectTokenWithUnregisteredServiceUserIsRejected(): void {
		$unregistered = $this->createMock( User::class );
		$unregistered->method( 'isRegistered' )->willReturn( false );
		$userFactory = $this->createMock( UserFactory::class );
		$userFactory->method( 'newFromName' )->willReturn( $unregistered );
		$authenticator = $this->newAuthenticator( 'secret', 'GhostUser', $userFactory );

		$this->assertNull( $authenticator->authenticate( 'Bearer secret', $this->fallback() ) );
	}

	public function testCorrectTokenWithValidServiceUserReturnsThatAuthority(): void {
		$serviceUser = $this->createMock( User::class );
		$serviceUser->method( 'isRegistered' )->willReturn( true );
		$userFactory = $this->createMock( UserFactory::class );
		$userFactory->method( 'newFromName' )->with( 'McpBot' )->willReturn( $serviceUser );
		$authenticator = $this->newAuthenticator( 'secret', 'McpBot', $userFactory );

		$this->assertSame( $serviceUser, $authenticator->authenticate( 'Bearer secret', $this->fallback() ) );
	}

	public function testCaseInsensitiveBearerScheme(): void {
		$serviceUser = $this->createMock( User::class );
		$serviceUser->method( 'isRegistered' )->willReturn( true );
		$userFactory = $this->createMock( UserFactory::class );
		$userFactory->method( 'newFromName' )->willReturn( $serviceUser );
		$authenticator = $this->newAuthenticator( 'secret', 'McpBot', $userFactory );

		$this->assertSame( $serviceUser, $authenticator->authenticate( 'bearer secret', $this->fallback() ) );
	}
}
```

- [ ] **Step 2: Run the test to verify it fails**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Auth/RequestAuthenticatorTest.php
```

Expected: fatal error / autoload failure — `MediaWiki\Extension\Mcp\Auth\RequestAuthenticator` does not exist yet.

- [ ] **Step 3: Verify the exact `Authority`/`UserFactory` signatures against the real core checkout**

Before writing the implementation, confirm these against
`mediawiki-core/includes/`, per this project's established practice of
checking API usage against the real source rather than memory (see
`TODO.md`'s Phase 1 note — this caught 3 real bugs the same way):

```bash
grep -n "function isRegistered\|function newFromName" mediawiki-core/includes/user/User.php mediawiki-core/includes/User/UserFactory.php
```

Confirm `User implements Authority` (directly or via a trait/interface
chain) and that `UserFactory::newFromName( string $name, $validate = 'valid' ): ?User`
exists with that return type. Fix Step 4 below if anything differs.

- [ ] **Step 4: Write the minimal implementation**

Create `includes/Auth/RequestAuthenticator.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Auth;

use Config;
use MediaWiki\Permissions\Authority;
use MediaWiki\User\UserFactory;

/**
 * Resolves the effective Authority for an MCP request from its Authorization
 * header — Route B (PLAN.md §5): a single shared-secret bearer token mapped
 * to one configured service-account Authority. Route A (no header) passes
 * the caller's ordinary session Authority through unchanged.
 *
 * Returning null means the header was present but invalid — the caller
 * (McpPostHandler) must reject the request with 401, not silently fall back
 * to anonymous, so a misconfigured or expired token is visible rather than
 * quietly downgrading to a read-only session.
 */
final class RequestAuthenticator {

	private Config $config;
	private UserFactory $userFactory;

	public function __construct( Config $config, UserFactory $userFactory ) {
		$this->config = $config;
		$this->userFactory = $userFactory;
	}

	public function authenticate( ?string $authorizationHeader, Authority $fallback ): ?Authority {
		$configuredToken = $this->config->get( 'McpBearerToken' );
		if ( !is_string( $configuredToken ) || $configuredToken === '' ) {
			// Route B not configured: bearer auth is off, ignore any header.
			return $fallback;
		}

		if ( $authorizationHeader === null || $authorizationHeader === '' ) {
			return $fallback;
		}

		if ( !preg_match( '/^Bearer\s+(.+)$/i', $authorizationHeader, $matches ) ) {
			return null;
		}

		if ( !hash_equals( $configuredToken, $matches[1] ) ) {
			return null;
		}

		$serviceUsername = $this->config->get( 'McpServiceUsername' );
		if ( !is_string( $serviceUsername ) || $serviceUsername === '' ) {
			return null;
		}

		$serviceUser = $this->userFactory->newFromName( $serviceUsername );
		if ( $serviceUser === null || !$serviceUser->isRegistered() ) {
			return null;
		}

		return $serviceUser;
	}
}
```

Create `includes/ServiceWiring.php`:

```php
<?php

declare( strict_types = 1 );

use MediaWiki\Extension\Mcp\Auth\RequestAuthenticator;
use MediaWiki\MediaWikiServices;

return [
	'Mcp.RequestAuthenticator' => static function ( MediaWikiServices $services ): RequestAuthenticator {
		return new RequestAuthenticator(
			$services->getMainConfig(),
			$services->getUserFactory()
		);
	},
];
```

In `extension.json`, add a top-level key (after `"MessagesDirs"`, before
`"RestRoutes"`):

```json
	"ServiceWiringFiles": [
		"includes/ServiceWiring.php"
	],
```

And add two entries inside the existing `"config"` object, alongside
`McpAllowedOrigins`/`McpRateLimit`/`McpRateLimitWindow`:

```json
		"McpBearerToken": {
			"value": "",
			"description": "Shared-secret bearer token for Route B authentication (PLAN.md §5). Empty (default) disables bearer auth entirely — any Authorization header is ignored and requests fall back to Route A's anonymous Authority. Never commit a real value; set it in LocalSettings.php."
		},
		"McpServiceUsername": {
			"value": "",
			"description": "Wiki username that authenticated bearer requests act as. Must name an existing registered account. Required for McpBearerToken to have any effect."
		}
```

- [ ] **Step 5: Run the test to verify it passes**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Auth/RequestAuthenticatorTest.php
```

Expected: PASS, 9/9 (8 written tests plus PHPUnit's `@covers`-validity
check).

- [ ] **Step 6: phpcs/lint clean**

```bash
composer test
```

Expected: 0 errors.

- [ ] **Step 7: Commit**

```bash
git add includes/Auth/RequestAuthenticator.php includes/ServiceWiring.php extension.json \
  tests/phpunit/unit/Auth/RequestAuthenticatorTest.php
git commit -m "feat: add RequestAuthenticator for Route B bearer auth (Phase 3)"
```

---

## Task 2: Wire `RequestAuthenticator` into `McpPostHandler`

**Files:**
- Modify: `includes/Rest/McpPostHandler.php`
- Modify: `extension.json`
- Test: `tests/phpunit/unit/Rest/McpPostHandlerTest.php`

**Interfaces:**
- Consumes: `RequestAuthenticator::authenticate()` from Task 1; core `WikiPageFactory` service (needed by Task 4/5's tools, wired here since it's the same constructor/registry touch point).
- Produces: `McpPostHandler` now dispatches with the Route-B-resolved `Authority` instead of the raw session `Authority`, and returns `401` + `WWW-Authenticate: Bearer realm="mcp"` for an invalid bearer token. `McpPostHandler::buildToolRegistry()` gains a `WikiPageFactory` parameter to inject into Task 4/5's tools.

- [ ] **Step 1: Write the failing unit tests**

In `tests/phpunit/unit/Rest/McpPostHandlerTest.php`, add these imports
alongside the existing ones (after `use MediaWiki\Extension\Mcp\Rest\McpPostHandler;`):

```php
use MediaWiki\Extension\Mcp\Auth\RequestAuthenticator;
use MediaWiki\User\UserFactory;
```

Replace the `newHandler()` helper (currently lines 26–46) with:

```php
	private function newHandler(
		array $configOverrides = [],
		?HashBagOStuff $cache = null,
		?LoggerInterface $logger = null,
		?RequestAuthenticator $requestAuthenticator = null
	): McpPostHandler {
		$config = new HashConfig( $configOverrides + [
			'McpAllowedOrigins' => [],
			'McpRateLimit' => 3,
			'McpRateLimitWindow' => 60,
			'McpBearerToken' => '',
			'McpServiceUsername' => '',
		] );

		return new McpPostHandler(
			$this->createMock( \MediaWiki\Revision\RevisionLookup::class ),
			$this->createMock( \SearchEngineFactory::class ),
			$this->createMock( \MediaWiki\Title\TitleFactory::class ),
			$config,
			$this->createMock( IConnectionProvider::class ),
			$cache ?? new HashBagOStuff(),
			$this->createMock( \MediaWiki\Page\WikiPageFactory::class ),
			$requestAuthenticator ?? new RequestAuthenticator( $config, $this->createMock( UserFactory::class ) ),
			$logger
		);
	}
```

Update the two tests that construct `McpPostHandler` directly
(`testSuccessfulPingIsLogged` and `testOversizedRequestIsLoggedAndRejectedWith413`)
so each `new McpPostHandler( ... )` call gains the same two new arguments in
the same positions, e.g. `testSuccessfulPingIsLogged`'s constructor call
becomes:

```php
		$handler = new McpPostHandler(
			$this->createMock( \MediaWiki\Revision\RevisionLookup::class ),
			$this->createMock( \SearchEngineFactory::class ),
			$this->createMock( \MediaWiki\Title\TitleFactory::class ),
			new HashConfig( [
				'McpAllowedOrigins' => [],
				'McpRateLimit' => 0,
				'McpRateLimitWindow' => 60,
				'McpBearerToken' => '',
				'McpServiceUsername' => '',
			] ),
			$this->createMock( IConnectionProvider::class ),
			new HashBagOStuff(),
			$this->createMock( \MediaWiki\Page\WikiPageFactory::class ),
			new RequestAuthenticator(
				new HashConfig( [ 'McpBearerToken' => '', 'McpServiceUsername' => '' ] ),
				$this->createMock( UserFactory::class )
			),
			$logger
		);
```

(apply the same shape to `testOversizedRequestIsLoggedAndRejectedWith413`).

Then add two new test methods at the end of the class, before the closing
`}`:

```php
	public function testValidBearerTokenReachesDispatcherAsServiceUser(): void {
		$serviceUser = $this->createMock( \MediaWiki\User\User::class );
		$serviceUser->method( 'isRegistered' )->willReturn( true );
		$userFactory = $this->createMock( UserFactory::class );
		$userFactory->method( 'newFromName' )->with( 'McpBot' )->willReturn( $serviceUser );

		$config = new HashConfig( [
			'McpAllowedOrigins' => [],
			'McpRateLimit' => 0,
			'McpRateLimitWindow' => 60,
			'McpBearerToken' => 'secret-token',
			'McpServiceUsername' => 'McpBot',
		] );
		$authenticator = new RequestAuthenticator( $config, $userFactory );

		$request = new RequestData( [
			'method' => 'POST',
			'headers' => [
				'Content-Type' => 'application/json',
				'Authorization' => 'Bearer secret-token',
			],
			'bodyContents' => json_encode( [ 'jsonrpc' => '2.0', 'method' => 'ping', 'id' => 1 ] ),
		] );

		$response = $this->executeHandler(
			$this->newHandler(
				[ 'McpBearerToken' => 'secret-token', 'McpServiceUsername' => 'McpBot' ],
				null,
				null,
				$authenticator
			),
			$request,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.2.1' )
		);

		$this->assertSame( 200, $response->getStatusCode() );
	}

	public function testInvalidBearerTokenIsRejectedWith401(): void {
		$config = new HashConfig( [
			'McpAllowedOrigins' => [],
			'McpRateLimit' => 0,
			'McpRateLimitWindow' => 60,
			'McpBearerToken' => 'secret-token',
			'McpServiceUsername' => 'McpBot',
		] );
		$authenticator = new RequestAuthenticator( $config, $this->createMock( UserFactory::class ) );

		$request = new RequestData( [
			'method' => 'POST',
			'headers' => [
				'Content-Type' => 'application/json',
				'Authorization' => 'Bearer wrong-token',
			],
			'bodyContents' => json_encode( [ 'jsonrpc' => '2.0', 'method' => 'ping', 'id' => 1 ] ),
		] );

		$response = $this->executeHandler(
			$this->newHandler(
				[ 'McpBearerToken' => 'secret-token', 'McpServiceUsername' => 'McpBot' ],
				null,
				null,
				$authenticator
			),
			$request,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.2.2' )
		);

		$this->assertSame( 401, $response->getStatusCode() );
		$this->assertSame( 'Bearer realm="mcp"', $response->getHeaderLine( 'WWW-Authenticate' ) );
		$this->assertSame( 'no-store', $response->getHeaderLine( 'Cache-Control' ) );
	}
```

- [ ] **Step 2: Run the tests to verify they fail**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Rest/McpPostHandlerTest.php
```

Expected: FAIL — `McpPostHandler`'s constructor doesn't accept the new
arguments yet (`ArgumentCountError` or similar).

- [ ] **Step 3: Update `extension.json`'s `RestRoutes` services**

The `services` array order must exactly match `McpPostHandler`'s
constructor parameter order (MediaWiki's `ObjectFactory` passes services
positionally). Change the existing array:

```json
			"services": [
				"RevisionLookup",
				"SearchEngineFactory",
				"TitleFactory",
				"MainConfig",
				"ConnectionProvider",
				"MainObjectStash"
			]
```

to:

```json
			"services": [
				"RevisionLookup",
				"SearchEngineFactory",
				"TitleFactory",
				"MainConfig",
				"ConnectionProvider",
				"MainObjectStash",
				"WikiPageFactory",
				"Mcp.RequestAuthenticator"
			]
```

- [ ] **Step 4: Update `McpPostHandler`'s constructor**

In `includes/Rest/McpPostHandler.php`, add imports:

```php
use MediaWiki\Extension\Mcp\Auth\RequestAuthenticator;
use MediaWiki\Page\WikiPageFactory;
```

Add two properties after `private BagOStuff $rateLimitCache;`:

```php
	private WikiPageFactory $wikiPageFactory;
	private RequestAuthenticator $requestAuthenticator;
```

Change the constructor (currently lines 51–67) to:

```php
	public function __construct(
		RevisionLookup $revisionLookup,
		SearchEngineFactory $searchEngineFactory,
		TitleFactory $titleFactory,
		Config $config,
		IConnectionProvider $connectionProvider,
		BagOStuff $rateLimitCache,
		WikiPageFactory $wikiPageFactory,
		RequestAuthenticator $requestAuthenticator,
		?LoggerInterface $logger = null
	) {
		$this->revisionLookup = $revisionLookup;
		$this->searchEngineFactory = $searchEngineFactory;
		$this->titleFactory = $titleFactory;
		$this->config = $config;
		$this->connectionProvider = $connectionProvider;
		$this->rateLimitCache = $rateLimitCache;
		$this->wikiPageFactory = $wikiPageFactory;
		$this->requestAuthenticator = $requestAuthenticator;
		$this->logger = $logger ?? LoggerFactory::getInstance( 'Mcp' );
	}
```

- [ ] **Step 5: Resolve the Authority via `RequestAuthenticator` and add the 401 path**

In `execute()`, immediately after the existing protocol-version `try`/`catch`
block (currently ending at line 156, just before
`try { $dispatcher = new Dispatcher(...` on line 158), insert:

```php

		$bearerHeader = $this->getRequest()->getHeaderLine( 'Authorization' ) ?: null;
		$authority = $this->requestAuthenticator->authenticate( $bearerHeader, $this->getAuthority() );
		if ( $authority === null ) {
			$this->logRequest( $method, $toolName, null, $clientIp, $startTime );
			$response = $this->httpErrorResponse( 401, 'Invalid bearer token' );
			$response->setHeader( 'WWW-Authenticate', 'Bearer realm="mcp"' );
			return $response;
		}
```

Then change the dispatch call (currently line 160) from:

```php
			$result = $dispatcher->dispatch( $decoded, $this->getAuthority() );
```

to:

```php
			$result = $dispatcher->dispatch( $decoded, $authority );
```

- [ ] **Step 6: Register the new tools' service in `buildToolRegistry()`**

This step only threads `$this->wikiPageFactory` through for Task 4/5 to
consume — no new tools are registered yet, so `buildToolRegistry()`'s body
is unchanged in this task. (Left as a note so Task 4/5 don't need to touch
the constructor again.)

- [ ] **Step 7: Run the tests to verify they pass**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Rest/McpPostHandlerTest.php
```

Expected: PASS, all existing tests plus the 2 new ones green.

- [ ] **Step 8: phpcs/lint clean, then run `maintenance/update.php` locally to catch schema mistakes early**

```bash
composer test
```

Expected: 0 errors. (Deploying and running `maintenance/update.php` against
the live host happens in Task 6's deployment checklist, not here.)

- [ ] **Step 9: Commit**

```bash
git add includes/Rest/McpPostHandler.php extension.json tests/phpunit/unit/Rest/McpPostHandlerTest.php
git commit -m "feat: resolve MCP requests through RequestAuthenticator, add 401 path (Phase 3)"
```

---

## Task 3: `WriteTool` marker interface + `ToolsCallMethod` authentication gate

**Files:**
- Create: `includes/Tools/WriteTool.php`
- Modify: `includes/Protocol/Methods/ToolsCallMethod.php`
- Test: `tests/phpunit/unit/Protocol/Methods/ToolsCallMethodTest.php`

**Interfaces:**
- Consumes: `Authority::isRegistered(): bool` (core).
- Produces: `WriteTool` (empty marker interface, `MediaWiki\Extension\Mcp\Tools\WriteTool`) — any class implementing both `Tool` and `WriteTool` is refused by `ToolsCallMethod::handle()` unless the caller's `Authority::isRegistered()` is true. Consumed by Task 4 (`CreatePageTool`) and Task 5 (`UpdatePageTool`).

- [ ] **Step 1: Write the failing unit tests**

Create `tests/phpunit/unit/Protocol/Methods/ToolsCallMethodTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Protocol\Methods;

use MediaWiki\Extension\Mcp\Protocol\Methods\ToolsCallMethod;
use MediaWiki\Extension\Mcp\Tools\Tool;
use MediaWiki\Extension\Mcp\Tools\ToolRegistry;
use MediaWiki\Extension\Mcp\Tools\ToolResult;
use MediaWiki\Extension\Mcp\Tools\WriteTool;
use MediaWiki\Permissions\Authority;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Protocol\Methods\ToolsCallMethod
 */
class ToolsCallMethodTest extends MediaWikiUnitTestCase {

	private function registryWithWriteTool(): ToolRegistry {
		$tool = new class implements Tool, WriteTool {
			public function getName(): string {
				return 'fake-write';
			}

			public function getDescription(): string {
				return 'A fake write tool for testing.';
			}

			public function getInputSchema(): array {
				return [ 'type' => 'object' ];
			}

			public function execute( array $arguments, Authority $authority ): ToolResult {
				return ToolResult::text( 'wrote it' );
			}
		};

		$registry = new ToolRegistry();
		$registry->register( $tool );
		return $registry;
	}

	public function testAnonymousAuthorityIsRefusedForAWriteTool(): void {
		$method = new ToolsCallMethod( $this->registryWithWriteTool() );
		$anonymous = new SimpleAuthority( new UserIdentityValue( 0, 'Anon' ), [] );

		$result = $method->handle( [ 'name' => 'fake-write', 'arguments' => [] ], $anonymous );

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'authentication', $result['content'][0]['text'] );
	}

	public function testRegisteredAuthorityCanCallAWriteTool(): void {
		$method = new ToolsCallMethod( $this->registryWithWriteTool() );
		$registered = new SimpleAuthority( new UserIdentityValue( 1, 'RegisteredUser' ), [] );

		$result = $method->handle( [ 'name' => 'fake-write', 'arguments' => [] ], $registered );

		$this->assertFalse( $result['isError'] );
		$this->assertSame( 'wrote it', $result['content'][0]['text'] );
	}
}
```

- [ ] **Step 2: Run the tests to verify they fail**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Protocol/Methods/ToolsCallMethodTest.php
```

Expected: FAIL — `MediaWiki\Extension\Mcp\Tools\WriteTool` does not exist.

- [ ] **Step 3: Create the marker interface**

Create `includes/Tools/WriteTool.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

/**
 * Marker interface for tools that write to the wiki. A tool implementing
 * this in addition to Tool is refused by ToolsCallMethod unless the
 * requesting Authority is registered (never anonymous) — see PLAN.md §5.
 * Carries no methods: it exists purely so ToolsCallMethod can gate on
 * `instanceof WriteTool` without every read tool needing to declare a
 * "false" write flag.
 */
interface WriteTool {
}
```

- [ ] **Step 4: Add the gate to `ToolsCallMethod::handle()`**

In `includes/Protocol/Methods/ToolsCallMethod.php`, add an import:

```php
use MediaWiki\Extension\Mcp\Tools\WriteTool;
```

Change the body of `handle()` from:

```php
		$tool = $this->toolRegistry->get( $name );

		try {
			$result = $tool->execute( $arguments, $authority );
		} catch ( Throwable $e ) {
			$result = ToolResult::error( 'Tool execution failed unexpectedly.' );
		}

		return $result->toArray();
```

to:

```php
		$tool = $this->toolRegistry->get( $name );

		if ( $tool instanceof WriteTool && !$authority->isRegistered() ) {
			return ToolResult::error( 'This tool requires authentication.' )->toArray();
		}

		try {
			$result = $tool->execute( $arguments, $authority );
		} catch ( Throwable $e ) {
			$result = ToolResult::error( 'Tool execution failed unexpectedly.' );
		}

		return $result->toArray();
```

- [ ] **Step 5: Run the tests to verify they pass**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Protocol/Methods/ToolsCallMethodTest.php
```

Expected: PASS, 3/3 (2 written tests plus PHPUnit's `@covers`-validity
check).

- [ ] **Step 6: Re-run `DispatcherTest` — it already covers `ToolsCallMethod` via `@covers`**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Protocol/DispatcherTest.php
```

Expected: still PASS, unchanged — `DispatcherTest`'s `ToolRegistry` is
always empty or holds only read tools, so the new gate never triggers there.

- [ ] **Step 7: phpcs/lint clean**

```bash
composer test
```

Expected: 0 errors.

- [ ] **Step 8: Commit**

```bash
git add includes/Tools/WriteTool.php includes/Protocol/Methods/ToolsCallMethod.php \
  tests/phpunit/unit/Protocol/Methods/ToolsCallMethodTest.php
git commit -m "feat: refuse WriteTool calls from an unregistered Authority (Phase 3)"
```

---

## Task 4: `CreatePageTool`

**Files:**
- Create: `includes/Tools/CreatePageTool.php`
- Modify: `includes/Rest/McpPostHandler.php`
- Test: `tests/phpunit/integration/Tools/CreatePageToolTest.php`

**Interfaces:**
- Consumes: `Tool`, `WriteTool` (Task 3), `TitleFactory` (core), `WikiPageFactory` (core, wired into `McpPostHandler` in Task 2), `Authority::authorizeWrite( string $action, PageIdentity $target ): bool` (core), `WikiPage::newPageUpdater( Authority $performer ): PageUpdater` (core), `PageUpdater::setContent()`/`saveRevision()` (core).
- Produces: tool name `create-page`, registered in `McpPostHandler::buildToolRegistry()`.

- [ ] **Step 1: Verify the exact core signatures this task depends on**

```bash
grep -n "function newPageUpdater\|function exists\b" mediawiki-core/includes/page/WikiPage.php
grep -n "function setContent\|function saveRevision\|function getStatus\b" mediawiki-core/includes/Storage/PageUpdater.php
grep -n "function authorizeWrite" mediawiki-core/includes/Permissions/Authority.php
grep -n "function newUnsavable" mediawiki-core/includes/CommentStore/CommentStoreComment.php
```

Confirm parameter/return types match what Step 3 below assumes. Fix Step 3
if anything differs — this is the same discipline that caught 3 real bugs
in Phase 1 (see `TODO.md`).

- [ ] **Step 2: Write the failing integration test**

Create `tests/phpunit/integration/Tools/CreatePageToolTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Tools;

use MediaWiki\Extension\Mcp\Tools\CreatePageTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\Revision\SlotRecord;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\CreatePageTool
 * @group Database
 */
class CreatePageToolTest extends MediaWikiIntegrationTestCase {

	private function newTool(): CreatePageTool {
		return new CreatePageTool(
			$this->getServiceContainer()->getTitleFactory(),
			$this->getServiceContainer()->getWikiPageFactory()
		);
	}

	private function fullAuthority(): SimpleAuthority {
		return new SimpleAuthority( $this->getTestUser()->getUser(), [ 'read', 'create', 'edit' ] );
	}

	public function testCreatesNewPageAndAttributesToTheAuthority(): void {
		$title = 'CreateTest-' . __FUNCTION__;
		$authority = $this->fullAuthority();

		$result = $this->newTool()->execute(
			[ 'title' => $title, 'content' => 'Hello, world.' ],
			$authority
		)->toArray();

		$this->assertFalse( $result['isError'], $result['content'][0]['text'] );
		$this->assertStringContainsString( "Created $title", $result['content'][0]['text'] );

		$page = $this->getServiceContainer()->getWikiPageFactory()
			->newFromTitle( $this->getServiceContainer()->getTitleFactory()->newFromText( $title ) );
		$this->assertTrue( $page->exists() );
		$revision = $page->getRevisionRecord();
		$this->assertSame( $authority->getUser()->getName(), $revision->getUser()->getName() );
		$this->assertSame( 'Hello, world.', $revision->getContent( SlotRecord::MAIN )->getText() );
	}

	public function testFailsIfPageAlreadyExists(): void {
		$title = 'ExistingCreateTest-' . __FUNCTION__;
		$this->insertPage( $title, 'Already here.' );

		$result = $this->newTool()->execute(
			[ 'title' => $title, 'content' => 'New content.' ],
			$this->fullAuthority()
		)->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'already exists', $result['content'][0]['text'] );
	}

	public function testRefusesWithoutCreatePermission(): void {
		$title = 'NoPermCreateTest-' . __FUNCTION__;
		$authority = new SimpleAuthority( $this->getTestUser()->getUser(), [ 'read' ] );

		$result = $this->newTool()->execute(
			[ 'title' => $title, 'content' => 'Should not save.' ],
			$authority
		)->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'permission', $result['content'][0]['text'] );

		$exists = $this->getServiceContainer()->getTitleFactory()->newFromText( $title )->exists();
		$this->assertFalse( $exists );
	}

	public function testRejectsEmptyTitle(): void {
		$result = $this->newTool()->execute(
			[ 'title' => '', 'content' => 'x' ],
			$this->fullAuthority()
		)->toArray();
		$this->assertTrue( $result['isError'] );
	}

	public function testRejectsEmptyContent(): void {
		$title = 'EmptyContentCreateTest-' . __FUNCTION__;
		$result = $this->newTool()->execute(
			[ 'title' => $title, 'content' => '' ],
			$this->fullAuthority()
		)->toArray();
		$this->assertTrue( $result['isError'] );
	}
}
```

- [ ] **Step 3: Run the test to verify it fails**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Tools/CreatePageToolTest.php
```

Expected: FAIL — `MediaWiki\Extension\Mcp\Tools\CreatePageTool` does not
exist.

- [ ] **Step 4: Write the minimal implementation**

Create `includes/Tools/CreatePageTool.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\TitleFactory;

final class CreatePageTool implements Tool, WriteTool {

	private TitleFactory $titleFactory;
	private WikiPageFactory $wikiPageFactory;

	public function __construct( TitleFactory $titleFactory, WikiPageFactory $wikiPageFactory ) {
		$this->titleFactory = $titleFactory;
		$this->wikiPageFactory = $wikiPageFactory;
	}

	public function getName(): string {
		return 'create-page';
	}

	public function getDescription(): string {
		return 'Create a new wiki page with the given title and wikitext content. '
			. 'Fails if a page with that title already exists — use update-page instead. '
			. 'Requires authentication.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'title' => [
					'type' => 'string',
					'description' => 'Title of the page to create, e.g. "Sandbox/Draft".',
				],
				'content' => [
					'type' => 'string',
					'description' => 'Wikitext content of the new page.',
				],
				'summary' => [
					'type' => 'string',
					'description' => 'Edit summary. Defaults to "Created via MCP" if omitted.',
				],
			],
			'required' => [ 'title', 'content' ],
		];
	}

	public function execute( array $arguments, Authority $authority ): ToolResult {
		$titleText = $arguments['title'] ?? null;
		if ( !is_string( $titleText ) || $titleText === '' ) {
			return ToolResult::error( 'A non-empty "title" argument is required.' );
		}

		$content = $arguments['content'] ?? null;
		if ( !is_string( $content ) || $content === '' ) {
			return ToolResult::error( 'A non-empty "content" argument is required.' );
		}

		$title = $this->titleFactory->newFromText( $titleText );
		if ( $title === null ) {
			return ToolResult::error( "Invalid title: $titleText" );
		}

		if ( $title->exists() ) {
			return ToolResult::error( "Page already exists: $titleText. Use update-page to change it." );
		}

		if ( !$authority->authorizeWrite( 'create', $title ) ) {
			return ToolResult::error( 'You do not have permission to create this page.' );
		}

		$summary = $arguments['summary'] ?? null;
		$summaryText = is_string( $summary ) && $summary !== '' ? $summary : 'Created via MCP';

		$updater = $this->wikiPageFactory->newFromTitle( $title )->newPageUpdater( $authority );
		$updater->setContent( SlotRecord::MAIN, new WikitextContent( $content ) );
		$revision = $updater->saveRevision( CommentStoreComment::newUnsavable( $summaryText ), EDIT_NEW );

		if ( $revision === null ) {
			return ToolResult::error(
				"Failed to create $titleText: " . $updater->getStatus()->getMessage()->text()
			);
		}

		return ToolResult::text( "Created $titleText (revision " . $revision->getId() . ').' );
	}
}
```

In `includes/Rest/McpPostHandler.php`, add an import:

```php
use MediaWiki\Extension\Mcp\Tools\CreatePageTool;
```

and register the tool in `buildToolRegistry()` (currently lines 264–273),
adding one line before the closing `return $registry;`:

```php
		$registry->register( new CreatePageTool( $this->titleFactory, $this->wikiPageFactory ) );
```

- [ ] **Step 5: Run the test to verify it passes**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Tools/CreatePageToolTest.php
```

Expected: PASS, 6/6 (5 written tests plus the `@covers`-validity check).

- [ ] **Step 6: phpcs/lint clean**

```bash
composer test
```

Expected: 0 errors.

- [ ] **Step 7: Commit**

```bash
git add includes/Tools/CreatePageTool.php includes/Rest/McpPostHandler.php \
  tests/phpunit/integration/Tools/CreatePageToolTest.php
git commit -m "feat: add create-page write tool (Phase 3)"
```

---

## Task 5: `UpdatePageTool`

**Files:**
- Create: `includes/Tools/UpdatePageTool.php`
- Modify: `includes/Rest/McpPostHandler.php`
- Test: `tests/phpunit/integration/Tools/UpdatePageToolTest.php`

**Interfaces:**
- Consumes: `Tool`, `WriteTool` (Task 3), `TitleFactory`, `WikiPageFactory`, `RevisionLookup` (all core), `WikiPage::newPageUpdater()`/`PageUpdater` (core, same as Task 4).
- Produces: tool name `update-page`, registered in `McpPostHandler::buildToolRegistry()`.

- [ ] **Step 1: Write the failing integration test**

Create `tests/phpunit/integration/Tools/UpdatePageToolTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Tools;

use MediaWiki\Extension\Mcp\Tools\UpdatePageTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\Revision\SlotRecord;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\UpdatePageTool
 * @group Database
 */
class UpdatePageToolTest extends MediaWikiIntegrationTestCase {

	private function newTool(): UpdatePageTool {
		return new UpdatePageTool(
			$this->getServiceContainer()->getTitleFactory(),
			$this->getServiceContainer()->getWikiPageFactory(),
			$this->getServiceContainer()->getRevisionLookup()
		);
	}

	private function fullAuthority(): SimpleAuthority {
		return new SimpleAuthority( $this->getTestUser()->getUser(), [ 'read', 'create', 'edit' ] );
	}

	public function testUpdatesExistingPageAndAttributesToTheAuthority(): void {
		$title = 'UpdateTest-' . __FUNCTION__;
		$this->insertPage( $title, 'Old content.' );
		$authority = $this->fullAuthority();

		$result = $this->newTool()->execute(
			[ 'title' => $title, 'content' => 'New content.' ],
			$authority
		)->toArray();

		$this->assertFalse( $result['isError'], $result['content'][0]['text'] );
		$this->assertStringContainsString( "Updated $title", $result['content'][0]['text'] );

		$page = $this->getServiceContainer()->getWikiPageFactory()
			->newFromTitle( $this->getServiceContainer()->getTitleFactory()->newFromText( $title ) );
		$revision = $page->getRevisionRecord();
		$this->assertSame( 'New content.', $revision->getContent( SlotRecord::MAIN )->getText() );
		$this->assertSame( $authority->getUser()->getName(), $revision->getUser()->getName() );
	}

	public function testFailsIfPageDoesNotExist(): void {
		$title = 'MissingUpdateTest-' . __FUNCTION__;
		$result = $this->newTool()->execute(
			[ 'title' => $title, 'content' => 'x' ],
			$this->fullAuthority()
		)->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'not found', $result['content'][0]['text'] );
	}

	public function testMatchingBaseRevisionIdSucceeds(): void {
		$title = 'BaseRevOkTest-' . __FUNCTION__;
		$this->insertPage( $title, 'Old content.' );
		$currentId = $this->getServiceContainer()->getRevisionLookup()
			->getRevisionByTitle( $this->getServiceContainer()->getTitleFactory()->newFromText( $title ) )
			->getId();

		$result = $this->newTool()->execute(
			[ 'title' => $title, 'content' => 'New content.', 'baseRevisionId' => $currentId ],
			$this->fullAuthority()
		)->toArray();

		$this->assertFalse( $result['isError'], $result['content'][0]['text'] );
	}

	public function testStaleBaseRevisionIdIsRefusedAsAConflict(): void {
		$title = 'BaseRevConflictTest-' . __FUNCTION__;
		$this->insertPage( $title, 'Version 1.' );
		$titleObj = $this->getServiceContainer()->getTitleFactory()->newFromText( $title );
		$staleId = $this->getServiceContainer()->getRevisionLookup()->getRevisionByTitle( $titleObj )->getId();

		// A second edit lands in between, moving the page past $staleId.
		$this->editPage( $titleObj, 'Version 2.' );

		$result = $this->newTool()->execute(
			[
				'title' => $title,
				'content' => 'Version 3, based on stale read.',
				'baseRevisionId' => $staleId,
			],
			$this->fullAuthority()
		)->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'Edit conflict', $result['content'][0]['text'] );

		$page = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $titleObj );
		$this->assertSame( 'Version 2.', $page->getRevisionRecord()->getContent( SlotRecord::MAIN )->getText() );
	}

	public function testRefusesWithoutEditPermission(): void {
		$title = 'NoPermUpdateTest-' . __FUNCTION__;
		$this->insertPage( $title, 'Untouched.' );
		$authority = new SimpleAuthority( $this->getTestUser()->getUser(), [ 'read' ] );

		$result = $this->newTool()->execute(
			[ 'title' => $title, 'content' => 'Should not save.' ],
			$authority
		)->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'permission', $result['content'][0]['text'] );

		$page = $this->getServiceContainer()->getWikiPageFactory()
			->newFromTitle( $this->getServiceContainer()->getTitleFactory()->newFromText( $title ) );
		$this->assertSame( 'Untouched.', $page->getRevisionRecord()->getContent( SlotRecord::MAIN )->getText() );
	}
}
```

- [ ] **Step 2: Run the test to verify it fails**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Tools/UpdatePageToolTest.php
```

Expected: FAIL — `MediaWiki\Extension\Mcp\Tools\UpdatePageTool` does not
exist. If `MediaWikiIntegrationTestCase::editPage()` doesn't exist in this
checkout, confirm the right helper via
`grep -n "function editPage" mediawiki-core/tests/phpunit/MediaWikiIntegrationTestCase.php`
and adjust `testStaleBaseRevisionIdIsRefusedAsAConflict()` to call it
correctly (e.g. positional args may differ slightly across versions).

- [ ] **Step 3: Write the minimal implementation**

Create `includes/Tools/UpdatePageTool.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\TitleFactory;

final class UpdatePageTool implements Tool, WriteTool {

	private TitleFactory $titleFactory;
	private WikiPageFactory $wikiPageFactory;
	private RevisionLookup $revisionLookup;

	public function __construct(
		TitleFactory $titleFactory,
		WikiPageFactory $wikiPageFactory,
		RevisionLookup $revisionLookup
	) {
		$this->titleFactory = $titleFactory;
		$this->wikiPageFactory = $wikiPageFactory;
		$this->revisionLookup = $revisionLookup;
	}

	public function getName(): string {
		return 'update-page';
	}

	public function getDescription(): string {
		return 'Replace the content of an existing wiki page with new wikitext. '
			. 'Fails if the page does not exist — use create-page instead. '
			. 'Pass baseRevisionId (from get-page or get-revision) to detect and refuse '
			. 'an edit conflict if the page changed since you last read it. Requires authentication.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'title' => [
					'type' => 'string',
					'description' => 'Title of the page to update, e.g. "Sandbox/Draft".',
				],
				'content' => [
					'type' => 'string',
					'description' => 'New wikitext content, replacing the page entirely.',
				],
				'summary' => [
					'type' => 'string',
					'description' => 'Edit summary. Defaults to "Updated via MCP" if omitted.',
				],
				'baseRevisionId' => [
					'type' => 'integer',
					'minimum' => 1,
					'description' => 'Revision ID this edit is based on. If the page\'s current '
						. 'revision differs, the edit is refused as a conflict instead of silently '
						. 'overwriting a newer change.',
				],
			],
			'required' => [ 'title', 'content' ],
		];
	}

	public function execute( array $arguments, Authority $authority ): ToolResult {
		$titleText = $arguments['title'] ?? null;
		if ( !is_string( $titleText ) || $titleText === '' ) {
			return ToolResult::error( 'A non-empty "title" argument is required.' );
		}

		$content = $arguments['content'] ?? null;
		if ( !is_string( $content ) || $content === '' ) {
			return ToolResult::error( 'A non-empty "content" argument is required.' );
		}

		$title = $this->titleFactory->newFromText( $titleText );
		if ( $title === null || !$title->exists() ) {
			return ToolResult::error( "Page not found: $titleText" );
		}

		$currentRevision = $this->revisionLookup->getRevisionByTitle( $title );
		if ( $currentRevision === null ) {
			return ToolResult::error( "Page not found: $titleText" );
		}

		if ( array_key_exists( 'baseRevisionId', $arguments ) ) {
			$baseRevisionId = $arguments['baseRevisionId'];
			if ( !is_int( $baseRevisionId ) || $baseRevisionId < 1 ) {
				return ToolResult::error( '"baseRevisionId" must be a positive integer.' );
			}
			if ( $baseRevisionId !== $currentRevision->getId() ) {
				return ToolResult::error(
					"Edit conflict: $titleText has been modified since revision $baseRevisionId "
					. '(current revision is ' . $currentRevision->getId() . '). '
					. 'Re-fetch the page and try again.'
				);
			}
		}

		if ( !$authority->authorizeWrite( 'edit', $title ) ) {
			return ToolResult::error( 'You do not have permission to edit this page.' );
		}

		$summary = $arguments['summary'] ?? null;
		$summaryText = is_string( $summary ) && $summary !== '' ? $summary : 'Updated via MCP';

		$updater = $this->wikiPageFactory->newFromTitle( $title )->newPageUpdater( $authority );
		$updater->setContent( SlotRecord::MAIN, new WikitextContent( $content ) );
		$revision = $updater->saveRevision( CommentStoreComment::newUnsavable( $summaryText ), EDIT_UPDATE );

		if ( $revision === null ) {
			return ToolResult::error(
				"Failed to update $titleText: " . $updater->getStatus()->getMessage()->text()
			);
		}

		return ToolResult::text( "Updated $titleText (revision " . $revision->getId() . ').' );
	}
}
```

In `includes/Rest/McpPostHandler.php`, add an import:

```php
use MediaWiki\Extension\Mcp\Tools\UpdatePageTool;
```

and register the tool in `buildToolRegistry()`, right after the
`CreatePageTool` registration added in Task 4:

```php
		$registry->register(
			new UpdatePageTool( $this->titleFactory, $this->wikiPageFactory, $this->revisionLookup )
		);
```

- [ ] **Step 4: Run the test to verify it passes**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Tools/UpdatePageToolTest.php
```

Expected: PASS, 6/6 (5 written tests plus the `@covers`-validity check).

- [ ] **Step 5: Full local suite, phpcs/lint clean**

```bash
composer test
cd mediawiki-core
COMPOSER_ALLOW_SUPERUSER=1 composer phpunit:unit
php vendor/bin/phpunit -c phpunit.xml.dist --testsuite=extensions:unit --testdox
```

Expected: 0 phpcs errors; the full unit suite (core + this extension) stays
green; the `extensions:unit` suite includes every test this plan added.

- [ ] **Step 6: Commit**

```bash
git add includes/Tools/UpdatePageTool.php includes/Rest/McpPostHandler.php \
  tests/phpunit/integration/Tools/UpdatePageToolTest.php
git commit -m "feat: add update-page write tool with edit-conflict detection (Phase 3)"
```

---

## Task 6: Documentation and manual live verification

**Files:**
- Modify: `README.md`
- Modify: `TODO.md`

**Interfaces:**
- Consumes: nothing new (documents Tasks 1–5's finished behaviour).
- Produces: nothing consumed by later tasks — this is the plan's closing task.

- [ ] **Step 1: Update `README.md`'s Configuration table**

Add two rows after the existing `$wgMcpRateLimitWindow` row (currently
line 107):

```markdown
| `$wgMcpBearerToken` | `""` (disabled) | Shared-secret bearer token for Route B authentication. When set, requests carrying `Authorization: Bearer <token>` matching this value are attributed to `$wgMcpServiceUsername` and may call write tools (`create-page`, `update-page`). Requests without this header stay anonymous and read-only, unaffected. Never commit a real value — set it in `LocalSettings.php`. |
| `$wgMcpServiceUsername` | `""` | Wiki username that authenticated bearer requests act as. Must name an existing registered account. Required for `$wgMcpBearerToken` to have any effect. |
```

Update the sentence directly below the table (currently "No
`LocalSettings.php` fragments, tokens, or OAuth client secrets belong in
this repository. Authentication configuration (Phase 3) will be documented
here once it lands.") to:

```markdown
No `LocalSettings.php` fragments, tokens, or OAuth client secrets belong in
this repository. Route C (full OAuth 2.1) is not yet implemented — see
`PLAN.md` §5 and `TODO.md`'s Phase 3 section for its status.
```

- [ ] **Step 2: Update `README.md`'s Status line**

Change the Status paragraph (currently lines 8–17) to reflect Phase 3's
Route B slice landing. Replace:

```markdown
Hardening (rate limiting, response caps and pagination, structured logging,
Origin allowlist, `Cache-Control: no-store`) has shipped and is unit/
integration tested. No authentication yet — the endpoint is unauthenticated
and read-only by design until Phase 3. See [`PLAN.md`](PLAN.md) for the full
design and phased delivery plan, and [`TODO.md`](TODO.md) for the detailed,
checked-off exit criteria per phase.
```

with:

```markdown
Hardening (rate limiting, response caps and pagination, structured logging,
Origin allowlist, `Cache-Control: no-store`) has shipped and is unit/
integration tested. Phase 3's Route B authentication (a shared bearer token
mapped to one configured service account) and the `create-page`/
`update-page` write tools have shipped and are unit/integration tested;
Route C (full OAuth 2.1, for per-user attribution) has not. See
[`PLAN.md`](PLAN.md) for the full design and phased delivery plan, and
[`TODO.md`](TODO.md) for the detailed, checked-off exit criteria per phase.
```

- [ ] **Step 3: Update `TODO.md`'s Phase 3 checklist**

Change the Phase 3 section (currently the block starting
`## Phase 3 — Authentication and write tools`) to:

```markdown
## Phase 3 — Authentication and write tools

- [ ] Ask Anthropic whether the request-headers beta (Route B) is available
- [x] Route B implemented regardless of beta availability — the header
      check works whether or not Claude can send it yet:
      `$wgMcpBearerToken`/`$wgMcpServiceUsername`, `RequestAuthenticator`
      (`includes/Auth/`), wired into `McpPostHandler`. Invalid/mismatched
      token → `401` + `WWW-Authenticate: Bearer realm="mcp"`; no header →
      unaffected Route A behaviour. See
      `docs/superpowers/plans/2026-08-24-phase3-auth-and-write-tools.md`.
- [ ] Route C (deferred — see that plan's Scope note; only needed if Route
      B's beta turns out unavailable):
  - [ ] `/.well-known/oauth-protected-resource` (RFC 9728)
  - [ ] `/.well-known/oauth-authorization-server` (RFC 8414)
  - [ ] `401` + `WWW-Authenticate` challenge
  - [ ] Manually-registered OAuth consumer via
        `Special:OAuthConsumerRegistration/propose/oauth2`
- [x] `update-page`, `create-page` tools — gated via a `WriteTool` marker
      interface (`includes/Tools/WriteTool.php`) that `ToolsCallMethod`
      checks against `Authority::isRegistered()`, rather than
      `Handler::needsWriteAccess()` (that's a per-route, not per-tool,
      declaration, and this route serves both read and write tools — see
      the plan doc's Task 3).
- [x] Anonymous request to a write tool is refused — confirmed via
      `ToolsCallMethodTest::testAnonymousAuthorityIsRefusedForAWriteTool`
      and, live, via the curl repro in this section's manual verification
      below.
- [x] Authenticated edit appears in page history with correct attribution
      — confirmed via `CreatePageToolTest`/`UpdatePageToolTest`'s
      attribution assertions and, live, below.
```

- [ ] **Step 4: Deploy and manually verify against the real host**

Follow `TODO.md`'s existing Deployment checklist pattern. On the 20i host,
in `LocalSettings.php` after `wfLoadExtension( 'Mcp' );`, set a real bearer
token and point `McpServiceUsername` at an existing wiki account created
for this purpose (never reuse a personal admin account as the service
identity):

```php
$wgMcpBearerToken = '<a long random secret — generate with e.g. `openssl rand -hex 32`>';
$wgMcpServiceUsername = 'McpBot';
```

Run the update script (required — `extension.json`'s config schema
changed):

```bash
php maintenance/update.php
```

From a dev machine, confirm the anonymous-write-refused path:

```bash
curl -s -X POST https://<your-wiki>/rest.php/mcp/v0 \
  -H 'Content-Type: application/json' \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"create-page","arguments":{"title":"McpTestPage","content":"hi"}}}'
```

Expected: `200` with `"isError":true` and text containing "requires
authentication" (this is a domain-level tool refusal per `AGENTS.md`'s
protocol rules, not an HTTP-level rejection — the caller *is* allowed to
reach `tools/call`, the tool itself just refuses).

Confirm the wrong-token path:

```bash
curl -s -i -X POST https://<your-wiki>/rest.php/mcp/v0 \
  -H 'Content-Type: application/json' \
  -H 'Authorization: Bearer wrong-token' \
  -d '{"jsonrpc":"2.0","id":1,"method":"ping"}'
```

Expected: `401`, `WWW-Authenticate: Bearer realm="mcp"`,
`Cache-Control: no-store`.

Confirm the authenticated create → update round trip:

```bash
curl -s -X POST https://<your-wiki>/rest.php/mcp/v0 \
  -H 'Content-Type: application/json' \
  -H 'Authorization: Bearer <the real token>' \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"create-page","arguments":{"title":"McpTestPage","content":"hi"}}}'

curl -s -X POST https://<your-wiki>/rest.php/mcp/v0 \
  -H 'Content-Type: application/json' \
  -H 'Authorization: Bearer <the real token>' \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"update-page","arguments":{"title":"McpTestPage","content":"hi, updated"}}}'
```

Expected: both `200` with `"isError":false`. Check
`https://<your-wiki>/wiki/Special:Contributions/McpBot` shows both edits
attributed to the service account.

Run the Inspector to confirm `tools/list` now advertises 8 tools:

```bash
npx @modelcontextprotocol/inspector --cli https://<your-wiki>/rest.php/mcp/v0 \
  --transport http --method tools/list
```

Delete the test page (`Special:Delete` or `action=delete`) once verified —
don't leave scratch content on the live wiki.

Record the actual results (dates, pass/fail, anything that didn't match
this plan's expectations) in `TODO.md`'s Phase 3 section and Deployment
checklist, following the existing style of Phase 1/2's dated entries.

- [ ] **Step 5: Commit**

```bash
git add README.md TODO.md
git commit -m "docs: record Phase 3 Route B and write-tool status (Phase 3)"
```
