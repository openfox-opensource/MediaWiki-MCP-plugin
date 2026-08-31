# Phase 6 — Gallery Release Prep Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Close every gap between this codebase's actual state and
mediawiki.org's "Best practices for extensions" guide that's realistically
in scope for a third-party, self-hosted extension (not Wikimedia's own
cluster), fix a real CSRF gap the audit surfaced along the way, and
produce the release-history and mediawiki.org documentation a gallery
listing needs.

**Architecture:** Six independent tasks, ordered from fully
self-contained (pure code/config/docs this repo controls) to externally
dependent (a page on mediawiki.org someone has to paste in by hand).
Task 1 is a security fix; Tasks 2–5 are docs/CI/audit work; Task 6
produces a draft for an external wiki page.

**Tech Stack:** PHP 8.4, MediaWiki 1.43 REST/Session APIs, PHPUnit,
GitHub Actions, Markdown.

**Spec:** `docs/superpowers/specs/2026-08-31-phase6-gallery-release-design.md`

## Global Constraints

- No Node.js as a runtime or repo dependency (`AGENTS.md`) — Task 2's
  banana-checker step runs via `npx` inside CI only, nothing added to
  this repo's own `package.json`/`vendor/`.
- No runtime Composer dependencies (`AGENTS.md`) — nothing in this plan
  adds one; `composer.json`'s `require-dev` is untouched.
- PHP 8.4, MediaWiki >= 1.43.0 (`extension.json`) — don't use APIs newer
  than that.
- Every existing test file's established conventions (fixture helpers,
  mock style) are the pattern to match, not a fresh style — see each
  task's cited example file.
- `composer test` (parallel-lint, minus-x, phpcs) and, where touched,
  `composer phpunit`/`phpunit:integration` must stay green after every
  task.

---

## Task 1: Write-tool CSRF gate

**Files:**
- Modify: `includes/Auth/AuthenticationOutcome.php`
- Modify: `includes/Auth/RequestAuthenticator.php`
- Modify: `includes/Rest/McpPostHandler.php`
- Modify: `includes/Protocol/Dispatcher.php`
- Modify: `includes/Protocol/Methods/ToolsCallMethod.php`
- Modify: `PLAN.md`
- Test: `tests/phpunit/unit/Auth/AuthenticationOutcomeTest.php`
- Test: `tests/phpunit/unit/Auth/RequestAuthenticatorTest.php`
- Test: `tests/phpunit/unit/Protocol/DispatcherTest.php`
- Test: `tests/phpunit/unit/Protocol/Methods/ToolsCallMethodTest.php`
- Test: `tests/phpunit/unit/Rest/McpPostHandlerTest.php`

