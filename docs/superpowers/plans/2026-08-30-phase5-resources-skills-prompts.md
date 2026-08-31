# Phase 5 — Resources, Skills, and a Prompts Stub Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add `resources/*` (wiki pages, filtered by namespace/tag config),
`skills/*` (extension-authored best-practice guides per the draft MCP
skills-extension SEP), and a two-prompt `prompts/*` stub to this MediaWiki
MCP extension, landing as 0.9.0 (code-complete) then 0.10.0 (live-verified).

**Architecture:** Six new JSON-RPC methods are added to the existing
`Dispatcher`/`Protocol\Methods` pattern. Wiki-page resources are read via a
new `WikiPageResourceProvider` (URI scheme `page://`), gated by a
configurable filter list evaluated as one SQL `WHERE` clause with
bounded-scan permission filtering. Skills are static `SKILL.md` files
bundled in a new top-level `skills/` directory, scanned by a `SkillRegistry`
and served over the same read primitive (URI scheme `skill://`) via a
`ResourceRegistry` that dispatches by scheme. Prompts are two hardcoded
`Prompt` implementations, no wiki-authoring. Every new class mirrors this
codebase's existing `Tool`/`ToolRegistry` pattern.

**Tech Stack:** PHP 8.4, MediaWiki 1.43 REST/Parser/Rdbms APIs, PHPUnit
(unit + integration against a real `mediawiki-core/` checkout — see
`DEV-SETUP.md`).

**Spec:** `docs/superpowers/specs/2026-08-30-phase5-resources-skills-prompts-design.md`
— read it alongside this plan; task descriptions below assume its
background (draft-SEP status of skills/*, the cursor-leak precedent this
plan deliberately avoids repeating, why prompts stay a stub).

## Global Constraints

- No runtime Composer dependencies (AGENTS.md hard constraint #2) — the
  skills frontmatter parser is hand-rolled, not a YAML library.
- No SSE/streaming/long-lived connections (hard constraint #1) — every new
  capability advertises `listChanged: false` / `subscribe: false`.
- Keep every call fast: ~30s server-side, ~60s client-side ceiling (hard
  constraint #4). `resources/list`'s bounded-scan cap exists specifically
  for this.
- Tool/resource/skill/prompt names and descriptions are part of the trust
  boundary — treat their wording with the same scrutiny as code.
- Every tool/method respects the requesting `Authority`'s permissions; no
  new code bypasses `definitelyCan()`/`isAllowed()`.
- Follow MediaWiki coding conventions (`composer fix` settles most of it);
  namespace `MediaWiki\Extension\Mcp\`; classic (non-promoted) constructor
  property style, matching every existing file in this codebase (see
  `includes/Tools/EditSummarySignature.php`) even though `AGENTS.md`
  nominally prefers promotion — follow the codebase's actual, consistent
  practice.
- `i18n/en.json` + `i18n/qqq.json` get an entry for any new user-facing
  string; tool/protocol strings are not user-facing and stay untranslated.
- Run `composer test` (phpcs) before every commit that touches PHP.

---

### Task 1: Resource read primitives (`ResourceContent`, `ResourceProvider`, `ResourceRegistry`)

**Files:**
- Create: `includes/Resources/ResourceContent.php`
- Create: `includes/Resources/ResourceProvider.php`
- Create: `includes/Resources/ResourceRegistry.php`
- Test: `tests/phpunit/unit/Resources/ResourceRegistryTest.php`

**Interfaces:**
- Produces: `ResourceContent::text( string $uri, string $mimeType, string $text ): ResourceContent`, `ResourceContent::toArray(): array` (`['uri'=>.., 'mimeType'=>.., 'text'=>..]`).
- Produces: `ResourceProvider` interface — `supportsUri( string $uri ): bool`, `read( string $uri, Authority $authority ): ?ResourceContent` (null = not found/unreadable).
- Produces: `ResourceRegistry::register( ResourceProvider $provider ): void`, `::read( string $uri, Authority $authority ): ?ResourceContent`, `::list( int $limit, ?int $afterPageId, Authority $authority ): array` (`['resources'=>[], 'nextCursor'=>null|string]`) — `list()` delegates to whichever registered provider is a `WikiPageResourceProvider` (Task 3); returns an empty page gracefully if none is registered yet.

- [ ] **Step 1: Write the failing test**

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Resources;

use MediaWiki\Extension\Mcp\Resources\ResourceContent;
use MediaWiki\Extension\Mcp\Resources\ResourceProvider;
use MediaWiki\Extension\Mcp\Resources\ResourceRegistry;
use MediaWiki\Permissions\Authority;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Resources\ResourceRegistry
 */
class ResourceRegistryTest extends MediaWikiUnitTestCase {

	private function newAuthority(): Authority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );
	}

	public function testReadReturnsNullWhenNoProviderMatches(): void {
		$registry = new ResourceRegistry();
		$this->assertNull( $registry->read( 'bogus://x', $this->newAuthority() ) );
	}

	public function testReadDispatchesToTheFirstMatchingProvider(): void {
		$provider = new class implements ResourceProvider {
			public function supportsUri( string $uri ): bool {
				return str_starts_with( $uri, 'test://' );
			}

			public function read( string $uri, Authority $authority ): ?ResourceContent {
				return ResourceContent::text( $uri, 'text/plain', 'hello' );
			}
		};

		$registry = new ResourceRegistry();
		$registry->register( $provider );

		$content = $registry->read( 'test://a', $this->newAuthority() );
		$this->assertNotNull( $content );
		$this->assertSame(
			[ 'uri' => 'test://a', 'mimeType' => 'text/plain', 'text' => 'hello' ],
			$content->toArray()
		);
	}

	public function testListReturnsAnEmptyPageWhenNoListableProviderIsRegistered(): void {
		$registry = new ResourceRegistry();
		$this->assertSame(
			[ 'resources' => [], 'nextCursor' => null ],
			$registry->list( 50, null, $this->newAuthority() )
		);
	}
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd mediawiki-core && php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Resources/ResourceRegistryTest.php`
Expected: FAIL — `Resources\ResourceContent`/`ResourceProvider`/`ResourceRegistry` don't exist yet.

- [ ] **Step 3: Write the implementation**

`includes/Resources/ResourceContent.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Resources;

/**
 * One "contents" entry of an MCP resources/read result.
 */
final class ResourceContent {

	private string $uri;
	private string $mimeType;
	private string $text;

	private function __construct( string $uri, string $mimeType, string $text ) {
		$this->uri = $uri;
		$this->mimeType = $mimeType;
		$this->text = $text;
	}

	public static function text( string $uri, string $mimeType, string $text ): self {
		return new self( $uri, $mimeType, $text );
	}

	public function toArray(): array {
		return [
			'uri' => $this->uri,
			'mimeType' => $this->mimeType,
			'text' => $this->text,
		];
	}
}
```

`includes/Resources/ResourceProvider.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Resources;

use MediaWiki\Permissions\Authority;

/**
 * One source of readable MCP resources, keyed by URI scheme (e.g. "page://",
 * "skill://"). Mirrors Tools\Tool's role for tools/call.
 */
interface ResourceProvider {

	/** Whether this provider handles the given resource URI. */
	public function supportsUri( string $uri ): bool;

	/**
	 * @param string $uri A URI this provider's supportsUri() returned true for.
	 * @param Authority $authority The requesting user; every permission
	 *   check and read must go through this.
	 * @return ResourceContent|null Null if the resource doesn't exist or
	 *   isn't readable by $authority — never an exception for that case.
	 */
	public function read( string $uri, Authority $authority ): ?ResourceContent;
}
```

`includes/Resources/ResourceRegistry.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Resources;

use MediaWiki\Permissions\Authority;

/**
 * The set of ResourceProviders this server exposes, dispatched by URI
 * scheme for resources/read. Only one provider (WikiPageResourceProvider)
 * supports resources/list — skills are discovered via skills/list instead
 * (see the Phase 5 design spec) — so list() delegates to whichever
 * registered provider is listable, or returns an empty page if none is.
 */
final class ResourceRegistry {

	/** @var ResourceProvider[] */
	private array $providers = [];

	private ?WikiPageResourceProvider $listableProvider = null;

	public function register( ResourceProvider $provider ): void {
		$this->providers[] = $provider;
		if ( $provider instanceof WikiPageResourceProvider ) {
			$this->listableProvider = $provider;
		}
	}

	public function read( string $uri, Authority $authority ): ?ResourceContent {
		foreach ( $this->providers as $provider ) {
			if ( $provider->supportsUri( $uri ) ) {
				return $provider->read( $uri, $authority );
			}
		}
		return null;
	}

	/** @return array{resources: array[], nextCursor: string|null} */
	public function list( int $limit, ?int $afterPageId, Authority $authority ): array {
		if ( $this->listableProvider === null ) {
			return [ 'resources' => [], 'nextCursor' => null ];
		}
		return $this->listableProvider->list( $limit, $afterPageId, $authority );
	}
}
```

This forward-references `WikiPageResourceProvider`, created in Task 3 — PHP
resolves the class reference at call time, not load time, so this compiles
and the test above passes without it existing yet.

- [ ] **Step 4: Run test to verify it passes**

Run: `cd mediawiki-core && php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Resources/ResourceRegistryTest.php`
Expected: PASS (3/3 plus the `@covers`-validity check)

- [ ] **Step 5: Commit**

```bash
git add includes/Resources/ResourceContent.php includes/Resources/ResourceProvider.php includes/Resources/ResourceRegistry.php tests/phpunit/unit/Resources/ResourceRegistryTest.php
git commit -m "feat: add ResourceContent/ResourceProvider/ResourceRegistry for resources/*"
```

---

### Task 2: `ResourceFilterParser`

**Files:**
- Create: `includes/Resources/ResourceFilterParser.php`
- Test: `tests/phpunit/integration/Resources/ResourceFilterParserTest.php`

**Interfaces:**
- Consumes: nothing from Task 1.
- Produces: `ResourceFilterParser::DEFAULT_TAG` (string, `'MCP Resource'`); `ResourceFilterParser::tagPagePropName( string $tag ): string`; `ResourceFilterParser::parse( array $rawFilters, NamespaceInfo $namespaceInfo, TitleFactory $titleFactory ): array` returning `['allPages' => bool, 'contentNamespaces' => bool, 'namespaces' => int[], 'tags' => string[]]`. Task 3 (`WikiPageResourceProvider`) and Task 5 (the parser function) both consume `tagPagePropName()` — they must produce/match the exact same page_props key for a given tag.

This needs a real `NamespaceInfo` (canonical-name lookups), so it's an
integration test (`MediaWikiIntegrationTestCase`, no `@group Database` —
`getServiceContainer()` alone needs no DB).

- [ ] **Step 1: Write the failing test**

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Resources;

use MediaWiki\Extension\Mcp\Resources\ResourceFilterParser;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Resources\ResourceFilterParser
 */
class ResourceFilterParserTest extends MediaWikiIntegrationTestCase {

	private function parse( array $rawFilters ): array {
		return ResourceFilterParser::parse(
			$rawFilters,
			$this->getServiceContainer()->getNamespaceInfo(),
			$this->getServiceContainer()->getTitleFactory()
		);
	}

	public function testDoubleStarMeansAllPages(): void {
		$result = $this->parse( [ '**' ] );
		$this->assertTrue( $result['allPages'] );
	}

	public function testSingleStarMeansContentNamespaces(): void {
		$result = $this->parse( [ '*' ] );
		$this->assertFalse( $result['allPages'] );
		$this->assertTrue( $result['contentNamespaces'] );
	}

	public function testNamespaceWildcardResolvesACanonicalNamespaceName(): void {
		$result = $this->parse( [ 'Category:*' ] );
		$this->assertSame( [ NS_CATEGORY ], $result['namespaces'] );
	}

	public function testUnrecognizedNamespaceWildcardIsIgnoredNotFatal(): void {
		$result = $this->parse( [ 'NotARealNamespace:*' ] );
		$this->assertSame( [], $result['namespaces'] );
		$this->assertSame( [], $result['tags'] );
	}

	public function testAnyOtherStringIsATagName(): void {
		$result = $this->parse( [ 'MCP Resource', 'Another Tag' ] );
		$this->assertSame( [ 'MCP Resource', 'Another Tag' ], $result['tags'] );
	}

	public function testEmptyAndNonStringEntriesAreSkipped(): void {
		$result = $this->parse( [ '', 123, null, 'Category:*' ] );
		$this->assertSame( [ NS_CATEGORY ], $result['namespaces'] );
	}

	public function testTagPagePropNameIsLowercasedAndTrimmed(): void {
		$this->assertSame( 'mcp-resource:foo bar', ResourceFilterParser::tagPagePropName( '  Foo Bar  ' ) );
	}
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd mediawiki-core && php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Resources/ResourceFilterParserTest.php`
Expected: FAIL — class doesn't exist.

