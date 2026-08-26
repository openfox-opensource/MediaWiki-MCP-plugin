# Phase 4 — Tool Parity Implementation Plan (0.7.0 read tools + move-page)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Close the 0.7.0 slice of Phase 4's tool-parity gap with
[ProfessionalWiki/mediawiki-mcp-server](https://github.com/ProfessionalWiki/mediawiki-mcp-server):
seven new read tools, one new write tool (`move-page`), and the
already-deferred MCP edit-summary signature fix — taking the server from 8
tools to 16, all following the exact `Tool`/`WriteTool` conventions Phases
1–3 already established.

**Architecture:** Every new tool is one `final class ... implements Tool`
(write tool: `implements Tool, WriteTool`) under `includes/Tools/`,
constructed with whatever core services it needs and registered in
`McpPostHandler::buildToolRegistry()` — identical shape to the existing 8
tools, no new abstractions introduced. Four tools need a core service this
extension hasn't wired yet (`NamespaceInfo`, `BacklinkCacheFactory`,
`MovePageFactory`, `ParserFactory`); each is added to `extension.json`'s
`/mcp/v0` route `services` list and threaded through `McpPostHandler`'s
constructor in the same task that first needs it, mirroring how
`WikiPageFactory` was added in Phase 3. `compare-pages` and
`get-recent-changes` need no new service — they reuse `RevisionLookup`/
`TitleFactory` (diffing via the `Wikimedia\Diff` library already vendored in
MediaWiki core) and `IConnectionProvider` (a direct `recentchanges` query via
`RecentChange::getQueryInfo()`/`newFromRow()`, the same "query the table
directly" pattern `GetCategoryMembersTool` already uses for `categorylinks`)
respectively.

**Tech Stack:** PHP 8.4, MediaWiki 1.43 LTS (`MovePage`/`MovePageFactory`,
`BacklinkCache`/`BacklinkCacheFactory`, `ParserFactory`/`ParserOptions`,
`NamespaceInfo`, `RecentChange`, `Wikimedia\Diff\Diff`/`UnifiedDiffFormatter`),
PHPUnit (unit + `@group Database` integration tests), no new runtime
dependencies.

**Spec:** [`PLAN.md`](../../../PLAN.md) §Phase 4 (tool split and versioning),
[`TODO.md`](../../../TODO.md) Phase 4 checklist and the deferred
edit-summary-signature item under Phase 3's manual-verification notes,
[`AGENTS.md`](../../../AGENTS.md) (hard constraints and API notes this plan
must not violate).

## Global Constraints

- PHP >= 8.4, MediaWiki >= 1.43.0 — do not use APIs added after 1.43
  (`AGENTS.md`). Every core API this plan depends on has been read directly
  from the `mediawiki-core/` REL1_43 checkout, not assumed.
- No runtime Composer dependencies; dev dependencies (phpcs, phpunit) only
  (`AGENTS.md`).
- No SSE, no streaming, no long-lived connections — every request is one
  POST in, one JSON object out (`AGENTS.md`).
- Tool names <= 64 characters (`AGENTS.md`) — the longest new name,
  `get-recent-changes`, is 19 characters.
- Every tool must keep respecting `Authority` permission checks; no tool
  bypasses `$wgRateLimits` (`AGENTS.md` Security) — every read tool below
  calls `Authority::definitelyCan( 'read', ... )` per page it touches before
  including it in output, and `move-page` calls `authorizeWrite()` before
  attempting the move, exactly like `create-page`/`update-page`.
- Keep every tool fast; paginate, cap result sizes, never fetch unbounded
  result sets (`AGENTS.md`) — every new tool has an explicit `limit`/count
  cap (see each task).
- Inject services through the route's ObjectFactory spec in `extension.json`.
  Never call `MediaWikiServices::getInstance()` from a handler or tool
  constructor (`AGENTS.md`) — the one accepted exception already in this
  codebase is `ExtensionRegistry::getInstance()`, a separate static registry
  (not `MediaWikiServices`), which `McpPostHandler`'s constructor already
  calls directly; `get-site-info` reuses that same accepted pattern.
- A domain-level failure (page not found, bad argument, permission denied)
  is a successful `tools/call` result with `isError: true`, never a
  JSON-RPC error (`AGENTS.md`).
- Tool descriptions are part of the trust boundary; treat edits to them with
  the same scrutiny as code (`AGENTS.md` Security).
- i18n: tool names/descriptions and JSON-RPC strings are protocol strings,
  never translated (`AGENTS.md` Style). This plan adds no new user-facing
  string, so `i18n/en.json`/`i18n/qqq.json` are unchanged.
- Commits use conventional prefixes and reference the phase (`AGENTS.md`
  Commits). Never commit `LocalSettings.php` fragments, tokens, or secrets.
- A page/revision that doesn't exist and one the caller can't read return
  the *same* error message, per the existing precedent in `GetPageTool`,
  `GetRevisionTool`, and `GetPageHistoryTool` — never let a tool's error text
  leak whether a hidden page/revision exists.

## Scope note: what's in and out of this plan

Per `PLAN.md`'s Phase 4 three-way split, this plan covers exactly the
**0.7.0 — read tools** and **0.7.0 — one write tool** items from `TODO.md`:
`get-site-info`, `get-pages`, `get-recent-changes`, `get-links-here`,
`compare-pages`, `parse-wikitext`, `whoami`, and `move-page`. It also folds
in the small, already-decided-but-deferred edit-summary signature fix
(Task 7), since it touches the same write-tool code this plan is already
modifying.

**Explicitly out of scope**, left exactly as `TODO.md` already tracks them:

- File tools (`get-file`, `upload-file`, etc.) and `delete-page`/
  `undelete-page` — deferred past 0.8.0 per `PLAN.md`.
- The `get-category-members` pagination-cursor permission leak — stays a
  separately tracked, not-yet-decided fix (three design options recorded in
  `TODO.md`, none picked); this plan does not touch
  `GetCategoryMembersTool.php`.
- 0.8.0's live verification against the real wiki — this plan produces
  0.7.0 (code-complete, tested); Task 10's closing checklist documents what
  live verification still needs to happen afterward, but does not perform
  it (the executor doesn't have host SSH access).

---

## Task 1: `WhoamiTool`

**Files:**
- Create: `includes/Tools/WhoamiTool.php`
- Modify: `includes/Rest/McpPostHandler.php`
- Test: `tests/phpunit/unit/Tools/WhoamiToolTest.php`

**Interfaces:**
- Consumes: `Tool` (existing), `Authority::isRegistered(): bool`,
  `Authority::getUser(): UserIdentity`, `UserIdentity::getName(): string`,
  `UserIdentity::getId(): int` (all core, already used elsewhere in this
  codebase).
- Produces: tool name `whoami`, registered in
  `McpPostHandler::buildToolRegistry()`. No constructor arguments — the
  simplest tool in the codebase, since it only inspects the `Authority`
  already passed to `execute()`.

This is the simplest tool to land first: it needs no new core service, no
DB access, and directly answers the attribution question `TODO.md`'s
Phase 3 live-testing notes raised ("Confirmed gaps... edits are attributed
to the authorizing user... [no way to] confirm which wiki user a Route C
OAuth token resolved to").

- [ ] **Step 1: Write the failing unit test**

Create `tests/phpunit/unit/Tools/WhoamiToolTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Tools;

use MediaWiki\Extension\Mcp\Tools\WhoamiTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\WhoamiTool
 */
class WhoamiToolTest extends MediaWikiUnitTestCase {

	public function testReportsAnonymousRequest(): void {
		$authority = new SimpleAuthority( UserIdentityValue::newAnonymous( '127.0.0.1' ), [] );

		$result = ( new WhoamiTool() )->execute( [], $authority )->toArray();

		$this->assertFalse( $result['isError'] );
		$this->assertStringContainsString( 'Not authenticated', $result['content'][0]['text'] );
	}

	public function testReportsAuthenticatedUser(): void {
		$user = new UserIdentityValue( 42, 'ExampleUser' );
		$authority = new SimpleAuthority( $user, [] );

		$result = ( new WhoamiTool() )->execute( [], $authority )->toArray();

		$this->assertFalse( $result['isError'] );
		$this->assertStringContainsString( 'ExampleUser', $result['content'][0]['text'] );
		$this->assertStringContainsString( '42', $result['content'][0]['text'] );
	}

	public function testInputSchemaHasNoRequiredArguments(): void {
		$schema = ( new WhoamiTool() )->getInputSchema();
		$this->assertArrayNotHasKey( 'required', $schema );
	}
}
```

- [ ] **Step 2: Run the test to verify it fails**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Tools/WhoamiToolTest.php
```

Expected: FAIL — `MediaWiki\Extension\Mcp\Tools\WhoamiTool` does not exist.

- [ ] **Step 3: Write the minimal implementation**

Create `includes/Tools/WhoamiTool.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Permissions\Authority;

final class WhoamiTool implements Tool {

	public function getName(): string {
		return 'whoami';
	}

	public function getDescription(): string {
		return 'Report which wiki user, if any, the current request is authenticated as. '
			. 'Useful after authenticating via OAuth to confirm which account a token resolved to.';
	}

	public function getInputSchema(): array {
		// No arguments. `properties` must serialize as a JSON object ({}),
		// not an array ([]) — an empty PHP array would encode as the latter,
		// which violates the JSON Schema "object" type this represents.
		return [
			'type' => 'object',
			'properties' => (object)[],
		];
	}

	public function execute( array $arguments, Authority $authority ): ToolResult {
		if ( !$authority->isRegistered() ) {
			return ToolResult::text( 'Not authenticated (anonymous request).' );
		}

		$user = $authority->getUser();
		return ToolResult::text(
			'Authenticated as ' . $user->getName() . ' (user ID ' . $user->getId() . ').'
		);
	}
}
```

In `includes/Rest/McpPostHandler.php`, add an import:

```php
use MediaWiki\Extension\Mcp\Tools\WhoamiTool;
```

and register the tool in `buildToolRegistry()`, adding one line before the
closing `return $registry;`:

```php
		$registry->register( new WhoamiTool() );
```

- [ ] **Step 4: Run the test to verify it passes**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Tools/WhoamiToolTest.php
```

Expected: PASS, 3/3 (plus the `@covers`-validity check).

- [ ] **Step 5: phpcs/lint clean**

```bash
composer test
```

Expected: 0 errors.

- [ ] **Step 6: Commit**

```bash
git add includes/Tools/WhoamiTool.php includes/Rest/McpPostHandler.php \
  tests/phpunit/unit/Tools/WhoamiToolTest.php
git commit -m "feat: add whoami tool (Phase 4)"
```

---

## Task 2: `GetSiteInfoTool`

**Files:**
- Create: `includes/Tools/GetSiteInfoTool.php`
- Modify: `includes/Rest/McpPostHandler.php`
- Modify: `extension.json`
- Test: `tests/phpunit/integration/Tools/GetSiteInfoToolTest.php`

**Interfaces:**
- Consumes: `Tool` (existing), `Config::get( string ): mixed` (core, already
  injected into `McpPostHandler` as `$this->config`),
  `NamespaceInfo::getCanonicalNamespaces(): array` (core, newly wired this
  task), `ExtensionRegistry::getInstance()->getAllThings(): array` (core
  static singleton, called directly per this plan's accepted-exception
  note above), the `MW_VERSION` global constant (core, defined in
  `includes/Defines.php`, loaded on every MediaWiki bootstrap).
- Produces: tool name `get-site-info`, registered in
  `McpPostHandler::buildToolRegistry()`. New service wired onto the `/mcp/v0`
  route: `NamespaceInfo`.

- [ ] **Step 1: Verify the exact core signatures this task depends on**

```bash
grep -n "'NamespaceInfo' =>" mediawiki-core/includes/ServiceWiring.php
grep -n "function getCanonicalNamespaces" mediawiki-core/includes/title/NamespaceInfo.php
grep -n "function getAllThings" mediawiki-core/includes/Registration/ExtensionRegistry.php
grep -n "define( 'MW_VERSION'" mediawiki-core/includes/Defines.php
```

Confirm parameter/return types match what Step 3 below assumes. Fix Step 3
if anything differs.

- [ ] **Step 2: Write the failing integration test**

Create `tests/phpunit/integration/Tools/GetSiteInfoToolTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Tools;

use MediaWiki\Extension\Mcp\Tools\GetSiteInfoTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\GetSiteInfoTool
 */
class GetSiteInfoToolTest extends MediaWikiIntegrationTestCase {

	private function newTool(): GetSiteInfoTool {
		return new GetSiteInfoTool(
			$this->getServiceContainer()->getMainConfig(),
			$this->getServiceContainer()->getNamespaceInfo()
		);
	}

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );
	}

	public function testReportsMediaWikiVersion(): void {
		$result = $this->newTool()->execute( [], $this->newAuthority() )->toArray();

		$this->assertFalse( $result['isError'] );
		$this->assertStringContainsString( MW_VERSION, $result['content'][0]['text'] );
	}

	public function testReportsMainNamespaceAsUnnamed(): void {
		$result = $this->newTool()->execute( [], $this->newAuthority() )->toArray();

		$this->assertStringContainsString( '0:(Main)', $result['content'][0]['text'] );
	}

	public function testReportsThisExtensionAsInstalled(): void {
		$result = $this->newTool()->execute( [], $this->newAuthority() )->toArray();

		$this->assertStringContainsString( 'Mcp', $result['content'][0]['text'] );
	}

	public function testInputSchemaHasNoRequiredArguments(): void {
		$schema = $this->newTool()->getInputSchema();
		$this->assertArrayNotHasKey( 'required', $schema );
	}
}
```

- [ ] **Step 3: Run the test to verify it fails**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Tools/GetSiteInfoToolTest.php
```

Expected: FAIL — `MediaWiki\Extension\Mcp\Tools\GetSiteInfoTool` does not
exist.

- [ ] **Step 4: Write the minimal implementation**

Create `includes/Tools/GetSiteInfoTool.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use Config;
use MediaWiki\Permissions\Authority;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Title\NamespaceInfo;

final class GetSiteInfoTool implements Tool {

	private Config $config;
	private NamespaceInfo $namespaceInfo;

	public function __construct( Config $config, NamespaceInfo $namespaceInfo ) {
		$this->config = $config;
		$this->namespaceInfo = $namespaceInfo;
	}

	public function getName(): string {
		return 'get-site-info';
	}

	public function getDescription(): string {
		return 'Report general information about this wiki: MediaWiki version, site name, '
			. 'configured namespaces, and installed extensions.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => (object)[],
		];
	}

	public function execute( array $arguments, Authority $authority ): ToolResult {
		$namespaces = [];
		foreach ( $this->namespaceInfo->getCanonicalNamespaces() as $id => $name ) {
			$namespaces[] = $id . ':' . ( $name !== '' ? $name : '(Main)' );
		}

		$extensions = array_keys( ExtensionRegistry::getInstance()->getAllThings() );
		sort( $extensions );

		$lines = [
			'MediaWiki version: ' . MW_VERSION,
			'Site name: ' . $this->config->get( 'Sitename' ),
			'Namespaces: ' . implode( ', ', $namespaces ),
			'Installed extensions/skins: ' . ( $extensions !== [] ? implode( ', ', $extensions ) : '(none)' ),
		];

		return ToolResult::text( implode( "\n", $lines ) );
	}
}
```

In `extension.json`, add `"NamespaceInfo"` to the `/mcp/v0` route's
`services` array (after `"MainConfig"`):

```json
			"services": [
				"RevisionLookup",
				"SearchEngineFactory",
				"TitleFactory",
				"MainConfig",
				"NamespaceInfo",
				"ConnectionProvider",
				"MainObjectStash",
				"WikiPageFactory",
				"Mcp.RequestAuthenticator"
			]
```

In `includes/Rest/McpPostHandler.php`:

Add an import:

```php
use MediaWiki\Extension\Mcp\Tools\GetSiteInfoTool;
use MediaWiki\Title\NamespaceInfo;
```

Add a constructor property and parameter (`NamespaceInfo $namespaceInfo`,
placed after the existing `Config $config` parameter — the REST framework
matches constructor parameters to the `services` array positionally, so the
new parameter's position must match `NamespaceInfo`'s position in the
`services` array edit above):

```php
	private NamespaceInfo $namespaceInfo;
```

```php
	public function __construct(
		RevisionLookup $revisionLookup,
		SearchEngineFactory $searchEngineFactory,
		TitleFactory $titleFactory,
		Config $config,
		NamespaceInfo $namespaceInfo,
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
		$this->namespaceInfo = $namespaceInfo;
		$this->connectionProvider = $connectionProvider;
		$this->rateLimitCache = $rateLimitCache;
		$this->wikiPageFactory = $wikiPageFactory;
		$this->requestAuthenticator = $requestAuthenticator;
		$this->logger = $logger ?? LoggerFactory::getInstance( 'Mcp' );
		$this->oauthExtensionLoaded = $oauthExtensionLoaded
			?? ExtensionRegistry::getInstance()->isLoaded( 'OAuth' );
	}
```

Register the tool in `buildToolRegistry()`, before `return $registry;`:

```php
		$registry->register( new GetSiteInfoTool( $this->config, $this->namespaceInfo ) );
```

- [ ] **Step 5: Run the test to verify it passes**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Tools/GetSiteInfoToolTest.php
```

Expected: PASS, 4/4 (plus the `@covers`-validity check).

- [ ] **Step 6: Regenerate the extension registration**

```bash
cd mediawiki-core
php maintenance/update.php --quick
```

Expected: exits clean, no schema errors — this confirms the new
`extension.json` `services` entry is well-formed before it's ever deployed.

- [ ] **Step 7: phpcs/lint clean**

```bash
composer test
```

Expected: 0 errors.

- [ ] **Step 8: Commit**

```bash
git add includes/Tools/GetSiteInfoTool.php includes/Rest/McpPostHandler.php \
  extension.json tests/phpunit/integration/Tools/GetSiteInfoToolTest.php
git commit -m "feat: add get-site-info tool (Phase 4)"
```

---

## Task 3: `GetPagesTool`

**Files:**
- Create: `includes/Tools/GetPagesTool.php`
- Modify: `includes/Rest/McpPostHandler.php`
- Test: `tests/phpunit/integration/Tools/GetPagesToolTest.php`

**Interfaces:**
- Consumes: `Tool` (existing), `TitleFactory`/`RevisionLookup` (core,
  already injected into `McpPostHandler`) — the exact same services
  `GetPageTool` uses, reused here rather than shared via a new abstraction
  (this mirrors the existing, accepted duplication between
  `GetPageHistoryTool` and `GetRevisionTool`'s identical
  `wfTimestamp( TS_ISO_8601, ... )` conversion).
- Produces: tool name `get-pages`, registered in
  `McpPostHandler::buildToolRegistry()`. No new service.

`get-pages` is the batch form of `get-page`: given up to 20 titles, fetch
each one's current wikitext. A single bad title (missing, unreadable,
invalid) reports inline as that title's own section, not as a whole-call
failure — the same "partial success" shape
`ProfessionalWiki/mediawiki-mcp-server`'s batch tool uses.

- [ ] **Step 1: Write the failing integration test**

Create `tests/phpunit/integration/Tools/GetPagesToolTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Tools;

use MediaWiki\Extension\Mcp\Tools\GetPagesTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\GetPagesTool
 * @group Database
 */
class GetPagesToolTest extends MediaWikiIntegrationTestCase {

	private function newTool(): GetPagesTool {
		return new GetPagesTool(
			$this->getServiceContainer()->getTitleFactory(),
			$this->getServiceContainer()->getRevisionLookup()
		);
	}

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [ 'read' ] );
	}

	public function testFetchesMultiplePagesInOneCall(): void {
		$titleA = 'PagesTestA-' . __FUNCTION__;
		$titleB = 'PagesTestB-' . __FUNCTION__;
		$this->insertPage( $titleA, 'Content of A.' );
		$this->insertPage( $titleB, 'Content of B.' );

		$result = $this->newTool()->execute(
			[ 'titles' => [ $titleA, $titleB ] ],
			$this->newAuthority()
		)->toArray();

		$this->assertFalse( $result['isError'] );
		$text = $result['content'][0]['text'];
		$this->assertStringContainsString( 'Content of A.', $text );
		$this->assertStringContainsString( 'Content of B.', $text );
	}

	public function testMissingPageReportsInlineWithoutFailingTheBatch(): void {
		$existing = 'PagesExists-' . __FUNCTION__;
		$this->insertPage( $existing, 'Here.' );

		$result = $this->newTool()->execute(
			[ 'titles' => [ $existing, 'PagesMissing-' . __FUNCTION__ ] ],
			$this->newAuthority()
		)->toArray();

		$this->assertFalse( $result['isError'] );
		$text = $result['content'][0]['text'];
		$this->assertStringContainsString( 'Here.', $text );
		$this->assertStringContainsString( 'Page not found', $text );
	}

	public function testRejectsEmptyTitlesArray(): void {
		$result = $this->newTool()->execute( [ 'titles' => [] ], $this->newAuthority() )->toArray();
		$this->assertTrue( $result['isError'] );
	}

	public function testRejectsMissingTitlesArgument(): void {
		$result = $this->newTool()->execute( [], $this->newAuthority() )->toArray();
		$this->assertTrue( $result['isError'] );
	}

	public function testRejectsTooManyTitles(): void {
		$titles = array_map( static fn ( int $i ) => "Page$i", range( 1, 21 ) );
		$result = $this->newTool()->execute( [ 'titles' => $titles ], $this->newAuthority() )->toArray();
		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( '20', $result['content'][0]['text'] );
	}

	public function testRejectsNonStringTitleEntry(): void {
		$result = $this->newTool()->execute( [ 'titles' => [ 42 ] ], $this->newAuthority() )->toArray();
		$this->assertFalse( $result['isError'] );
		$this->assertStringContainsString( 'non-empty string', $result['content'][0]['text'] );
	}
}
```

- [ ] **Step 2: Run the test to verify it fails**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Tools/GetPagesToolTest.php
```

Expected: FAIL — `MediaWiki\Extension\Mcp\Tools\GetPagesTool` does not
exist.

- [ ] **Step 3: Write the minimal implementation**

Create `includes/Tools/GetPagesTool.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Content\TextContent;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\TitleFactory;

final class GetPagesTool implements Tool {

	private const MAX_TITLES = 20;
	private const MAX_BYTES_PER_PAGE = 20000;

	private TitleFactory $titleFactory;
	private RevisionLookup $revisionLookup;

	public function __construct( TitleFactory $titleFactory, RevisionLookup $revisionLookup ) {
		$this->titleFactory = $titleFactory;
		$this->revisionLookup = $revisionLookup;
	}

	public function getName(): string {
		return 'get-pages';
	}

	public function getDescription(): string {
		return 'Fetch the current wikitext of multiple pages by title in one call. '
			. 'Equivalent to calling get-page once per title. Large pages are truncated; a '
			. 'missing or unreadable page reports an error inline for that title rather than '
			. 'failing the whole batch. Maximum ' . self::MAX_TITLES . ' titles per call.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'titles' => [
					'type' => 'array',
					'items' => [ 'type' => 'string' ],
					'minItems' => 1,
					'maxItems' => self::MAX_TITLES,
					'description' => 'Page titles to fetch, e.g. ["Main Page", "Sandbox"]. '
						. 'Maximum ' . self::MAX_TITLES . ' per call.',
				],
			],
			'required' => [ 'titles' ],
		];
	}

	public function execute( array $arguments, Authority $authority ): ToolResult {
		$titles = $arguments['titles'] ?? null;
		if ( !is_array( $titles ) || $titles === [] ) {
			return ToolResult::error( 'A non-empty "titles" array argument is required.' );
		}
		if ( count( $titles ) > self::MAX_TITLES ) {
			return ToolResult::error( 'At most ' . self::MAX_TITLES . ' titles are allowed per call.' );
		}

		$sections = [];
		foreach ( $titles as $titleText ) {
			$sections[] = $this->fetchOne( $titleText, $authority );
		}

		return ToolResult::text( implode( "\n\n---\n\n", $sections ) );
	}

	private function fetchOne( mixed $titleText, Authority $authority ): string {
		if ( !is_string( $titleText ) || $titleText === '' ) {
			return '(invalid entry): a non-empty string title is required.';
		}

		$title = $this->titleFactory->newFromText( $titleText );
		if ( $title === null || !$title->exists() || !$authority->definitelyCan( 'read', $title ) ) {
			// Same message whether missing or unreadable, to avoid leaking which — see
			// GetPageTool's identical rule.
			return "Page not found: $titleText";
		}

		$revision = $this->revisionLookup->getRevisionByTitle( $title );
		if ( $revision === null ) {
			return "Page not found: $titleText";
		}

		$content = $revision->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC, $authority );
		if ( $content === null ) {
			return "Content of $titleText is not accessible.";
		}

		$text = $content instanceof TextContent ? $content->getText() : $content->serialize();

		$truncated = strlen( $text ) > self::MAX_BYTES_PER_PAGE;
		if ( $truncated ) {
			$text = substr( $text, 0, self::MAX_BYTES_PER_PAGE );
		}

		$header = $title->getPrefixedText() . ' (revision ' . $revision->getId() . ")\n\n";
		if ( $truncated ) {
			$header .= '[Content truncated to ' . self::MAX_BYTES_PER_PAGE . " bytes]\n\n";
		}

		return $header . $text;
	}
}
```

In `includes/Rest/McpPostHandler.php`, add an import:

```php
use MediaWiki\Extension\Mcp\Tools\GetPagesTool;
```

and register the tool in `buildToolRegistry()`, before `return $registry;`:

```php
		$registry->register( new GetPagesTool( $this->titleFactory, $this->revisionLookup ) );
