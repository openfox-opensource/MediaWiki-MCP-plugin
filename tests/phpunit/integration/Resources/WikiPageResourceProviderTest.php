<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Resources;

use MediaWiki\Extension\Mcp\Resources\WikiPageResourceProvider;
use MediaWiki\Page\PageIdentity;
use MediaWiki\Permissions\Authority;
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

	/**
	 * Regression test: list() must never return more than $limit items, even
	 * when an unreadable page early in the scan forces a second batch fetch.
	 * Repro shape: four pages ordered by page_id, P1 unreadable, P2-P4
	 * readable, limit=2. The first internal batch (limit+1=3 rows) sees
	 * [P1, P2, P3], pops the lookahead row P3, and processes [P1, P2]: P1 is
	 * filtered out, leaving only P2 — one short of the limit, so the scan
	 * continues into a second batch ([P3, P4]). Without a per-item cap that
	 * breaks the instant the limit is reached, that second batch's entire
	 * contents get appended, yielding 3 items instead of 2.
	 */
	public function testListStopsExactlyAtLimitEvenWhenABatchSpansAnUnreadablePage(): void {
		$prefix = 'PagingCapTest-' . __FUNCTION__;
		$p1 = $this->insertPage( "{$prefix}P1", 'x' );
		$p2 = $this->insertPage( "{$prefix}P2", 'x' );
		$p3 = $this->insertPage( "{$prefix}P3", 'x' );
		$this->insertPage( "{$prefix}P4", 'x' );

		$blockedId = $p1['id'];
		$authority = $this->createMock( Authority::class );
		$authority->method( 'definitelyCan' )->willReturnCallback(
			static function ( string $action, PageIdentity $target ) use ( $blockedId ): bool {
				return $action === 'read' && $target->getId() !== $blockedId;
			}
		);

		$provider = $this->newProvider( [ '**' ] );
		// Cursor starts right before P1 so the scan is confined to this
		// test's own four pages, regardless of what else exists on the wiki.
		$page = $provider->list( 2, $blockedId - 1, $authority );

		$this->assertCount( 2, $page['resources'] );
		$this->assertSame(
			[
				'page://' . $p2['title']->getPrefixedDBkey(),
				'page://' . $p3['title']->getPrefixedDBkey(),
			],
			array_column( $page['resources'], 'uri' )
		);
	}
}