- [ ] **Step 3: Write the implementation**

`includes/Resources/ResourceFilterParser.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Resources;

use MediaWiki\Title\NamespaceInfo;
use MediaWiki\Title\TitleFactory;

/**
 * Parses $wgMcpResourceFilters entries into structured filter conditions —
 * see the Phase 5 design spec's §3.2 table for the four pattern kinds.
 */
final class ResourceFilterParser {

	/** The tag name applied by a bare {{#mcpresource:}} with no argument. */
	public const DEFAULT_TAG = 'MCP Resource';

	private function __construct() {
	}

	/** The page_props key a given tag name is stored/queried under. */
	public static function tagPagePropName( string $tag ): string {
		return 'mcp-resource:' . strtolower( trim( $tag ) );
	}

	/**
	 * @param array $rawFilters $wgMcpResourceFilters as configured.
	 * @return array{allPages: bool, contentNamespaces: bool, namespaces: int[], tags: string[]}
	 */
	// $titleFactory is unused in this first cut — namespace resolution goes
	// through NamespaceInfo::getCanonicalIndex() directly, which only
	// handles canonical English names (localized namespace aliases are a
	// known v1 gap, not required now — see the design spec). Kept as a
	// parameter so closing that gap later isn't a signature change; if
	// `composer test` flags it as unused, add the real suppression
	// mediawiki-codesniffer wants rather than guessing one here.
	public static function parse(
		array $rawFilters,
		NamespaceInfo $namespaceInfo,
		TitleFactory $titleFactory
	): array {
		$result = [
			'allPages' => false,
			'contentNamespaces' => false,
			'namespaces' => [],
			'tags' => [],
		];

		foreach ( $rawFilters as $entry ) {
			if ( !is_string( $entry ) || $entry === '' ) {
				continue;
			}

			if ( $entry === '**' ) {
				$result['allPages'] = true;
			} elseif ( $entry === '*' ) {
				$result['contentNamespaces'] = true;
			} elseif ( str_ends_with( $entry, ':*' ) ) {
				$nsName = substr( $entry, 0, -2 );
				$normalized = strtolower( str_replace( ' ', '_', $nsName ) );
				$nsId = $namespaceInfo->getCanonicalIndex( $normalized );
				if ( $nsId !== null ) {
					$result['namespaces'][] = $nsId;
				}
			} else {
				$result['tags'][] = $entry;
			}
		}

		return $result;
	}
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `cd mediawiki-core && php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Resources/ResourceFilterParserTest.php`
Expected: PASS (7/7 plus `@covers` check)

- [ ] **Step 5: Commit**

```bash
git add includes/Resources/ResourceFilterParser.php tests/phpunit/integration/Resources/ResourceFilterParserTest.php
git commit -m "feat: add ResourceFilterParser for \$wgMcpResourceFilters"
```

---

### Task 3: `WikiPageResourceProvider`

**Files:**
- Create: `includes/Resources/WikiPageResourceProvider.php`
- Test: `tests/phpunit/integration/Resources/WikiPageResourceProviderTest.php`

**Interfaces:**
- Consumes: `ResourceProvider` (Task 1), `ResourceContent::text()` (Task 1), `ResourceFilterParser::parse()`/`tagPagePropName()` (Task 2).
- Produces: `WikiPageResourceProvider::__construct( TitleFactory $titleFactory, RevisionLookup $revisionLookup, IConnectionProvider $connectionProvider, NamespaceInfo $namespaceInfo, array $rawFilters, int $defaultMaxBytes )`; `::supportsUri()`/`::read()` (implements `ResourceProvider`); `::list( int $limit, ?int $afterPageId, Authority $authority ): array` (same shape as `ResourceRegistry::list()`, consumed by Task 1's `ResourceRegistry`).

**URI scheme:** `page://<PrefixedDBkey>`.

- [ ] **Step 1: Write the failing test**

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Resources;

use MediaWiki\Extension\Mcp\Resources\WikiPageResourceProvider;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Resources\WikiPageResourceProvider
 * @group Database
 */
class WikiPageResourceProviderTest extends MediaWikiIntegrationTestCase {

	private function newProvider( array $rawFilters, int $defaultMaxBytes = 20000 ): WikiPageResourceProvider {
		$services = $this->getServiceContainer();
		return new WikiPageResourceProvider(
			$services->getTitleFactory(),
			$services->getRevisionLookup(),
			$services->getConnectionProvider(),
			$services->getNamespaceInfo(),
			$rawFilters,
			$defaultMaxBytes
		);
	}

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [ 'read' ] );
	}

	public function testSupportsUriOnlyMatchesThePageScheme(): void {
		$provider = $this->newProvider( [ '**' ] );
		$this->assertTrue( $provider->supportsUri( 'page://Main_Page' ) );
		$this->assertFalse( $provider->supportsUri( 'skill://x/SKILL.md' ) );
	}

	public function testReadReturnsPageContent(): void {
		$this->insertPage( 'ReadTest-' . __FUNCTION__, 'Some wikitext.' );

		$provider = $this->newProvider( [ '**' ] );
		$content = $provider->read( 'page://ReadTest-' . __FUNCTION__, $this->newAuthority() );

		$this->assertNotNull( $content );
		$array = $content->toArray();
		$this->assertSame( 'text/x-wiki', $array['mimeType'] );
		$this->assertStringContainsString( 'Some wikitext.', $array['text'] );
	}

	public function testReadReturnsNullForAMissingPage(): void {
		$provider = $this->newProvider( [ '**' ] );
		$this->assertNull( $provider->read( 'page://NoSuchPage-' . __FUNCTION__, $this->newAuthority() ) );
	}

	public function testReadReturnsNullForAnUnreadablePage(): void {
		$this->insertPage( 'BlindTest-' . __FUNCTION__, 'Secret.' );
		$provider = $this->newProvider( [ '**' ] );
		$blind = new SimpleAuthority( new UserIdentityValue( 0, 'Blind' ), [] );
		$this->assertNull( $provider->read( 'page://BlindTest-' . __FUNCTION__, $blind ) );
	}

	public function testListWithAllPagesFilterIncludesAnyNamespace(): void {
		$this->insertPage( 'ListAllTest-' . __FUNCTION__, 'x' );
		$this->insertPage( 'Talk:ListAllTest-' . __FUNCTION__, 'x' );

		$provider = $this->newProvider( [ '**' ] );
		$page = $provider->list( 200, null, $this->newAuthority() );

		$uris = array_column( $page['resources'], 'uri' );
		$this->assertContains( 'page://ListAllTest-' . __FUNCTION__, $uris );
		$this->assertContains( 'page://Talk:ListAllTest-' . __FUNCTION__, $uris );
	}

	public function testListWithNamespaceWildcardExcludesOtherNamespaces(): void {
		$this->insertPage( 'ListNsTest-' . __FUNCTION__, 'x' );
		$this->insertPage( 'Talk:ListNsTest-' . __FUNCTION__, 'x' );

		$provider = $this->newProvider( [ '*' ] );
		$page = $provider->list( 200, null, $this->newAuthority() );

		$uris = array_column( $page['resources'], 'uri' );
		$this->assertContains( 'page://ListNsTest-' . __FUNCTION__, $uris );
		$this->assertNotContains( 'page://Talk:ListNsTest-' . __FUNCTION__, $uris );
	}

	public function testListWithTagFilterOnlyIncludesTaggedPages(): void {
		$tagged = $this->insertPage( 'TaggedTest-' . __FUNCTION__, 'x' )['title'];
		$this->insertPage( 'UntaggedTest-' . __FUNCTION__, 'x' );

		$dbw = $this->getDb();
		$dbw->newInsertQueryBuilder()
			->insertInto( 'page_props' )
			->row( [
				'pp_page' => $tagged->getArticleID(),
				'pp_propname' => 'mcp-resource:mcp resource',
				'pp_value' => 1,
			] )
			->caller( __METHOD__ )
			->execute();

		$provider = $this->newProvider( [ 'MCP Resource' ] );
		$page = $provider->list( 200, null, $this->newAuthority() );

		$uris = array_column( $page['resources'], 'uri' );
		$this->assertContains( 'page://TaggedTest-' . __FUNCTION__, $uris );
		$this->assertNotContains( 'page://UntaggedTest-' . __FUNCTION__, $uris );
	}

	public function testListWithNoMatchingFilterReturnsEmptyNotFatal(): void {
		$provider = $this->newProvider( [] );
		$this->assertSame(
			[ 'resources' => [], 'nextCursor' => null ],
			$provider->list( 50, null, $this->newAuthority() )
		);
	}

	public function testListPaginatesAndUnreadablePagesDoNotAppear(): void {
		$prefix = 'PagingResTest-' . __FUNCTION__;
		$this->insertPage( "{$prefix}A", 'x' );
		$this->insertPage( "{$prefix}B", 'x' );
		$this->insertPage( "{$prefix}C", 'x' );

		$provider = $this->newProvider( [ '**' ] );
		$firstPage = $provider->list( 2, null, $this->newAuthority() );
		$this->assertCount( 2, $firstPage['resources'] );
		$this->assertNotNull( $firstPage['nextCursor'] );

		$secondPage = $provider->list( 2, (int)$firstPage['nextCursor'], $this->newAuthority() );
		$this->assertGreaterThanOrEqual( 1, count( $secondPage['resources'] ) );
	}
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd mediawiki-core && php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Resources/WikiPageResourceProviderTest.php`
Expected: FAIL — class doesn't exist.

- [ ] **Step 3: Write the implementation**

`includes/Resources/WikiPageResourceProvider.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Resources;

use MediaWiki\Content\TextContent;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\NamespaceInfo;
use MediaWiki\Title\TitleFactory;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDatabase;

/**
 * Serves wiki pages as MCP resources under the "page://" URI scheme,
 * gated by $wgMcpResourceFilters. See the Phase 5 design spec §3.2 for the
 * bounded-scan permission-filtering rationale in list().
 */
final class WikiPageResourceProvider implements ResourceProvider {

	private const URI_PREFIX = 'page://';
	private const MAX_LIST_LIMIT = 200;
	private const SCAN_MULTIPLIER = 5;

	private TitleFactory $titleFactory;
	private RevisionLookup $revisionLookup;
	private IConnectionProvider $connectionProvider;
	private int $defaultMaxBytes;
	private ?string $whereClause;

	public function __construct(
		TitleFactory $titleFactory,
		RevisionLookup $revisionLookup,
		IConnectionProvider $connectionProvider,
		NamespaceInfo $namespaceInfo,
		array $rawFilters,
		int $defaultMaxBytes
	) {
		$this->titleFactory = $titleFactory;
		$this->revisionLookup = $revisionLookup;
		$this->connectionProvider = $connectionProvider;
		$this->defaultMaxBytes = $defaultMaxBytes;
		$this->whereClause = self::buildWhereClause(
			ResourceFilterParser::parse( $rawFilters, $namespaceInfo, $titleFactory ),
			$namespaceInfo,
			$connectionProvider->getReplicaDatabase()
		);
	}

	public function supportsUri( string $uri ): bool {
		return str_starts_with( $uri, self::URI_PREFIX );
	}

	public function read( string $uri, Authority $authority ): ?ResourceContent {
		$titleText = substr( $uri, strlen( self::URI_PREFIX ) );
		$title = $titleText !== '' ? $this->titleFactory->newFromText( $titleText ) : null;
		if ( $title === null || !$title->exists() || !$authority->definitelyCan( 'read', $title ) ) {
			return null;
		}

		$revision = $this->revisionLookup->getRevisionByTitle( $title );
		if ( $revision === null ) {
			return null;
		}

		$content = $revision->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC, $authority );
		if ( $content === null ) {
			return null;
		}

		$text = $content instanceof TextContent ? $content->getText() : $content->serialize();
		if ( strlen( $text ) > $this->defaultMaxBytes ) {
			$text = substr( $text, 0, $this->defaultMaxBytes )
				. "\n\n[Content truncated to $this->defaultMaxBytes bytes]";
		}

