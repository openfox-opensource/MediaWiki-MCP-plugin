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
}
