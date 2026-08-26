# OAuth Route C and Verbose Error Reporting Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ship 0.5.5 — real OAuth 2.1 authentication (Route C) via the
already-installed `Extension:OAuth`, auto-selected over Route B whenever that
extension is loaded, plus an opt-in extension-wide numbered error taxonomy
(`$wgMcpVerboseErrors`) that makes every `McpPostHandler` rejection path
diagnosable without leaking detail by default.

**Architecture:** `McpPostHandler::execute()` gains a small branch —
`ExtensionRegistry::isLoaded('OAuth')` picks Route B's existing
`RequestAuthenticator` or a new `resolveOAuthAuthority()` method — both now
returning a shared `AuthenticationOutcome` value object (authority-or-null
plus an optional numbered failure reason) instead of a bare `?Authority`.
Every existing rejection path (origin, rate limit, body size, both 401
paths) gains an optional numbered reason via a new `VerboseErrorReason` data
class, surfaced in the response message only when `$wgMcpVerboseErrors` is
`true`. Two new REST routes serve RFC 9728/8414 discovery documents.
`CreatePageTool`, `UpdatePageTool`, `ToolsCallMethod`'s `WriteTool` gating,
and `RequestAuthenticator`'s core matching logic are **unchanged** — they
already operate purely on "an `Authority`," never on which route produced
it.

**Tech Stack:** PHP 8.4, MediaWiki 1.43 REL1_43 core APIs
(`MediaWiki\Registration\ExtensionRegistry`, `MediaWiki\Rest\Handler`),
PHPUnit via MediaWiki's test runner (`MediaWikiUnitTestCase` +
`HandlerTestTrait`, matching every prior phase's test setup).

**Spec:** [`docs/superpowers/specs/2026-08-25-oauth-route-c-design.md`](../specs/2026-08-25-oauth-route-c-design.md)
— read this before starting; it has the full root-cause investigation this
plan's Task 5 implements a fix for.

## Global Constraints

- **PHP 8.4 / MediaWiki 1.43 only.** Do not use APIs added after 1.43 — see
  `AGENTS.md`'s "MediaWiki 1.43 API notes".
- **No SSE, no streaming, no long-lived connections.** Every request is one
  POST in, one JSON object out (the two new `.well-known` routes are `GET`,
  matching the MCP endpoint's own `Cache-Control`-free-for-metadata style —
  see Task 6/7).