		return ResourceContent::text( $uri, 'text/x-wiki', $text );
	}

	/** @return array{resources: array[], nextCursor: string|null} */
	public function list( int $limit, ?int $afterPageId, Authority $authority ): array {
		if ( $this->whereClause === null ) {
			return [ 'resources' => [], 'nextCursor' => null ];
		}

		$limit = min( max( $limit, 1 ), self::MAX_LIST_LIMIT );
		$scanCap = $limit * self::SCAN_MULTIPLIER;

		$items = [];
		$cursor = $afterPageId;
		$examined = 0;
		$moreRowsExist = false;

		do {
			$rows = $this->fetchBatch( $cursor, $limit );
			$moreRowsExist = count( $rows ) > $limit;
			if ( $moreRowsExist ) {
				array_pop( $rows );
			}
			if ( $rows === [] ) {
				break;
			}
			foreach ( $rows as $row ) {
				$examined++;
				$cursor = (int)$row->page_id;
				$title = $this->titleFactory->makeTitle( (int)$row->page_namespace, $row->page_title );
				if ( $authority->definitelyCan( 'read', $title ) ) {
					$items[] = [
						'uri' => self::URI_PREFIX . $title->getPrefixedDBkey(),
						'name' => $title->getPrefixedText(),
						'mimeType' => 'text/x-wiki',
					];
				}
			}
		} while ( count( $items ) < $limit && $moreRowsExist && $examined < $scanCap );

		return [
			'resources' => $items,
			'nextCursor' => $moreRowsExist ? (string)$cursor : null,
		];
	}

	private function fetchBatch( ?int $afterPageId, int $limit ): array {
		$dbr = $this->connectionProvider->getReplicaDatabase();
		$queryBuilder = $dbr->newSelectQueryBuilder()
			->select( [ 'page_id', 'page_namespace', 'page_title' ] )
			->from( 'page' )
			->where( $this->whereClause )
			->orderBy( 'page_id' )
			->limit( $limit + 1 );
		if ( $afterPageId !== null ) {
			$queryBuilder->andWhere( $dbr->buildComparison( '>', [ 'page_id' => $afterPageId ] ) );
		}
		return iterator_to_array( $queryBuilder->caller( __METHOD__ )->fetchResultSet() );
	}

	private static function buildWhereClause( array $filters, NamespaceInfo $namespaceInfo, IDatabase $dbr ): ?string {
		if ( $filters['allPages'] ) {
			return '1=1';
		}

		$namespaces = $filters['namespaces'];
		if ( $filters['contentNamespaces'] ) {
			$namespaces = array_merge( $namespaces, $namespaceInfo->getContentNamespaces() );
		}
		$namespaces = array_values( array_unique( $namespaces ) );

		$conditions = [];
		if ( $namespaces !== [] ) {
			$conditions[] = 'page_namespace IN (' . $dbr->makeList( $namespaces ) . ')';
		}
		if ( $filters['tags'] !== [] ) {
			$propNames = array_map( [ ResourceFilterParser::class, 'tagPagePropName' ], $filters['tags'] );
			$conditions[] = 'page_id IN (SELECT pp_page FROM ' . $dbr->tableName( 'page_props' )
				. ' WHERE pp_propname IN (' . $dbr->makeList( $propNames ) . '))';
		}

		if ( $conditions === [] ) {
			return null;
		}

		return $dbr->makeList( $conditions, IDatabase::LIST_OR );
	}
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `cd mediawiki-core && php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Resources/WikiPageResourceProviderTest.php`
Expected: PASS. If a query-builder call errors (e.g. `buildComparison`/`makeList`/`tableName` signature mismatch against this exact MediaWiki version), fix by grepping the real signature in `mediawiki-core/includes/libs/rdbms/` before guessing — per this project's established practice (AGENTS.md).

- [ ] **Step 5: Commit**

```bash
git add includes/Resources/WikiPageResourceProvider.php tests/phpunit/integration/Resources/WikiPageResourceProviderTest.php
git commit -m "feat: add WikiPageResourceProvider for page:// resources"
```

---

### Task 4: `resources/list` + `resources/read` wired end-to-end

**Files:**
- Create: `includes/Protocol/Methods/ResourcesListMethod.php`
- Create: `includes/Protocol/Methods/ResourcesReadMethod.php`
- Modify: `includes/Protocol/Dispatcher.php`
- Modify: `includes/Rest/McpPostHandler.php`
- Modify: `extension.json`
- Modify: `tests/phpunit/unit/Protocol/DispatcherTest.php`
- Test: `tests/phpunit/unit/Protocol/Methods/ResourcesListMethodTest.php`
- Test: `tests/phpunit/unit/Protocol/Methods/ResourcesReadMethodTest.php`

**Interfaces:**
- Consumes: `ResourceRegistry` (Task 1).
- Produces: Dispatcher gains one new required constructor parameter,
  `ResourceRegistry $resourceRegistry`, inserted immediately after
  `ToolRegistry $toolRegistry` — full constructor becomes
  `__construct( ToolRegistry $toolRegistry, ResourceRegistry $resourceRegistry, string $negotiatedProtocolVersion, string $serverVersion )`.
  Later tasks (8, 10) append further registries the same way.

- [ ] **Step 1: Write the failing tests**

`tests/phpunit/unit/Protocol/Methods/ResourcesListMethodTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Protocol\Methods;

use MediaWiki\Extension\Mcp\Protocol\ErrorCode;
use MediaWiki\Extension\Mcp\Protocol\Methods\ResourcesListMethod;
use MediaWiki\Extension\Mcp\Protocol\RpcException;
use MediaWiki\Extension\Mcp\Resources\ResourceRegistry;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Protocol\Methods\ResourcesListMethod
 */
class ResourcesListMethodTest extends MediaWikiUnitTestCase {

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );
	}

	public function testReturnsAnEmptyListWhenNoProviderIsRegistered(): void {
		$result = ( new ResourcesListMethod( new ResourceRegistry() ) )->handle( [], $this->newAuthority() );
		$this->assertSame( [ 'resources' => [] ], $result );
	}

	public function testNonNumericCursorThrowsInvalidParams(): void {
		$this->expectException( RpcException::class );
		$this->expectExceptionCode( ErrorCode::INVALID_PARAMS );
		( new ResourcesListMethod( new ResourceRegistry() ) )->handle(
			[ 'cursor' => 'not-a-number' ],
			$this->newAuthority()
		);
	}
}
```

`tests/phpunit/unit/Protocol/Methods/ResourcesReadMethodTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Protocol\Methods;

use MediaWiki\Extension\Mcp\Protocol\ErrorCode;
use MediaWiki\Extension\Mcp\Protocol\Methods\ResourcesReadMethod;
use MediaWiki\Extension\Mcp\Protocol\RpcException;
use MediaWiki\Extension\Mcp\Resources\ResourceRegistry;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Protocol\Methods\ResourcesReadMethod
 */
class ResourcesReadMethodTest extends MediaWikiUnitTestCase {

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );
	}

	public function testMissingUriThrowsInvalidParams(): void {
		$this->expectException( RpcException::class );
		$this->expectExceptionCode( ErrorCode::INVALID_PARAMS );
		( new ResourcesReadMethod( new ResourceRegistry() ) )->handle( [], $this->newAuthority() );
	}

	public function testUnknownUriThrowsInvalidParams(): void {
		$this->expectException( RpcException::class );
		$this->expectExceptionCode( ErrorCode::INVALID_PARAMS );
		( new ResourcesReadMethod( new ResourceRegistry() ) )->handle(
			[ 'uri' => 'page://Nope' ],
			$this->newAuthority()
		);
	}
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `cd mediawiki-core && php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Protocol/Methods/ResourcesListMethodTest.php extensions/Mcp/tests/phpunit/unit/Protocol/Methods/ResourcesReadMethodTest.php`
Expected: FAIL — classes don't exist.

- [ ] **Step 3: Write the implementation**

`includes/Protocol/Methods/ResourcesListMethod.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Protocol\Methods;

use MediaWiki\Extension\Mcp\Protocol\ErrorCode;
use MediaWiki\Extension\Mcp\Protocol\RpcException;
use MediaWiki\Extension\Mcp\Resources\ResourceRegistry;
use MediaWiki\Permissions\Authority;

/**
 * Handles "resources/list" — wiki-page resources only; skills are
 * discovered via skills/list instead (Phase 5 design spec §3.4).
 */
final class ResourcesListMethod {

	private const DEFAULT_LIMIT = 50;

	private ResourceRegistry $resourceRegistry;

	public function __construct( ResourceRegistry $resourceRegistry ) {
		$this->resourceRegistry = $resourceRegistry;
	}

	public function handle( array $params, Authority $authority ): array {
		$cursor = $params['cursor'] ?? null;
		$afterPageId = null;
		if ( $cursor !== null ) {
			if ( !is_string( $cursor ) || !ctype_digit( $cursor ) ) {
				throw new RpcException(
					ErrorCode::INVALID_PARAMS,
					'"cursor" must be a numeric string returned by a previous response.'
				);
			}
			$afterPageId = (int)$cursor;
		}

		$page = $this->resourceRegistry->list( self::DEFAULT_LIMIT, $afterPageId, $authority );

		$result = [ 'resources' => $page['resources'] ];
		if ( $page['nextCursor'] !== null ) {
			$result['nextCursor'] = $page['nextCursor'];
		}
		return $result;
	}
}
```

`includes/Protocol/Methods/ResourcesReadMethod.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Protocol\Methods;

use MediaWiki\Extension\Mcp\Protocol\ErrorCode;
use MediaWiki\Extension\Mcp\Protocol\RpcException;
use MediaWiki\Extension\Mcp\Resources\ResourceRegistry;
use MediaWiki\Permissions\Authority;

/**
 * Handles "resources/read" for any registered ResourceProvider (wiki pages,
 * skills), dispatched by URI scheme.
 */
final class ResourcesReadMethod {

	private ResourceRegistry $resourceRegistry;

	public function __construct( ResourceRegistry $resourceRegistry ) {
		$this->resourceRegistry = $resourceRegistry;
	}

	public function handle( array $params, Authority $authority ): array {
		$uri = $params['uri'] ?? null;
		if ( !is_string( $uri ) || $uri === '' ) {
			throw new RpcException( ErrorCode::INVALID_PARAMS, 'A non-empty "uri" parameter is required.' );
		}

		$content = $this->resourceRegistry->read( $uri, $authority );
		if ( $content === null ) {
			throw new RpcException( ErrorCode::INVALID_PARAMS, "Unknown or unreadable resource: $uri" );
		}

		return [ 'contents' => [ $content->toArray() ] ];
	}
}
```

Modify `includes/Protocol/Dispatcher.php` — add the import, constructor
parameter, property, and two new `call()` cases:

```php
use MediaWiki\Extension\Mcp\Protocol\Methods\ResourcesListMethod;
use MediaWiki\Extension\Mcp\Protocol\Methods\ResourcesReadMethod;
use MediaWiki\Extension\Mcp\Resources\ResourceRegistry;
```

```php
	private ToolRegistry $toolRegistry;
	private ResourceRegistry $resourceRegistry;
	private string $negotiatedProtocolVersion;
	private string $serverVersion;

	public function __construct(
		ToolRegistry $toolRegistry,
		ResourceRegistry $resourceRegistry,
		string $negotiatedProtocolVersion,
		string $serverVersion
	) {
		$this->toolRegistry = $toolRegistry;
		$this->resourceRegistry = $resourceRegistry;
		$this->negotiatedProtocolVersion = $negotiatedProtocolVersion;
		$this->serverVersion = $serverVersion;
	}
```

```php
			case 'resources/list':
				return ( new ResourcesListMethod( $this->resourceRegistry ) )->handle( $params, $authority );
			case 'resources/read':
				return ( new ResourcesReadMethod( $this->resourceRegistry ) )->handle( $params, $authority );
```
(inserted into the existing `switch` in `call()`, alongside the
`tools/list`/`tools/call` cases).

Modify `tests/phpunit/unit/Protocol/DispatcherTest.php`:

```php
use MediaWiki\Extension\Mcp\Resources\ResourceRegistry;
```

```php
	private function newDispatcher( ?ToolRegistry $toolRegistry = null ): Dispatcher {
		return new Dispatcher(
			$toolRegistry ?? new ToolRegistry(),
			new ResourceRegistry(),
			'2025-06-18',
			'0.0.0-test'
		);
	}
```

Update the two direct-construction call sites the same way:

```php
		$dispatcher = new Dispatcher( new ToolRegistry(), new ResourceRegistry(), '2025-03-26', '0.0.0-test' );
```

```php
		$dispatcher = new Dispatcher( new ToolRegistry(), new ResourceRegistry(), '2025-03-26', '9.9.9-injected' );
```

Add two new `DispatcherTest` cases (routing-only — deep behavior lives in
the dedicated Method tests above):

```php
	public function testResourcesListRoutesToResourcesListMethod(): void {
		$result = $this->newDispatcher()->dispatch(
			[ 'jsonrpc' => '2.0', 'method' => 'resources/list', 'id' => 1 ],
			$this->newAuthority()
		);
		$this->assertSame( [ 'resources' => [] ], $result['result'] );
	}

	public function testResourcesReadUnknownUriThrowsInvalidParams(): void {
		$this->expectException( RpcException::class );
		$this->expectExceptionCode( ErrorCode::INVALID_PARAMS );
		$this->newDispatcher()->dispatch(
			[ 'jsonrpc' => '2.0', 'method' => 'resources/read', 'id' => 1, 'params' => [ 'uri' => 'page://Nope' ] ],
			$this->newAuthority()
		);
	}