```

- [ ] **Step 4: Run the test to verify it passes**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Tools/GetPagesToolTest.php
```

Expected: PASS, 6/6 (plus the `@covers`-validity check).

- [ ] **Step 5: phpcs/lint clean**

```bash
composer test
```

Expected: 0 errors.

- [ ] **Step 6: Commit**

```bash
git add includes/Tools/GetPagesTool.php includes/Rest/McpPostHandler.php \
  tests/phpunit/integration/Tools/GetPagesToolTest.php
git commit -m "feat: add get-pages batch read tool (Phase 4)"
```

---

## Task 4: `GetRecentChangesTool`

**Files:**
- Create: `includes/Tools/GetRecentChangesTool.php`
- Modify: `includes/Rest/McpPostHandler.php`
- Test: `tests/phpunit/integration/Tools/GetRecentChangesToolTest.php`

**Interfaces:**
- Consumes: `Tool` (existing), `IConnectionProvider` (core, already injected
  into `McpPostHandler`), `RecentChange::getQueryInfo(): array`,
  `RecentChange::newFromRow( $row ): RecentChange`,
  `RecentChange::parseFromRCType( int ): string`,
  `RecentChange::getAttribute( string ): mixed` (all core — `getQueryInfo()`
  internally resolves `MediaWikiServices::getInstance()->getCommentStore()`
  itself, which is core's own code, not this extension's, so it doesn't
  violate the "never call `MediaWikiServices::getInstance()` from a tool"
  rule), `TitleFactory::makeTitle()` (core, already injected).