- **No runtime Composer dependencies.**
- **Never call `MediaWikiServices::getInstance()`** from a handler or tool
  constructor. Inject services through the route's `services` list in
  `extension.json`. `ExtensionRegistry::getInstance()` is a separate static
  singleton unrelated to the DI container and is fine to call directly
  (it's what `isLoaded()` checks require), but see Task 5 for why the
  actual boolean result is threaded through an optional constructor
  parameter instead of called inline, for testability.
- **Route B is never removed and its existing tests must keep passing
  unmodified in behavior** (return-value *shape* changes, per Task 3, are
  expected and covered by updated assertions — but no *behavioral*
  regression). It remains the correct mechanism for installs without
  `Extension:OAuth`.
- **`$wgMcpVerboseErrors` defaults to `false`, and every existing response's
  message text must be byte-identical to today's when it's `false`** — this
  feature is strictly additive. Every new/modified test must include an
  explicit `'McpVerboseErrors' => false` (or `true`) in its config, never
  rely on an implicit default, since `HashConfig::get()` throws on an
  undeclared key.
- Follow MediaWiki coding conventions; `composer fix` settles most phpcs
  arguments. Namespace `MediaWiki\Extension\Mcp\`. Strict types, constructor
  property promotion is NOT used in this codebase's existing files (typed
  properties + explicit constructor assignment) — match that style.
- Unit-testable logic lives in `tests/phpunit/unit/`; anything touching a
  real DB or other `MediaWikiServices`-backed service lives in
  `tests/phpunit/integration/`. Every task in this plan is unit-testable —
  none touch the database.

---

### Task 1: `VerboseErrorReason` — the numbered reason taxonomy

**Files:**
- Create: `includes/Rest/VerboseErrorReason.php`
- Test: `tests/phpunit/unit/Rest/VerboseErrorReasonTest.php`

**Interfaces:**
- Produces: `VerboseErrorReason` — a final class of `public const int`
  reason codes (`ORIGIN_REJECTED = 1`, `RATE_LIMITED = 2`,
  `BODY_TOO_LARGE = 3`, `PARSE_ERROR = 4`, `INVALID_REQUEST_SHAPE = 5`,
  `UNSUPPORTED_PROTOCOL_VERSION = 6`, `ROUTE_B_MALFORMED_HEADER = 8`,
  `ROUTE_B_TOKEN_MISMATCH = 9`, `ROUTE_B_SERVICE_USER_MISCONFIGURED = 10`,
  `ROUTE_C_OAUTH_TOKEN_INVALID = 11` — `7` is deliberately unused, reserved
  per the spec for "no token, falls through to Route A" which isn't an
  error) plus `public static function format( int $reasonCode, ?string
  $detail = null ): string`. Every later task that builds an error message
  uses this class and this method — no other task defines its own numbering.

- [ ] **Step 1: Write the failing test**

Create `tests/phpunit/unit/Rest/VerboseErrorReasonTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Rest;

use MediaWiki\Extension\Mcp\Rest\VerboseErrorReason;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Rest\VerboseErrorReason
 */
class VerboseErrorReasonTest extends MediaWikiUnitTestCase {

	public function testFormatWithDetailIncludesBothNumberAndDetail(): void {
		$this->assertSame(
			' (#1) Origin \'https://evil.example\' is not in the configured allowlist.',
			VerboseErrorReason::format(
				VerboseErrorReason::ORIGIN_REJECTED,
				"Origin 'https://evil.example' is not in the configured allowlist."
			)
		);
	}

	public function testFormatWithoutDetailIncludesOnlyTheNumber(): void {
		$this->assertSame(
			' (#4)',
			VerboseErrorReason::format( VerboseErrorReason::PARSE_ERROR )
		);
	}

	public function testReasonCodesAreDistinctIntegers(): void {
		$codes = [
			VerboseErrorReason::ORIGIN_REJECTED,
			VerboseErrorReason::RATE_LIMITED,
			VerboseErrorReason::BODY_TOO_LARGE,
			VerboseErrorReason::PARSE_ERROR,
			VerboseErrorReason::INVALID_REQUEST_SHAPE,
			VerboseErrorReason::UNSUPPORTED_PROTOCOL_VERSION,
			VerboseErrorReason::ROUTE_B_MALFORMED_HEADER,
			VerboseErrorReason::ROUTE_B_TOKEN_MISMATCH,
			VerboseErrorReason::ROUTE_B_SERVICE_USER_MISCONFIGURED,
			VerboseErrorReason::ROUTE_C_OAUTH_TOKEN_INVALID,
		];
		$this->assertSame( $codes, array_unique( $codes ) );
	}
}
```

- [ ] **Step 2: Run the test to verify it fails**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Rest/VerboseErrorReasonTest.php
```

Expected: FAIL — `MediaWiki\Extension\Mcp\Rest\VerboseErrorReason` does not
exist yet (class-not-found fatal).

- [ ] **Step 3: Implement `VerboseErrorReason`**

Create `includes/Rest/VerboseErrorReason.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Rest;

/**
 * Stable, append-only reason numbers surfaced in error responses when
 * $wgMcpVerboseErrors is enabled — see
 * docs/superpowers/specs/2026-08-25-oauth-route-c-design.md §6 for the full
 * taxonomy and rationale. Never renumber an existing constant; add new ones
 * past the highest in use.
 */
final class VerboseErrorReason {

	public const ORIGIN_REJECTED = 1;
	public const RATE_LIMITED = 2;
	public const BODY_TOO_LARGE = 3;
	public const PARSE_ERROR = 4;
	public const INVALID_REQUEST_SHAPE = 5;
	public const UNSUPPORTED_PROTOCOL_VERSION = 6;
	// 7 is deliberately unused: "no Authorization header, falls through to
	// Route A" is not an error and never produces a reason code.
	public const ROUTE_B_MALFORMED_HEADER = 8;
	public const ROUTE_B_TOKEN_MISMATCH = 9;
	public const ROUTE_B_SERVICE_USER_MISCONFIGURED = 10;
	public const ROUTE_C_OAUTH_TOKEN_INVALID = 11;

	private function __construct() {
	}

	public static function format( int $reasonCode, ?string $detail = null ): string {
		return $detail === null
			? " (#$reasonCode)"
			: " (#$reasonCode) $detail";
	}
}
```

- [ ] **Step 4: Run the test to verify it passes**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Rest/VerboseErrorReasonTest.php
```

Expected: PASS (3/3, plus PHPUnit's own `@covers`-validity check).

- [ ] **Step 5: Commit**

```bash
git add includes/Rest/VerboseErrorReason.php tests/phpunit/unit/Rest/VerboseErrorReasonTest.php
git commit -m "feat: add VerboseErrorReason numbered error taxonomy"
```

---

### Task 2: `AuthenticationOutcome` — shared success/failure value object

**Files:**
- Create: `includes/Auth/AuthenticationOutcome.php`
- Test: `tests/phpunit/unit/Auth/AuthenticationOutcomeTest.php`

**Interfaces:**
- Consumes: `MediaWiki\Permissions\Authority` (core).
- Produces: `AuthenticationOutcome::success( Authority $authority ): self`,
  `AuthenticationOutcome::failure( int $reasonCode, ?string $detail = null ): self`,
  `getAuthority(): ?Authority`, `getFailureReason(): ?int`,
  `getFailureDetail(): ?string`. The `$detail` string is the human-readable
  explanation for spec §6.2's taxonomy (e.g. "Bearer token did not match
  the configured secret.") — `VerboseErrorReason::format()` (Task 1) needs
  both the numeric code and this string to build a verbose message, and the
  code alone can't carry it: only the branch that detected the failure
  (`RequestAuthenticator`, Task 3; `McpPostHandler::resolveOAuthAuthority()`,
  Task 5) knows the detail text, so it must travel with the outcome, not be
  reconstructed later from the code alone. Task 3 and Task 5 both return
  this type; Task 4 wires the consuming side in `McpPostHandler::execute()`.

- [ ] **Step 1: Write the failing test**

Create `tests/phpunit/unit/Auth/AuthenticationOutcomeTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Auth;

use MediaWiki\Extension\Mcp\Auth\AuthenticationOutcome;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Auth\AuthenticationOutcome
 */
class AuthenticationOutcomeTest extends MediaWikiUnitTestCase {

	public function testSuccessCarriesTheAuthorityAndNoFailureReason(): void {
		$authority = new SimpleAuthority( new UserIdentityValue( 1, 'Test' ), [] );
		$outcome = AuthenticationOutcome::success( $authority );

		$this->assertSame( $authority, $outcome->getAuthority() );
		$this->assertNull( $outcome->getFailureReason() );
		$this->assertNull( $outcome->getFailureDetail() );
	}

	public function testFailureWithDetailCarriesBothAndNoAuthority(): void {
		$outcome = AuthenticationOutcome::failure( 9, 'Bearer token did not match the configured secret.' );

		$this->assertNull( $outcome->getAuthority() );
		$this->assertSame( 9, $outcome->getFailureReason() );
		$this->assertSame( 'Bearer token did not match the configured secret.', $outcome->getFailureDetail() );
	}

	public function testFailureWithoutDetailLeavesDetailNull(): void {
		$outcome = AuthenticationOutcome::failure( 11 );

		$this->assertNull( $outcome->getAuthority() );
		$this->assertSame( 11, $outcome->getFailureReason() );
		$this->assertNull( $outcome->getFailureDetail() );
	}
}
```

- [ ] **Step 2: Run the test to verify it fails**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Auth/AuthenticationOutcomeTest.php
```

Expected: FAIL — `AuthenticationOutcome` does not exist yet.

- [ ] **Step 3: Implement `AuthenticationOutcome`**

Create `includes/Auth/AuthenticationOutcome.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Auth;

use MediaWiki\Permissions\Authority;

/**
 * The result of resolving a request's Authority via either Route B
 * (RequestAuthenticator) or Route C (McpPostHandler::resolveOAuthAuthority()).
 * Mirrors Tools\ToolResult's success/error factory pattern: a private
 * constructor plus named factories, since "authority XOR failure reason" is
 * a genuine sum type, not something a single nullable return value can
 * carry cleanly once a failure needs to distinguish *why*.
 */
final class AuthenticationOutcome {

	private ?Authority $authority;
	private ?int $failureReason;
	private ?string $failureDetail;

	private function __construct( ?Authority $authority, ?int $failureReason, ?string $failureDetail ) {
		$this->authority = $authority;
		$this->failureReason = $failureReason;
		$this->failureDetail = $failureDetail;
	}

	public static function success( Authority $authority ): self {
		return new self( $authority, null, null );
	}

	public static function failure( int $reasonCode, ?string $detail = null ): self {
		return new self( null, $reasonCode, $detail );
	}

	public function getAuthority(): ?Authority {
		return $this->authority;
	}

	public function getFailureReason(): ?int {
		return $this->failureReason;
	}

	public function getFailureDetail(): ?string {
		return $this->failureDetail;
	}
}
```

- [ ] **Step 4: Run the test to verify it passes**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Auth/AuthenticationOutcomeTest.php
```

Expected: PASS (3/3, plus `@covers`-validity check).

- [ ] **Step 5: Commit**

```bash
git add includes/Auth/AuthenticationOutcome.php tests/phpunit/unit/Auth/AuthenticationOutcomeTest.php
git commit -m "feat: add AuthenticationOutcome value object"
```

---

### Task 3: `RequestAuthenticator` returns `AuthenticationOutcome` with distinct Route B reasons

**Files:**
- Modify: `includes/Auth/RequestAuthenticator.php`
- Modify: `tests/phpunit/unit/Auth/RequestAuthenticatorTest.php` (every
  existing test method changes its assertions to unwrap
  `->getAuthority()`, plus new reason-code assertions)

**Interfaces:**
- Consumes: `AuthenticationOutcome` (Task 2), `VerboseErrorReason` (Task 1).
- Produces: `RequestAuthenticator::authenticate( ?string $authorizationHeader,
  Authority $fallback ): AuthenticationOutcome` — **breaking change** from
  today's `?Authority` return type. `McpPostHandler`'s call site is updated
  in Task 4; this task only changes `RequestAuthenticator` and its own
  tests.

- [ ] **Step 1: Rewrite the failing/changed tests**

Replace the full contents of `tests/phpunit/unit/Auth/RequestAuthenticatorTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Auth;

use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\Mcp\Auth\RequestAuthenticator;
use MediaWiki\Extension\Mcp\Rest\VerboseErrorReason;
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

		$this->assertSame( $fallback, $authenticator->authenticate( 'Bearer anything', $fallback )->getAuthority() );
		$this->assertSame( $fallback, $authenticator->authenticate( null, $fallback )->getAuthority() );
	}

	public function testNoHeaderReturnsFallback(): void {
		$authenticator = $this->newAuthenticator( 'secret', 'McpBot' );
		$fallback = $this->fallback();

		$this->assertSame( $fallback, $authenticator->authenticate( null, $fallback )->getAuthority() );
		$this->assertSame( $fallback, $authenticator->authenticate( '', $fallback )->getAuthority() );
	}

	public function testMalformedHeaderIsRejectedWithMalformedHeaderReason(): void {
		$authenticator = $this->newAuthenticator( 'secret', 'McpBot' );

		$outcome = $authenticator->authenticate( 'secret', $this->fallback() );
		$this->assertNull( $outcome->getAuthority() );
		$this->assertSame( VerboseErrorReason::ROUTE_B_MALFORMED_HEADER, $outcome->getFailureReason() );
		$this->assertSame(
			'Authorization header did not match the expected "Bearer <token>" format.',
			$outcome->getFailureDetail()
		);

		$outcome2 = $authenticator->authenticate( 'Basic secret', $this->fallback() );
		$this->assertNull( $outcome2->getAuthority() );
		$this->assertSame( VerboseErrorReason::ROUTE_B_MALFORMED_HEADER, $outcome2->getFailureReason() );
	}

	public function testWrongTokenIsRejectedWithTokenMismatchReason(): void {
		$authenticator = $this->newAuthenticator( 'secret', 'McpBot' );
		$outcome = $authenticator->authenticate( 'Bearer wrong', $this->fallback() );

		$this->assertNull( $outcome->getAuthority() );
		$this->assertSame( VerboseErrorReason::ROUTE_B_TOKEN_MISMATCH, $outcome->getFailureReason() );
		$this->assertSame(
			'Bearer token did not match the configured secret.',
			$outcome->getFailureDetail()
		);
	}

	public function testCorrectTokenWithMisconfiguredServiceUsernameIsRejectedWithServiceUserReason(): void {
		$authenticator = $this->newAuthenticator( 'secret', '' );
		$outcome = $authenticator->authenticate( 'Bearer secret', $this->fallback() );

		$this->assertNull( $outcome->getAuthority() );
		$this->assertSame( VerboseErrorReason::ROUTE_B_SERVICE_USER_MISCONFIGURED, $outcome->getFailureReason() );
		$this->assertSame(
			'McpServiceUsername is not configured or does not name a registered account — check LocalSettings.php.',
			$outcome->getFailureDetail()
		);
	}

	public function testCorrectTokenWithUnknownServiceUserIsRejectedWithServiceUserReason(): void {
		$userFactory = $this->createMock( UserFactory::class );
		$userFactory->method( 'newFromName' )->willReturn( null );
		$authenticator = $this->newAuthenticator( 'secret', 'GhostUser', $userFactory );

		$outcome = $authenticator->authenticate( 'Bearer secret', $this->fallback() );
		$this->assertNull( $outcome->getAuthority() );
		$this->assertSame( VerboseErrorReason::ROUTE_B_SERVICE_USER_MISCONFIGURED, $outcome->getFailureReason() );
		$this->assertSame(
			'McpServiceUsername is not configured or does not name a registered account — check LocalSettings.php.',
			$outcome->getFailureDetail()
		);
	}

	public function testCorrectTokenWithUnregisteredServiceUserIsRejectedWithServiceUserReason(): void {
		$unregistered = $this->createMock( User::class );
		$unregistered->method( 'isRegistered' )->willReturn( false );
		$userFactory = $this->createMock( UserFactory::class );
		$userFactory->method( 'newFromName' )->willReturn( $unregistered );
		$authenticator = $this->newAuthenticator( 'secret', 'GhostUser', $userFactory );

		$outcome = $authenticator->authenticate( 'Bearer secret', $this->fallback() );
		$this->assertNull( $outcome->getAuthority() );
		$this->assertSame( VerboseErrorReason::ROUTE_B_SERVICE_USER_MISCONFIGURED, $outcome->getFailureReason() );
		$this->assertSame(
			'McpServiceUsername is not configured or does not name a registered account — check LocalSettings.php.',
			$outcome->getFailureDetail()
		);
	}

	public function testCorrectTokenWithValidServiceUserReturnsThatAuthority(): void {
		$serviceUser = $this->createMock( User::class );
		$serviceUser->method( 'isRegistered' )->willReturn( true );
		$userFactory = $this->createMock( UserFactory::class );
		$userFactory->method( 'newFromName' )->with( 'McpBot' )->willReturn( $serviceUser );
		$authenticator = $this->newAuthenticator( 'secret', 'McpBot', $userFactory );

		$outcome = $authenticator->authenticate( 'Bearer secret', $this->fallback() );
		$this->assertSame( $serviceUser, $outcome->getAuthority() );
		$this->assertNull( $outcome->getFailureReason() );
	}

	public function testCaseInsensitiveBearerScheme(): void {
		$serviceUser = $this->createMock( User::class );
		$serviceUser->method( 'isRegistered' )->willReturn( true );
		$userFactory = $this->createMock( UserFactory::class );
		$userFactory->method( 'newFromName' )->willReturn( $serviceUser );
		$authenticator = $this->newAuthenticator( 'secret', 'McpBot', $userFactory );

		$this->assertSame(
			$serviceUser,
			$authenticator->authenticate( 'bearer secret', $this->fallback() )->getAuthority()
		);
	}
}
```

- [ ] **Step 2: Run the tests to verify they fail**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Auth/RequestAuthenticatorTest.php
```