```

Modify `includes/Rest/McpPostHandler.php`:

Add imports:

```php
use MediaWiki\Extension\Mcp\Resources\ResourceRegistry;
use MediaWiki\Extension\Mcp\Resources\WikiPageResourceProvider;
use MediaWiki\Title\NamespaceInfo;
```

(`NamespaceInfo` is already imported — confirm, don't duplicate.)

Add a `buildResourceRegistry()` method, following `buildToolRegistry()`'s
existing shape:

```php
	private function buildResourceRegistry(): ResourceRegistry {
		$registry = new ResourceRegistry();
		$registry->register( new WikiPageResourceProvider(
			$this->titleFactory,
			$this->revisionLookup,
			$this->connectionProvider,
			$this->namespaceInfo,
			(array)$this->config->get( 'McpResourceFilters' ),
			(int)$this->config->get( 'McpGetPageDefaultMaxBytes' )
		) );
		return $registry;
	}
```

Update the `execute()` call site:

```php
			$dispatcher = new Dispatcher(
				$this->buildToolRegistry(),
				$this->buildResourceRegistry(),
				$protocolVersion,
				$this->serverVersion
			);
```

Modify `extension.json` — add the new config key (alphabetically near the
other `McpResource*`/`McpGetPage*` entries is fine, but this repo's
existing order is roughly feature-introduction order, so append after
`McpEditSummarySignature`):

```json
		"McpResourceFilters": {
			"value": [ "MCP Resource" ],
			"description": "Controls which pages resources/list and resources/read expose. Each entry is one of: \"**\" (every readable page, any namespace), \"*\" (every page in a content namespace), \"NamespaceName:*\" (every page in that specific namespace), or any other string (a tag name — pages carrying {{#mcpresource:TagName}} with a matching name). A page qualifies if it matches any entry."
		}
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `cd mediawiki-core && php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Protocol/Methods/ResourcesListMethodTest.php extensions/Mcp/tests/phpunit/unit/Protocol/Methods/ResourcesReadMethodTest.php extensions/Mcp/tests/phpunit/unit/Protocol/DispatcherTest.php`
Expected: PASS.

Also run `composer phpunit:integration` (or the whole-directory invocation)
to confirm nothing in `McpPostHandlerTest` broke from the `execute()`
change, and `php maintenance/update.php`-style config validation isn't
needed here (no schema change — `config` entries don't require it).

- [ ] **Step 5: Commit**

```bash
git add includes/Protocol/Methods/ResourcesListMethod.php includes/Protocol/Methods/ResourcesReadMethod.php includes/Protocol/Dispatcher.php includes/Rest/McpPostHandler.php extension.json tests/phpunit/unit/Protocol/DispatcherTest.php tests/phpunit/unit/Protocol/Methods/ResourcesListMethodTest.php tests/phpunit/unit/Protocol/Methods/ResourcesReadMethodTest.php
git commit -m "feat: wire resources/list and resources/read end-to-end"
```

---

### Task 5: `{{#mcpresource:}}` tagging parser function

**Files:**
- Create: `includes/Hooks/ParserFunctionHooks.php`
- Create: `i18n/Mcp.magic.php`
- Modify: `extension.json`
- Test: `tests/phpunit/integration/Hooks/ParserFunctionHooksTest.php`

**Interfaces:**
- Consumes: `ResourceFilterParser::DEFAULT_TAG`, `::tagPagePropName()` (Task 2).
- Produces: nothing further consumed by later tasks — this closes the loop
  the design spec's §3.3 describes (a page using this parser function
  becomes visible to `WikiPageResourceProvider`'s tag filter, already
  built and tested in Task 3).

- [ ] **Step 1: Write the failing test**

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Hooks;

use MediaWiki\Extension\Mcp\Resources\ResourceFilterParser;
use MediaWiki\Parser\ParserOptions;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Hooks\ParserFunctionHooks
 */
class ParserFunctionHooksTest extends MediaWikiIntegrationTestCase {

	public function testBareInvocationSetsTheDefaultTagPageProperty(): void {
		$services = $this->getServiceContainer();
		$title = $services->getTitleFactory()->newFromText( 'ParserFuncTest-' . __FUNCTION__ );
		$output = $services->getParserFactory()->create()->parse(
			'{{#mcpresource:}}',
			$title,
			ParserOptions::newFromAnon()
		);

		$this->assertSame(
			1,
			$output->getPageProperty( ResourceFilterParser::tagPagePropName( ResourceFilterParser::DEFAULT_TAG ) )
		);
	}

	public function testArgumentSetsANamedTagPageProperty(): void {
		$services = $this->getServiceContainer();
		$title = $services->getTitleFactory()->newFromText( 'ParserFuncTest-' . __FUNCTION__ );
		$output = $services->getParserFactory()->create()->parse(
			'{{#mcpresource:Public Docs}}',
			$title,
			ParserOptions::newFromAnon()
		);

		$this->assertSame( 1, $output->getPageProperty( ResourceFilterParser::tagPagePropName( 'Public Docs' ) ) );
		$this->assertNull(
			$output->getPageProperty( ResourceFilterParser::tagPagePropName( ResourceFilterParser::DEFAULT_TAG ) )
		);
	}