- Produces: tool name `get-recent-changes`, registered in
  `McpPostHandler::buildToolRegistry()`. No new service — this queries
  `recentchanges` directly via the already-injected `IConnectionProvider`,
  the same "direct query, not a higher-level wrapper" pattern
  `GetCategoryMembersTool` uses for `categorylinks`.

No pagination cursor (unlike `get-category-members`): this is a simple
newest-first feed capped at `limit`, matching `get-page-history`'s
simplicity rather than `get-category-members`'s cursor complexity — there's
no equivalent "browse the whole history of the wiki" use case here to
justify it.

A row with any `rc_deleted` bit set (any part of it suppressed/deleted) is
skipped entirely unless the caller has `deletedhistory` — a coarser,
whole-row check rather than the field-by-field redaction MediaWiki's own UI
does, deliberately: partial redaction (hide the username but keep the
comment, or vice versa) is real complexity for a rare case, and skipping
the whole row is a strictly more conservative (never leakier) choice.

- [ ] **Step 1: Verify the exact core signatures this task depends on**

```bash
grep -n "function getQueryInfo\|function newFromRow\|function parseFromRCType\|function getAttribute" \
  mediawiki-core/includes/recentchanges/RecentChange.php
grep -n "const DELETED_" mediawiki-core/includes/Revision/RevisionRecord.php
```

Confirm parameter/return types match what Step 3 below assumes. Fix Step 3
if anything differs.

- [ ] **Step 2: Write the failing integration test**

Create `tests/phpunit/integration/Tools/GetRecentChangesToolTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Tools;

use MediaWiki\Extension\Mcp\Tools\GetRecentChangesTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\GetRecentChangesTool
 * @group Database
 */
class GetRecentChangesToolTest extends MediaWikiIntegrationTestCase {

	private function newTool(): GetRecentChangesTool {
		return new GetRecentChangesTool(
			$this->getServiceContainer()->getConnectionProvider(),
			$this->getServiceContainer()->getTitleFactory()
		);
	}

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [ 'read' ] );
	}

	public function testListsARecentEdit(): void {
		$title = 'RcTest-' . __FUNCTION__;
		$this->insertPage( $title, 'Some content.', NS_MAIN, $this->getTestUser()->getUser() );

		$result = $this->newTool()->execute( [], $this->newAuthority() )->toArray();

		$this->assertFalse( $result['isError'] );
		$this->assertStringContainsString( $title, $result['content'][0]['text'] );
	}

	public function testRespectsLimit(): void {
		for ( $i = 0; $i < 3; $i++ ) {
			$this->insertPage( 'RcLimitTest-' . __FUNCTION__ . "-$i", 'x' );
		}

		$result = $this->newTool()->execute( [ 'limit' => 1 ], $this->newAuthority() )->toArray();
		$lines = array_filter( explode( "\n", $result['content'][0]['text'] ) );
		// One header line plus exactly one change line.
		$this->assertCount( 2, $lines );
	}

	public function testUnreadablePageIsExcluded(): void {
		$title = 'RcHiddenTest-' . __FUNCTION__;
		$this->insertPage( $title, 'Secret content.' );

		$blindAuthority = new SimpleAuthority( new UserIdentityValue( 0, 'Blind' ), [] );
		$result = $this->newTool()->execute( [ 'limit' => 50 ], $blindAuthority )->toArray();

		$this->assertStringNotContainsString( $title, $result['content'][0]['text'] );
	}

	public function testNonIntegerLimitIsAnError(): void {
		$result = $this->newTool()->execute( [ 'limit' => 'lots' ], $this->newAuthority() )->toArray();
		$this->assertTrue( $result['isError'] );
	}

	public function testZeroLimitIsAnError(): void {
		$result = $this->newTool()->execute( [ 'limit' => 0 ], $this->newAuthority() )->toArray();
		$this->assertTrue( $result['isError'] );
	}
}
```

- [ ] **Step 3: Run the test to verify it fails**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Tools/GetRecentChangesToolTest.php
```

Expected: FAIL — `MediaWiki\Extension\Mcp\Tools\GetRecentChangesTool` does
not exist.

- [ ] **Step 4: Write the minimal implementation**

Create `includes/Tools/GetRecentChangesTool.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Permissions\Authority;
use MediaWiki\Title\TitleFactory;
use RecentChange;
use Wikimedia\Rdbms\IConnectionProvider;

final class GetRecentChangesTool implements Tool {

	private const DEFAULT_LIMIT = 10;
	private const MAX_LIMIT = 50;

	private IConnectionProvider $connectionProvider;
	private TitleFactory $titleFactory;

	public function __construct( IConnectionProvider $connectionProvider, TitleFactory $titleFactory ) {
		$this->connectionProvider = $connectionProvider;
		$this->titleFactory = $titleFactory;
	}

	public function getName(): string {
		return 'get-recent-changes';
	}

	public function getDescription(): string {
		return 'List the most recent changes across the whole wiki, newest first.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'limit' => [
					'type' => 'integer',
					'minimum' => 1,
					'maximum' => self::MAX_LIMIT,
					'default' => self::DEFAULT_LIMIT,
					'description' => 'Maximum number of changes to return.',
				],
			],
		];
	}

	public function execute( array $arguments, Authority $authority ): ToolResult {
		$limit = $arguments['limit'] ?? self::DEFAULT_LIMIT;
		if ( !is_int( $limit ) || $limit < 1 ) {
			return ToolResult::error( '"limit" must be a positive integer.' );
		}
		$limit = min( $limit, self::MAX_LIMIT );

		$dbr = $this->connectionProvider->getReplicaDatabase();
		$rows = $dbr->newSelectQueryBuilder()
			->queryInfo( RecentChange::getQueryInfo() )
			->orderBy( [ 'rc_timestamp', 'rc_id' ], 'DESC' )
			->limit( $limit )
			->caller( __METHOD__ )
			->fetchResultSet();

		$lines = [];
		foreach ( $rows as $row ) {
			$line = $this->describeChange( RecentChange::newFromRow( $row ), $authority );
			if ( $line !== null ) {
				$lines[] = $line;
			}
		}

		if ( $lines === [] ) {
			return ToolResult::text( 'No recent changes.' );
		}

		return ToolResult::text( "Recent changes:\n" . implode( "\n", $lines ) );
	}

	private function describeChange( RecentChange $rc, Authority $authority ): ?string {
		if ( (int)$rc->getAttribute( 'rc_deleted' ) !== 0 && !$authority->isAllowed( 'deletedhistory' ) ) {
			return null;
		}

		$title = $this->titleFactory->makeTitle(
			(int)$rc->getAttribute( 'rc_namespace' ),
			$rc->getAttribute( 'rc_title' )
		);
		if ( !$authority->definitelyCan( 'read', $title ) ) {
			return null;
		}

		$type = RecentChange::parseFromRCType( (int)$rc->getAttribute( 'rc_type' ) );
		$username = $rc->getAttribute( 'rc_user_text' );
		$comment = (string)$rc->getAttribute( 'rc_comment' );
		$timestamp = wfTimestamp( TS_ISO_8601, $rc->getAttribute( 'rc_timestamp' ) );

		return sprintf(
			'%s (%s) by %s at %s%s',
			$title->getPrefixedText(),
			$type,
			$username,
			$timestamp,
			$comment !== '' ? " ($comment)" : ''
		);
	}
}
```

In `includes/Rest/McpPostHandler.php`, add an import:

```php
use MediaWiki\Extension\Mcp\Tools\GetRecentChangesTool;
```

and register the tool in `buildToolRegistry()`, before `return $registry;`:

```php
		$registry->register(
			new GetRecentChangesTool( $this->connectionProvider, $this->titleFactory )
		);