**Interfaces:**
- Produces: `AuthenticationOutcome::success( Authority $authority, bool $isExplicitlyAuthenticated ): self` (breaking change — both args now required) and `AuthenticationOutcome::isExplicitlyAuthenticated(): bool`.
- Produces: `Dispatcher::dispatch( array $decoded, Authority $authority, bool $isExplicitlyAuthenticated = false ): ?array` (new 3rd param, defaulted — existing read-only-focused callers don't need updating).
- Produces: `ToolsCallMethod::handle( array $params, Authority $authority, bool $isExplicitlyAuthenticated ): array` (breaking change — 3rd arg now required, no default, since this is the actual security gate).
- Consumes: nothing new from outside this task.

### Background this task's tests rely on

`Handler::requireSafeAgainstCsrf()` defaults to `false` in MediaWiki core
(`mediawiki-core/includes/Rest/Handler.php:1175`) and `McpPostHandler`
never overrides it, so `Handler::checkSession()`
(`mediawiki-core/includes/Rest/Handler.php:450-457`) never blocks a
CSRF-unsafe ambient session from reaching this route. `ToolsCallMethod`
currently gates write tools on `Authority::isRegistered()` alone
(`includes/Protocol/Methods/ToolsCallMethod.php:48`), so any registered
user's ordinary cookie session (Route A's ambient fallback — see
`RequestAuthenticator`'s own docblock) can currently call write tools
with no CSRF token. `PLAN.md` §5's "Route A" subsection already states
the original intent ("writes impossible" under Route A) — this task
re-establishes that intent in enforced code, it doesn't invent a new
restriction.

- [ ] **Step 1: Write failing tests for `AuthenticationOutcome`'s new flag**

Add to `tests/phpunit/unit/Auth/AuthenticationOutcomeTest.php` (matching
its existing style exactly):

```php
	public function testSuccessCarriesTheAuthorityAndNoFailureReason(): void {
		$authority = new SimpleAuthority( new UserIdentityValue( 1, 'Test' ), [] );
		$outcome = AuthenticationOutcome::success( $authority, true );

		$this->assertSame( $authority, $outcome->getAuthority() );
		$this->assertNull( $outcome->getFailureReason() );
		$this->assertNull( $outcome->getFailureDetail() );
		$this->assertTrue( $outcome->isExplicitlyAuthenticated() );
	}

	public function testSuccessCanCarryAnAmbientNonExplicitAuthority(): void {
		$authority = new SimpleAuthority( new UserIdentityValue( 1, 'Test' ), [] );
		$outcome = AuthenticationOutcome::success( $authority, false );

		$this->assertFalse( $outcome->isExplicitlyAuthenticated() );
	}
```

(Replace the existing `testSuccessCarriesTheAuthorityAndNoFailureReason`
body with the first version above — it's the same test, extended — and
add the second as a new test.)

- [ ] **Step 2: Run to verify it fails**

Run: `composer phpunit` (or, once `mediawiki-core/extensions/Mcp` is
linked per `DEV-SETUP.md`, `cd mediawiki-core && php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Auth/AuthenticationOutcomeTest.php`)
Expected: FAIL — `AuthenticationOutcome::success()` doesn't accept a
2nd argument yet, and `isExplicitlyAuthenticated()` doesn't exist.

- [ ] **Step 3: Implement the `AuthenticationOutcome` change**

Replace the full contents of `includes/Auth/AuthenticationOutcome.php`:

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
 *
 * $isExplicitlyAuthenticated distinguishes a caller who presented a real
 * credential (Route B's shared token, Route C's OAuth grant) from Route
 * A's ambient/cookie-session fallback — see ToolsCallMethod's WriteTool
 * gate, the one place this matters: an ambient session must never be
 * enough to authorize a write, only to read (PLAN.md §5's original
 * intent for Route A).
 */
final class AuthenticationOutcome {

	private ?Authority $authority;
	private bool $isExplicitlyAuthenticated;
	private ?int $failureReason;
	private ?string $failureDetail;

	private function __construct(
		?Authority $authority,
		bool $isExplicitlyAuthenticated,
		?int $failureReason,
		?string $failureDetail
	) {
		$this->authority = $authority;
		$this->isExplicitlyAuthenticated = $isExplicitlyAuthenticated;
		$this->failureReason = $failureReason;
		$this->failureDetail = $failureDetail;
	}

	public static function success( Authority $authority, bool $isExplicitlyAuthenticated ): self {
		return new self( $authority, $isExplicitlyAuthenticated, null, null );
	}

	public static function failure( int $reasonCode, ?string $detail = null ): self {
		return new self( null, false, $reasonCode, $detail );
	}

	public function getAuthority(): ?Authority {
		return $this->authority;
	}

	public function isExplicitlyAuthenticated(): bool {
		return $this->isExplicitlyAuthenticated;
	}

	public function getFailureReason(): ?int {
		return $this->failureReason;
	}

	public function getFailureDetail(): ?string {
		return $this->failureDetail;
	}
}
```

- [ ] **Step 4: Run to verify `AuthenticationOutcomeTest` passes**

Run the same command as Step 2.
Expected: `AuthenticationOutcomeTest` PASSes. `RequestAuthenticatorTest`
and `McpPostHandlerTest` will now fail with an `ArgumentCountError` (both
still call `success()` with 1 arg) — expected at this point, fixed in
the next steps within this same task.

- [ ] **Step 5: Update `RequestAuthenticator`'s three `success()` call sites**

In `includes/Auth/RequestAuthenticator.php`, `authenticate()`: the two
ambient-fallback returns become explicit `false`, the verified-token
return becomes `true`.

```php
	public function authenticate( ?string $authorizationHeader, Authority $fallback ): AuthenticationOutcome {
		$configuredToken = $this->config->get( 'McpBearerToken' );
		if ( !is_string( $configuredToken ) || $configuredToken === '' ) {
			// Route B not configured: bearer auth is off, ignore any header.
			return AuthenticationOutcome::success( $fallback, false );
		}

		if ( $authorizationHeader === null || $authorizationHeader === '' ) {
			return AuthenticationOutcome::success( $fallback, false );
		}
```

...(the malformed-header, token-mismatch, and service-user-misconfigured
`failure(...)` branches in between are unchanged)...

```php
		return AuthenticationOutcome::success( $serviceUser, true );
	}
```

- [ ] **Step 6: Write the failing `RequestAuthenticatorTest` assertions for the flag**

Add `->isExplicitlyAuthenticated()` assertions to the existing fallback
and success tests in `tests/phpunit/unit/Auth/RequestAuthenticatorTest.php`:

```php
	public function testDisabledTokenAlwaysReturnsFallback(): void {
		$authenticator = $this->newAuthenticator( '', '' );
		$fallback = $this->fallback();

		$outcome1 = $authenticator->authenticate( 'Bearer anything', $fallback );
		$this->assertSame( $fallback, $outcome1->getAuthority() );
		$this->assertFalse( $outcome1->isExplicitlyAuthenticated() );

		$outcome2 = $authenticator->authenticate( null, $fallback );
		$this->assertSame( $fallback, $outcome2->getAuthority() );
		$this->assertFalse( $outcome2->isExplicitlyAuthenticated() );
	}

	public function testNoHeaderReturnsFallback(): void {
		$authenticator = $this->newAuthenticator( 'secret', 'McpBot' );
		$fallback = $this->fallback();

		$outcome1 = $authenticator->authenticate( null, $fallback );
		$this->assertSame( $fallback, $outcome1->getAuthority() );
		$this->assertFalse( $outcome1->isExplicitlyAuthenticated() );

		$outcome2 = $authenticator->authenticate( '', $fallback );
		$this->assertSame( $fallback, $outcome2->getAuthority() );
		$this->assertFalse( $outcome2->isExplicitlyAuthenticated() );
	}
```

And to the two tests that already assert a successful verified token
(`testCorrectTokenWithValidServiceUserReturnsThatAuthority`,
`testCaseInsensitiveBearerScheme`), add:

```php
		$this->assertTrue( $outcome->isExplicitlyAuthenticated() );
```

(For `testCaseInsensitiveBearerScheme`, capture the outcome into a
variable first instead of chaining `->getAuthority()` directly, so both
assertions can read from it.)

- [ ] **Step 7: Run to verify `RequestAuthenticatorTest` passes**

Same command as Step 2, targeting `RequestAuthenticatorTest`.
Expected: PASS.

- [ ] **Step 8: Update `McpPostHandler::resolveOAuthAuthority()` and thread the flag into `Dispatcher::dispatch()`**

In `includes/Rest/McpPostHandler.php`, `resolveOAuthAuthority()`'s
success return (the one case needing a real decision, since it covers
both genuine Route C and the "OAuth loaded but this request didn't use
it, Route A applies" fallback — `$isOAuthSession` is already computed
and is exactly the right value):

```php
		return AuthenticationOutcome::success( $authority, $isOAuthSession );
```

And in `execute()`, right after `$authority = $outcome->getAuthority();`
(currently line 278), capture the flag and pass it into `dispatch()`:

```php
		$authority = $outcome->getAuthority();
		$isExplicitlyAuthenticated = $outcome->isExplicitlyAuthenticated();

		try {
			$dispatcher = new Dispatcher(
				$this->buildToolRegistry(),
				$this->buildResourceRegistry(),
				$this->buildSkillRegistry(),
				$this->buildPromptRegistry(),
				$protocolVersion,
				$this->serverVersion
			);
			$result = $dispatcher->dispatch( $decoded, $authority, $isExplicitlyAuthenticated );
```

- [ ] **Step 9: Update `Dispatcher::dispatch()`/`call()` and the `tools/call` case**

In `includes/Protocol/Dispatcher.php`:

```php
	public function dispatch( array $decoded, Authority $authority, bool $isExplicitlyAuthenticated = false ): ?array {
```

(body unchanged except the one line calling `call()`:)

```php
		$result = $this->call( $method, $params, $authority, $isExplicitlyAuthenticated );
```

```php
	private function call( string $method, array $params, Authority $authority, bool $isExplicitlyAuthenticated ): array {
		switch ( $method ) {
			// ...all cases unchanged except:
			case 'tools/call':
				return ( new ToolsCallMethod( $this->toolRegistry ) )->handle( $params, $authority, $isExplicitlyAuthenticated );
			// ...remaining cases unchanged
```

Update the docblock above `dispatch()` to add a `@param bool
$isExplicitlyAuthenticated` line describing it as "true only for Route
B/C's explicit credentials, false for Route A's ambient session — see
ToolsCallMethod's WriteTool gate", matching this file's existing docblock
style.

- [ ] **Step 10: Write the failing `ToolsCallMethod` gate change and its tests**

In `includes/Protocol/Methods/ToolsCallMethod.php`:

```php
	public function handle( array $params, Authority $authority, bool $isExplicitlyAuthenticated ): array {
```

...(unchanged body until the gate:)...

```php
		if ( $tool instanceof WriteTool && ( !$authority->isRegistered() || !$isExplicitlyAuthenticated ) ) {
			return ToolResult::error( 'This tool requires authentication.' )->toArray();
		}
```

In `tests/phpunit/unit/Protocol/Methods/ToolsCallMethodTest.php`, update
both existing `handle()` calls to pass the new argument, and add the new
regression test:

```php
	public function testAnonymousAuthorityIsRefusedForAWriteTool(): void {
		$method = new ToolsCallMethod( $this->registryWithWriteTool() );
		$anonymous = new SimpleAuthority( new UserIdentityValue( 0, 'Anon' ), [] );

		$result = $method->handle( [ 'name' => 'fake-write', 'arguments' => [] ], $anonymous, true );

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'authentication', $result['content'][0]['text'] );
	}

	public function testRegisteredAuthorityCanCallAWriteTool(): void {
		$method = new ToolsCallMethod( $this->registryWithWriteTool() );
		$registered = new SimpleAuthority( new UserIdentityValue( 1, 'RegisteredUser' ), [] );

		$result = $method->handle( [ 'name' => 'fake-write', 'arguments' => [] ], $registered, true );

		$this->assertFalse( $result['isError'] );
		$this->assertSame( 'wrote it', $result['content'][0]['text'] );
	}

	public function testRegisteredButAmbientAuthorityIsRefusedForAWriteTool(): void {
		// The actual CSRF fix: a registered user's Route A ambient/cookie
		// session must not be enough to authorize a write, only Route B/C's
		// explicit credentials — see PLAN.md §5 and this project's Phase 6
		// design spec §3.1.
		$method = new ToolsCallMethod( $this->registryWithWriteTool() );
		$registered = new SimpleAuthority( new UserIdentityValue( 1, 'RegisteredUser' ), [] );

		$result = $method->handle( [ 'name' => 'fake-write', 'arguments' => [] ], $registered, false );

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'authentication', $result['content'][0]['text'] );
	}
```

- [ ] **Step 11: Run to verify `ToolsCallMethodTest` passes**

Same command pattern as Step 2, targeting `ToolsCallMethodTest`.
Expected: all 3 tests PASS.

- [ ] **Step 12: Update `DispatcherTest`'s two `tools/call`-touching tests, add one end-to-end case**

`testToolsCallMissingNameThrowsInvalidParams` and
`testToolsCallUnknownToolThrowsInvalidParams` don't need changes — they
throw `RpcException` before the gate is ever reached, and `dispatch()`'s
new parameter defaults to `false`, which doesn't change either test's
outcome. Add one new test proving the flag actually reaches
`ToolsCallMethod` through the full `Dispatcher`:

```php
	public function testExplicitlyAuthenticatedFlagReachesToolsCallMethod(): void {
		$tool = new class implements \MediaWiki\Extension\Mcp\Tools\Tool, \MediaWiki\Extension\Mcp\Tools\WriteTool {
			public function getName(): string {
				return 'fake-write';
			}

			public function getDescription(): string {
				return 'A fake write tool for testing.';
			}

			public function getInputSchema(): array {
				return [ 'type' => 'object' ];
			}

			public function execute( array $arguments, Authority $authority ): \MediaWiki\Extension\Mcp\Tools\ToolResult {
				return \MediaWiki\Extension\Mcp\Tools\ToolResult::text( 'wrote it' );
			}
		};
		$toolRegistry = new ToolRegistry();
		$toolRegistry->register( $tool );
		$dispatcher = new Dispatcher(
			$toolRegistry, new ResourceRegistry(), new SkillRegistry( '/nonexistent' ),
			$this->newPromptRegistry(), '2025-06-18', '0.0.0-test'
		);
		$registered = new SimpleAuthority( new UserIdentityValue( 1, 'RegisteredUser' ), [] );

		$request = [ 'jsonrpc' => '2.0', 'method' => 'tools/call', 'id' => 1,
			'params' => [ 'name' => 'fake-write', 'arguments' => [] ] ];

		// Default (false, ambient) — refused.
		$ambientResult = $dispatcher->dispatch( $request, $registered );
		$this->assertTrue( $ambientResult['result']['isError'] );

		// Explicit true — succeeds.
		$explicitResult = $dispatcher->dispatch( $request, $registered, true );
		$this->assertFalse( $explicitResult['result']['isError'] );
	}
```

- [ ] **Step 13: Run to verify `DispatcherTest` passes**

Same command pattern, targeting `DispatcherTest`.
Expected: all tests PASS, including the new one.

- [ ] **Step 14: Add the two `McpPostHandlerTest` end-to-end regression tests**

Add to `tests/phpunit/unit/Rest/McpPostHandlerTest.php`, following the
file's existing helper conventions exactly (see `newHandler()`,
`newSessionFromIp()`, the existing OAuth tests around line 805 for the
`executeHandler()` call shape):

```php
	public function testAmbientSessionCannotCallWriteToolEvenWhenRegistered(): void {
		// The actual CSRF fix, exercised through the full HTTP handler
		// stack: an ordinary registered user's cookie session, with no
		// bearer token and no OAuth, must not be able to call a write
		// tool — only reads. See PLAN.md §5 and this project's Phase 6
		// design spec §3.1.
		$session = $this->newSessionFromIp( '10.0.4.5' );
		$registered = new SimpleAuthority( new UserIdentityValue( 7, 'RegisteredNoToken' ), [] );

		$request = new RequestData( [
			'method' => 'POST',
			'headers' => [ 'Content-Type' => 'application/json' ],
			'bodyContents' => json_encode( [
				'jsonrpc' => '2.0',
				'method' => 'tools/call',
				'id' => 1,
				'params' => [ 'name' => 'create-page', 'arguments' => [ 'title' => 'X', 'content' => 'Y' ] ],
			] ),
		] );

		$response = $this->executeHandler(
			$this->newHandler( [ 'McpRateLimit' => 0 ] ),
			$request,
			[],
			[],
			[],
			[],
			$registered,
			$session
		);

		$this->assertSame( 200, $response->getStatusCode() );
		$body = json_decode( (string)$response->getBody(), true );
		$this->assertTrue( $body['result']['isError'] );
		$this->assertStringContainsString( 'authentication', $body['result']['content'][0]['text'] );
	}

	public function testExplicitRouteBAuthenticationCanReachAWriteTool(): void {
		// The other half of the fix: Route B's real, explicit bearer
		// token must still work exactly as before — this doesn't get
		// past the gate only to fail on the write itself (services are
		// bare mocks here), it proves the gate itself let it through.
		$session = $this->newSessionFromIp( '10.0.4.6' );
		$serviceUser = $this->createMock( \MediaWiki\User\User::class );
		$serviceUser->method( 'isRegistered' )->willReturn( true );
		$userFactory = $this->createMock( UserFactory::class );
		$userFactory->method( 'newFromName' )->willReturn( $serviceUser );
		$requestAuthenticator = new RequestAuthenticator(
			new HashConfig( [ 'McpBearerToken' => 'secret', 'McpServiceUsername' => 'McpBot' ] ),
			$userFactory
		);

		$request = new RequestData( [
			'method' => 'POST',
			'headers' => [
				'Content-Type' => 'application/json',
				'Authorization' => 'Bearer secret',
			],
			'bodyContents' => json_encode( [
				'jsonrpc' => '2.0',
				'method' => 'tools/call',
				'id' => 1,
				'params' => [ 'name' => 'create-page', 'arguments' => [ 'title' => 'X', 'content' => 'Y' ] ],
			] ),
		] );

		$response = $this->executeHandler(
			$this->newHandler( [ 'McpRateLimit' => 0 ], null, null, $requestAuthenticator ),
			$request,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'AmbientAnon' ), [] ),
			$session
		);

		$body = json_decode( (string)$response->getBody(), true );
		$this->assertStringNotContainsString( 'requires authentication', $body['result']['content'][0]['text'] );
	}
```

- [ ] **Step 15: Run to verify both new `McpPostHandlerTest` tests pass**

Same command pattern, targeting `McpPostHandlerTest`.
Expected: both PASS. `RequestAuthenticator` is `final`, so it's
constructed for real here (with mocked `UserFactory`), never
`createMock()`'d directly — matches this file's own established
pattern for exercising Route B.

- [ ] **Step 16: Document the decision in `PLAN.md` §5**

Insert immediately after the "Route A" subsection's existing bullet list
(after the line ending "...read-only tools only; log every call.", before
`### Route B`) in `PLAN.md`:

```markdown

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
```

- [ ] **Step 17: Run the full local suite**

Run: `composer phpunit && composer phpunit:integration && composer test`
Expected: all green. The integration suite (`CreatePageToolTest`,
`UpdatePageToolTest`, etc.) exercises the `Tool` classes directly, not
through `ToolsCallMethod`, so it's unaffected by this task and passing
is simply confirmation nothing else broke.

- [ ] **Step 18: Commit**

```bash
git add includes/Auth/AuthenticationOutcome.php includes/Auth/RequestAuthenticator.php \
  includes/Rest/McpPostHandler.php includes/Protocol/Dispatcher.php \
  includes/Protocol/Methods/ToolsCallMethod.php PLAN.md \
  tests/phpunit/unit/Auth/AuthenticationOutcomeTest.php \
  tests/phpunit/unit/Auth/RequestAuthenticatorTest.php \
  tests/phpunit/unit/Protocol/DispatcherTest.php \
  tests/phpunit/unit/Protocol/Methods/ToolsCallMethodTest.php \
  tests/phpunit/unit/Rest/McpPostHandlerTest.php
git commit -m "fix: require explicit Route B/C credentials for write tools, close Route A CSRF gap"
```

---

## Task 2: CI — `composer test` + banana-checker

**Files:**
- Create: `.github/workflows/test.yml`

**Interfaces:**
- Consumes: `composer test` (existing `composer.json` script — no change needed).
- Produces: nothing other code depends on; a CI gate only.

- [ ] **Step 1: Determine banana-checker's actual current invocation**

Before writing the workflow, check
`https://gerrit.wikimedia.org/g/mediawiki/tools/banana-checker`'s current
`README.md` (via `WebFetch` or equivalent) for its real package name and
CLI usage — whether it's an `npx`-runnable standalone package or a
Grunt-task-only tool (`grunt-banana-checker`, which would need a
`Gruntfile.js`/`package.json` this repo deliberately doesn't have). If
it turns out to be Grunt-only, prefer running it via `npx
grunt-cli banana --gruntfile <inline-or-generated-config>` if that's
workable in a single CI step without committing a `package.json` to this
repo, or fall back to invoking its underlying JS checks directly if
there's a documented programmatic entry point. Record whichever command
actually works — this step's output is the exact shell command Step 2
uses, not a guess.

- [ ] **Step 2: Write `.github/workflows/test.yml`**

```yaml
name: Test

on:
  push:
    branches: [ '**' ]
  pull_request:

jobs:
  composer-test:
    runs-on: ubuntu-latest
    steps:
      - name: Checkout repository
        uses: actions/checkout@v4

      - name: Set up PHP
        uses: shivammathur/setup-php@v2
        with:
          php-version: '8.4'
          coverage: none

      - name: Install Composer dependencies
        run: composer install --no-interaction --prefer-dist

      - name: Run composer test
        run: composer test

  i18n-lint:
    runs-on: ubuntu-latest
    steps:
      - name: Checkout repository
        uses: actions/checkout@v4

      - name: Lint i18n message files with banana-checker
        run: <exact command determined in Step 1>
```

Replace the placeholder line with Step 1's actual command — this is the
one line in this task that can't be written until Step 1 runs, since it
depends on that step's findings, not on anything this repo controls.

- [ ] **Step 3: Push to a branch and confirm the workflow runs**

Push this change on its own branch (or as part of this phase's ongoing
branch) and check the Actions tab / `gh run list` — both jobs must
actually execute and pass, not just parse as valid YAML.

Run: `gh run list --workflow=test.yml --limit 3` (after pushing)
Expected: the most recent run's `composer-test` and `i18n-lint` jobs both
show `success`.

- [ ] **Step 4: Commit**

```bash
git add .github/workflows/test.yml
git commit -m "ci: run composer test and banana-checker on push/PR"
```

---

## Task 3: Internationalization & Accessibility pass

**Files:**
- Modify: `PLAN.md`
- Modify: `includes/Tools/*.php` (only if any content-parameter description turns out not to already say "wikitext" — see Step 1)

**Interfaces:** none — this task produces documentation and (possibly)
description-string tweaks, nothing else depends on its output.

- [ ] **Step 1: Audit every write tool's content-parameter description**

Read `getInputSchema()` in each of: `CreatePageTool.php`,
`UpdatePageTool.php`, and any other tool in `includes/Tools/` accepting
a page-body/content string. Confirm each one's `description` explicitly
says "wikitext" (matching `CreatePageTool`'s existing "Wikitext content
of the new page."). If any doesn't, edit that one field to say so,
following the exact phrasing style already used. Record the file list
checked and the outcome (all compliant, or which ones were fixed) — this
becomes part of the commit message in Step 4.

- [ ] **Step 2: Audit for escape-at-source instead of escape-at-output**

Grep `includes/` for any sanitization/escaping call (`htmlspecialchars`,
`Sanitizer::`, `wfEscapeWikiText`, etc.) and confirm each one sits at an
actual output/render boundary, not applied to a value before it's stored
or returned as raw data. Given this extension round-trips raw wikitext
almost everywhere and only `parse-wikitext` renders HTML (via core's own
`Parser`, which handles its own escaping internally), expect this to
turn up nothing needing a change — confirm that expectation holds rather
than assuming it without checking.

- [ ] **Step 3: Write the `wfMessage()`/minimal-i18n-surface rationale into `PLAN.md`**

Find `PLAN.md`'s protocol/architecture section (§3 or §4 — read the file
first to place this next to the most relevant existing material rather
than appending it disconnected at the end) and add:

```markdown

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
```

- [ ] **Step 4: Run `composer test`, commit**

Run: `composer test`
Expected: PASS (phpcs clean on any tool-description edits from Step 1).

```bash
git add PLAN.md includes/Tools/
git commit -m "docs: document i18n scope decision and confirm wikitext-vs-HTML tool descriptions"
```

(Adjust the `git add` file list to match whichever tool files, if any,
were actually touched in Step 1.)

---

## Task 4: `README.md` refresh

**Files:**
- Modify: `README.md`

**Interfaces:** none.

- [ ] **Step 1: Fix the stale Phase 3 line in Installation**

In `README.md`'s Installation section, replace step 6 (currently reading
"**Add it as a Claude custom connector** using that same URL
(`https://<your-wiki>/rest.php/mcp/v0`) — no OAuth setup needed yet,
since authentication lands in Phase 3.") with:

```markdown
6. **Set up authentication for write access** (optional — skip this if
   you only need read-only tools). A fresh install is read-only until
   you configure one of:
   - **Route C (recommended if your wiki already has `Extension:OAuth`
     installed)** — auto-detected, no extra config needed here; see
     [Configuration](#configuration) below for the OAuth-specific notes.
   - **Route B** — set `$wgMcpBearerToken` and `$wgMcpServiceUsername`
     in `LocalSettings.php` (see the [Configuration](#configuration)
     table for both).
7. **Add it as a Claude custom connector** using that same URL
   (`https://<your-wiki>/rest.php/mcp/v0`).
```

(This renumbers the old step 6 to 7 — check whether a step 7 already
exists below it in the current file and adjust numbering so the list
stays sequential; read the file immediately before editing to confirm
the exact current numbering, since intervening edits earlier in this
plan's execution could have already touched line numbers elsewhere in
the file.)

- [ ] **Step 2: Refresh the Layout section**

Replace `README.md`'s Layout section code block (currently listing only
`extension.json`, `includes/Rest/`, `includes/Protocol/`,
`includes/Tools/`, `includes/Auth/`, `i18n/`, `tests/phpunit/unit/`,
`tests/phpunit/integration/`) with the canonical version from
`AGENTS.md`'s own Layout table (`AGENTS.md:19-32`), reformatted to
README's existing style (no trailing path-only entries, keep the
existing two-column alignment):

```
extension.json              Manifest. Routes declared here.
includes/Rest/               MediaWiki REST handlers
includes/Protocol/            JSON-RPC 2.0 + MCP envelope, error codes, version logic
includes/Tools/                One class per tool
includes/Auth/                  Bearer/OAuth verification
includes/Resources/              Read primitives and WikiPageResourceProvider, resources/*
includes/Skills/                  Bundled skills/* content loader
includes/Prompts/                  Static prompts/* stub
skills/                              Bundled SKILL.md content served via skills/* and resources/read
i18n/                                 en.json / qqq.json
tests/phpunit/unit/                    Pure logic tests
tests/phpunit/integration/              Tests touching MediaWikiServices
```

(Column alignment above is illustrative — match whatever fixed-width
convention the existing block actually uses once you're editing the real
file, don't introduce a new one.)

- [ ] **Step 3: Proofread against the actual current feature set**

Re-read the full `README.md` top-to-bottom once these two edits are in
place. Confirm nothing else references a since-completed phase as
upcoming (the file's opening "Status:" paragraph already correctly
tracks each phase — this is a spot-check, not expected to find more
issues per this plan's own audit, but confirm rather than assume).

- [ ] **Step 4: Commit**

```bash
git add README.md
git commit -m "docs: refresh README installation auth guidance and layout table for Phase 3-5"
```

---

## Task 5: `CHANGELOG.md`

**Files:**
- Create: `CHANGELOG.md`

**Interfaces:** none — `TODO.md` stays untouched per this phase's
explicit decision (§2 of the design spec).

- [ ] **Step 1: Confirm the source data**

Run: `git for-each-ref refs/tags --sort=creatordate --format='%(refname:short) | %(creatordate:short) | %(contents:subject)'`
Expected: the same eleven tags this plan was written against — `0.4.0`,
`0.5.0`, `v0.5.5`, `v0.6.0`, `v0.7.0`, `v0.7.5`, `v0.7.6`, `v0.7.7`,
`v0.8.0`, `v0.9.0`, `v0.10.0`. If a twelfth tag now exists (e.g. from
Task 1 shipping as a new release before this task runs), add it as the
newest entry following the same format Step 3 establishes — this task
isn't blocked on being the last thing tagged.

- [ ] **Step 2: Read each tag's source phase section in `TODO.md`**

Cross-reference each tag against its corresponding `## Phase N` section
in `TODO.md` (`grep -n '^## Phase' TODO.md` to find them) for detail a
bare tag message compresses away. Two are already fully worked out as
examples in Step 3 below (the pre-`0.4.0` preamble and `0.4.0` itself,
sourced from `TODO.md:6-207`) — read the remaining phase sections
(`TODO.md:241` Phase 3 onward) the same way before writing their entries.

- [ ] **Step 3: Write `CHANGELOG.md`**

```markdown
# Changelog

All notable changes to this project are documented here, one entry per
git tag. Format loosely follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

Versioning follows this project's own odd/even convention (see
[`README.md`](README.md#releases)): even minor versions are
**live-verified** against a real wiki; odd minor versions are
**code-complete betas** — usable, but not yet confirmed against a real
deployment. Both are tagged and released.

## [Unreleased]

Phase 6 (gallery release prep) — see
[`docs/superpowers/specs/2026-08-31-phase6-gallery-release-design.md`](docs/superpowers/specs/2026-08-31-phase6-gallery-release-design.md).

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
`0.7.7` follow-ups above, all deployed and live-verified together.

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
```

Everything above `## [0.4.0]` (i.e. Phase 0/1, predating any tag) is
covered by the `## [Unreleased]` convention not fitting — write one more
section, placed after `[0.10.0]` at the bottom of the file (oldest
last, matching Keep a Changelog's overall ordering) documenting the
pre-`0.4.0` work as an unnumbered entry:

```markdown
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
```

- [ ] **Step 4: Proofread against `git for-each-ref`'s actual output**

Confirm every tag from Step 1's command has a matching `##` heading in
the file, in the same order, with the same date. This is the check that
catches a silently-dropped release — don't skip it.

- [ ] **Step 5: Commit**

```bash
git add CHANGELOG.md
git commit -m "docs: add CHANGELOG.md derived from tag history and TODO.md"
```

---

## Task 6: `Extension:Mcp` mediawiki.org page draft

**Files:**
- Create: `docs/superpowers/mediawiki-org-extension-page-draft.wikitext`

**Interfaces:** none — this file is a draft for you to paste into
mediawiki.org yourself; nothing in this repo reads it.

- [ ] **Step 1: Confirm current mediawiki.org category conventions**

Before writing categories into the draft, check a comparable existing
`Extension:` page on mediawiki.org (e.g. a small REST/API-oriented
extension) for its actual current category tags, since the spec
(§3.6) deliberately left exact category names unconfirmed rather than
guessing them. Use whatever categories that page's own source
demonstrates are the live convention today.

- [ ] **Step 2: Write the draft**

Create `docs/superpowers/mediawiki-org-extension-page-draft.wikitext`
covering every section listed in the design spec §3.6:

- `{{Extension}}` infobox: name `Mcp`, status stable, type `other`,
  license BSD-3-Clause, download linking to
  `https://github.com/EvoGamer/MediaWiki-MCP-plugin/releases`, MediaWiki
  version requirement `>= 1.43.0`.
- A description paragraph adapted from `README.md`'s opening paragraph.
- An Installation section mirroring `README.md`'s (post-Task-4).
- A Configuration section: the settings table adapted from `README.md`'s
  Configuration table.
- A "Hooks used" section listing `LoadExtensionSchemaUpdates` and
  `ParserFirstCallInit` as consumed (not provided), with an explicit
  sentence noting this extension defines zero hooks of its own for
  other extensions to consume.
- A "Release history" section linking to `CHANGELOG.md` on GitHub
  (`https://github.com/EvoGamer/MediaWiki-MCP-plugin/blob/main/CHANGELOG.md`)
  rather than duplicating its content.
- Categories from Step 1.

Use real MediaWiki wikitext syntax throughout (`{{Extension|...}}`
template call with actual parameter names — check the template's
documented parameters at `https://www.mediawiki.org/wiki/Template:Extension`
if unfamiliar with its exact field names before writing the call, rather
than guessing parameter names).

- [ ] **Step 3: Proofread against the actual current `README.md`/`extension.json`**

Confirm every fact in the draft (version requirement, license, tool
count, capability list) matches the real files as they stand once Tasks
1-5 have landed, not a stale snapshot from when this plan was written.

- [ ] **Step 4: Commit**

```bash
git add docs/superpowers/mediawiki-org-extension-page-draft.wikitext
git commit -m "docs: draft Extension:Mcp mediawiki.org page content"
```

Publishing it to mediawiki.org itself is a manual step for you — paste
the file's content into a new `Extension:Mcp` page under your own
mediawiki.org account.

---

## Self-Review Notes

- **Spec coverage:** every task in the design spec's §3 has a
  corresponding task here (§3.1→Task 1, §3.2→Task 2, §3.3→Task 3,
  §3.4→Task 4, §3.5→Task 5, §3.6→Task 6). The compliance matrix (spec
  §4) is reference material, not a task, per the spec's own framing —
  nothing to implement there beyond what Tasks 1-3 already cover.
- **Type/signature consistency:** `AuthenticationOutcome::success()`'s
  new required 2nd param, `Dispatcher::dispatch()`'s new defaulted 3rd
  param, and `ToolsCallMethod::handle()`'s new required 3rd param are
  each introduced exactly once (Task 1, Steps 3/9/10) and referenced
  identically in every later step that calls them — no drift between the
  name `isExplicitlyAuthenticated` used in the class, the dispatcher, the
  method, and every test.
- **No placeholders:** Task 1 is complete, real code throughout. Task
  2's one genuinely unresolvable-in-advance detail (banana-checker's
  exact invocation) is scoped as an explicit research step with a named
  fallback strategy, not a vague TODO. Tasks 4-6 quote exact current
  file content being replaced and exact new content replacing it, sourced
  from files read during this plan's own preparation.