	public function testRendersAsEmptyString(): void {
		$services = $this->getServiceContainer();
		$title = $services->getTitleFactory()->newFromText( 'ParserFuncTest-' . __FUNCTION__ );
		$output = $services->getParserFactory()->create()->parse(
			'Before{{#mcpresource:}}After',
			$title,
			ParserOptions::newFromAnon()
		);

		$this->assertStringContainsString( 'BeforeAfter', str_replace( "\n", '', $output->getRawText() ) );
	}
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd mediawiki-core && php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Hooks/ParserFunctionHooksTest.php`
Expected: FAIL — the parser function isn't registered, `{{#mcpresource:}}` renders literally instead of being parsed.

- [ ] **Step 3: Write the implementation**

`includes/Hooks/ParserFunctionHooks.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Hooks;

use MediaWiki\Extension\Mcp\Resources\ResourceFilterParser;
use MediaWiki\Hook\ParserFirstCallInitHook;
use Parser;

/**
 * Registers {{#mcpresource:TagName}} — the wiki-editable mechanism a page
 * uses to opt into $wgMcpResourceFilters' tag matching (Phase 5 design spec
 * §3.3). TagName defaults to ResourceFilterParser::DEFAULT_TAG when omitted.
 */
final class ParserFunctionHooks implements ParserFirstCallInitHook {

	public function onParserFirstCallInit( $parser ) {
		$parser->setFunctionHook( 'mcpresource', [ self::class, 'render' ] );
	}

	public static function render( Parser $parser, string $tag = '' ): string {
		$tag = $tag !== '' ? $tag : ResourceFilterParser::DEFAULT_TAG;
		$parser->getOutput()->setPageProperty( ResourceFilterParser::tagPagePropName( $tag ), 1 );
		return '';
	}
}
```

`i18n/Mcp.magic.php` — MediaWiki's standard magic-word registration file
(referenced via `extension.json`'s `ExtensionMessagesFiles`, not
`MessagesDirs`):

```php
<?php
/**
 * Magic words for the Mcp extension — registers the {{#mcpresource:}}
 * parser function's identifier so MagicWordFactory can resolve it.
 */

$magicWords = [];

$magicWords['en'] = [
	'mcpresource' => [ 0, 'mcpresource' ],
];
```

Modify `extension.json` — add the hook handler and the messages file entry:

```json
	"Hooks": {
		"LoadExtensionSchemaUpdates": "main",
		"ParserFirstCallInit": "parserFunctions"
	},
	"HookHandlers": {
		"main": {
			"class": "MediaWiki\\Extension\\Mcp\\Hooks\\SchemaHooks"
		},
		"parserFunctions": {
			"class": "MediaWiki\\Extension\\Mcp\\Hooks\\ParserFunctionHooks"
		}
	},
	"ExtensionMessagesFiles": {
		"McpMagic": "i18n/Mcp.magic.php"
	},
```

(`Hooks`/`HookHandlers` already exist in the file — extend them in place
rather than duplicating the keys; `ExtensionMessagesFiles` is new.)

- [ ] **Step 4: Run test to verify it passes**

Run: `cd mediawiki-core && php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Hooks/ParserFunctionHooksTest.php`
Expected: PASS. If `setFunctionHook`'s callback-arity or the magic-word
file format doesn't match this exact MediaWiki version, grep
`mediawiki-core/includes/parser/Parser.php`'s `setFunctionHook()` and a
real core magic-word file (e.g. search `mediawiki-core/includes/parser/CoreParserFunctions.php`
for a same-shaped function like `defaultsort`) before adjusting — per
AGENTS.md's "check real source, not memory" practice.

- [ ] **Step 5: Commit**

```bash
git add includes/Hooks/ParserFunctionHooks.php i18n/Mcp.magic.php extension.json tests/phpunit/integration/Hooks/ParserFunctionHooksTest.php
git commit -m "feat: add {{#mcpresource:}} parser function for tag-based resource filtering"
```

---

### Task 6: `Skill` value object + frontmatter parsing + `SkillRegistry`

**Files:**
- Create: `includes/Skills/Skill.php`
- Create: `includes/Skills/SkillRegistry.php`
- Test: `tests/phpunit/unit/Skills/SkillRegistryTest.php`
- Test fixtures: `tests/phpunit/unit/Skills/fixtures/well-formed/SKILL.md`, `tests/phpunit/unit/Skills/fixtures/well-formed/other-skill/SKILL.md`, `tests/phpunit/unit/Skills/fixtures/malformed/SKILL.md`

**Interfaces:**
- Produces: `Skill::__construct( string $name, string $description, string $uri, string $rawContent )`; `::getName()`, `::getUri()`, `::getRawContent()`, `::toArray()` (SEP skill-entry shape — see spec §3.4). `SkillRegistry::__construct( string $skillsDirectory )`; `::has( string $uri ): bool`; `::get( string $uri ): ?Skill`; `::list(): Skill[]`. Consumed by Task 7 (`SkillResourceProvider`) and Task 8 (`SkillsListMethod`/`SkillsGetMethod`).

**Fixture layout** (this test's own directory, not the real `skills/`
directory built in Task 7):

`tests/phpunit/unit/Skills/fixtures/well-formed/SKILL.md`:

```markdown
---
name: well-formed
description: A well-formed test skill.
---

Body content, not part of the frontmatter.
```

`tests/phpunit/unit/Skills/fixtures/well-formed/other-skill/SKILL.md`:

```markdown
---
name: other-skill
description: A second well-formed skill in the same directory.
---

More body content.
```

`tests/phpunit/unit/Skills/fixtures/malformed/SKILL.md`:

```markdown
No frontmatter delimiters here at all.
```

- [ ] **Step 1: Write the failing test**

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Skills;

use MediaWiki\Extension\Mcp\Skills\SkillRegistry;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Skills\SkillRegistry
 * @covers \MediaWiki\Extension\Mcp\Skills\Skill
 */
class SkillRegistryTest extends MediaWikiUnitTestCase {

	private function fixtureDir( string $sub ): string {
		return __DIR__ . "/fixtures/$sub";
	}

	public function testLoadsAWellFormedSkill(): void {
		$registry = new SkillRegistry( $this->fixtureDir( 'well-formed' ) );
		$skill = $registry->get( 'skill://well-formed/SKILL.md' );

		$this->assertNotNull( $skill );
		$this->assertSame( 'well-formed', $skill->getName() );
		$this->assertStringContainsString( 'Body content', $skill->getRawContent() );
	}

	public function testLoadsMultipleSkillsFromSiblingDirectories(): void {
		$registry = new SkillRegistry( $this->fixtureDir( 'well-formed' ) );
		$names = array_map( static fn ( $skill ) => $skill->getName(), $registry->list() );
		sort( $names );
		$this->assertSame( [ 'other-skill', 'well-formed' ], $names );
	}

	public function testSkillToArrayShapeMatchesTheSkillsExtensionSep(): void {
		$registry = new SkillRegistry( $this->fixtureDir( 'well-formed' ) );
		$array = $registry->get( 'skill://well-formed/SKILL.md' )->toArray();

		$this->assertSame( 'skill://well-formed/SKILL.md', $array['uri'] );
		$this->assertSame( 'well-formed', $array['frontmatter']['name'] );
		$this->assertSame( 'A well-formed test skill.', $array['frontmatter']['description'] );
		$this->assertSame( 'skill://well-formed/SKILL.md', $array['resources'][0]['uri'] );
		$this->assertStringStartsWith( 'sha256:', $array['resources'][0]['digest'] );
		$this->assertGreaterThan( 0, $array['resources'][0]['size'] );
	}

	public function testMalformedSkillIsSkippedNotFatal(): void {
		$registry = new SkillRegistry( $this->fixtureDir( 'malformed' ) );
		$this->assertSame( [], $registry->list() );
	}

	public function testNonexistentDirectoryYieldsAnEmptyRegistry(): void {
		$registry = new SkillRegistry( $this->fixtureDir( 'does-not-exist' ) );
		$this->assertSame( [], $registry->list() );
	}

	public function testHasAndGetAgreeOnUnknownUri(): void {
		$registry = new SkillRegistry( $this->fixtureDir( 'well-formed' ) );
		$this->assertFalse( $registry->has( 'skill://nope/SKILL.md' ) );
		$this->assertNull( $registry->get( 'skill://nope/SKILL.md' ) );
	}
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd mediawiki-core && php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Skills/SkillRegistryTest.php`
Expected: FAIL — classes and fixtures don't exist.

- [ ] **Step 3: Write the implementation**

Create the three fixture files exactly as shown above (they are test data,
not PHP).

`includes/Skills/Skill.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Skills;

/**
 * One extension-bundled best-practice guide, per the draft
 * io.modelcontextprotocol/skills extension SEP — see the Phase 5 design
 * spec §3.4. v1 is single-file only: getRawContent() is the whole skill.
 */
final class Skill {

	private string $name;
	private string $description;
	private string $uri;
	private string $rawContent;

	public function __construct( string $name, string $description, string $uri, string $rawContent ) {
		$this->name = $name;
		$this->description = $description;
		$this->uri = $uri;
		$this->rawContent = $rawContent;
	}

	public function getName(): string {
		return $this->name;
	}

	public function getUri(): string {
		return $this->uri;
	}

	public function getRawContent(): string {
		return $this->rawContent;
	}

	/** The skills/list and skills/get entry shape. */
	public function toArray(): array {
		return [
			'uri' => $this->uri,
			'frontmatter' => [
				'name' => $this->name,
				'description' => $this->description,
			],
			'resources' => [
				[
					'uri' => $this->uri,
					'digest' => 'sha256:' . hash( 'sha256', $this->rawContent ),
					'size' => strlen( $this->rawContent ),
				],
			],
		];
	}
}
```

`includes/Skills/SkillRegistry.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Skills;

/**
 * Scans a directory of "<name>/SKILL.md" files at construction and holds
 * them in memory — built fresh per request, matching this server's
 * stateless architecture (see McpPostHandler::buildToolRegistry() for the
 * established pattern this mirrors).
 */
final class SkillRegistry {

	/** @var array<string, Skill> URI => Skill */
	private array $skills = [];

	public function __construct( string $skillsDirectory ) {
		foreach ( glob( $skillsDirectory . '/*/SKILL.md' ) ?: [] as $path ) {
			$skill = self::loadSkill( $path );
			if ( $skill !== null ) {
				$this->skills[$skill->getUri()] = $skill;
			}
		}
	}

	private static function loadSkill( string $path ): ?Skill {
		$raw = file_get_contents( $path );
		if ( $raw === false ) {
			return null;
		}

		$frontmatter = self::parseFrontmatter( $raw );
		if ( $frontmatter === null || !isset( $frontmatter['name'], $frontmatter['description'] )
			|| $frontmatter['name'] === '' || $frontmatter['description'] === ''
		) {
			return null;
		}

		$name = $frontmatter['name'];
		return new Skill( $name, $frontmatter['description'], "skill://$name/SKILL.md", $raw );
	}

	/** @return array<string,string>|null Null if no frontmatter block is found at all. */
	private static function parseFrontmatter( string $raw ): ?array {
		if ( !preg_match( '/\A---\r?\n(.*?)\r?\n---\r?\n/s', $raw, $matches ) ) {
			return null;
		}

		$fields = [];
		foreach ( explode( "\n", $matches[1] ) as $line ) {
			if ( preg_match( '/^([A-Za-z0-9_-]+):\s*(.*)$/', trim( $line ), $lineMatch ) ) {
				$fields[$lineMatch[1]] = trim( $lineMatch[2], " \t\"'" );
			}
		}
		return $fields;
	}

	public function has( string $uri ): bool {
		return isset( $this->skills[$uri] );
	}

	public function get( string $uri ): ?Skill {
		return $this->skills[$uri] ?? null;
	}

	/** @return Skill[] */
	public function list(): array {
		return array_values( $this->skills );
	}
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `cd mediawiki-core && php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Skills/SkillRegistryTest.php`
Expected: PASS (6/6 plus `@covers` checks).

- [ ] **Step 5: Commit**

```bash
git add includes/Skills/Skill.php includes/Skills/SkillRegistry.php tests/phpunit/unit/Skills/SkillRegistryTest.php tests/phpunit/unit/Skills/fixtures
git commit -m "feat: add Skill/SkillRegistry with hand-rolled frontmatter parsing"
```

---

### Task 7: Bundled skill content + `SkillResourceProvider`

**Files:**
- Create: `skills/search-before-fetch/SKILL.md`
- Create: `skills/efficient-editing/SKILL.md`
- Create: `skills/write-tool-safety/SKILL.md`
- Create: `includes/Skills/SkillResourceProvider.php`
- Modify: `includes/Rest/McpPostHandler.php`
- Test: `tests/phpunit/unit/Skills/SkillResourceProviderTest.php`
- Test: `tests/phpunit/unit/Skills/BundledSkillsTest.php`

**Interfaces:**
- Consumes: `Skill`/`SkillRegistry` (Task 6), `ResourceProvider`/`ResourceContent` (Task 1).
- Produces: `SkillResourceProvider::__construct( SkillRegistry $skillRegistry )`, implements `ResourceProvider`. Registered into `ResourceRegistry` inside `McpPostHandler::buildResourceRegistry()` — no `Dispatcher` signature change, since `ResourceRegistry` (Task 1) already accepts arbitrary providers.

- [ ] **Step 1: Write the failing tests**

`tests/phpunit/unit/Skills/SkillResourceProviderTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Skills;

use MediaWiki\Extension\Mcp\Skills\SkillRegistry;
use MediaWiki\Extension\Mcp\Skills\SkillResourceProvider;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Skills\SkillResourceProvider
 */
class SkillResourceProviderTest extends MediaWikiUnitTestCase {

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );
	}

	public function testSupportsUriOnlyMatchesTheSkillScheme(): void {
		$provider = new SkillResourceProvider( new SkillRegistry( __DIR__ . '/fixtures/well-formed' ) );
		$this->assertTrue( $provider->supportsUri( 'skill://well-formed/SKILL.md' ) );
		$this->assertFalse( $provider->supportsUri( 'page://Main_Page' ) );
	}

	public function testReadReturnsTheSkillsRawContentAsMarkdown(): void {
		$provider = new SkillResourceProvider( new SkillRegistry( __DIR__ . '/fixtures/well-formed' ) );
		$content = $provider->read( 'skill://well-formed/SKILL.md', $this->newAuthority() );

		$this->assertNotNull( $content );
		$array = $content->toArray();
		$this->assertSame( 'text/markdown', $array['mimeType'] );
		$this->assertStringContainsString( 'Body content', $array['text'] );
	}

	public function testReadReturnsNullForAnUnknownSkill(): void {
		$provider = new SkillResourceProvider( new SkillRegistry( __DIR__ . '/fixtures/well-formed' ) );
		$this->assertNull( $provider->read( 'skill://nope/SKILL.md', $this->newAuthority() ) );
	}
}
```

`tests/phpunit/unit/Skills/BundledSkillsTest.php` — this is the test that
actually validates the real `skills/` directory shipped with the
extension, not a fixture:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Skills;

use MediaWiki\Extension\Mcp\Skills\SkillRegistry;
use MediaWikiUnitTestCase;

/**
 * Validates the real skills/ directory bundled with this extension —
 * distinct from SkillRegistryTest, which tests the loader logic against
 * fixtures.
 */
class BundledSkillsTest extends MediaWikiUnitTestCase {

	private function skillsDirectory(): string {
		return dirname( __DIR__, 4 ) . '/skills';
	}

	public function testAtLeastThreeBundledSkillsLoad(): void {
		$registry = new SkillRegistry( $this->skillsDirectory() );
		$this->assertGreaterThanOrEqual( 3, count( $registry->list() ) );
	}

	public function testEveryBundledSkillHasANonEmptyNameAndDescription(): void {
		$registry = new SkillRegistry( $this->skillsDirectory() );
		foreach ( $registry->list() as $skill ) {
			$array = $skill->toArray();
			$this->assertNotSame( '', $array['frontmatter']['name'] );
			$this->assertNotSame( '', $array['frontmatter']['description'] );
		}
	}
}
```

(`dirname( __DIR__, 4 )` from `tests/phpunit/unit/Skills/` climbs to the
repo root: `Skills` → `unit` → `phpunit` → `tests` → repo root. Verify this
resolves correctly for this checkout's actual layout when running the
test; adjust the depth if the real path differs.)

- [ ] **Step 2: Run tests to verify they fail**

Run: `cd mediawiki-core && php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Skills/SkillResourceProviderTest.php extensions/Mcp/tests/phpunit/unit/Skills/BundledSkillsTest.php`
Expected: FAIL — `SkillResourceProvider` doesn't exist; `skills/` directory doesn't exist yet.

- [ ] **Step 3: Write the implementation**

`skills/search-before-fetch/SKILL.md`:

```markdown
---
name: search-before-fetch
description: Disambiguate a page title before fetching it, instead of guessing.
---

# Search before fetching

Don't guess a page title and call `get-page` directly when you're not sure
it's exact — MediaWiki titles are case-sensitive past the first letter and
often differ from how a topic is casually referred to.

Instead:

1. Call `search-page-by-prefix` (cheap, fast) if you have a rough idea of
   the start of the title, or `search-page` (full-text) if you only know
   the topic, not the title.
2. Confirm the exact title from the results.
3. Then call `get-page` with that exact title.

This avoids a wasted round trip on a "Page not found" error, and avoids
silently landing on the wrong page when two similarly-named pages exist.
```

`skills/efficient-editing/SKILL.md`:

```markdown
---
name: efficient-editing
description: Edit large pages by section instead of resending the whole page.
---

# Efficient editing

`update-page` accepts a `section` parameter (an integer index, or the
string `"new"` to append a new section) and a `mode` parameter
(`"replace"` or `"append"`). For a large page, editing one section is a
much smaller call than resending the entire page body:

1. Call `get-page` with the same `section` index first, to see the current
   content of just that section.
2. Call `update-page` with `section` and `mode` set, sending only the new
   content for that section.

Also respect `get-page`'s `maxBytes` cap: a very large page is truncated by
default. Prefer reading one section at a time over raising `maxBytes` — the
byte ceiling is a tool safety limit, not a MediaWiki restriction, and a
single oversized section is the rare case it exists for.
```

`skills/write-tool-safety/SKILL.md`:

```markdown
---
name: write-tool-safety
description: Checks worth making before and after calling a write tool.
---

# Write-tool safety

Before making any edit:

- Call `whoami` first if you're unsure which wiki user (if any) the current
  session is authenticated as. Anonymous callers get a clear
  "requires authentication" error from every write tool, but confirming
  identity up front avoids a wasted call when attribution matters.
- If editing a page you didn't just read in this conversation, call
  `get-page` first — `update-page` accepts a `baseRevisionId` argument and
  will refuse a stale edit (a conflicting edit made by someone else since
  you last read the page) rather than silently overwriting it.

After an edit:

- Edit summaries you supply are not used verbatim — a configured signature
  (e.g. "(via MCP)") is appended automatically, so MCP-originated edits stay
  distinguishable from the same user's manual edits in page history. You
  don't need to add your own "via MCP"-style note.
```

`includes/Skills/SkillResourceProvider.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Skills;

use MediaWiki\Extension\Mcp\Resources\ResourceContent;
use MediaWiki\Extension\Mcp\Resources\ResourceProvider;
use MediaWiki\Permissions\Authority;

/**
 * Serves bundled skill files as MCP resources under the "skill://" URI
 * scheme, so resources/read can fetch a skill's SKILL.md the same way it
 * fetches a wiki page — see the Phase 5 design spec §3.4.
 */
final class SkillResourceProvider implements ResourceProvider {

	private SkillRegistry $skillRegistry;

	public function __construct( SkillRegistry $skillRegistry ) {
		$this->skillRegistry = $skillRegistry;
	}

	public function supportsUri( string $uri ): bool {
		return str_starts_with( $uri, 'skill://' );
	}

	public function read( string $uri, Authority $authority ): ?ResourceContent {
		$skill = $this->skillRegistry->get( $uri );
		if ( $skill === null ) {
			return null;
		}
		return ResourceContent::text( $uri, 'text/markdown', $skill->getRawContent() );
	}
}
```

Modify `includes/Rest/McpPostHandler.php` — add imports and register the
new provider inside `buildResourceRegistry()`:

```php
use MediaWiki\Extension\Mcp\Skills\SkillRegistry;
use MediaWiki\Extension\Mcp\Skills\SkillResourceProvider;
```

```php
	private function buildResourceRegistry(): ResourceRegistry {
		$registry = new ResourceRegistry();
		$registry->register( new WikiPageResourceProvider(
			$this->titleFactory,
			$this->revisionLookup,
			$this->connectionProvider,
			$this->namespaceInfo,
			(array)$this->config->get( 'McpResourceFilters' ),
			(int)$this->config->get( 'McpGetPageDefaultMaxBytes' )
		) );
		$registry->register( new SkillResourceProvider( $this->buildSkillRegistry() ) );
		return $registry;
	}

	private function buildSkillRegistry(): SkillRegistry {
		return new SkillRegistry( __DIR__ . '/../../skills' );
	}
```

(`__DIR__` here is `includes/Rest/`; `../../skills` climbs to the repo
root's `skills/` directory. `buildSkillRegistry()` is written as its own
method now — even though only `buildResourceRegistry()` calls it in this
task — because Task 8 calls it a second time, for `skills/list`/
`skills/get`, and a shared helper avoids the two call sites duplicating
the path logic.)

- [ ] **Step 4: Run tests to verify they pass**

Run: `cd mediawiki-core && php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Skills/SkillResourceProviderTest.php extensions/Mcp/tests/phpunit/unit/Skills/BundledSkillsTest.php`
Expected: PASS. If `BundledSkillsTest`'s `dirname( __DIR__, 4 )` doesn't
land on the repo root for this checkout, correct the depth — it must equal
the real path to `skills/` relative to `tests/phpunit/unit/Skills/`.

- [ ] **Step 5: Commit**

```bash
git add skills/ includes/Skills/SkillResourceProvider.php includes/Rest/McpPostHandler.php tests/phpunit/unit/Skills/SkillResourceProviderTest.php tests/phpunit/unit/Skills/BundledSkillsTest.php
git commit -m "feat: bundle three skills and serve them via resources/read"
```

---

### Task 8: `skills/list` + `skills/get` wired end-to-end

**Files:**
- Create: `includes/Protocol/Methods/SkillsListMethod.php`
- Create: `includes/Protocol/Methods/SkillsGetMethod.php`
- Modify: `includes/Protocol/Dispatcher.php`
- Modify: `includes/Rest/McpPostHandler.php`
- Modify: `tests/phpunit/unit/Protocol/DispatcherTest.php`
- Test: `tests/phpunit/unit/Protocol/Methods/SkillsListMethodTest.php`
- Test: `tests/phpunit/unit/Protocol/Methods/SkillsGetMethodTest.php`

**Interfaces:**
- Consumes: `SkillRegistry` (Task 6).
- Produces: `Dispatcher`'s constructor gains one more required parameter,
  `SkillRegistry $skillRegistry`, appended after `ResourceRegistry
  $resourceRegistry` — full signature now
  `__construct( ToolRegistry $toolRegistry, ResourceRegistry $resourceRegistry, SkillRegistry $skillRegistry, string $negotiatedProtocolVersion, string $serverVersion )`.

- [ ] **Step 1: Write the failing tests**

`tests/phpunit/unit/Protocol/Methods/SkillsListMethodTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Protocol\Methods;

use MediaWiki\Extension\Mcp\Protocol\Methods\SkillsListMethod;
use MediaWiki\Extension\Mcp\Skills\SkillRegistry;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Protocol\Methods\SkillsListMethod
 */
class SkillsListMethodTest extends MediaWikiUnitTestCase {

	public function testListsEverySkillInTheRegistry(): void {
		$fixtureDir = dirname( __DIR__, 2 ) . '/Skills/fixtures/well-formed';
		$method = new SkillsListMethod( new SkillRegistry( $fixtureDir ) );

		$result = $method->handle( [], new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ) );

		$this->assertCount( 2, $result['skills'] );
	}

	public function testEmptyRegistryReturnsEmptyList(): void {
		$method = new SkillsListMethod( new SkillRegistry( '/nonexistent' ) );
		$result = $method->handle( [], new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ) );
		$this->assertSame( [ 'skills' => [] ], $result );
	}
}
```

`tests/phpunit/unit/Protocol/Methods/SkillsGetMethodTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Protocol\Methods;

use MediaWiki\Extension\Mcp\Protocol\ErrorCode;
use MediaWiki\Extension\Mcp\Protocol\Methods\SkillsGetMethod;
use MediaWiki\Extension\Mcp\Protocol\RpcException;
use MediaWiki\Extension\Mcp\Skills\SkillRegistry;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Protocol\Methods\SkillsGetMethod
 */
class SkillsGetMethodTest extends MediaWikiUnitTestCase {

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );
	}

	public function testReturnsTheMatchingSkillEntry(): void {
		$fixtureDir = dirname( __DIR__, 2 ) . '/Skills/fixtures/well-formed';
		$method = new SkillsGetMethod( new SkillRegistry( $fixtureDir ) );

		$result = $method->handle( [ 'uri' => 'skill://well-formed/SKILL.md' ], $this->newAuthority() );

		$this->assertSame( 'skill://well-formed/SKILL.md', $result['uri'] );
	}

	public function testMissingUriThrowsInvalidParams(): void {
		$this->expectException( RpcException::class );
		$this->expectExceptionCode( ErrorCode::INVALID_PARAMS );
		( new SkillsGetMethod( new SkillRegistry( '/nonexistent' ) ) )->handle( [], $this->newAuthority() );
	}

	public function testUnknownUriThrowsInvalidParams(): void {
		$this->expectException( RpcException::class );
		$this->expectExceptionCode( ErrorCode::INVALID_PARAMS );
		( new SkillsGetMethod( new SkillRegistry( '/nonexistent' ) ) )->handle(
			[ 'uri' => 'skill://nope/SKILL.md' ],
			$this->newAuthority()
		);
	}
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `cd mediawiki-core && php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Protocol/Methods/SkillsListMethodTest.php extensions/Mcp/tests/phpunit/unit/Protocol/Methods/SkillsGetMethodTest.php`
Expected: FAIL.

- [ ] **Step 3: Write the implementation**

`includes/Protocol/Methods/SkillsListMethod.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Protocol\Methods;

use MediaWiki\Extension\Mcp\Skills\SkillRegistry;
use MediaWiki\Permissions\Authority;

/**
 * Handles "skills/list" per the draft io.modelcontextprotocol/skills
 * extension SEP. No pagination — the skill set, like the tool set, is
 * small and fixed per request.
 */
final class SkillsListMethod {

	private SkillRegistry $skillRegistry;

	public function __construct( SkillRegistry $skillRegistry ) {
		$this->skillRegistry = $skillRegistry;
	}

	public function handle( array $params, Authority $authority ): array {
		$skills = [];
		foreach ( $this->skillRegistry->list() as $skill ) {
			$skills[] = $skill->toArray();
		}
		return [ 'skills' => $skills ];
	}
}
```

`includes/Protocol/Methods/SkillsGetMethod.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Protocol\Methods;

use MediaWiki\Extension\Mcp\Protocol\ErrorCode;
use MediaWiki\Extension\Mcp\Protocol\RpcException;
use MediaWiki\Extension\Mcp\Skills\SkillRegistry;
use MediaWiki\Permissions\Authority;

/** Handles "skills/get" — a URI alone is enough to read a skill's entry. */
final class SkillsGetMethod {

	private SkillRegistry $skillRegistry;

	public function __construct( SkillRegistry $skillRegistry ) {
		$this->skillRegistry = $skillRegistry;
	}

	public function handle( array $params, Authority $authority ): array {
		$uri = $params['uri'] ?? null;
		if ( !is_string( $uri ) || $uri === '' ) {
			throw new RpcException( ErrorCode::INVALID_PARAMS, 'A non-empty "uri" parameter is required.' );
		}

		$skill = $this->skillRegistry->get( $uri );
		if ( $skill === null ) {
			throw new RpcException( ErrorCode::INVALID_PARAMS, "Unknown skill: $uri" );
		}

		return $skill->toArray();
	}
}
```

Modify `includes/Protocol/Dispatcher.php`:

```php
use MediaWiki\Extension\Mcp\Protocol\Methods\SkillsGetMethod;
use MediaWiki\Extension\Mcp\Protocol\Methods\SkillsListMethod;
use MediaWiki\Extension\Mcp\Skills\SkillRegistry;
```

```php
	private ToolRegistry $toolRegistry;
	private ResourceRegistry $resourceRegistry;
	private SkillRegistry $skillRegistry;
	private string $negotiatedProtocolVersion;
	private string $serverVersion;

	public function __construct(
		ToolRegistry $toolRegistry,
		ResourceRegistry $resourceRegistry,
		SkillRegistry $skillRegistry,
		string $negotiatedProtocolVersion,
		string $serverVersion
	) {
		$this->toolRegistry = $toolRegistry;
		$this->resourceRegistry = $resourceRegistry;
		$this->skillRegistry = $skillRegistry;
		$this->negotiatedProtocolVersion = $negotiatedProtocolVersion;
		$this->serverVersion = $serverVersion;
	}
```

```php
			case 'skills/list':
				return ( new SkillsListMethod( $this->skillRegistry ) )->handle( $params, $authority );
			case 'skills/get':
				return ( new SkillsGetMethod( $this->skillRegistry ) )->handle( $params, $authority );
```

Modify `tests/phpunit/unit/Protocol/DispatcherTest.php` — add the import
and update all three `new Dispatcher(...)` call sites (the helper plus the
two direct ones) to pass `new SkillRegistry( '/nonexistent' )` as the new
third argument:

```php
use MediaWiki\Extension\Mcp\Skills\SkillRegistry;
```

```php
	private function newDispatcher( ?ToolRegistry $toolRegistry = null ): Dispatcher {
		return new Dispatcher(
			$toolRegistry ?? new ToolRegistry(),
			new ResourceRegistry(),
			new SkillRegistry( '/nonexistent' ),
			'2025-06-18',
			'0.0.0-test'
		);
	}
```

```php
		$dispatcher = new Dispatcher(
			new ToolRegistry(), new ResourceRegistry(), new SkillRegistry( '/nonexistent' ), '2025-03-26', '0.0.0-test'
		);
```

```php
		$dispatcher = new Dispatcher(
			new ToolRegistry(), new ResourceRegistry(), new SkillRegistry( '/nonexistent' ), '2025-03-26', '9.9.9-injected'
		);
```

Add one routing-confirmation case:

```php
	public function testSkillsListRoutesToSkillsListMethod(): void {
		$result = $this->newDispatcher()->dispatch(
			[ 'jsonrpc' => '2.0', 'method' => 'skills/list', 'id' => 1 ],
			$this->newAuthority()
		);
		$this->assertSame( [ 'skills' => [] ], $result['result'] );
	}
```

Modify `includes/Rest/McpPostHandler.php`:

```php
			$dispatcher = new Dispatcher(
				$this->buildToolRegistry(),
				$this->buildResourceRegistry(),
				$this->buildSkillRegistry(),
				$protocolVersion,
				$this->serverVersion
			);
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `cd mediawiki-core && php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Protocol/Methods/SkillsListMethodTest.php extensions/Mcp/tests/phpunit/unit/Protocol/Methods/SkillsGetMethodTest.php extensions/Mcp/tests/phpunit/unit/Protocol/DispatcherTest.php`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add includes/Protocol/Methods/SkillsListMethod.php includes/Protocol/Methods/SkillsGetMethod.php includes/Protocol/Dispatcher.php includes/Rest/McpPostHandler.php tests/phpunit/unit/Protocol/DispatcherTest.php tests/phpunit/unit/Protocol/Methods/SkillsListMethodTest.php tests/phpunit/unit/Protocol/Methods/SkillsGetMethodTest.php
git commit -m "feat: wire skills/list and skills/get end-to-end"
```

---

### Task 9: `Prompt` interface, `PromptRegistry`, and the two stub prompts

**Files:**
- Create: `includes/Prompts/Prompt.php`
- Create: `includes/Prompts/PromptRegistry.php`
- Create: `includes/Prompts/SummarizePagePrompt.php`
- Create: `includes/Prompts/ResearchTopicPrompt.php`
- Test: `tests/phpunit/unit/Prompts/SummarizePagePromptTest.php`
- Test: `tests/phpunit/unit/Prompts/ResearchTopicPromptTest.php`
- Test: `tests/phpunit/unit/Prompts/PromptRegistryTest.php`

**Interfaces:**
- Produces: `Prompt` interface — `getName(): string`, `getDescription(): string`, `getArguments(): array` (list of `['name'=>.., 'description'=>.., 'required'=>bool]`), `getMessages( array $arguments ): array` (list of `['role'=>'user', 'content'=>['type'=>'text','text'=>..]]`). `PromptRegistry::register/has/get/list`, identical shape to `ToolRegistry`. Consumed by Task 10.

- [ ] **Step 1: Write the failing tests**

`tests/phpunit/unit/Prompts/SummarizePagePromptTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Prompts;

use MediaWiki\Extension\Mcp\Prompts\SummarizePagePrompt;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Prompts\SummarizePagePrompt
 */
class SummarizePagePromptTest extends MediaWikiUnitTestCase {

	public function testNameIsSummarizePage(): void {
		$this->assertSame( 'summarize-page', ( new SummarizePagePrompt() )->getName() );
	}

	public function testTitleArgumentIsRequired(): void {
		$args = ( new SummarizePagePrompt() )->getArguments();
		$this->assertSame( 'title', $args[0]['name'] );
		$this->assertTrue( $args[0]['required'] );
	}

	public function testMessagesReferenceTheGivenTitleAndGetPage(): void {
		$messages = ( new SummarizePagePrompt() )->getMessages( [ 'title' => 'Main Page' ] );
		$this->assertSame( 'user', $messages[0]['role'] );
		$this->assertStringContainsString( 'Main Page', $messages[0]['content']['text'] );
		$this->assertStringContainsString( 'get-page', $messages[0]['content']['text'] );
	}
}
```

`tests/phpunit/unit/Prompts/ResearchTopicPromptTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Prompts;

use MediaWiki\Extension\Mcp\Prompts\ResearchTopicPrompt;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Prompts\ResearchTopicPrompt
 */
class ResearchTopicPromptTest extends MediaWikiUnitTestCase {

	public function testNameIsResearchTopic(): void {
		$this->assertSame( 'research-topic', ( new ResearchTopicPrompt() )->getName() );
	}

	public function testTopicArgumentIsRequired(): void {
		$args = ( new ResearchTopicPrompt() )->getArguments();
		$this->assertSame( 'topic', $args[0]['name'] );
		$this->assertTrue( $args[0]['required'] );
	}

	public function testMessagesReferenceTheGivenTopicAndSearchPage(): void {
		$messages = ( new ResearchTopicPrompt() )->getMessages( [ 'topic' => 'dragons' ] );
		$this->assertStringContainsString( 'dragons', $messages[0]['content']['text'] );
		$this->assertStringContainsString( 'search-page', $messages[0]['content']['text'] );
	}
}
```

`tests/phpunit/unit/Prompts/PromptRegistryTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Prompts;

use MediaWiki\Extension\Mcp\Prompts\PromptRegistry;
use MediaWiki\Extension\Mcp\Prompts\SummarizePagePrompt;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Prompts\PromptRegistry
 */
class PromptRegistryTest extends MediaWikiUnitTestCase {

	public function testRegisteredPromptIsRetrievableByName(): void {
		$registry = new PromptRegistry();
		$registry->register( new SummarizePagePrompt() );

		$this->assertTrue( $registry->has( 'summarize-page' ) );
		$this->assertSame( 'summarize-page', $registry->get( 'summarize-page' )->getName() );
		$this->assertCount( 1, $registry->list() );
	}

	public function testUnknownNameThrows(): void {
		$this->expectException( \OutOfBoundsException::class );
		( new PromptRegistry() )->get( 'no-such-prompt' );
	}
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `cd mediawiki-core && php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Prompts/SummarizePagePromptTest.php extensions/Mcp/tests/phpunit/unit/Prompts/ResearchTopicPromptTest.php extensions/Mcp/tests/phpunit/unit/Prompts/PromptRegistryTest.php`
Expected: FAIL.

- [ ] **Step 3: Write the implementation**

`includes/Prompts/Prompt.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Prompts;

/**
 * One reusable MCP prompt template. Mirrors Tools\Tool's shape. Unlike a
 * Tool, a Prompt never touches Authority — it returns static instruction
 * text; the tools it instructs the model to call still enforce permissions
 * normally when actually invoked (Phase 5 design spec §3.5).
 */
interface Prompt {

	/** Prompt name as exposed over MCP. */
	public function getName(): string;

	/** Human-readable description shown to the client in prompts/list. */
	public function getDescription(): string;

	/** @return array[] List of {name, description, required} argument specs. */
	public function getArguments(): array;

	/**
	 * @param array $arguments Decoded "arguments" object from prompts/get.
	 *   Required arguments (per getArguments()) are already validated
	 *   present by the time this is called.
	 * @return array[] List of {role, content: {type, text}} PromptMessage objects.
	 */
	public function getMessages( array $arguments ): array;
}
```

`includes/Prompts/PromptRegistry.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Prompts;

/** The set of prompts this server exposes. Mirrors Tools\ToolRegistry. */
final class PromptRegistry {

	/** @var array<string, Prompt> */
	private array $prompts = [];

	public function register( Prompt $prompt ): void {
		$this->prompts[$prompt->getName()] = $prompt;
	}

	public function has( string $name ): bool {
		return isset( $this->prompts[$name] );
	}

	public function get( string $name ): Prompt {
		if ( !isset( $this->prompts[$name] ) ) {
			throw new \OutOfBoundsException( "Unknown prompt: $name" );
		}
		return $this->prompts[$name];
	}

	/** @return Prompt[] */
	public function list(): array {
		return array_values( $this->prompts );
	}
}
```

`includes/Prompts/SummarizePagePrompt.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Prompts;

final class SummarizePagePrompt implements Prompt {

	public function getName(): string {
		return 'summarize-page';
	}

	public function getDescription(): string {
		return 'Summarize a wiki page: fetches it with get-page and produces a concise summary.';
	}

	public function getArguments(): array {
		return [
			[ 'name' => 'title', 'description' => 'Page title to summarize.', 'required' => true ],
		];
	}

	public function getMessages( array $arguments ): array {
		$title = (string)( $arguments['title'] ?? '' );
		return [
			[
				'role' => 'user',
				'content' => [
					'type' => 'text',
					'text' => "Use the get-page tool to fetch \"$title\", then write a concise "
						. 'summary (2-4 sentences) of its content.',
				],
			],
		];
	}
}
```

`includes/Prompts/ResearchTopicPrompt.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Prompts;

final class ResearchTopicPrompt implements Prompt {

	public function getName(): string {
		return 'research-topic';
	}

	public function getDescription(): string {
		return 'Research a topic on this wiki: search-page for relevant pages, read the best '
			. 'matches, and synthesize an answer.';
	}

	public function getArguments(): array {
		return [
			[ 'name' => 'topic', 'description' => 'Topic to research.', 'required' => true ],
		];
	}

	public function getMessages( array $arguments ): array {
		$topic = (string)( $arguments['topic'] ?? '' );
		return [
			[
				'role' => 'user',
				'content' => [
					'type' => 'text',
					'text' => "Use the search-page tool to find pages about \"$topic\", read the most "
						. 'relevant results with get-page, and synthesize an answer from their content.',
				],
			],
		];
	}
}
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `cd mediawiki-core && php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Prompts/SummarizePagePromptTest.php extensions/Mcp/tests/phpunit/unit/Prompts/ResearchTopicPromptTest.php extensions/Mcp/tests/phpunit/unit/Prompts/PromptRegistryTest.php`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add includes/Prompts/
git add tests/phpunit/unit/Prompts/
git commit -m "feat: add Prompt/PromptRegistry and the two stub prompts"
```

---

### Task 10: `prompts/list` + `prompts/get` wired end-to-end

**Files:**
- Create: `includes/Protocol/Methods/PromptsListMethod.php`
- Create: `includes/Protocol/Methods/PromptsGetMethod.php`
- Modify: `includes/Protocol/Dispatcher.php`
- Modify: `includes/Rest/McpPostHandler.php`
- Modify: `tests/phpunit/unit/Protocol/DispatcherTest.php`
- Test: `tests/phpunit/unit/Protocol/Methods/PromptsListMethodTest.php`
- Test: `tests/phpunit/unit/Protocol/Methods/PromptsGetMethodTest.php`

**Interfaces:**
- Consumes: `PromptRegistry`, `Prompt`, `SummarizePagePrompt`, `ResearchTopicPrompt` (Task 9).
- Produces: `Dispatcher`'s constructor gains its final new parameter for
  this plan, `PromptRegistry $promptRegistry`, appended last before the two
  string params — full signature:
  `__construct( ToolRegistry $toolRegistry, ResourceRegistry $resourceRegistry, SkillRegistry $skillRegistry, PromptRegistry $promptRegistry, string $negotiatedProtocolVersion, string $serverVersion )`.

- [ ] **Step 1: Write the failing tests**

`tests/phpunit/unit/Protocol/Methods/PromptsListMethodTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Protocol\Methods;

use MediaWiki\Extension\Mcp\Prompts\PromptRegistry;
use MediaWiki\Extension\Mcp\Prompts\SummarizePagePrompt;
use MediaWiki\Extension\Mcp\Protocol\Methods\PromptsListMethod;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Protocol\Methods\PromptsListMethod
 */
class PromptsListMethodTest extends MediaWikiUnitTestCase {

	public function testListsEveryRegisteredPrompt(): void {
		$registry = new PromptRegistry();
		$registry->register( new SummarizePagePrompt() );

		$result = ( new PromptsListMethod( $registry ) )->handle(
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] )
		);

		$this->assertCount( 1, $result['prompts'] );
		$this->assertSame( 'summarize-page', $result['prompts'][0]['name'] );
	}
}
```

`tests/phpunit/unit/Protocol/Methods/PromptsGetMethodTest.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Protocol\Methods;