```

- [ ] **Step 5: Run the test to verify it passes**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Tools/GetRecentChangesToolTest.php
```

Expected: PASS, 5/5 (plus the `@covers`-validity check).

- [ ] **Step 6: phpcs/lint clean**

```bash
composer test
```

Expected: 0 errors.

- [ ] **Step 7: Commit**

```bash
git add includes/Tools/GetRecentChangesTool.php includes/Rest/McpPostHandler.php \
  tests/phpunit/integration/Tools/GetRecentChangesToolTest.php
git commit -m "feat: add get-recent-changes tool (Phase 4)"
```

---

## Task 5: `GetLinksHereTool`

**Files:**
- Create: `includes/Tools/GetLinksHereTool.php`
- Modify: `includes/Rest/McpPostHandler.php`
- Modify: `extension.json`
- Test: `tests/phpunit/integration/Tools/GetLinksHereToolTest.php`

**Interfaces:**
- Consumes: `Tool` (existing), `TitleFactory` (core, already injected),
  `BacklinkCacheFactory::getBacklinkCache( PageReference ): BacklinkCache`,
  `BacklinkCache::getLinkPages( string $table, $startId, $endId, $max ): Iterator<PageIdentity>`,
  `TitleFactory::newFromPageIdentity( PageIdentity ): Title` (all core,
  `BacklinkCacheFactory` newly wired this task).
- Produces: tool name `get-links-here`, registered in
  `McpPostHandler::buildToolRegistry()`. New service wired onto the
  `/mcp/v0` route: `BacklinkCacheFactory`.

No pagination — a flat `limit`-capped list, same simplicity call as
`get-recent-changes` above.

- [ ] **Step 1: Verify the exact core signatures this task depends on**

```bash
grep -n "'BacklinkCacheFactory' =>" mediawiki-core/includes/ServiceWiring.php
grep -n "function getBacklinkCache" mediawiki-core/includes/cache/BacklinkCacheFactory.php
grep -n "function getLinkPages" mediawiki-core/includes/cache/BacklinkCache.php
grep -n "function newFromPageIdentity" mediawiki-core/includes/title/TitleFactory.php
```

Confirm parameter/return types match what Step 3 below assumes. Fix Step 3
if anything differs.

- [ ] **Step 2: Write the failing integration test**

Create `tests/phpunit/integration/Tools/GetLinksHereToolTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Tools;

use MediaWiki\Extension\Mcp\Tools\GetLinksHereTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\GetLinksHereTool
 * @group Database
 */
class GetLinksHereToolTest extends MediaWikiIntegrationTestCase {

	private function newTool(): GetLinksHereTool {
		return new GetLinksHereTool(
			$this->getServiceContainer()->getTitleFactory(),
			$this->getServiceContainer()->getBacklinkCacheFactory()
		);
	}

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [ 'read' ] );
	}

	public function testListsAPageThatLinksToTheTarget(): void {
		$target = 'LinkTarget-' . __FUNCTION__;
		$source = 'LinkSource-' . __FUNCTION__;
		$this->insertPage( $target, 'The target page.' );
		$this->insertPage( $source, "See also [[$target]]." );
		$this->runJobs();

		$result = $this->newTool()->execute( [ 'title' => $target ], $this->newAuthority() )->toArray();

		$this->assertFalse( $result['isError'] );
		$this->assertStringContainsString( $source, $result['content'][0]['text'] );
	}

	public function testReportsNoBacklinks(): void {
		$target = 'NoBacklinksTarget-' . __FUNCTION__;
		$this->insertPage( $target, 'Nobody links here.' );

		$result = $this->newTool()->execute( [ 'title' => $target ], $this->newAuthority() )->toArray();

		$this->assertFalse( $result['isError'] );
		$this->assertStringContainsString( 'No pages link to', $result['content'][0]['text'] );
	}

	public function testMissingPageIsAnError(): void {
		$result = $this->newTool()
			->execute( [ 'title' => 'DoesNotExist-' . __FUNCTION__ ], $this->newAuthority() )
			->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'Page not found', $result['content'][0]['text'] );
	}

	public function testRejectsEmptyTitle(): void {
		$result = $this->newTool()->execute( [ 'title' => '' ], $this->newAuthority() )->toArray();
		$this->assertTrue( $result['isError'] );
	}

	public function testNonIntegerLimitIsAnError(): void {
		$target = 'LimitErrTarget-' . __FUNCTION__;
		$this->insertPage( $target, 'x' );
		$result = $this->newTool()
			->execute( [ 'title' => $target, 'limit' => 'lots' ], $this->newAuthority() )
			->toArray();
		$this->assertTrue( $result['isError'] );
	}
}
```

- [ ] **Step 3: Run the test to verify it fails**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Tools/GetLinksHereToolTest.php
```

Expected: FAIL — `MediaWiki\Extension\Mcp\Tools\GetLinksHereTool` does not
exist.

- [ ] **Step 4: Write the minimal implementation**

Create `includes/Tools/GetLinksHereTool.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Cache\BacklinkCacheFactory;
use MediaWiki\Permissions\Authority;
use MediaWiki\Title\TitleFactory;

final class GetLinksHereTool implements Tool {

	private const DEFAULT_LIMIT = 50;
	private const MAX_LIMIT = 200;

	private TitleFactory $titleFactory;
	private BacklinkCacheFactory $backlinkCacheFactory;

	public function __construct( TitleFactory $titleFactory, BacklinkCacheFactory $backlinkCacheFactory ) {
		$this->titleFactory = $titleFactory;
		$this->backlinkCacheFactory = $backlinkCacheFactory;
	}

	public function getName(): string {
		return 'get-links-here';
	}

	public function getDescription(): string {
		return 'List pages that link to the given page via an ordinary wikilink.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'title' => [
					'type' => 'string',
					'description' => 'Page title, e.g. "Main Page".',
				],
				'limit' => [
					'type' => 'integer',
					'minimum' => 1,
					'maximum' => self::MAX_LIMIT,
					'default' => self::DEFAULT_LIMIT,
					'description' => 'Maximum number of linking pages to return.',
				],
			],
			'required' => [ 'title' ],
		];
	}

	public function execute( array $arguments, Authority $authority ): ToolResult {
		$titleText = $arguments['title'] ?? null;
		if ( !is_string( $titleText ) || $titleText === '' ) {
			return ToolResult::error( 'A non-empty "title" argument is required.' );
		}

		$limit = $arguments['limit'] ?? self::DEFAULT_LIMIT;
		if ( !is_int( $limit ) || $limit < 1 ) {
			return ToolResult::error( '"limit" must be a positive integer.' );
		}
		$limit = min( $limit, self::MAX_LIMIT );

		$title = $this->titleFactory->newFromText( $titleText );
		if ( $title === null || !$title->exists() || !$authority->definitelyCan( 'read', $title ) ) {
			return ToolResult::error( "Page not found: $titleText" );
		}

		$backlinkCache = $this->backlinkCacheFactory->getBacklinkCache( $title );
		$lines = [];
		foreach ( $backlinkCache->getLinkPages( 'pagelinks', false, false, $limit ) as $pageIdentity ) {
			$linkingTitle = $this->titleFactory->newFromPageIdentity( $pageIdentity );
			if ( $authority->definitelyCan( 'read', $linkingTitle ) ) {
				$lines[] = $linkingTitle->getPrefixedText();
			}
			if ( count( $lines ) >= $limit ) {
				break;
			}
		}

		if ( $lines === [] ) {
			return ToolResult::text( "No pages link to \"$titleText\"." );
		}

		return ToolResult::text( $title->getPrefixedText() . " is linked from:\n" . implode( "\n", $lines ) );
	}
}
```

In `extension.json`, add `"BacklinkCacheFactory"` to the `/mcp/v0` route's
`services` array (after `"NamespaceInfo"`, assuming Task 2 already added
that entry — otherwise after `"MainConfig"`):

```json
			"services": [
				"RevisionLookup",
				"SearchEngineFactory",
				"TitleFactory",
				"MainConfig",
				"NamespaceInfo",
				"BacklinkCacheFactory",
				"ConnectionProvider",
				"MainObjectStash",
				"WikiPageFactory",
				"Mcp.RequestAuthenticator"
			]
```

In `includes/Rest/McpPostHandler.php`:

Add imports:

```php
use MediaWiki\Cache\BacklinkCacheFactory;
use MediaWiki\Extension\Mcp\Tools\GetLinksHereTool;
```

Add a constructor property and parameter (placed immediately after
`NamespaceInfo $namespaceInfo`, matching the `services` array order above):

```php
	private BacklinkCacheFactory $backlinkCacheFactory;
```

```php
		NamespaceInfo $namespaceInfo,
		BacklinkCacheFactory $backlinkCacheFactory,
		IConnectionProvider $connectionProvider,
```

```php
		$this->namespaceInfo = $namespaceInfo;
		$this->backlinkCacheFactory = $backlinkCacheFactory;
		$this->connectionProvider = $connectionProvider;
```

Register the tool in `buildToolRegistry()`, before `return $registry;`:

```php
		$registry->register(
			new GetLinksHereTool( $this->titleFactory, $this->backlinkCacheFactory )
		);
```

- [ ] **Step 5: Run the test to verify it passes**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Tools/GetLinksHereToolTest.php
```

Expected: PASS, 5/5 (plus the `@covers`-validity check).

- [ ] **Step 6: Regenerate the extension registration**

```bash
cd mediawiki-core
php maintenance/update.php --quick
```

Expected: exits clean.

- [ ] **Step 7: phpcs/lint clean**

```bash
composer test
```

Expected: 0 errors.

- [ ] **Step 8: Commit**

```bash
git add includes/Tools/GetLinksHereTool.php includes/Rest/McpPostHandler.php \
  extension.json tests/phpunit/integration/Tools/GetLinksHereToolTest.php
git commit -m "feat: add get-links-here tool (Phase 4)"
```

---

## Task 6: `MovePageTool`

**Files:**
- Create: `includes/Tools/MovePageTool.php`
- Modify: `includes/Rest/McpPostHandler.php`
- Modify: `extension.json`
- Test: `tests/phpunit/integration/Tools/MovePageToolTest.php`

**Interfaces:**
- Consumes: `Tool`, `WriteTool` (existing), `TitleFactory` (core, already
  injected), `Authority::authorizeWrite( string, PageIdentity ): bool`
  (core, already used by `CreatePageTool`/`UpdatePageTool`),
  `MovePageFactory::newMovePage( Title, Title ): MovePage`,
  `MovePage::moveIfAllowed( Authority, ?string, bool, array ): Status`
  (all core, `MovePageFactory` newly wired this task).
- Produces: tool name `move-page`, registered in
  `McpPostHandler::buildToolRegistry()`, gated the same way as
  `create-page`/`update-page` (implements `WriteTool`, refused by
  `ToolsCallMethod` for an anonymous `Authority` before `execute()` is even
  called). New service wired onto the `/mcp/v0` route: `MovePageFactory`.

This task does **not** yet add the "(via MCP)" edit-summary signature —
that lands uniformly across all three write tools in Task 7, right after
this one, so each task's diff stays focused on one concern.

- [ ] **Step 1: Verify the exact core signatures this task depends on**

```bash
grep -n "'MovePageFactory' =>" mediawiki-core/includes/ServiceWiring.php
grep -n "function newMovePage" mediawiki-core/includes/page/MovePageFactory.php
grep -n "function moveIfAllowed" -A 5 mediawiki-core/includes/page/MovePage.php
```

Confirm parameter/return types match what Step 3 below assumes. Fix Step 3
if anything differs.

- [ ] **Step 2: Write the failing integration test**

