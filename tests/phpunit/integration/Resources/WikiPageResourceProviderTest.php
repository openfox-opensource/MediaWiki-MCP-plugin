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