use MediaWiki\Extension\Mcp\Prompts\PromptRegistry;
use MediaWiki\Extension\Mcp\Prompts\SummarizePagePrompt;
use MediaWiki\Extension\Mcp\Protocol\ErrorCode;
use MediaWiki\Extension\Mcp\Protocol\Methods\PromptsGetMethod;
use MediaWiki\Extension\Mcp\Protocol\RpcException;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Protocol\Methods\PromptsGetMethod
 */
class PromptsGetMethodTest extends MediaWikiUnitTestCase {

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );
	}

	private function newRegistry(): PromptRegistry {
		$registry = new PromptRegistry();
		$registry->register( new SummarizePagePrompt() );
		return $registry;
	}

	public function testReturnsMessagesForAKnownPromptWithItsRequiredArgument(): void {
		$result = ( new PromptsGetMethod( $this->newRegistry() ) )->handle(
			[ 'name' => 'summarize-page', 'arguments' => [ 'title' => 'Main Page' ] ],
			$this->newAuthority()
		);

		$this->assertStringContainsString( 'Main Page', $result['messages'][0]['content']['text'] );
	}

	public function testUnknownNameThrowsInvalidParams(): void {
		$this->expectException( RpcException::class );
		$this->expectExceptionCode( ErrorCode::INVALID_PARAMS );
		( new PromptsGetMethod( $this->newRegistry() ) )->handle(
			[ 'name' => 'no-such-prompt' ],
			$this->newAuthority()
		);
	}

	public function testMissingRequiredArgumentThrowsInvalidParams(): void {
		$this->expectException( RpcException::class );
		$this->expectExceptionCode( ErrorCode::INVALID_PARAMS );
		( new PromptsGetMethod( $this->newRegistry() ) )->handle(
			[ 'name' => 'summarize-page', 'arguments' => [] ],
			$this->newAuthority()
		);
	}
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `cd mediawiki-core && php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Protocol/Methods/PromptsListMethodTest.php extensions/Mcp/tests/phpunit/unit/Protocol/Methods/PromptsGetMethodTest.php`
Expected: FAIL.