Create `tests/phpunit/integration/Tools/MovePageToolTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Tools;

use MediaWiki\Extension\Mcp\Tools\MovePageTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\MovePageTool
 * @group Database
 */
class MovePageToolTest extends MediaWikiIntegrationTestCase {

	private function newTool(): MovePageTool {
		return new MovePageTool(
			$this->getServiceContainer()->getTitleFactory(),
			$this->getServiceContainer()->getMovePageFactory()
		);
	}

	private function fullAuthority(): SimpleAuthority {
		// MovePage::authorizeMove() checks 'move'+'edit' on the source title and
		// 'move-target'+'edit' on the destination title (see MovePage::authorizeInternal()) —
		// SimpleAuthority applies this flat list to both regardless of target, so all four
		// action names must be present for a move to succeed.
		return new SimpleAuthority(
			$this->getTestUser()->getUser(),
			[ 'read', 'move', 'move-target', 'edit' ]
		);
	}

	public function testMovesAnExistingPageAndLeavesARedirect(): void {
		$from = 'MoveFrom-' . __FUNCTION__;
		$to = 'MoveTo-' . __FUNCTION__;
		$this->insertPage( $from, 'Content to move.' );

		$result = $this->newTool()->execute(
			[ 'from' => $from, 'to' => $to ],
			$this->fullAuthority()
		)->toArray();

		$this->assertFalse( $result['isError'], $result['content'][0]['text'] );
		$titleFactory = $this->getServiceContainer()->getTitleFactory();
		$this->assertTrue( $titleFactory->newFromText( $to )->exists() );
		$this->assertTrue( $titleFactory->newFromText( $from )->exists(), 'a redirect should be left behind' );
	}

	public function testNoRedirectOptionLeavesNoRedirect(): void {
		$from = 'MoveNoRedirectFrom-' . __FUNCTION__;
		$to = 'MoveNoRedirectTo-' . __FUNCTION__;
		$this->insertPage( $from, 'Content to move.' );
		$authority = new SimpleAuthority(
			$this->getTestUser( [ 'sysop' ] )->getUser(),
			[ 'read', 'move', 'move-target', 'edit', 'suppressredirect' ]
		);

		$result = $this->newTool()->execute(
			[ 'from' => $from, 'to' => $to, 'noRedirect' => true ],
			$authority
		)->toArray();

		$this->assertFalse( $result['isError'], $result['content'][0]['text'] );
		$this->assertFalse( $this->getServiceContainer()->getTitleFactory()->newFromText( $from )->exists() );
	}

	public function testFailsIfSourceDoesNotExist(): void {
		$result = $this->newTool()->execute(
			[ 'from' => 'MoveMissing-' . __FUNCTION__, 'to' => 'MoveMissingTarget-' . __FUNCTION__ ],
			$this->fullAuthority()
		)->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'not found', $result['content'][0]['text'] );
	}

	public function testFailsIfTargetAlreadyExists(): void {
		$from = 'MoveExistsFrom-' . __FUNCTION__;
		$to = 'MoveExistsTo-' . __FUNCTION__;
		$this->insertPage( $from, 'Source.' );
		$this->insertPage( $to, 'Already here.' );

		$result = $this->newTool()->execute(
			[ 'from' => $from, 'to' => $to ],
			$this->fullAuthority()
		)->toArray();

		$this->assertTrue( $result['isError'] );
	}

	public function testRefusesWithoutMovePermission(): void {
		$from = 'MoveNoPermFrom-' . __FUNCTION__;
		$to = 'MoveNoPermTo-' . __FUNCTION__;
		$this->insertPage( $from, 'Source.' );
		$authority = new SimpleAuthority( $this->getTestUser()->getUser(), [ 'read' ] );

		$result = $this->newTool()->execute(
			[ 'from' => $from, 'to' => $to ],
			$authority
		)->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'permission', $result['content'][0]['text'] );
		$this->assertTrue( $this->getServiceContainer()->getTitleFactory()->newFromText( $from )->exists() );
	}

	public function testRejectsEmptyFromOrTo(): void {
		$result = $this->newTool()
			->execute( [ 'from' => '', 'to' => 'X' ], $this->fullAuthority() )
			->toArray();
		$this->assertTrue( $result['isError'] );
	}
}
```

- [ ] **Step 3: Run the test to verify it fails**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Tools/MovePageToolTest.php
```

Expected: FAIL — `MediaWiki\Extension\Mcp\Tools\MovePageTool` does not
exist.

- [ ] **Step 4: Write the minimal implementation**

Create `includes/Tools/MovePageTool.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Page\MovePageFactory;
use MediaWiki\Permissions\Authority;
use MediaWiki\Title\TitleFactory;

final class MovePageTool implements Tool, WriteTool {

	private TitleFactory $titleFactory;
	private MovePageFactory $movePageFactory;

	public function __construct( TitleFactory $titleFactory, MovePageFactory $movePageFactory ) {
		$this->titleFactory = $titleFactory;
		$this->movePageFactory = $movePageFactory;
	}

	public function getName(): string {
		return 'move-page';
	}

	public function getDescription(): string {
		return 'Move (rename) a wiki page to a new title, leaving a redirect behind by default. '
			. 'Requires authentication.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'from' => [
					'type' => 'string',
					'description' => 'Title of the page to move, e.g. "Sandbox/Draft".',
				],
				'to' => [
					'type' => 'string',
					'description' => 'New title for the page.',
				],
				'reason' => [
					'type' => 'string',
					'description' => 'Move reason, recorded in the move log. Defaults to '
						. '"Moved via MCP" if omitted.',
				],
				'noRedirect' => [
					'type' => 'boolean',
					'default' => false,
					'description' => 'If true, do not leave a redirect at the old title. '
						. 'Requires the suppressredirect permission — otherwise a redirect '
						. 'is left regardless.',
				],
			],
			'required' => [ 'from', 'to' ],
		];
	}

	public function execute( array $arguments, Authority $authority ): ToolResult {
		$fromText = $arguments['from'] ?? null;
		if ( !is_string( $fromText ) || $fromText === '' ) {
			return ToolResult::error( 'A non-empty "from" argument is required.' );
		}

		$toText = $arguments['to'] ?? null;
		if ( !is_string( $toText ) || $toText === '' ) {
			return ToolResult::error( 'A non-empty "to" argument is required.' );
		}

		$fromTitle = $this->titleFactory->newFromText( $fromText );
		if ( $fromTitle === null || !$fromTitle->exists() || !$authority->definitelyCan( 'read', $fromTitle ) ) {
			return ToolResult::error( "Page not found: $fromText" );
		}

		$toTitle = $this->titleFactory->newFromText( $toText );
		if ( $toTitle === null ) {
			return ToolResult::error( "Invalid title: $toText" );
		}

		if ( !$authority->authorizeWrite( 'move', $fromTitle ) ) {
			return ToolResult::error( 'You do not have permission to move this page.' );
		}

		$reason = $arguments['reason'] ?? null;
		$reasonText = is_string( $reason ) && $reason !== '' ? $reason : 'Moved via MCP';

		$noRedirect = $arguments['noRedirect'] ?? false;
		if ( !is_bool( $noRedirect ) ) {
			return ToolResult::error( '"noRedirect" must be a boolean.' );
		}

		$movePage = $this->movePageFactory->newMovePage( $fromTitle, $toTitle );
		$status = $movePage->moveIfAllowed( $authority, $reasonText, !$noRedirect );

		if ( !$status->isOK() ) {
			return ToolResult::error(
				"Failed to move $fromText to $toText: " . $status->getMessage()->text()
			);
		}

		return ToolResult::text( "Moved $fromText to $toText." );
	}
}
```

In `extension.json`, add `"MovePageFactory"` to the `/mcp/v0` route's
`services` array (after `"BacklinkCacheFactory"`, assuming Task 5 already
added that entry):

```json
			"services": [
				"RevisionLookup",
				"SearchEngineFactory",
				"TitleFactory",
				"MainConfig",
				"NamespaceInfo",
				"BacklinkCacheFactory",
				"MovePageFactory",
				"ConnectionProvider",
				"MainObjectStash",
				"WikiPageFactory",
				"Mcp.RequestAuthenticator"
			]
```

In `includes/Rest/McpPostHandler.php`:

Add imports:

```php
use MediaWiki\Extension\Mcp\Tools\MovePageTool;
use MediaWiki\Page\MovePageFactory;
```

Add a constructor property and parameter (placed immediately after
`BacklinkCacheFactory $backlinkCacheFactory`, matching the `services` array
order above):

```php
	private MovePageFactory $movePageFactory;
```

```php
		BacklinkCacheFactory $backlinkCacheFactory,
		MovePageFactory $movePageFactory,
		IConnectionProvider $connectionProvider,
```

```php
		$this->backlinkCacheFactory = $backlinkCacheFactory;
		$this->movePageFactory = $movePageFactory;
		$this->connectionProvider = $connectionProvider;
```

Register the tool in `buildToolRegistry()`, before `return $registry;`:

```php
		$registry->register( new MovePageTool( $this->titleFactory, $this->movePageFactory ) );
```

- [ ] **Step 5: Run the test to verify it passes**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Tools/MovePageToolTest.php
```

Expected: PASS, 6/6 (plus the `@covers`-validity check).

- [ ] **Step 6: Confirm the anonymous-refusal gate covers this new tool**

`ToolsCallMethod` already refuses any `WriteTool` for an unregistered
`Authority` (Phase 3, `ToolsCallMethodTest::testAnonymousAuthorityIsRefusedForAWriteTool`)
and that test doesn't name specific tool classes, so it already covers
`move-page` with zero changes. Confirm by running it:

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Protocol/Methods/ToolsCallMethodTest.php
```

Expected: PASS, unchanged.

- [ ] **Step 7: Regenerate the extension registration**

```bash
cd mediawiki-core
php maintenance/update.php --quick
```

Expected: exits clean.

- [ ] **Step 8: phpcs/lint clean**

```bash
composer test
```

Expected: 0 errors.

- [ ] **Step 9: Commit**

```bash
git add includes/Tools/MovePageTool.php includes/Rest/McpPostHandler.php \
  extension.json tests/phpunit/integration/Tools/MovePageToolTest.php
git commit -m "feat: add move-page write tool (Phase 4)"
```

---

## Task 7: MCP edit-summary signature on all write tools

**Files:**
- Modify: `includes/Tools/CreatePageTool.php`
- Modify: `includes/Tools/UpdatePageTool.php`
- Modify: `includes/Tools/MovePageTool.php`
- Modify: `tests/phpunit/integration/Tools/CreatePageToolTest.php`
- Modify: `tests/phpunit/integration/Tools/UpdatePageToolTest.php`
- Modify: `tests/phpunit/integration/Tools/MovePageToolTest.php`

**Interfaces:**
- Consumes: nothing new — this only changes each write tool's summary/
  reason string construction.
- Produces: nothing consumed by later tasks.

Closes the item deferred at the end of Phase 3 (`TODO.md`): "have
create-page/update-page always append a fixed signature (e.g. "via MCP") to
the edit summary, so MCP-originated edits are distinguishable from the same
user's manual edits in page history." The *default* summaries
(`"Created via MCP"`, `"Updated via MCP"`, `"Moved via MCP"`) already carry
the signature — the actual gap is a **custom** summary the caller supplies,
which today has no marker at all. This task appends `" (via MCP)"` to a
custom summary/reason in all three write tools, leaving the defaults
unchanged (they're already signed, and appending twice would read as
`"Created via MCP (via MCP)"`).

- [ ] **Step 1: Write the failing tests**

In `tests/phpunit/integration/Tools/CreatePageToolTest.php`, add two test
methods (anywhere inside the class body):

```php
	public function testCustomSummaryGetsMcpSignatureAppended(): void {
		$title = 'SummarySigCreateTest-' . __FUNCTION__;
		$this->newTool()->execute(
			[ 'title' => $title, 'content' => 'Hello.', 'summary' => 'My custom summary' ],
			$this->fullAuthority()
		);

		$page = $this->getServiceContainer()->getWikiPageFactory()
			->newFromTitle( $this->getServiceContainer()->getTitleFactory()->newFromText( $title ) );
		$this->assertSame( 'My custom summary (via MCP)', $page->getRevisionRecord()->getComment()->text );
	}

	public function testDefaultSummaryIsUnchanged(): void {
		$title = 'SummaryDefaultCreateTest-' . __FUNCTION__;
		$this->newTool()->execute(
			[ 'title' => $title, 'content' => 'Hello.' ],
			$this->fullAuthority()
		);

		$page = $this->getServiceContainer()->getWikiPageFactory()
			->newFromTitle( $this->getServiceContainer()->getTitleFactory()->newFromText( $title ) );
		$this->assertSame( 'Created via MCP', $page->getRevisionRecord()->getComment()->text );
	}