Expected: FAIL — `authenticate()` still returns `?Authority`, so
`->getAuthority()`/`->getFailureReason()` calls fatal ("Call to a member
function ... on null" or similar, since the raw `Authority`/`null` value
has no such methods).

- [ ] **Step 3: Rewrite `RequestAuthenticator`**

Replace the full contents of `includes/Auth/RequestAuthenticator.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Auth;

use Config;
use MediaWiki\Extension\Mcp\Rest\VerboseErrorReason;
use MediaWiki\Permissions\Authority;
use MediaWiki\User\UserFactory;

/**
 * Resolves the effective Authority for an MCP request from its Authorization
 * header — Route B (PLAN.md §5): a single shared-secret bearer token mapped
 * to one configured service-account Authority. Route A (no header) passes
 * the caller's ordinary session Authority through unchanged.
 *
 * A failure result means the header was present but invalid — the caller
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

	public function authenticate( ?string $authorizationHeader, Authority $fallback ): AuthenticationOutcome {
		$configuredToken = $this->config->get( 'McpBearerToken' );
		if ( !is_string( $configuredToken ) || $configuredToken === '' ) {
			// Route B not configured: bearer auth is off, ignore any header.
			return AuthenticationOutcome::success( $fallback );
		}

		if ( $authorizationHeader === null || $authorizationHeader === '' ) {
			return AuthenticationOutcome::success( $fallback );
		}

		if ( !preg_match( '/^Bearer\s+(.+)$/i', $authorizationHeader, $matches ) ) {
			return AuthenticationOutcome::failure(
				VerboseErrorReason::ROUTE_B_MALFORMED_HEADER,
				'Authorization header did not match the expected "Bearer <token>" format.'
			);
		}

		if ( !hash_equals( $configuredToken, $matches[1] ) ) {
			return AuthenticationOutcome::failure(
				VerboseErrorReason::ROUTE_B_TOKEN_MISMATCH,
				'Bearer token did not match the configured secret.'
			);
		}

		$serviceUsername = $this->config->get( 'McpServiceUsername' );
		if ( !is_string( $serviceUsername ) || $serviceUsername === '' ) {
			return AuthenticationOutcome::failure(
				VerboseErrorReason::ROUTE_B_SERVICE_USER_MISCONFIGURED,
				'McpServiceUsername is not configured or does not name a registered account — check LocalSettings.php.'
			);
		}

		$serviceUser = $this->userFactory->newFromName( $serviceUsername );
		if ( $serviceUser === null || !$serviceUser->isRegistered() ) {
			return AuthenticationOutcome::failure(
				VerboseErrorReason::ROUTE_B_SERVICE_USER_MISCONFIGURED,
				'McpServiceUsername is not configured or does not name a registered account — check LocalSettings.php.'
			);
		}

		return AuthenticationOutcome::success( $serviceUser );
	}
}
```