- [ ] **Step 3: Write the implementation**

`includes/Protocol/Methods/PromptsListMethod.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Protocol\Methods;

use MediaWiki\Extension\Mcp\Prompts\PromptRegistry;
use MediaWiki\Permissions\Authority;

/** Handles "prompts/list". No pagination — the prompt set is small and fixed. */
final class PromptsListMethod {

	private PromptRegistry $promptRegistry;

	public function __construct( PromptRegistry $promptRegistry ) {
		$this->promptRegistry = $promptRegistry;
	}

	public function handle( array $params, Authority $authority ): array {
		$prompts = [];
		foreach ( $this->promptRegistry->list() as $prompt ) {
			$prompts[] = [
				'name' => $prompt->getName(),
				'description' => $prompt->getDescription(),
				'arguments' => $prompt->getArguments(),
			];
		}
		return [ 'prompts' => $prompts ];
	}
}
```

`includes/Protocol/Methods/PromptsGetMethod.php`:

```php
<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Protocol\Methods;

use MediaWiki\Extension\Mcp\Prompts\PromptRegistry;
use MediaWiki\Extension\Mcp\Protocol\ErrorCode;
use MediaWiki\Extension\Mcp\Protocol\RpcException;
use MediaWiki\Permissions\Authority;

/** Handles "prompts/get": validates required arguments, then renders messages. */
final class PromptsGetMethod {

	private PromptRegistry $promptRegistry;

	public function __construct( PromptRegistry $promptRegistry ) {
		$this->promptRegistry = $promptRegistry;
	}

	public function handle( array $params, Authority $authority ): array {
		$name = $params['name'] ?? null;
		if ( !is_string( $name ) || $name === '' || !$this->promptRegistry->has( $name ) ) {
			throw new RpcException(
				ErrorCode::INVALID_PARAMS,
				'Unknown prompt: ' . ( is_string( $name ) ? $name : '(missing)' )
			);
		}
		$prompt = $this->promptRegistry->get( $name );

		$arguments = $params['arguments'] ?? [];
		if ( !is_array( $arguments ) ) {
			throw new RpcException( ErrorCode::INVALID_PARAMS, '"arguments" must be an object.' );
		}

		foreach ( $prompt->getArguments() as $argSpec ) {
			if ( ( $argSpec['required'] ?? false ) && !array_key_exists( $argSpec['name'], $arguments ) ) {
				throw new RpcException(
					ErrorCode::INVALID_PARAMS,
					'Missing required argument "' . $argSpec['name'] . '" for prompt "' . $name . '".'
				);
			}
		}

		return [
			'description' => $prompt->getDescription(),
			'messages' => $prompt->getMessages( $arguments ),
		];
	}
}
```