```

In `tests/phpunit/integration/Tools/UpdatePageToolTest.php`, add the
equivalent pair (adjust the fixture title-creation calls to match that
file's existing helper methods for creating a page to update first, then
calling the tool with an `update-page`-shaped argument list):

```php
	public function testCustomSummaryGetsMcpSignatureAppended(): void {
		$title = 'SummarySigUpdateTest-' . __FUNCTION__;
		$this->insertPage( $title, 'Original.' );

		$this->newTool()->execute(
			[ 'title' => $title, 'content' => 'Changed.', 'summary' => 'My custom summary' ],
			$this->fullAuthority()
		);

		$page = $this->getServiceContainer()->getWikiPageFactory()
			->newFromTitle( $this->getServiceContainer()->getTitleFactory()->newFromText( $title ) );
		$this->assertSame( 'My custom summary (via MCP)', $page->getRevisionRecord()->getComment()->text );
	}

	public function testDefaultSummaryIsUnchanged(): void {
		$title = 'SummaryDefaultUpdateTest-' . __FUNCTION__;
		$this->insertPage( $title, 'Original.' );

		$this->newTool()->execute(
			[ 'title' => $title, 'content' => 'Changed.' ],
			$this->fullAuthority()
		);

		$page = $this->getServiceContainer()->getWikiPageFactory()
			->newFromTitle( $this->getServiceContainer()->getTitleFactory()->newFromText( $title ) );
		$this->assertSame( 'Updated via MCP', $page->getRevisionRecord()->getComment()->text );
	}
```

In `tests/phpunit/integration/Tools/MovePageToolTest.php`, add:

```php
	public function testCustomReasonGetsMcpSignatureAppended(): void {
		$from = 'SummarySigMoveFrom-' . __FUNCTION__;
		$to = 'SummarySigMoveTo-' . __FUNCTION__;
		$this->insertPage( $from, 'Content.' );

		$this->newTool()->execute(
			[ 'from' => $from, 'to' => $to, 'reason' => 'My custom reason' ],
			$this->fullAuthority()
		);

		$page = $this->getServiceContainer()->getWikiPageFactory()
			->newFromTitle( $this->getServiceContainer()->getTitleFactory()->newFromText( $to ) );
		$this->assertSame( 'My custom reason (via MCP)', $page->getRevisionRecord()->getComment()->text );
	}

	public function testDefaultReasonIsUnchanged(): void {
		$from = 'SummaryDefaultMoveFrom-' . __FUNCTION__;
		$to = 'SummaryDefaultMoveTo-' . __FUNCTION__;
		$this->insertPage( $from, 'Content.' );

		$this->newTool()->execute(
			[ 'from' => $from, 'to' => $to ],
			$this->fullAuthority()
		);

		$page = $this->getServiceContainer()->getWikiPageFactory()
			->newFromTitle( $this->getServiceContainer()->getTitleFactory()->newFromText( $to ) );
		$this->assertSame( 'Moved via MCP', $page->getRevisionRecord()->getComment()->text );
	}
```

- [ ] **Step 2: Run the tests to verify the new ones fail**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Tools/CreatePageToolTest.php
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Tools/UpdatePageToolTest.php
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Tools/MovePageToolTest.php
```

Expected: the two new methods in each file FAIL (custom-summary assertion
gets `'My custom summary'` without the suffix); all pre-existing methods in
each file still PASS.

- [ ] **Step 3: Apply the signature to all three tools**

In `includes/Tools/CreatePageTool.php`, replace:

```php
		$summary = $arguments['summary'] ?? null;
		$summaryText = is_string( $summary ) && $summary !== '' ? $summary : 'Created via MCP';
```

with:

```php
		$summary = $arguments['summary'] ?? null;
		$summaryText = is_string( $summary ) && $summary !== ''
			? $summary . ' (via MCP)'
			: 'Created via MCP';
```

In `includes/Tools/UpdatePageTool.php`, replace:

```php
		$summary = $arguments['summary'] ?? null;
		$summaryText = is_string( $summary ) && $summary !== '' ? $summary : 'Updated via MCP';
```

with:

```php
		$summary = $arguments['summary'] ?? null;
		$summaryText = is_string( $summary ) && $summary !== ''
			? $summary . ' (via MCP)'
			: 'Updated via MCP';
```

In `includes/Tools/MovePageTool.php`, replace:

```php
		$reason = $arguments['reason'] ?? null;
		$reasonText = is_string( $reason ) && $reason !== '' ? $reason : 'Moved via MCP';
```

with:

```php
		$reason = $arguments['reason'] ?? null;
		$reasonText = is_string( $reason ) && $reason !== ''
			? $reason . ' (via MCP)'
			: 'Moved via MCP';
```

- [ ] **Step 4: Run the tests to verify they pass**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Tools/CreatePageToolTest.php
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Tools/UpdatePageToolTest.php
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Tools/MovePageToolTest.php
```

Expected: all PASS.

- [ ] **Step 5: phpcs/lint clean**

```bash
composer test
```

Expected: 0 errors.

- [ ] **Step 6: Commit**

```bash
git add includes/Tools/CreatePageTool.php includes/Tools/UpdatePageTool.php \
  includes/Tools/MovePageTool.php \
  tests/phpunit/integration/Tools/CreatePageToolTest.php \
  tests/phpunit/integration/Tools/UpdatePageToolTest.php \
  tests/phpunit/integration/Tools/MovePageToolTest.php
git commit -m "fix: append a (via MCP) signature to custom write-tool summaries"
```

---

## Task 8: `ComparePagesTool`

**Files:**
- Create: `includes/Tools/ComparePagesTool.php`
- Modify: `includes/Rest/McpPostHandler.php`
- Test: `tests/phpunit/integration/Tools/ComparePagesToolTest.php`

**Interfaces:**
- Consumes: `Tool` (existing), `RevisionLookup`/`TitleFactory` (core,
  already injected — same services `GetRevisionTool` uses),
  `Wikimedia\Diff\Diff::__construct( array $from, array $to )`,
  `Wikimedia\Diff\UnifiedDiffFormatter::format( Diff ): string` (core,
  vendored under `includes/libs/Diff/`, used internally by
  `DifferenceEngine` but usable standalone with zero `ContextSource`/
  `OutputPage` coupling — deliberately used directly here instead of
  `DifferenceEngine`, which requires a full `IContextSource` and would tie
  page-view permission checks to the global request context rather than
  this tool's own `Authority` parameter).
- Produces: tool name `compare-pages`, registered in
  `McpPostHandler::buildToolRegistry()`. No new service.

- [ ] **Step 1: Verify the exact core signatures this task depends on**

```bash
grep -n "namespace\|class Diff\b\|function __construct" mediawiki-core/includes/libs/Diff/Diff.php
grep -n "namespace\|class UnifiedDiffFormatter\|function format" \
  mediawiki-core/includes/libs/Diff/UnifiedDiffFormatter.php
```

Confirm parameter/return types match what Step 3 below assumes. Fix Step 3
if anything differs.

- [ ] **Step 2: Write the failing integration test**

Create `tests/phpunit/integration/Tools/ComparePagesToolTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Tools;

use MediaWiki\Extension\Mcp\Tools\ComparePagesTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\ComparePagesTool
 * @group Database
 */
class ComparePagesToolTest extends MediaWikiIntegrationTestCase {

	private function newTool(): ComparePagesTool {
		return new ComparePagesTool(
			$this->getServiceContainer()->getRevisionLookup(),
			$this->getServiceContainer()->getTitleFactory()
		);
	}

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [ 'read' ] );
	}

	public function testShowsAUnifiedDiffBetweenTwoRevisions(): void {
		$title = 'CompareTest-' . __FUNCTION__;
		$firstStatus = $this->editPage( $title, "Line one.\nLine two.\n" );
		$secondStatus = $this->editPage( $title, "Line one.\nLine TWO changed.\n" );
		$fromId = $firstStatus->getNewRevision()->getId();
		$toId = $secondStatus->getNewRevision()->getId();

		$result = $this->newTool()
			->execute( [ 'fromRevisionId' => $fromId, 'toRevisionId' => $toId ], $this->newAuthority() )
			->toArray();

		$this->assertFalse( $result['isError'], $result['content'][0]['text'] );
		$text = $result['content'][0]['text'];
		$this->assertStringContainsString( '-Line two.', $text );
		$this->assertStringContainsString( '+Line TWO changed.', $text );
	}

	public function testIdenticalRevisionsReportNoDifferences(): void {
		$title = 'CompareSameTest-' . __FUNCTION__;
		$status = $this->editPage( $title, 'Unchanging content.' );
		$id = $status->getNewRevision()->getId();

		$result = $this->newTool()
			->execute( [ 'fromRevisionId' => $id, 'toRevisionId' => $id ], $this->newAuthority() )
			->toArray();

		$this->assertFalse( $result['isError'] );
		$this->assertStringContainsString( 'No differences', $result['content'][0]['text'] );
	}

	public function testMissingRevisionIsAnError(): void {
		$title = 'CompareMissingTest-' . __FUNCTION__;
		$status = $this->editPage( $title, 'Content.' );
		$id = $status->getNewRevision()->getId();

		$result = $this->newTool()
			->execute( [ 'fromRevisionId' => $id, 'toRevisionId' => 999999999 ], $this->newAuthority() )
			->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'not found', $result['content'][0]['text'] );
	}

	public function testUnreadableRevisionIsAnError(): void {
		$title = 'CompareHiddenTest-' . __FUNCTION__;
		$status = $this->editPage( $title, 'Secret.' );
		$id = $status->getNewRevision()->getId();
		$blindAuthority = new SimpleAuthority( new UserIdentityValue( 0, 'Blind' ), [] );

		$result = $this->newTool()
			->execute( [ 'fromRevisionId' => $id, 'toRevisionId' => $id ], $blindAuthority )
			->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'not found', $result['content'][0]['text'] );
	}

	public function testRejectsNonIntegerRevisionId(): void {
		$result = $this->newTool()
			->execute( [ 'fromRevisionId' => 'x', 'toRevisionId' => 1 ], $this->newAuthority() )
			->toArray();
		$this->assertTrue( $result['isError'] );
	}
}
```

- [ ] **Step 3: Run the test to verify it fails**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Tools/ComparePagesToolTest.php
```

Expected: FAIL — `MediaWiki\Extension\Mcp\Tools\ComparePagesTool` does not
exist.

- [ ] **Step 4: Write the minimal implementation**

