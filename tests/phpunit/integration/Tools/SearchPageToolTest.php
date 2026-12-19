<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Tools;

use MediaWiki\Extension\Mcp\Tools\SearchPageTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\SearchPageTool
 * @group Database
 */
class SearchPageToolTest extends MediaWikiIntegrationTestCase {

	private function newTool(): SearchPageTool {
		return new SearchPageTool(
			$this->getServiceContainer()->getSearchEngineFactory(),
			$this->getServiceContainer()->getTitleMatcher()
		);
	}

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [ 'read' ] );
	}

	public function testExactTitleNearMatchIsListedFirst(): void {
		$title = 'SearchNearMatch-' . __FUNCTION__;
		$this->insertPage( $title, 'Unrelated body text that does not contain the query term.' );

		$result = $this->newTool()->execute( [ 'query' => $title ], $this->newAuthority() )->toArray();

		$this->assertFalse( $result['isError'] );
		$lines = explode( "\n", $result['content'][0]['text'] );
		$this->assertStringContainsString( $title, $lines[0] );
		$this->assertStringContainsString( 'page title matches the query', $lines[0] );
	}

	public function testNearMatchIsNotRepeatedOnSubsequentPages(): void {
		$title = 'SearchNearMatch-' . __FUNCTION__;
		$this->insertPage( $title, 'Unrelated body text.' );

		$result = $this->newTool()
			->execute( [ 'query' => $title, 'offset' => 1 ], $this->newAuthority() )
			->toArray();

		// Nothing else matches this made-up title textually, and the near
		// match is suppressed past the first page — so there is nothing to
		// find on page 2.
		$this->assertNoUsableResults( $result );
	}

	public function testUnreadableNearMatchIsExcluded(): void {
		$title = 'SearchNearMatch-' . __FUNCTION__;
		$this->insertPage( $title, 'Unrelated body text.' );

		$noReadAuthority = new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );
		$result = $this->newTool()->execute( [ 'query' => $title ], $noReadAuthority )->toArray();

		$this->assertNoUsableResults( $result );
	}

	public function testNoQueryMatchAtAllReturnsNoResultsMessage(): void {
		$result = $this->newTool()
			->execute( [ 'query' => 'NoSuchPageOrContentAnywhere-' . __FUNCTION__ ], $this->newAuthority() )
			->toArray();

		$this->assertNoUsableResults( $result );
	}

	/**
	 * Asserts the tool found nothing the caller can act on — either the
	 * ordinary "no results" text (full-text search available and simply
	 * came up empty) or the "unavailable" error (no full-text backend
	 * configured, e.g. SQLite without FTS3, and no near-match rescued it
	 * either). Both are the correct outcome depending on this test
	 * environment's DB, so callers that only care "nothing usable came
	 * back" use this instead of hardcoding one or the other.
	 */
	private function assertNoUsableResults( array $result ): void {
		if ( $this->fullTextSearchAvailable() ) {
			$this->assertFalse( $result['isError'] );
			$this->assertStringContainsString( 'No results for', $result['content'][0]['text'] );
		} else {
			$this->assertTrue( $result['isError'] );
			$this->assertStringContainsString( 'Search is currently unavailable', $result['content'][0]['text'] );
		}
	}

	public function testNearMatchIsNotDuplicatedWhenItAlsoMatchesFullText(): void {
		if ( !$this->fullTextSearchAvailable() ) {
			$this->markTestSkipped( 'No full-text search backend (e.g. SQLite without FTS3).' );
		}

		$title = 'SearchNearMatch-' . __FUNCTION__;
		// Body text repeats the title itself, so this page is both the near
		// match AND a full-text hit for the same query.
		$this->insertPage( $title, "This page's own title, $title, also appears in its body." );
		$this->runJobs();

		$result = $this->newTool()->execute( [ 'query' => $title ], $this->newAuthority() )->toArray();

		$this->assertFalse( $result['isError'] );
		$text = $result['content'][0]['text'];
		$this->assertSame( 1, substr_count( $text, $title ) );
	}

	/**
	 * Whether searchText() actually returns a usable result set on this
	 * test run's DB, checked by calling it directly rather than inferring
	 * it from the DB type/module name — SQLite can have the FTS3 module
	 * compiled in (what getFulltextSearchModule() reports) while the
	 * unittest DB clone's own searchindex table still isn't FTS-backed
	 * (what SearchSqlite::fulltextSearchSupported() actually checks), so
	 * only calling the real code path gives a reliable answer here.
	 */
	private function fullTextSearchAvailable(): bool {
		$engine = $this->getServiceContainer()->getSearchEngineFactory()->create();
		$probe = $engine->searchText( 'FullTextSearchAvailabilityProbe' );
		return is_object( $probe ) && method_exists( $probe, 'numRows' );
	}

	public function testNamespacesLimitTheNearMatch(): void {
		$title = 'Help:SearchNearMatch-' . __FUNCTION__;
		$this->insertPage( $title, 'Unrelated body text.' );

		$inHelp = $this->newTool()
			->execute( [ 'query' => $title, 'namespaces' => [ NS_HELP ] ], $this->newAuthority() )
			->toArray();
		$this->assertStringContainsString( $title, $inHelp['content'][0]['text'] );

		$inMain = $this->newTool()
			->execute( [ 'query' => $title, 'namespaces' => [ NS_MAIN ] ], $this->newAuthority() )
			->toArray();
		$this->assertStringNotContainsString( $title, $inMain['content'][0]['text'] ?? '' );
	}

	public function testInvalidNamespacesAreRejected(): void {
		foreach ( [ [ -1 ], [ 'Main' ], [ 'a' => 0 ], 'Help' ] as $namespaces ) {
			$result = $this->newTool()
				->execute( [ 'query' => 'x', 'namespaces' => $namespaces ], $this->newAuthority() )
				->toArray();
			$this->assertTrue( $result['isError'] );
		}
	}

	public function testSearchEngineStatusIsUnwrapped(): void {
		// CirrusSearch returns its result set inside a Status.
		$results = $this->createMock( \ISearchResultSet::class );
		$results->method( 'getIterator' )->willReturn( new \ArrayIterator( [] ) );
		$engine = $this->createMock( \SearchEngine::class );
		$engine->method( 'searchText' )->willReturn( \MediaWiki\Status\Status::newGood( $results ) );
		$factory = $this->createMock( \SearchEngineFactory::class );
		$factory->method( 'create' )->willReturn( $engine );
		$tool = new SearchPageTool( $factory, $this->getServiceContainer()->getTitleMatcher() );

		$result = $tool->execute( [ 'query' => 'nothing-matches-this' ], $this->newAuthority() )->toArray();

		$this->assertNotSame( 'Search is currently unavailable.', $result['content'][0]['text'] );
	}

	public function testQueryFilterGoesToTheEngineOnly(): void {
		$results = $this->createMock( \ISearchResultSet::class );
		$results->method( 'getIterator' )->willReturn( new \ArrayIterator( [] ) );
		$engine = $this->createMock( \SearchEngine::class );
		$engine->expects( $this->once() )->method( 'searchText' )
			->with( 'pageid:1|2 "unbalanced' )->willReturn( $results );
		$factory = $this->createMock( \SearchEngineFactory::class );
		$factory->method( 'create' )->willReturn( $engine );
		$tool = new SearchPageTool( $factory, $this->getServiceContainer()->getTitleMatcher(), 'pageid:1|2' );

		$text = $tool->execute( [ 'query' => '"unbalanced' ], $this->newAuthority() )->toArray()['content'][0]['text'];

		$this->assertStringNotContainsString( 'pageid', $text, 'the filter is not shown' );
	}
}