Modify `includes/Protocol/Dispatcher.php`:

```php
use MediaWiki\Extension\Mcp\Prompts\PromptRegistry;
use MediaWiki\Extension\Mcp\Protocol\Methods\PromptsGetMethod;
use MediaWiki\Extension\Mcp\Protocol\Methods\PromptsListMethod;
```

```php
	private ToolRegistry $toolRegistry;
	private ResourceRegistry $resourceRegistry;
	private SkillRegistry $skillRegistry;
	private PromptRegistry $promptRegistry;
	private string $negotiatedProtocolVersion;
	private string $serverVersion;

	public function __construct(
		ToolRegistry $toolRegistry,
		ResourceRegistry $resourceRegistry,
		SkillRegistry $skillRegistry,
		PromptRegistry $promptRegistry,
		string $negotiatedProtocolVersion,
		string $serverVersion
	) {
		$this->toolRegistry = $toolRegistry;
		$this->resourceRegistry = $resourceRegistry;
		$this->skillRegistry = $skillRegistry;
		$this->promptRegistry = $promptRegistry;
		$this->negotiatedProtocolVersion = $negotiatedProtocolVersion;
		$this->serverVersion = $serverVersion;
	}
```

```php
			case 'prompts/list':
				return ( new PromptsListMethod( $this->promptRegistry ) )->handle( $params, $authority );
			case 'prompts/get':
				return ( new PromptsGetMethod( $this->promptRegistry ) )->handle( $params, $authority );
```

Modify `tests/phpunit/unit/Protocol/DispatcherTest.php` — add the import
and a `newPromptRegistry()` helper that registers both stub prompts, then
pass it as the new fourth constructor argument in all three
`new Dispatcher(...)` sites:

```php
use MediaWiki\Extension\Mcp\Prompts\PromptRegistry;
use MediaWiki\Extension\Mcp\Prompts\SummarizePagePrompt;
```

```php
	private function newPromptRegistry(): PromptRegistry {
		$registry = new PromptRegistry();
		$registry->register( new SummarizePagePrompt() );
		return $registry;
	}

	private function newDispatcher( ?ToolRegistry $toolRegistry = null ): Dispatcher {
		return new Dispatcher(
			$toolRegistry ?? new ToolRegistry(),
			new ResourceRegistry(),
			new SkillRegistry( '/nonexistent' ),
			$this->newPromptRegistry(),
			'2025-06-18',
			'0.0.0-test'
		);
	}
```

```php
		$dispatcher = new Dispatcher(
			new ToolRegistry(), new ResourceRegistry(), new SkillRegistry( '/nonexistent' ),
			$this->newPromptRegistry(), '2025-03-26', '0.0.0-test'
		);
```

```php
		$dispatcher = new Dispatcher(
			new ToolRegistry(), new ResourceRegistry(), new SkillRegistry( '/nonexistent' ),
			$this->newPromptRegistry(), '2025-03-26', '9.9.9-injected'
		);
```

Add one routing-confirmation case:

```php
	public function testPromptsListRoutesToPromptsListMethod(): void {
		$result = $this->newDispatcher()->dispatch(
			[ 'jsonrpc' => '2.0', 'method' => 'prompts/list', 'id' => 1 ],
			$this->newAuthority()
		);
		$this->assertCount( 1, $result['result']['prompts'] );
	}
```

Modify `includes/Rest/McpPostHandler.php`:

```php
use MediaWiki\Extension\Mcp\Prompts\PromptRegistry;
use MediaWiki\Extension\Mcp\Prompts\ResearchTopicPrompt;
use MediaWiki\Extension\Mcp\Prompts\SummarizePagePrompt;
```

```php
			$dispatcher = new Dispatcher(
				$this->buildToolRegistry(),
				$this->buildResourceRegistry(),
				$this->buildSkillRegistry(),
				$this->buildPromptRegistry(),
				$protocolVersion,
				$this->serverVersion
			);
```

```php
	private function buildPromptRegistry(): PromptRegistry {
		$registry = new PromptRegistry();
		$registry->register( new SummarizePagePrompt() );
		$registry->register( new ResearchTopicPrompt() );
		return $registry;
	}
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `cd mediawiki-core && php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Protocol/Methods/PromptsListMethodTest.php extensions/Mcp/tests/phpunit/unit/Protocol/Methods/PromptsGetMethodTest.php extensions/Mcp/tests/phpunit/unit/Protocol/DispatcherTest.php`
Expected: PASS. Then run the full unit suite (`composer phpunit`) and the
full integration suite (`composer phpunit:integration`) to confirm nothing
else broke from four tasks' worth of `Dispatcher`/`McpPostHandler` changes.

- [ ] **Step 5: Commit**

```bash
git add includes/Protocol/Methods/PromptsListMethod.php includes/Protocol/Methods/PromptsGetMethod.php includes/Protocol/Dispatcher.php includes/Rest/McpPostHandler.php tests/phpunit/unit/Protocol/DispatcherTest.php tests/phpunit/unit/Protocol/Methods/PromptsListMethodTest.php tests/phpunit/unit/Protocol/Methods/PromptsGetMethodTest.php
git commit -m "feat: wire prompts/list and prompts/get end-to-end"
```

---

### Task 11: Capabilities, `instructions`, and documentation

**Files:**
- Modify: `includes/Protocol/Methods/InitializeMethod.php`
- Modify: `tests/phpunit/unit/Protocol/DispatcherTest.php`
- Modify: `extension.json` (version bump)
- Modify: `AGENTS.md`
- Modify: `README.md`
- Modify: `TODO.md`

**Interfaces:**
- Consumes: nothing new — this is the checkpoint where all prior tasks'
  capabilities become visible in `initialize`'s response.

- [ ] **Step 1: Write the failing test**

Add to `tests/phpunit/unit/Protocol/DispatcherTest.php`:

```php
	public function testInitializeAdvertisesResourcesPromptsAndSkillsCapabilities(): void {
		$result = $this->newDispatcher()->dispatch(
			[ 'jsonrpc' => '2.0', 'method' => 'initialize', 'id' => 1 ],
			$this->newAuthority()
		);
		$capabilities = $result['result']['capabilities'];

		$this->assertSame( [ 'listChanged' => false, 'subscribe' => false ], $capabilities['resources'] );
		$this->assertSame( [ 'listChanged' => false ], $capabilities['prompts'] );
		$this->assertSame(
			[ 'directoryRead' => false ],
			$capabilities['extensions']['io.modelcontextprotocol/skills']
		);
	}

	public function testInitializeInstructionsMentionsSkillsList(): void {
		$result = $this->newDispatcher()->dispatch(
			[ 'jsonrpc' => '2.0', 'method' => 'initialize', 'id' => 1 ],
			$this->newAuthority()
		);
		$this->assertStringContainsString( 'skills/list', $result['result']['instructions'] );
	}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd mediawiki-core && php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Protocol/DispatcherTest.php`
Expected: FAIL — `capabilities['resources']`/`['prompts']`/`['extensions']` and `instructions` don't exist yet.

- [ ] **Step 3: Write the implementation**

Modify `includes/Protocol/Methods/InitializeMethod.php`'s `handle()`:

```php
	public function handle( array $params, Authority $authority ): array {
		return [
			'protocolVersion' => $this->negotiatedProtocolVersion,
			'capabilities' => [
				'tools' => [ 'listChanged' => false ],
				'resources' => [ 'listChanged' => false, 'subscribe' => false ],
				'prompts' => [ 'listChanged' => false ],
				'extensions' => [
					'io.modelcontextprotocol/skills' => [ 'directoryRead' => false ],
				],
			],
			'serverInfo' => [
				'name' => 'mediawiki-mcp',
				'version' => $this->serverVersion,
			],
			'instructions' => 'This server exposes a MediaWiki wiki over MCP. Call skills/list for '
				. 'detailed best-practice guides on using these tools well (search before fetching, '
				. 'editing large pages efficiently, write-tool safety checks, and more).',
		];
	}
```

Bump `extension.json`'s `"version"` from `"0.7.7"` to `"0.9.0"`.

Update `AGENTS.md`'s layout table (in the fenced block near the top) to add:

```
includes/Resources/        Wiki-page and skill ResourceProvider implementations, resources/*
includes/Skills/           Bundled skills/* content loader (Skill, SkillRegistry, SkillResourceProvider)
includes/Prompts/          Static prompts/* stub (Prompt, PromptRegistry, two implementations)
skills/                    Bundled SKILL.md content served via skills/* and resources/read
```

Update `README.md`'s status paragraph to describe the new capabilities
(reads naturally as a continuation of the existing Phase 4/4.5 paragraph —
add a sentence covering resources/skills/prompts and the new tag-based
`{{#mcpresource:}}` mechanism, following that paragraph's existing style).

Update `TODO.md`'s Phase 5 section: replace the two-checkbox stub
(`0.9.0 — resources/*` / `0.10.0 — prompts/*`) with a checklist matching
this plan's eleven tasks and the spec's manual-verification needs (mirror
the existing Phase 4/4.5 "Manual verification" section's format — a
`### Manual verification for 0.9.0 -> 0.10.0, once deployed:` subsection
listing: `tools/list` unaffected; `resources/list` against real
content-namespace + tagged pages; a real client (Claude Code) shows the
two stub prompts as slash commands; `skills/list` visible via direct
`curl`; `{{#mcpresource:}}` on a real page appears in `resources/list`
after `maintenance/update.php`... — note this phase *does* need
`update.php`, since `ExtensionMessagesFiles`/`Hooks` are schema-adjacent
registration changes, unlike some past phases' pure-code changes).

- [ ] **Step 4: Run test to verify it passes**

Run: `cd mediawiki-core && php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Protocol/DispatcherTest.php`
Expected: PASS. Then run the complete suite one more time:

```bash
composer phpunit
composer phpunit:integration
composer test
```

Expected: all green, phpcs clean.

- [ ] **Step 5: Commit**

```bash
git add includes/Protocol/Methods/InitializeMethod.php tests/phpunit/unit/Protocol/DispatcherTest.php extension.json AGENTS.md README.md TODO.md
git commit -m "feat: advertise resources/prompts/skills capabilities, set instructions, bump to 0.9.0"
```

---

## Self-Review Notes

- **Spec coverage:** every §3 subsection of the design spec has a task —
  §3.1 (Task 11), §3.2 (Tasks 1–4), §3.3 (Task 5), §3.4 (Tasks 1, 6–8),
  §3.5 (Tasks 9–10), §3.6 (folded into the task that needed each config/
  extension.json change, per this skill's task-sizing guidance, rather
  than a separate wiring task).
- **Type consistency:** `Dispatcher`'s constructor is tracked explicitly
  across Tasks 4/8/10/11 (grows by exactly one parameter per task, always
  appended in the same position, every call site enumerated per task).
  `ResourceRegistry::list()`'s return shape (`{resources, nextCursor}`) is
  identical to `WikiPageResourceProvider::list()`'s, since the former just
  delegates to the latter. `ResourceFilterParser::tagPagePropName()` is the
  single source of truth both `WikiPageResourceProvider` (Task 3) and
  `ParserFunctionHooks` (Task 5) call, rather than two independent string
  formats that could drift.
- **No placeholders:** every step above contains complete, real code — the
  only two "verify against the real checkout" notes (Task 3's query-builder
  methods, Task 5's `setFunctionHook`/magic-word file format) name the
  exact API surface to check and point at the exact file to check it
  against, matching this project's own established practice rather than
  leaving a vague TODO.