Create `includes/Tools/ComparePagesTool.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Content\TextContent;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\TitleFactory;
use Wikimedia\Diff\Diff;
use Wikimedia\Diff\UnifiedDiffFormatter;

final class ComparePagesTool implements Tool {

	private const MAX_BYTES = 20000;

	private RevisionLookup $revisionLookup;
	private TitleFactory $titleFactory;

	public function __construct( RevisionLookup $revisionLookup, TitleFactory $titleFactory ) {
		$this->revisionLookup = $revisionLookup;
		$this->titleFactory = $titleFactory;
	}

	public function getName(): string {
		return 'compare-pages';
	}

	public function getDescription(): string {
		return 'Show a unified diff of the wikitext between two revisions, by revision ID. '
			. 'Use get-page-history or get-revision to find revision IDs.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'fromRevisionId' => [
					'type' => 'integer',
					'minimum' => 1,
					'description' => 'Revision ID to diff from (the "old" side).',
				],
				'toRevisionId' => [
					'type' => 'integer',
					'minimum' => 1,
					'description' => 'Revision ID to diff to (the "new" side).',
				],
			],
			'required' => [ 'fromRevisionId', 'toRevisionId' ],
		];
	}

	public function execute( array $arguments, Authority $authority ): ToolResult {
		$fromId = $arguments['fromRevisionId'] ?? null;
		if ( !is_int( $fromId ) || $fromId < 1 ) {
			return ToolResult::error( 'A positive integer "fromRevisionId" argument is required.' );
		}

		$toId = $arguments['toRevisionId'] ?? null;
		if ( !is_int( $toId ) || $toId < 1 ) {
			return ToolResult::error( 'A positive integer "toRevisionId" argument is required.' );
		}

		$fromText = $this->fetchRevisionText( $fromId, $authority );
		if ( is_string( $fromText ) === false ) {
			return ToolResult::error( "Revision not found: $fromId" );
		}

		$toText = $this->fetchRevisionText( $toId, $authority );
		if ( is_string( $toText ) === false ) {
			return ToolResult::error( "Revision not found: $toId" );
		}

		$diff = new Diff(
			explode( "\n", str_replace( "\r\n", "\n", $fromText ) ),
			explode( "\n", str_replace( "\r\n", "\n", $toText ) )
		);
		$diffText = ( new UnifiedDiffFormatter() )->format( $diff );

		if ( trim( $diffText ) === '' ) {
			return ToolResult::text( "No differences between revision $fromId and $toId." );
		}

		$truncated = strlen( $diffText ) > self::MAX_BYTES;
		if ( $truncated ) {
			$diffText = substr( $diffText, 0, self::MAX_BYTES );
		}

		$header = "Diff from revision $fromId to $toId:\n\n";
		if ( $truncated ) {
			$header .= '[Diff truncated to ' . self::MAX_BYTES . " bytes]\n\n";
		}

		return ToolResult::text( $header . $diffText );
	}

	/** @return string|false Revision text, or false if missing/unreadable/inaccessible. */
	private function fetchRevisionText( int $revisionId, Authority $authority ) {
		$revision = $this->revisionLookup->getRevisionById( $revisionId );
		if ( $revision === null ) {
			return false;
		}

		$title = $this->titleFactory->newFromLinkTarget( $revision->getPageAsLinkTarget() );
		if ( !$authority->definitelyCan( 'read', $title ) ) {
			return false;
		}

		$content = $revision->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC, $authority );
		if ( $content === null ) {
			return false;
		}

		return $content instanceof TextContent ? $content->getText() : $content->serialize();
	}
}
```

In `includes/Rest/McpPostHandler.php`, add an import:

```php
use MediaWiki\Extension\Mcp\Tools\ComparePagesTool;
```

and register the tool in `buildToolRegistry()`, before `return $registry;`:

```php
		$registry->register(
			new ComparePagesTool( $this->revisionLookup, $this->titleFactory )
		);
```

- [ ] **Step 5: Run the test to verify it passes**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Tools/ComparePagesToolTest.php
```

Expected: PASS, 5/5 (plus the `@covers`-validity check).

- [ ] **Step 6: phpcs/lint clean**

```bash
composer test
```

Expected: 0 errors.

- [ ] **Step 7: Commit**

```bash
git add includes/Tools/ComparePagesTool.php includes/Rest/McpPostHandler.php \
  tests/phpunit/integration/Tools/ComparePagesToolTest.php
git commit -m "feat: add compare-pages tool (Phase 4)"
```

---

## Task 9: `ParseWikitextTool`

**Files:**
- Create: `includes/Tools/ParseWikitextTool.php`
- Modify: `includes/Rest/McpPostHandler.php`
- Modify: `extension.json`
- Test: `tests/phpunit/integration/Tools/ParseWikitextToolTest.php`

**Interfaces:**
- Consumes: `Tool` (existing), `TitleFactory` (core, already injected),
  `ParserFactory::create(): Parser`, `Parser::parse( string, PageReference, ParserOptions, bool, bool, ?int ): ParserOutput`,
  `ParserOptions::newFromAnon(): ParserOptions`,
  `ParserOutput::getText( array ): string` (all core, `ParserFactory` newly
  wired this task).
- Produces: tool name `parse-wikitext`, registered in
  `McpPostHandler::buildToolRegistry()`. New service wired onto the
  `/mcp/v0` route: `ParserFactory`.

Parses arbitrary wikitext without saving it — a preview, not a page read,
so unlike every other tool here it needs no read-permission check on its
own: the wikitext comes from the caller, not from wiki storage. The
optional `title` argument is parse *context* only (for `{{PAGENAME}}`,
template resolution, etc.); it does not need to exist and its content is
never fetched, so there's nothing to leak by accepting an arbitrary or
nonexistent one.

- [ ] **Step 1: Verify the exact core signatures this task depends on**

```bash
grep -n "'ParserFactory' =>" mediawiki-core/includes/ServiceWiring.php
grep -n "function create(" mediawiki-core/includes/parser/ParserFactory.php
grep -n "function parse(" -A 4 mediawiki-core/includes/parser/Parser.php
grep -n "function newFromAnon" mediawiki-core/includes/parser/ParserOptions.php
grep -n "function getText(" mediawiki-core/includes/parser/ParserOutput.php
grep -n "function newMainPage" mediawiki-core/includes/title/TitleFactory.php
```

Confirm parameter/return types match what Step 3 below assumes. Fix Step 3
if anything differs.

- [ ] **Step 2: Write the failing integration test**

Create `tests/phpunit/integration/Tools/ParseWikitextToolTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Tools;

use MediaWiki\Extension\Mcp\Tools\ParseWikitextTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\ParseWikitextTool
 */
class ParseWikitextToolTest extends MediaWikiIntegrationTestCase {

	private function newTool(): ParseWikitextTool {
		return new ParseWikitextTool(
			$this->getServiceContainer()->getParserFactory(),
			$this->getServiceContainer()->getTitleFactory()
		);
	}

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );
	}

	public function testParsesBoldWikitextToHtml(): void {
		$result = $this->newTool()
			->execute( [ 'wikitext' => "'''bold text'''" ], $this->newAuthority() )
			->toArray();

		$this->assertFalse( $result['isError'] );
		$this->assertStringContainsString( '<b>bold text</b>', $result['content'][0]['text'] );
	}

	public function testResolvesTemplateContextFromGivenTitle(): void {
		$this->insertPage( 'Template:GreetTest', 'Hello from a template.' );

		$result = $this->newTool()
			->execute(
				[ 'wikitext' => '{{GreetTest}}', 'title' => 'ParseContextTest-' . __FUNCTION__ ],
				$this->newAuthority()
			)
			->toArray();

		$this->assertFalse( $result['isError'] );
		$this->assertStringContainsString( 'Hello from a template.', $result['content'][0]['text'] );
	}

	public function testWorksWithoutAnExplicitTitle(): void {
		$result = $this->newTool()
			->execute( [ 'wikitext' => 'Plain text.' ], $this->newAuthority() )
			->toArray();

		$this->assertFalse( $result['isError'] );
		$this->assertStringContainsString( 'Plain text.', $result['content'][0]['text'] );
	}

	public function testRejectsEmptyWikitext(): void {
		$result = $this->newTool()->execute( [ 'wikitext' => '' ], $this->newAuthority() )->toArray();
		$this->assertTrue( $result['isError'] );
	}

	public function testRejectsMissingWikitextArgument(): void {
		$result = $this->newTool()->execute( [], $this->newAuthority() )->toArray();
		$this->assertTrue( $result['isError'] );
	}

	public function testRejectsInvalidTitle(): void {
		$result = $this->newTool()
			->execute( [ 'wikitext' => 'x', 'title' => '<>' ], $this->newAuthority() )
			->toArray();
		$this->assertTrue( $result['isError'] );
	}
}
```

- [ ] **Step 3: Run the test to verify it fails**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Tools/ParseWikitextToolTest.php
```

Expected: FAIL — `MediaWiki\Extension\Mcp\Tools\ParseWikitextTool` does not
exist.

- [ ] **Step 4: Write the minimal implementation**

Create `includes/Tools/ParseWikitextTool.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Parser\ParserFactory;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Permissions\Authority;
use MediaWiki\Title\TitleFactory;

final class ParseWikitextTool implements Tool {

	private const MAX_BYTES = 20000;

	private ParserFactory $parserFactory;
	private TitleFactory $titleFactory;

	public function __construct( ParserFactory $parserFactory, TitleFactory $titleFactory ) {
		$this->parserFactory = $parserFactory;
		$this->titleFactory = $titleFactory;
	}

	public function getName(): string {
		return 'parse-wikitext';
	}

	public function getDescription(): string {
		return 'Parse wikitext to HTML without saving it anywhere. Optionally give a "title" '
			. 'for context (used to resolve {{PAGENAME}}, templates, etc.) — it does not need '
			. 'to be an existing page.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'wikitext' => [
					'type' => 'string',
					'description' => 'Wikitext to parse.',
				],
				'title' => [
					'type' => 'string',
					'description' => 'Context page title for template/magic-word resolution. '
						. 'Defaults to the wiki\'s main page if omitted. Need not exist.',
				],
			],
			'required' => [ 'wikitext' ],
		];
	}

	public function execute( array $arguments, Authority $authority ): ToolResult {
		$wikitext = $arguments['wikitext'] ?? null;
		if ( !is_string( $wikitext ) || $wikitext === '' ) {
			return ToolResult::error( 'A non-empty "wikitext" argument is required.' );
		}

		$titleText = $arguments['title'] ?? null;
		if ( $titleText !== null && !is_string( $titleText ) ) {
			return ToolResult::error( '"title" must be a string.' );
		}

		if ( is_string( $titleText ) && $titleText !== '' ) {
			$title = $this->titleFactory->newFromText( $titleText );
			if ( $title === null ) {
				return ToolResult::error( "Invalid title: $titleText" );
			}
		} else {
			$title = $this->titleFactory->newMainPage();
		}

		$parser = $this->parserFactory->create();
		$output = $parser->parse( $wikitext, $title, ParserOptions::newFromAnon() );
		$html = $output->getText();

		$truncated = strlen( $html ) > self::MAX_BYTES;
		if ( $truncated ) {
			$html = substr( $html, 0, self::MAX_BYTES );
		}

		if ( !$truncated ) {
			return ToolResult::text( $html );
		}

		return ToolResult::text( '[Content truncated to ' . self::MAX_BYTES . " bytes]\n\n" . $html );
	}
}
```

In `extension.json`, add `"ParserFactory"` to the `/mcp/v0` route's
`services` array (after `"MovePageFactory"`, assuming Task 6 already added
that entry):