- [ ] **Step 4: Run the tests to verify they pass**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Auth/RequestAuthenticatorTest.php
```

Expected: PASS (9/9, plus `@covers`-validity check).

- [ ] **Step 5: Run phpcs**

```bash
composer test
```

Expected: PASS. If it flags something, run `composer fix` first.

- [ ] **Step 6: Commit**

```bash
git add includes/Auth/RequestAuthenticator.php tests/phpunit/unit/Auth/RequestAuthenticatorTest.php
git commit -m "feat: RequestAuthenticator returns AuthenticationOutcome with distinct Route B reasons"
```

---

### Task 4: Wire `McpPostHandler` to `AuthenticationOutcome` and verbose errors for all existing rejection paths

**Files:**
- Modify: `includes/Rest/McpPostHandler.php`
- Modify: `extension.json` (add `McpVerboseErrors` config entry)
- Modify: `tests/phpunit/unit/Rest/McpPostHandlerTest.php`

**Interfaces:**
- Consumes: `AuthenticationOutcome` (Task 2), `VerboseErrorReason` (Task 1),
  `RequestAuthenticator::authenticate(): AuthenticationOutcome` (Task 3).
- Produces: `McpPostHandler::httpErrorResponse( int $code, string $message,
  ?int $reasonCode = null, ?string $detail = null ): Response` — **signature
  change** (two new optional trailing params) that Task 5 also uses for the
  Route C 401 path. `execute()`'s bearer-auth block now handles
  `AuthenticationOutcome` instead of `?Authority`; Task 5 adds the OAuth
  branch alongside it in this same block.

This task does **not** add the OAuth branch itself (Task 5 does) — it only
retrofits verbose-error support onto every path that already exists today,
and updates the Route B call site to the new `AuthenticationOutcome`
contract from Task 3.

- [ ] **Step 1: Write the failing tests**

Add these test methods to `tests/phpunit/unit/Rest/McpPostHandlerTest.php`
(inside the existing `McpPostHandlerTest` class). First, update
`newHandler()`'s default config array (it currently throws
`ConfigException` once `McpPostHandler` reads `McpVerboseErrors`, since
`HashConfig` throws on an undeclared key):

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
			'McpVerboseErrors' => false,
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

Also add `'McpVerboseErrors' => false,` to the two standalone `HashConfig`
blocks inside `testSuccessfulPingIsLogged()` and
`testOversizedRequestIsLoggedAndRejectedWith413()` (same key, same value,
same reason — `HashConfig` throws on the missing key otherwise).

Then add the new test methods:

```php
	public function testDisallowedOriginMessageStaysPlainWhenVerboseIsOff(): void {
		$request = new RequestData( [
			'method' => 'POST',
			'headers' => [
				'Content-Type' => 'application/json',
				'Origin' => 'https://not-allowed.example',
			],
			'bodyContents' => json_encode( [ 'jsonrpc' => '2.0', 'method' => 'ping', 'id' => 1 ] ),
		] );

		$response = $this->executeHandler(
			$this->newHandler( [ 'McpRateLimit' => 0, 'McpVerboseErrors' => false ] ),
			$request,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.3.1' )
		);

		$body = json_decode( (string)$response->getBody(), true );
		$this->assertSame( 'Origin not allowed', $body['message'] );
	}

	public function testDisallowedOriginMessageIncludesReasonWhenVerboseIsOn(): void {
		$request = new RequestData( [
			'method' => 'POST',
			'headers' => [
				'Content-Type' => 'application/json',
				'Origin' => 'https://not-allowed.example',
			],
			'bodyContents' => json_encode( [ 'jsonrpc' => '2.0', 'method' => 'ping', 'id' => 1 ] ),
		] );

		$response = $this->executeHandler(
			$this->newHandler( [ 'McpRateLimit' => 0, 'McpVerboseErrors' => true ] ),
			$request,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.3.2' )
		);

		$body = json_decode( (string)$response->getBody(), true );
		$this->assertSame(
			"Origin not allowed (#1) Origin 'https://not-allowed.example' is not in the configured allowlist.",
			$body['message']
		);
	}

	public function testRateLimitedMessageIncludesReasonWhenVerboseIsOn(): void {
		$cache = new HashBagOStuff();
		$session = $this->newSessionFromIp( '10.0.3.3' );
		$authority = new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );
		$handler = $this->newHandler( [ 'McpRateLimit' => 1, 'McpVerboseErrors' => true ], $cache );

		$this->executeHandler( $handler, $this->newRequest(), [], [], [], [], $authority, $session );
		$response = $this->executeHandler(
			$this->newHandler( [ 'McpRateLimit' => 1, 'McpVerboseErrors' => true ], $cache ),
			$this->newRequest(),
			[],
			[],
			[],
			[],
			$authority,
			$session
		);

		$body = json_decode( (string)$response->getBody(), true );
		$this->assertSame(
			'Too many requests (#2) Rate limit exceeded: 1 requests per 60s for this IP.',
			$body['message']
		);
	}

	public function testOversizedRequestMessageIncludesReasonWhenVerboseIsOn(): void {
		$oversizedRequest = new RequestData( [
			'method' => 'POST',
			'headers' => [ 'Content-Type' => 'application/json' ],
			'bodyContents' => str_repeat( 'a', 262145 ),
		] );

		$response = $this->executeHandler(
			$this->newHandler( [ 'McpRateLimit' => 0, 'McpVerboseErrors' => true ] ),
			$oversizedRequest,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.3.4' )
		);

		$body = json_decode( (string)$response->getBody(), true );
		$this->assertSame(
			'Request body too large (#3) Request body was 262145 bytes; limit is 262144 bytes.',
			$body['message']
		);
	}

	public function testAuthenticationFailedMessageIsRouteAgnosticAndVerboseAddsReason(): void {
		$config = new HashConfig( [
			'McpAllowedOrigins' => [],
			'McpRateLimit' => 0,
			'McpRateLimitWindow' => 60,
			'McpBearerToken' => 'secret-token',
			'McpServiceUsername' => 'McpBot',
			'McpVerboseErrors' => true,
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
				[
					'McpBearerToken' => 'secret-token',
					'McpServiceUsername' => 'McpBot',
					'McpVerboseErrors' => true,
				],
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
			$this->newSessionFromIp( '10.0.3.5' )
		);

		$this->assertSame( 401, $response->getStatusCode() );
		$this->assertSame( 'Bearer realm="mcp"', $response->getHeaderLine( 'WWW-Authenticate' ) );
		$body = json_decode( (string)$response->getBody(), true );
		$this->assertSame( 'Authentication failed. (#9) Bearer token did not match the configured secret.', $body['message'] );
	}
```

`testInvalidBearerTokenIsRejectedWith401` (the existing test) is
**unchanged** — it only checks status code and the plain
`WWW-Authenticate: Bearer realm="mcp"` header, both of which stay the same;
it doesn't assert on message text, so the message wording change ("Invalid
bearer token" → "Authentication failed.") doesn't break it.

- [ ] **Step 2: Run the tests to verify they fail**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Rest/McpPostHandlerTest.php
```

Expected: FAIL on the new tests — messages are still the old plain text
with no `(#N)` suffix, and `HashConfig` throws `ConfigException` on
`McpVerboseErrors` wherever it's referenced but not yet declared as config
(this also affects the *existing* tests until the config default is added
in Step 1 above — that's why Step 1 updates `newHandler()` and the two
standalone `HashConfig` blocks before this run).

- [ ] **Step 3: Add `McpVerboseErrors` to `extension.json`**

In the `config` object, add a new entry after `McpServiceUsername`:

```json
		"McpVerboseErrors": {
			"value": false,
			"description": "When true, every MCP endpoint rejection (origin, rate limit, body size, authentication failure, malformed request) includes a stable numbered reason and detail in its message — see docs/superpowers/specs/2026-08-25-oauth-route-c-design.md §6. Off by default: these are error responses on a public endpoint, and verbose detail (rate-limit thresholds, exact config problems) can reveal infrastructure details to any caller, including anonymous or malicious ones. Enable only for controlled debugging, not as a production default."
		}
```

- [ ] **Step 4: Update `McpPostHandler::httpErrorResponse()` and its call sites**

No new `use` statement is needed in `includes/Rest/McpPostHandler.php` —
its namespace is `MediaWiki\Extension\Mcp\Rest` (see its existing
`namespace` line), the same one Task 1 created `VerboseErrorReason` in, so
`VerboseErrorReason::...` resolves directly with no import.

Replace `httpErrorResponse()`:

```php
	private function httpErrorResponse(
		int $code,
		string $message,
		?int $reasonCode = null,
		?string $detail = null
	): Response {
		if ( $reasonCode !== null && $this->config->get( 'McpVerboseErrors' ) ) {
			$message .= VerboseErrorReason::format( $reasonCode, $detail );
		}
		$response = $this->getResponseFactory()->createHttpError( $code, [ 'message' => $message ] );
		$response->setHeader( 'Cache-Control', 'no-store' );
		return $response;
	}
```

Update the three existing HTTP-error call sites in `execute()`:

```php
		$origin = $this->getRequest()->getHeaderLine( 'Origin' );
		if ( $origin !== '' && !$this->isAllowedOrigin( $origin ) ) {
			$this->logRequest( null, null, null, $clientIp, $startTime );
			return $this->httpErrorResponse(
				403,
				'Origin not allowed',
				VerboseErrorReason::ORIGIN_REJECTED,
				"Origin '$origin' is not in the configured allowlist."
			);
		}

		if ( $this->isRateLimited( $clientIp ) ) {
			$this->logRequest( null, null, null, $clientIp, $startTime );
			return $this->httpErrorResponse(
				429,
				'Too many requests',
				VerboseErrorReason::RATE_LIMITED,
				'Rate limit exceeded: ' . $this->config->get( 'McpRateLimit' )
					. ' requests per ' . $this->config->get( 'McpRateLimitWindow' ) . 's for this IP.'
			);
		}

		$rawBody = $this->getRequest()->getBody()->getContents();
		if ( strlen( $rawBody ) > self::MAX_BODY_BYTES ) {
			$this->logRequest( null, null, null, $clientIp, $startTime );
			return $this->httpErrorResponse(
				413,
				'Request body too large',
				VerboseErrorReason::BODY_TOO_LARGE,
				'Request body was ' . strlen( $rawBody ) . ' bytes; limit is ' . self::MAX_BODY_BYTES . ' bytes.'
			);
		}
```

Update the `MCP-Protocol-Version` negotiation's `catch` block:

```php
		} catch ( HttpException $e ) {
			$this->logRequest( $method, $toolName, null, $clientIp, $startTime );
			return $this->httpErrorResponse(
				(int)$e->getCode(),
				$e->getMessage(),
				VerboseErrorReason::UNSUPPORTED_PROTOCOL_VERSION
			);
		}
```

(No `$detail` argument here — `$e->getMessage()` from
`ProtocolVersion::negotiate()` already names the specific unsupported
version string, so the reason number alone is enough; there's nothing
further to add without repeating the same text.)

- [ ] **Step 5: Wire verbose reasons into `decodeBody()`'s JSON-RPC error paths**

`decodeBody()` throws four distinct `RpcException`s today; two map to
`VerboseErrorReason::PARSE_ERROR` (empty body, JSON syntax error) and two
to `VerboseErrorReason::INVALID_REQUEST_SHAPE` (batch request, non-object
body) — spec §6.2 rows 4 and 5. Unlike the HTTP-error paths, these
messages are already specific by default (they include
`json_last_error_msg()` or name the exact shape problem), so verbose mode
only adds the `(#N)` tag itself, no extra `$detail` string — reuse
`VerboseErrorReason::format()` with its `$detail` argument omitted.

Add these two test methods to `tests/phpunit/unit/Rest/McpPostHandlerTest.php`,
alongside the ones from Step 1:

```php
	public function testParseErrorMessageStaysPlainWhenVerboseIsOff(): void {
		$request = new RequestData( [
			'method' => 'POST',
			'headers' => [ 'Content-Type' => 'application/json' ],
			'bodyContents' => 'not json',
		] );

		$response = $this->executeHandler(
			$this->newHandler( [ 'McpRateLimit' => 0, 'McpVerboseErrors' => false ] ),
			$request,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.3.6' )
		);

		$body = json_decode( (string)$response->getBody(), true );
		$this->assertStringStartsWith( 'Parse error: ', $body['error']['message'] );
		$this->assertStringNotContainsString( '(#4)', $body['error']['message'] );
	}

	public function testParseErrorMessageIncludesReasonTagWhenVerboseIsOn(): void {
		$request = new RequestData( [
			'method' => 'POST',
			'headers' => [ 'Content-Type' => 'application/json' ],
			'bodyContents' => 'not json',
		] );

		$response = $this->executeHandler(
			$this->newHandler( [ 'McpRateLimit' => 0, 'McpVerboseErrors' => true ] ),
			$request,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.3.7' )
		);

		$body = json_decode( (string)$response->getBody(), true );
		$this->assertStringContainsString( ' (#4)', $body['error']['message'] );
	}

	public function testBatchRequestMessageIncludesReasonTagWhenVerboseIsOn(): void {
		$request = new RequestData( [
			'method' => 'POST',
			'headers' => [ 'Content-Type' => 'application/json' ],
			'bodyContents' => '[]',
		] );

		$response = $this->executeHandler(
			$this->newHandler( [ 'McpRateLimit' => 0, 'McpVerboseErrors' => true ] ),
			$request,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.3.8' )
		);

		$body = json_decode( (string)$response->getBody(), true );
		$this->assertSame( 'Batch requests are not supported (#5)', $body['error']['message'] );
	}
```

Then update `decodeBody()` in `includes/Rest/McpPostHandler.php`:

```php
	private function decodeBody( string $rawBody ): array {
		$verbose = (bool)$this->config->get( 'McpVerboseErrors' );

		if ( $rawBody === '' ) {
			throw new RpcException(
				ErrorCode::PARSE_ERROR,
				'Empty request body' . ( $verbose ? VerboseErrorReason::format( VerboseErrorReason::PARSE_ERROR ) : '' )
			);
		}

		$decoded = json_decode( $rawBody, true );
		if ( json_last_error() !== JSON_ERROR_NONE ) {
			throw new RpcException(
				ErrorCode::PARSE_ERROR,
				'Parse error: ' . json_last_error_msg()
					. ( $verbose ? VerboseErrorReason::format( VerboseErrorReason::PARSE_ERROR ) : '' )
			);
		}

		// json_decode(..., true) can't tell a JSON object from a JSON array
		// once both decode to a PHP array — `{}` and `[]` are indistinguishable
		// via array_is_list(). Check the top-level shape without the assoc
		// flag instead, so an empty object isn't misclassified as a batch.
		if ( is_array( json_decode( $rawBody ) ) ) {
			// Batching was removed in MCP 2025-06-18 (see PLAN.md §4).
			throw new RpcException(
				ErrorCode::INVALID_REQUEST,
				'Batch requests are not supported'
					. ( $verbose ? VerboseErrorReason::format( VerboseErrorReason::INVALID_REQUEST_SHAPE ) : '' )
			);
		}

		if ( !is_array( $decoded ) ) {
			throw new RpcException(
				ErrorCode::INVALID_REQUEST,
				'Request body must be a JSON object'
					. ( $verbose ? VerboseErrorReason::format( VerboseErrorReason::INVALID_REQUEST_SHAPE ) : '' )
			);
		}

		return $decoded;
	}
```

Run the three new tests to verify they fail first (the existing messages
don't have the `(#N)` tag yet), then apply the `decodeBody()` change above
and re-run to verify they pass:

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Rest/McpPostHandlerTest.php --filter 'testParseError|testBatchRequest'
```

Expected: FAIL, then (after the `decodeBody()` change) PASS.

- [ ] **Step 6: Update the bearer-auth block to consume `AuthenticationOutcome`**

Replace the existing block:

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

with:

```php
		$bearerHeader = $this->getRequest()->getHeaderLine( 'Authorization' ) ?: null;
		$outcome = $this->requestAuthenticator->authenticate( $bearerHeader, $this->getAuthority() );
		if ( $outcome->getAuthority() === null ) {
			$this->logRequest( $method, $toolName, null, $clientIp, $startTime );
			$response = $this->httpErrorResponse(
				401,
				'Authentication failed.',
				$outcome->getFailureReason(),
				$outcome->getFailureDetail()
			);
			$response->setHeader( 'WWW-Authenticate', 'Bearer realm="mcp"' );
			return $response;
		}
		$authority = $outcome->getAuthority();
```

(Task 5 replaces this whole block again to add the OAuth branch — this
step's version is the Route-B-only intermediate state, and both this
task's tests and Task 3's should already be green before Task 5 starts.)

- [ ] **Step 7: Run the tests to verify they pass**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Rest/McpPostHandlerTest.php
```

Expected: PASS — all pre-existing tests plus the 8 new ones from Steps 1
and 5 (5 HTTP-error-path tests plus 3 JSON-RPC-path tests).

- [ ] **Step 8: Run the full unit suite as a regression check**

```bash
cd mediawiki-core
COMPOSER_ALLOW_SUPERUSER=1 composer phpunit:unit
```

Expected: PASS (no regressions elsewhere).

- [ ] **Step 9: Run phpcs**

```bash
composer test
```

Expected: PASS.

- [ ] **Step 10: Commit**

```bash
git add includes/Rest/McpPostHandler.php extension.json tests/phpunit/unit/Rest/McpPostHandlerTest.php
git commit -m "feat: wire verbose error reasons into all existing McpPostHandler rejection paths"
```

---

### Task 5: Route C auto-detection — `resolveOAuthAuthority()`

**Files:**
- Modify: `includes/Rest/McpPostHandler.php`
- Modify: `tests/phpunit/unit/Rest/McpPostHandlerTest.php`
- Create: `tests/phpunit/unit/Rest/OAuthSessionProviderFixture.php`

**Interfaces:**
- Consumes: `AuthenticationOutcome`/`VerboseErrorReason` (already wired by
  Task 4), `MediaWiki\Registration\ExtensionRegistry` (core).
- Produces (test-only): a conditionally-declared
  `MediaWiki\Extension\OAuth\SessionProvider` stub class, `require_once`'d
  from `McpPostHandlerTest.php`. `resolveOAuthAuthority()`'s `instanceof`
  check needs a *real, loadable* class with that exact name to test against
  — `class_exists()` returns false for an unloaded class regardless of what
  a mock claims to be, so mocking the real (uninstalled) OAuth class would
  fatal with "class does not exist." The stub is guarded by
  `class_exists( ..., false )` so it never redeclares if a real
  `Extension:OAuth` install ever is present in the same test run.
- Produces: `McpPostHandler::__construct( ..., ?LoggerInterface $logger =
  null, ?bool $oauthExtensionLoaded = null )` — one new optional trailing
  constructor parameter, defaulting to a real
  `ExtensionRegistry::getInstance()->isLoaded( 'OAuth' )` check when
  omitted, so the real route wiring in `extension.json` (which never lists
  this parameter, same as `$logger`) needs no change, while tests can pass
  `true`/`false` directly instead of needing a real `Extension:OAuth`
  install. A new private method
  `resolveOAuthAuthority(): AuthenticationOutcome`.

- [ ] **Step 1: Write the failing tests**

First, create `tests/phpunit/unit/Rest/OAuthSessionProviderFixture.php` —
this is what makes the OAuth-session tests below possible without a real
`Extension:OAuth` install:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\OAuth;

// Test-only stand-in for Extension:OAuth's real SessionProvider class.
// McpPostHandler::resolveOAuthAuthority() checks
// `class_exists( '\MediaWiki\Extension\OAuth\SessionProvider' )` before an
// `instanceof` test — class_exists() returns false for a class that isn't
// actually loaded, regardless of what a PHPUnit mock claims to be, so
// mocking the real (uninstalled) class would fatal with "class does not
// exist" rather than behave like a normal mock. Declaring a minimal real
// class with the exact same fully-qualified name makes both class_exists()
// and instanceof behave correctly in this test file. Guarded so it never
// redeclares if a real Extension:OAuth install is ever present in the same
// test run.
if ( !class_exists( SessionProvider::class, false ) ) {
	class SessionProvider {
	}
}
```

Add this `require_once` to `tests/phpunit/unit/Rest/McpPostHandlerTest.php`,
directly after its `use` import block and before the `class
McpPostHandlerTest` declaration:

```php
require_once __DIR__ . '/OAuthSessionProviderFixture.php';
```

Then extend `newHandler()` to accept the new constructor parameter:

```php
	private function newHandler(
		array $configOverrides = [],
		?HashBagOStuff $cache = null,
		?LoggerInterface $logger = null,
		?RequestAuthenticator $requestAuthenticator = null,
		?bool $oauthExtensionLoaded = null
	): McpPostHandler {
		$config = new HashConfig( $configOverrides + [
			'McpAllowedOrigins' => [],
			'McpRateLimit' => 3,
			'McpRateLimitWindow' => 60,
			'McpBearerToken' => '',
			'McpServiceUsername' => '',
			'McpVerboseErrors' => false,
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
			$logger,
			$oauthExtensionLoaded
		);
	}
```

`executeHandler()` (from `HandlerTestTrait`) builds the request's session
internally from the `$session` argument already passed to every call in
this file — to make a request look like it came through OAuth's own
`SessionProvider`, mock `getProvider()` on that session. Add this new
helper alongside the existing `newSessionFromIp()`:

```php
	private function newOAuthSession( string $ip, bool $resolvesToRealUser ) {
		$fauxRequest = new FauxRequest();
		$fauxRequest->setIP( $ip );

		$session = $this->getSession( true );
		$session->method( 'getRequest' )->willReturn( $fauxRequest );
		$session->method( 'getProvider' )->willReturn(
			$this->createMock( \MediaWiki\Extension\OAuth\SessionProvider::class )
		);

		return $session;
	}
```

`$resolvesToRealUser` is accepted for readability at call sites but not
used inside this helper — whether the *Authority* resolves to a real user
is controlled by the `$authority` argument passed to `executeHandler()`
separately, not by the session mock. Now add the test methods:

```php
	public function testOAuthLoadedWithRealAuthorityIsUsedDirectly(): void {
		$realUser = new SimpleAuthority( new UserIdentityValue( 5, 'RealOAuthUser' ), [ 'read' ] );

		$response = $this->executeHandler(
			$this->newHandler( [ 'McpRateLimit' => 0 ], null, null, null, true ),
			$this->newRequest(),
			[],
			[],
			[],
			[],
			$realUser,
			$this->newOAuthSession( '10.0.4.1', true )
		);

		$this->assertSame( 200, $response->getStatusCode() );
	}

	public function testOAuthLoadedWithAnonymousResultReturns401(): void {
		$anonymous = new SimpleAuthority( new UserIdentityValue( 0, '127.0.0.1' ), [] );

		$response = $this->executeHandler(
			$this->newHandler( [ 'McpRateLimit' => 0, 'McpVerboseErrors' => true ], null, null, null, true ),
			$this->newRequest(),
			[],
			[],
			[],
			[],
			$anonymous,
			$this->newOAuthSession( '10.0.4.2', false )
		);

		$this->assertSame( 401, $response->getStatusCode() );
		$this->assertSame( 'Bearer realm="mcp"', $response->getHeaderLine( 'WWW-Authenticate' ) );
		$body = json_decode( (string)$response->getBody(), true );
		$this->assertSame(
			'Authentication failed. (#11) OAuth token invalid, expired, or unrecognized.',
			$body['message']
		);
	}

	public function testOAuthLoadedButNoOAuthSessionStaysAnonymousRouteA(): void {
		// OAuth is loaded, but this particular request never went through
		// OAuth's SessionProvider at all (e.g. no Authorization header) —
		// must behave exactly like ordinary Route A, not 401.
		$anonymous = new SimpleAuthority( new UserIdentityValue( 0, '127.0.0.1' ), [] );

		$response = $this->executeHandler(
			$this->newHandler( [ 'McpRateLimit' => 0 ], null, null, null, true ),
			$this->newRequest(),
			[],
			[],
			[],
			[],
			$anonymous,
			$this->newSessionFromIp( '10.0.4.3' )
		);

		$this->assertSame( 200, $response->getStatusCode() );
	}

	public function testOAuthNotLoadedFallsBackToRouteB(): void {
		// oauthExtensionLoaded explicitly false, and no bearer token
		// configured — must behave exactly like today's Route A.
		$response = $this->executeHandler(
			$this->newHandler( [ 'McpRateLimit' => 0 ], null, null, null, false ),
			$this->newRequest(),
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.4.4' )
		);

		$this->assertSame( 200, $response->getStatusCode() );
	}
```

- [ ] **Step 2: Run the tests to verify they fail**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Rest/McpPostHandlerTest.php
```

Expected: FAIL — `McpPostHandler`'s constructor doesn't accept an 10th
argument yet (silently ignored by PHP's extra-positional-arguments
behavior, so this compiles), and there is no OAuth branch at all, so
`testOAuthLoadedWithAnonymousResultReturns401` in particular fails (gets
200 via the Route B/Route A fallback instead of 401).

- [ ] **Step 3: Implement `resolveOAuthAuthority()` and wire the branch**

In `includes/Rest/McpPostHandler.php`, add the import:

```php
use MediaWiki\Registration\ExtensionRegistry;
```

Update the property list and constructor:

```php
	private RevisionLookup $revisionLookup;
	private SearchEngineFactory $searchEngineFactory;
	private TitleFactory $titleFactory;
	private Config $config;
	private IConnectionProvider $connectionProvider;
	private BagOStuff $rateLimitCache;
	private WikiPageFactory $wikiPageFactory;
	private RequestAuthenticator $requestAuthenticator;
	private LoggerInterface $logger;
	private bool $oauthExtensionLoaded;

	public function __construct(
		RevisionLookup $revisionLookup,
		SearchEngineFactory $searchEngineFactory,
		TitleFactory $titleFactory,
		Config $config,
		IConnectionProvider $connectionProvider,
		BagOStuff $rateLimitCache,
		WikiPageFactory $wikiPageFactory,
		RequestAuthenticator $requestAuthenticator,
		?LoggerInterface $logger = null,
		?bool $oauthExtensionLoaded = null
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
		$this->oauthExtensionLoaded = $oauthExtensionLoaded
			?? ExtensionRegistry::getInstance()->isLoaded( 'OAuth' );
	}
```

Replace the bearer-auth block from Task 4's Step 6 with:

```php
		$bearerHeader = $this->getRequest()->getHeaderLine( 'Authorization' ) ?: null;
		$outcome = $this->oauthExtensionLoaded
			? $this->resolveOAuthAuthority()
			: $this->requestAuthenticator->authenticate( $bearerHeader, $this->getAuthority() );
		if ( $outcome->getAuthority() === null ) {
			$this->logRequest( $method, $toolName, null, $clientIp, $startTime );
			$response = $this->httpErrorResponse(
				401,
				'Authentication failed.',
				$outcome->getFailureReason(),
				$outcome->getFailureDetail()
			);
			$response->setHeader( 'WWW-Authenticate', 'Bearer realm="mcp"' );
			return $response;
		}
		$authority = $outcome->getAuthority();
```

Add the new private method, near `isAllowedOrigin()`:

```php
	/**
	 * Route C: on a wiki with Extension:OAuth loaded, that extension's own
	 * SessionProvider already resolves $this->getAuthority() to the correct
	 * per-user identity before this code runs (or leaves it anonymous, if
	 * no OAuth attempt was made at all — ordinary Route A applies then).
	 * The one case needing explicit handling: OAuth's SessionProvider
	 * engaged (it matches on the mere presence of an Authorization header,
	 * per the spec's root-cause section) but failed to validate the token,
	 * leaving the ambient Authority anonymous — that must 401, not silently
	 * degrade to an anonymous read-only session, matching Route B's
	 * existing behaviour for a bad token.
	 */
	private function resolveOAuthAuthority(): AuthenticationOutcome {
		$authority = $this->getAuthority();
		$provider = $this->getSession()->getProvider();

		$isOAuthSession = class_exists( '\MediaWiki\Extension\OAuth\SessionProvider' )
			&& $provider instanceof \MediaWiki\Extension\OAuth\SessionProvider;

		if ( $isOAuthSession && !$authority->isRegistered() ) {
			return AuthenticationOutcome::failure(
				VerboseErrorReason::ROUTE_C_OAUTH_TOKEN_INVALID,
				'OAuth token invalid, expired, or unrecognized.'
			);
		}

		return AuthenticationOutcome::success( $authority );
	}
```

Add the import for `AuthenticationOutcome`:

```php
use MediaWiki\Extension\Mcp\Auth\AuthenticationOutcome;
```

- [ ] **Step 4: Run the tests to verify they pass**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Rest/McpPostHandlerTest.php
```

Expected: PASS — all pre-existing tests plus the 4 new ones from Step 1.

- [ ] **Step 5: Run the full unit suite as a regression check**

```bash
cd mediawiki-core
COMPOSER_ALLOW_SUPERUSER=1 composer phpunit:unit
```

Expected: PASS.

- [ ] **Step 6: Run phpcs**

```bash
composer test
```

Expected: PASS.

- [ ] **Step 7: Commit**

```bash
git add includes/Rest/McpPostHandler.php tests/phpunit/unit/Rest/McpPostHandlerTest.php \
  tests/phpunit/unit/Rest/OAuthSessionProviderFixture.php
git commit -m "feat: auto-detect Route C (OAuth) via ExtensionRegistry, add resolveOAuthAuthority"
```

---

### Task 6: `/.well-known/oauth-protected-resource` (RFC 9728)

**Files:**
- Create: `includes/Rest/OAuthProtectedResourceHandler.php`
- Modify: `extension.json` (new `RestRoutes` entry)
- Test: `tests/phpunit/integration/Rest/OAuthProtectedResourceHandlerTest.php`

This is an integration test, not unit, because it needs a real `Config`
service resolved through `MediaWikiServices` (`CanonicalServer`/`ScriptPath`
have core-computed defaults that are awkward to fake convincingly with a
bare `HashConfig` — using the real service, as `DEV-SETUP.md` already
documents for this project's DB-backed tests, is simpler and just as fast
here since this handler touches no database).

**Interfaces:**
- Consumes: `Config` (core, `MainConfig` service — `CanonicalServer`,
  `ScriptPath`).
- Produces: `OAuthProtectedResourceHandler::execute()` returning a JSON
  `Response` with `resource` and `authorization_servers` keys. No other
  task in this plan consumes this class directly — it's registered purely
  via `extension.json`'s `RestRoutes`.

- [ ] **Step 1: Write the failing test**

Create `tests/phpunit/integration/Rest/OAuthProtectedResourceHandlerTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Rest;

use MediaWiki\Extension\Mcp\Rest\OAuthProtectedResourceHandler;
use MediaWiki\Rest\RequestData;
use MediaWiki\Tests\Rest\Handler\HandlerTestTrait;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Rest\OAuthProtectedResourceHandler
 */
class OAuthProtectedResourceHandlerTest extends MediaWikiIntegrationTestCase {

	use HandlerTestTrait;

	public function testReturnsResourceAndAuthorizationServers(): void {
		$config = $this->getServiceContainer()->getMainConfig();
		$handler = new OAuthProtectedResourceHandler( $config );

		$response = $this->executeHandler( $handler, new RequestData( [ 'method' => 'GET' ] ) );

		$this->assertSame( 200, $response->getStatusCode() );
		$body = json_decode( (string)$response->getBody(), true );

		$server = $config->get( 'CanonicalServer' );
		$scriptPath = $config->get( 'ScriptPath' );

		$this->assertSame( "$server$scriptPath/rest.php/mcp/v0", $body['resource'] );
		$this->assertSame( [ $server ], $body['authorization_servers'] );
	}
}
```

- [ ] **Step 2: Run the test to verify it fails**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Rest/OAuthProtectedResourceHandlerTest.php
```

Expected: FAIL — `OAuthProtectedResourceHandler` does not exist yet.

- [ ] **Step 3: Implement `OAuthProtectedResourceHandler`**

Create `includes/Rest/OAuthProtectedResourceHandler.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Rest;

use Config;
use MediaWiki\Rest\Handler;

/**
 * Serves /.well-known/oauth-protected-resource (RFC 9728) so an
 * OAuth-capable MCP client can discover this server's authorization server
 * from the resource_metadata URL in a 401's WWW-Authenticate header.
 *
 * Served under /rest.php/ rather than the site root — RFC 9728 §5.1 has the
 * client fetch whatever URL the challenge names literally, so this doesn't
 * need to live at the conventional root-level path. See
 * docs/superpowers/specs/2026-08-25-oauth-route-c-design.md §3.2 for the
 * root-vs-REST-route tradeoff and the plan to verify this live before
 * assuming it's sufficient for every real client.
 */
final class OAuthProtectedResourceHandler extends Handler {

	private Config $config;

	public function __construct( Config $config ) {
		$this->config = $config;
	}

	public function needsReadAccess(): bool {
		return false;
	}

	public function execute() {
		$server = $this->config->get( 'CanonicalServer' );
		$scriptPath = $this->config->get( 'ScriptPath' );

		return $this->getResponseFactory()->createJson( [
			'resource' => "$server$scriptPath/rest.php/mcp/v0",
			'authorization_servers' => [ $server ],
		] );
	}
}
```

- [ ] **Step 4: Register the route in `extension.json`**

In the `RestRoutes` array, add after the existing `/mcp/v0` entry:

```json
		{
			"path": "/.well-known/oauth-protected-resource",
			"method": "GET",
			"class": "MediaWiki\\Extension\\Mcp\\Rest\\OAuthProtectedResourceHandler",
			"services": [
				"MainConfig"
			]
		}
```

- [ ] **Step 5: Run the test to verify it passes**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Rest/OAuthProtectedResourceHandlerTest.php
```

Expected: PASS.

- [ ] **Step 6: Run phpcs**

```bash
composer test
```

Expected: PASS.

- [ ] **Step 7: Commit**

```bash
git add includes/Rest/OAuthProtectedResourceHandler.php extension.json \
  tests/phpunit/integration/Rest/OAuthProtectedResourceHandlerTest.php
git commit -m "feat: serve /.well-known/oauth-protected-resource (RFC 9728)"
```

---

### Task 7: `/.well-known/oauth-authorization-server` (RFC 8414)

**Files:**
- Create: `includes/Rest/OAuthAuthorizationServerHandler.php`
- Modify: `extension.json` (new `RestRoutes` entry)
- Test: `tests/phpunit/integration/Rest/OAuthAuthorizationServerHandlerTest.php`

**Interfaces:**
- Consumes: `Config` (core, `MainConfig` — same two keys as Task 6).
- Produces: `OAuthAuthorizationServerHandler::execute()` returning a JSON
  `Response` with `issuer`, `authorization_endpoint`, `token_endpoint`,
  `code_challenge_methods_supported`, `response_types_supported`,
  `grant_types_supported`. Standalone, like Task 6 — no other task consumes
  this class directly.

- [ ] **Step 1: Write the failing test**

Create `tests/phpunit/integration/Rest/OAuthAuthorizationServerHandlerTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Rest;

use MediaWiki\Extension\Mcp\Rest\OAuthAuthorizationServerHandler;
use MediaWiki\Rest\RequestData;
use MediaWiki\Tests\Rest\Handler\HandlerTestTrait;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Rest\OAuthAuthorizationServerHandler
 */
class OAuthAuthorizationServerHandlerTest extends MediaWikiIntegrationTestCase {

	use HandlerTestTrait;

	public function testReturnsWellFormedAuthorizationServerMetadata(): void {
		$config = $this->getServiceContainer()->getMainConfig();
		$handler = new OAuthAuthorizationServerHandler( $config );

		$response = $this->executeHandler( $handler, new RequestData( [ 'method' => 'GET' ] ) );

		$this->assertSame( 200, $response->getStatusCode() );
		$body = json_decode( (string)$response->getBody(), true );

		$server = $config->get( 'CanonicalServer' );
		$scriptPath = $config->get( 'ScriptPath' );

		$this->assertSame( $server, $body['issuer'] );
		$this->assertSame( "$server$scriptPath/rest.php/oauth2/authorize", $body['authorization_endpoint'] );
		$this->assertSame( "$server$scriptPath/rest.php/oauth2/access_token", $body['token_endpoint'] );
		$this->assertSame( [ 'S256' ], $body['code_challenge_methods_supported'] );
		$this->assertSame( [ 'code' ], $body['response_types_supported'] );
		$this->assertSame( [ 'authorization_code', 'refresh_token' ], $body['grant_types_supported'] );
	}
}
```

- [ ] **Step 2: Run the test to verify it fails**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Rest/OAuthAuthorizationServerHandlerTest.php
```

Expected: FAIL — `OAuthAuthorizationServerHandler` does not exist yet.

- [ ] **Step 3: Implement `OAuthAuthorizationServerHandler`**

Create `includes/Rest/OAuthAuthorizationServerHandler.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Rest;

use Config;
use MediaWiki\Rest\Handler;

/**
 * Serves /.well-known/oauth-authorization-server (RFC 8414), pointing at
 * Extension:OAuth's own /rest.php/oauth2/{authorize,access_token} endpoints
 * — that extension implements the actual OAuth 2.1 flow; this document
 * only advertises where it lives. See
 * docs/superpowers/specs/2026-08-25-oauth-route-c-design.md §3.2.
 */
final class OAuthAuthorizationServerHandler extends Handler {

	private Config $config;

	public function __construct( Config $config ) {
		$this->config = $config;
	}

	public function needsReadAccess(): bool {
		return false;
	}

	public function execute() {
		$server = $this->config->get( 'CanonicalServer' );
		$scriptPath = $this->config->get( 'ScriptPath' );

		return $this->getResponseFactory()->createJson( [
			'issuer' => $server,
			'authorization_endpoint' => "$server$scriptPath/rest.php/oauth2/authorize",
			'token_endpoint' => "$server$scriptPath/rest.php/oauth2/access_token",
			'code_challenge_methods_supported' => [ 'S256' ],
			'response_types_supported' => [ 'code' ],
			'grant_types_supported' => [ 'authorization_code', 'refresh_token' ],
		] );
	}
}
```

- [ ] **Step 4: Register the route in `extension.json`**

In the `RestRoutes` array, add after the `/.well-known/oauth-protected-resource`
entry from Task 6:

```json
		{
			"path": "/.well-known/oauth-authorization-server",
			"method": "GET",
			"class": "MediaWiki\\Extension\\Mcp\\Rest\\OAuthAuthorizationServerHandler",
			"services": [
				"MainConfig"
			]
		}
```

- [ ] **Step 5: Run the test to verify it passes**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Rest/OAuthAuthorizationServerHandlerTest.php
```

Expected: PASS.

- [ ] **Step 6: Update `McpPostHandler`'s 401 to advertise `resource_metadata` only when OAuth is active**

In `includes/Rest/McpPostHandler.php`, update the 401 block from Task 5 to
add the `resource_metadata` parameter — but only for Route C, since
advertising an OAuth discovery URL on a wiki without `Extension:OAuth`
would point clients at endpoints that don't exist:

```php
		$bearerHeader = $this->getRequest()->getHeaderLine( 'Authorization' ) ?: null;
		$outcome = $this->oauthExtensionLoaded
			? $this->resolveOAuthAuthority()
			: $this->requestAuthenticator->authenticate( $bearerHeader, $this->getAuthority() );
		if ( $outcome->getAuthority() === null ) {
			$this->logRequest( $method, $toolName, null, $clientIp, $startTime );
			$response = $this->httpErrorResponse(
				401,
				'Authentication failed.',
				$outcome->getFailureReason(),
				$outcome->getFailureDetail()
			);
			$wwwAuthenticate = 'Bearer realm="mcp"';
			if ( $this->oauthExtensionLoaded ) {
				$server = $this->config->get( 'CanonicalServer' );
				$scriptPath = $this->config->get( 'ScriptPath' );
				$wwwAuthenticate .= ', resource_metadata="'
					. "$server$scriptPath/rest.php/.well-known/oauth-protected-resource"
					. '"';
			}
			$response->setHeader( 'WWW-Authenticate', $wwwAuthenticate );
			return $response;
		}
		$authority = $outcome->getAuthority();
```

Add this test to `tests/phpunit/unit/Rest/McpPostHandlerTest.php`, replacing
Task 5's `testOAuthLoadedWithAnonymousResultReturns401` (same scenario, now
also asserting the header):

```php
	public function testOAuthLoadedWithAnonymousResultReturns401WithResourceMetadata(): void {
		$anonymous = new SimpleAuthority( new UserIdentityValue( 0, '127.0.0.1' ), [] );
		$config = $this->getServiceContainer()->getMainConfig();

		$response = $this->executeHandler(
			$this->newHandler( [ 'McpRateLimit' => 0, 'McpVerboseErrors' => true ], null, null, null, true ),
			$this->newRequest(),
			[],
			[],
			[],
			[],
			$anonymous,
			$this->newOAuthSession( '10.0.4.2', false )
		);

		$this->assertSame( 401, $response->getStatusCode() );
		$this->assertStringStartsWith( 'Bearer realm="mcp", resource_metadata="', $response->getHeaderLine( 'WWW-Authenticate' ) );
		$this->assertStringEndsWith( '/rest.php/.well-known/oauth-protected-resource"', $response->getHeaderLine( 'WWW-Authenticate' ) );
	}
```

This new test needs `$this->getServiceContainer()` — since
`McpPostHandlerTest` extends `MediaWikiUnitTestCase`, not
`MediaWikiIntegrationTestCase`, that method isn't available. Use a fixed,
explicit `HashConfig` value instead — add `'CanonicalServer' => 'https://wiki.example'`
and `'ScriptPath' => ''` to this test's config override, and assert the
exact resulting string instead of a prefix/suffix check:

```php
	public function testOAuthLoadedWithAnonymousResultReturns401WithResourceMetadata(): void {
		$anonymous = new SimpleAuthority( new UserIdentityValue( 0, '127.0.0.1' ), [] );

		$response = $this->executeHandler(
			$this->newHandler(
				[
					'McpRateLimit' => 0,
					'McpVerboseErrors' => true,
					'CanonicalServer' => 'https://wiki.example',
					'ScriptPath' => '',
				],
				null,
				null,
				null,
				true
			),
			$this->newRequest(),
			[],
			[],
			[],
			[],
			$anonymous,
			$this->newOAuthSession( '10.0.4.2', false )
		);

		$this->assertSame( 401, $response->getStatusCode() );
		$this->assertSame(
			'Bearer realm="mcp", resource_metadata="https://wiki.example/rest.php/.well-known/oauth-protected-resource"',
			$response->getHeaderLine( 'WWW-Authenticate' )
		);
	}
```

Delete Task 5's `testOAuthLoadedWithAnonymousResultReturns401` method
entirely (this one supersedes it — keeping both would duplicate the same
scenario).

- [ ] **Step 7: Run the tests to verify they pass**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Rest/McpPostHandlerTest.php
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Rest/OAuthAuthorizationServerHandlerTest.php
```

Expected: PASS.

- [ ] **Step 8: Run the full unit and integration suites as a regression check**

```bash
cd mediawiki-core
COMPOSER_ALLOW_SUPERUSER=1 composer phpunit:unit
php vendor/bin/phpunit -c phpunit.xml.dist --testsuite=extensions:integration
```

Expected: PASS.

- [ ] **Step 9: Run phpcs**

```bash
composer test
```

Expected: PASS.

- [ ] **Step 10: Commit**

```bash
git add includes/Rest/OAuthAuthorizationServerHandler.php includes/Rest/McpPostHandler.php \
  extension.json tests/phpunit/unit/Rest/McpPostHandlerTest.php \
  tests/phpunit/integration/Rest/OAuthAuthorizationServerHandlerTest.php
git commit -m "feat: serve /.well-known/oauth-authorization-server, scope resource_metadata to Route C"
```

---

### Task 8: Version bump and tracking docs

**Files:**
- Modify: `extension.json` (version bump)
- Modify: `TODO.md`
- Modify: `README.md`

**Interfaces:** None — documentation and metadata only.

- [ ] **Step 1: Bump the version**

In `extension.json`, change:

```json
	"version": "0.5.0",
```

to:

```json
	"version": "0.5.5",
```

- [ ] **Step 2: Check off the completed Phase 3 items in `TODO.md`**

In `TODO.md`'s Phase 3 section, under "Decision: implement Route C...",
change:

```markdown
  - [ ] `/.well-known/oauth-protected-resource` (RFC 9728) — new REST route,
        built dynamically from config, not a static file.
  - [ ] `/.well-known/oauth-authorization-server` (RFC 8414) — same.
  - [ ] `401` + `WWW-Authenticate: Bearer realm="mcp",
        resource_metadata="<url>"` when the session provider is OAuth's but
        the resolved Authority is anonymous (failed/invalid token) —
        genuinely anonymous requests with no OAuth attempt are unaffected.
  - [ ] Manually-registered OAuth consumer via
        `Special:OAuthConsumerRegistration/propose/oauth2` — confirmed this
        is still required: `Extension:OAuth`'s `/oauth2/client` REST route
        requires an already-authenticated wiki cookie session, so it isn't
        usable as anonymous RFC 7591 dynamic client registration.
  - [ ] `$wgMcpVerboseErrors` (default `false`) — appends a stable numbered
        reason + detail to every `McpPostHandler` rejection path (origin,
        rate limit, body size, parse/invalid-request, both 401 paths), not
        just auth. Route B reasons carry real distinguishing detail; the
        Route C/OAuth reason is necessarily one fixed message — MediaWiki
        core discards the specific per-case reason for REST requests
        (`SessionProvider::makeException()`, tracked as Phabricator
        T252591). Full taxonomy: spec §6.
```

to:

```markdown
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
        Not yet live-verified — see "Manual verification for 0.5.5" below.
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
```

Leave
the "Manual verification for 0.5.5 (Route C), once implemented" checklist
entirely unchecked — none of it can be done until this code is live on the
real host.

- [ ] **Step 3: Add the `$wgMcpVerboseErrors` config row to `README.md`**

In `README.md`'s Configuration table, add a new row after
`$wgMcpServiceUsername`:

```markdown
| `$wgMcpVerboseErrors` | `false` | When `true`, every rejection (origin, rate limit, body size, authentication failure, malformed request) includes a stable numbered reason and detail in its error message — see `PLAN.md` §5 and the Route C design spec for the full taxonomy. **Off by default and meant to stay off in production** — these are error responses on a public endpoint, and verbose detail can reveal infrastructure information (rate-limit thresholds, exact configuration problems) to any caller, including anonymous or malicious ones. Enable only for controlled debugging. |
```

- [ ] **Step 4: Commit**

```bash
git add extension.json TODO.md README.md
git commit -m "chore: bump version to 0.5.5 for Route C and verbose errors"
```