```json
			"services": [
				"RevisionLookup",
				"SearchEngineFactory",
				"TitleFactory",
				"MainConfig",
				"NamespaceInfo",
				"BacklinkCacheFactory",
				"MovePageFactory",
				"ParserFactory",
				"ConnectionProvider",
				"MainObjectStash",
				"WikiPageFactory",
				"Mcp.RequestAuthenticator"
			]
```

In `includes/Rest/McpPostHandler.php`:

Add imports:

```php
use MediaWiki\Extension\Mcp\Tools\ParseWikitextTool;
use MediaWiki\Parser\ParserFactory;
```

Add a constructor property and parameter (placed immediately after
`MovePageFactory $movePageFactory`, matching the `services` array order
above):

```php
	private ParserFactory $parserFactory;
```

```php
		MovePageFactory $movePageFactory,
		ParserFactory $parserFactory,
		IConnectionProvider $connectionProvider,
```

```php
		$this->movePageFactory = $movePageFactory;
		$this->parserFactory = $parserFactory;
		$this->connectionProvider = $connectionProvider;
```

Register the tool in `buildToolRegistry()`, before `return $registry;`:

```php
		$registry->register( new ParseWikitextTool( $this->parserFactory, $this->titleFactory ) );
```

- [ ] **Step 5: Run the test to verify it passes**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Tools/ParseWikitextToolTest.php
```

Expected: PASS, 6/6 (plus the `@covers`-validity check).

- [ ] **Step 6: Regenerate the extension registration**

```bash
cd mediawiki-core
php maintenance/update.php --quick
```

Expected: exits clean.

- [ ] **Step 7: phpcs/lint clean**

```bash
composer test
```

Expected: 0 errors.

- [ ] **Step 8: Commit**

```bash
git add includes/Tools/ParseWikitextTool.php includes/Rest/McpPostHandler.php \
  extension.json tests/phpunit/integration/Tools/ParseWikitextToolTest.php
git commit -m "feat: add parse-wikitext tool (Phase 4)"
```

---

## Task 10: Documentation, tool-count check, and TODO.md/PLAN.md updates

**Files:**
- Modify: `README.md`
- Modify: `TODO.md`
- Modify: `tests/phpunit/unit/Protocol/Methods/ToolsListMethodTest.php` (create
  if it doesn't already exist)

**Interfaces:**
- Consumes: nothing new — documents Tasks 1–9's finished behaviour.
- Produces: nothing consumed by later tasks — this is the plan's closing
  task.

- [ ] **Step 1: Check whether a `tools/list` count test already exists**

```bash
grep -rn "tools/list\|ToolsListMethod" tests/phpunit/unit/Protocol/Methods/ 2>/dev/null
```

If a test file exists and already asserts a tool count, update that
assertion from 8 to 16 in Step 2 below instead of creating a new file.

- [ ] **Step 2: Add or update a tool-count regression test**

If `tests/phpunit/unit/Protocol/Methods/ToolsListMethodTest.php` doesn't
exist, create it:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Protocol\Methods;

use MediaWiki\Extension\Mcp\Protocol\Methods\ToolsListMethod;
use MediaWiki\Extension\Mcp\Tools\ComparePagesTool;
use MediaWiki\Extension\Mcp\Tools\CreatePageTool;
use MediaWiki\Extension\Mcp\Tools\GetCategoryMembersTool;
use MediaWiki\Extension\Mcp\Tools\GetLinksHereTool;
use MediaWiki\Extension\Mcp\Tools\GetPageHistoryTool;
use MediaWiki\Extension\Mcp\Tools\GetPagesTool;
use MediaWiki\Extension\Mcp\Tools\GetPageTool;
use MediaWiki\Extension\Mcp\Tools\GetRecentChangesTool;
use MediaWiki\Extension\Mcp\Tools\GetRevisionTool;
use MediaWiki\Extension\Mcp\Tools\GetSiteInfoTool;
use MediaWiki\Extension\Mcp\Tools\MovePageTool;
use MediaWiki\Extension\Mcp\Tools\ParseWikitextTool;
use MediaWiki\Extension\Mcp\Tools\SearchPageByPrefixTool;
use MediaWiki\Extension\Mcp\Tools\SearchPageTool;
use MediaWiki\Extension\Mcp\Tools\ToolRegistry;
use MediaWiki\Extension\Mcp\Tools\UpdatePageTool;
use MediaWiki\Extension\Mcp\Tools\WhoamiTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Protocol\Methods\ToolsListMethod
 */
class ToolsListMethodTest extends MediaWikiUnitTestCase {

	public function testAdvertisesSixteenTools(): void {
		$registry = new ToolRegistry();
		$registry->register( new GetPageTool(
			$this->createMock( \MediaWiki\Title\TitleFactory::class ),
			$this->createMock( \MediaWiki\Revision\RevisionLookup::class )
		) );
		$registry->register( new SearchPageTool( $this->createMock( \SearchEngineFactory::class ) ) );
		$registry->register( new SearchPageByPrefixTool( $this->createMock( \SearchEngineFactory::class ) ) );
		$registry->register( new GetPageHistoryTool(
			$this->createMock( \MediaWiki\Title\TitleFactory::class ),
			$this->createMock( \MediaWiki\Revision\RevisionLookup::class )
		) );
		$registry->register( new GetRevisionTool(
			$this->createMock( \MediaWiki\Revision\RevisionLookup::class ),
			$this->createMock( \MediaWiki\Title\TitleFactory::class )
		) );
		$registry->register( new GetCategoryMembersTool(
			$this->createMock( \MediaWiki\Title\TitleFactory::class ),
			$this->createMock( \Wikimedia\Rdbms\IConnectionProvider::class )
		) );
		$registry->register( new CreatePageTool(
			$this->createMock( \MediaWiki\Title\TitleFactory::class ),
			$this->createMock( \MediaWiki\Page\WikiPageFactory::class )
		) );
		$registry->register( new UpdatePageTool(
			$this->createMock( \MediaWiki\Title\TitleFactory::class ),
			$this->createMock( \MediaWiki\Page\WikiPageFactory::class )
		) );
		$registry->register( new WhoamiTool() );
		$registry->register( new GetSiteInfoTool(
			$this->createMock( \Config::class ),
			$this->createMock( \MediaWiki\Title\NamespaceInfo::class )
		) );
		$registry->register( new GetPagesTool(
			$this->createMock( \MediaWiki\Title\TitleFactory::class ),
			$this->createMock( \MediaWiki\Revision\RevisionLookup::class )
		) );
		$registry->register( new GetRecentChangesTool(
			$this->createMock( \Wikimedia\Rdbms\IConnectionProvider::class ),
			$this->createMock( \MediaWiki\Title\TitleFactory::class )
		) );
		$registry->register( new GetLinksHereTool(
			$this->createMock( \MediaWiki\Title\TitleFactory::class ),
			$this->createMock( \MediaWiki\Cache\BacklinkCacheFactory::class )
		) );
		$registry->register( new MovePageTool(
			$this->createMock( \MediaWiki\Title\TitleFactory::class ),
			$this->createMock( \MediaWiki\Page\MovePageFactory::class )
		) );
		$registry->register( new ComparePagesTool(
			$this->createMock( \MediaWiki\Revision\RevisionLookup::class ),
			$this->createMock( \MediaWiki\Title\TitleFactory::class )
		) );
		$registry->register( new ParseWikitextTool(
			$this->createMock( \MediaWiki\Parser\ParserFactory::class ),
			$this->createMock( \MediaWiki\Title\TitleFactory::class )
		) );

		$method = new ToolsListMethod( $registry );
		$authority = new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );
		$result = $method->handle( [], $authority );

		$this->assertCount( 16, $result['tools'] );
	}
}
```

If the file already exists with a similar test asserting 8 tools, extend
its tool list to all 16 above and change the expected count instead of
creating a parallel test.

- [ ] **Step 3: Run the test to verify it fails, then passes**

```bash
cd mediawiki-core
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Protocol/Methods/ToolsListMethodTest.php
```

Expected: FAILs before Tasks 1–9 are all applied (it can't be, since this
task runs last — this step is a final end-to-end confirmation that every
earlier task's registration wiring is actually present), PASSes once all
nine tool registrations exist in `McpPostHandler::buildToolRegistry()`.

- [ ] **Step 4: Update `README.md`'s Status line and tool list**

Update the Status paragraph to mention the tool count moving from 8 to 16
and name the new tools, following the same style as the existing sentence
that lists Phase 1–3's tools. Also add a "Configuration" table row only if
this phase introduced new `$wg*` config (it does not — every new service is
wired via `extension.json`'s `services` array, not new config).

- [ ] **Step 5: Update `TODO.md`'s Phase 4 checklist**

Change the Phase 4 section's checkboxes for `get-site-info`, `get-pages`,
`get-recent-changes`, `get-links-here`, `compare-pages`, `parse-wikitext`,
`whoami`, and `move-page` from `- [ ]` to `- [x]`, each with a note
mirroring the existing style (short description plus the file/plan
reference), e.g.:

```markdown
  - [x] `get-site-info` — MediaWiki version, namespaces, installed
        extensions. See
        `docs/superpowers/plans/2026-08-26-phase4-tool-parity.md` Task 2.
```

Add a new checked item under Phase 4 recording the edit-summary-signature
fold-in, referencing Task 7:

```markdown
- [x] MCP edit-summary signature: a caller-supplied `summary`/`reason` on
      `create-page`, `update-page`, and `move-page` now has " (via MCP)"
      appended; the unchanged defaults ("Created via MCP" etc.) already
      carried the signature. Closes the item deferred at the end of
      Phase 3. See
      `docs/superpowers/plans/2026-08-26-phase4-tool-parity.md` Task 7.
```

Leave the "0.7.0 — one write tool" line's `move-page` item checked with a
similar note, and leave the "Explicitly deferred past 0.8.0" sub-bullets
(file tools, `delete-page`/`undelete-page`, extension-dependent tools)
untouched — still correctly unchecked and out of scope.

- [ ] **Step 6: Add a manual live-verification checklist for 0.8.0**

Underneath the Phase 4 section in `TODO.md`, add (mirroring Phase 3's
"Manual verification for 0.5.5" sub-section format):

```markdown
### Manual verification for 0.7.0 -> 0.8.0, once deployed:

- [ ] Deploy to the live host and run `php maintenance/update.php` (no
      schema changes expected — this phase adds no new tables/config, only
      REST-injected services — but re-run as a sanity check per the
      Deployment checklist below).
- [ ] `tools/list` via the MCP Inspector reports 16 tools with correct
      schemas.
- [ ] `whoami` returns the real authenticated username when called through
      an authorized Claude OAuth session, and "Not authenticated" when
      called with no `Authorization` header at all.
- [ ] `get-site-info` reports the real MediaWiki version and this
      extension's own name (`Mcp`) in its extensions list.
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
      a redirect; delete the test page and its redirect by hand afterward
      (no delete tool exists, same posture as Phase 3's write-tool
      verification).
- [ ] Confirm every new write-tool edit summary/move reason carries
      "(via MCP)" when a custom one is supplied, exactly as designed in
      Task 7 — not just the defaults.
- [ ] Once all of the above pass, tag **0.8.0**.
```

- [ ] **Step 7: phpcs/lint clean**

```bash
composer test
```

Expected: 0 errors.

- [ ] **Step 8: Commit**

```bash
git add README.md TODO.md tests/phpunit/unit/Protocol/Methods/ToolsListMethodTest.php
git commit -m "docs: check off Phase 4's 0.7.0 tools and add 0.8.0 verification checklist"
```

- [ ] **Step 9: Bump the version for the 0.7.0 tag**

In `extension.json`, change `"version": "0.6.0"` to `"version": "0.7.0"`.

```bash
git add extension.json
git commit -m "chore: bump version to 0.7.0 for Phase 4 code-complete"
```
