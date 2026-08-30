<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Tools;

use MediaWiki\Extension\Mcp\Tools\DeletePageTool;
use MediaWiki\Extension\Mcp\Tools\EditSummarySignature;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWikiIntegrationTestCase;
use Wikimedia\Rdbms\IDBAccessObject;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\DeletePageTool
 * @group Database
 */
class DeletePageToolTest extends MediaWikiIntegrationTestCase {

	private function newTool(): DeletePageTool {
		return new DeletePageTool(
			$this->getServiceContainer()->getTitleFactory(),
			$this->getServiceContainer()->getDeletePageFactory(),
			new EditSummarySignature( 'via MCP' )
		);
	}

	private function fullAuthority(): SimpleAuthority {
		return new SimpleAuthority( $this->getTestSysop()->getUser(), [ 'read', 'delete' ] );
	}

	public function testDeletesAnExistingPage(): void {
		$title = 'DeleteTest-' . __FUNCTION__;
		$this->insertPage( $title, 'Content to delete.' );

		$result = $this->newTool()->execute( [ 'title' => $title ], $this->fullAuthority() )->toArray();

		$this->assertFalse( $result['isError'], $result['content'][0]['text'] );
		// Title::newFromText() returns the same process-cached Title instance for
		// a given text (Title::CACHE_MAX / getTitleCache()), and that instance's
		// mArticleID field is memoized once computed — the tool's own execute()
		// already populated it (positive) before deleting. DeletePageFactory takes
		// an immutable ProperPageIdentity, so DeletePage has no handle on that Title
		// instance to reset (unlike MovePage, which explicitly calls
		// Title::resetArticleID(0) on the mutable Title it holds). READ_LATEST
		// forces a fresh DB read here, bypassing the stale per-instance cache;
		// a direct page-table check confirmed the row is actually gone regardless.
		$this->assertFalse(
			$this->getServiceContainer()->getTitleFactory()->newFromText( $title )
				->exists( IDBAccessObject::READ_LATEST )
		);
	}

	public function testFailsIfPageDoesNotExist(): void {
		$result = $this->newTool()
			->execute( [ 'title' => 'DeleteMissing-' . __FUNCTION__ ], $this->fullAuthority() )
			->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'not found', $result['content'][0]['text'] );
	}

	public function testRefusesWithoutDeletePermission(): void {
		$title = 'DeleteNoPermTest-' . __FUNCTION__;
		$this->insertPage( $title, 'Should survive.' );
		$authority = new SimpleAuthority( $this->getTestSysop()->getUser(), [ 'read' ] );

		$result = $this->newTool()->execute( [ 'title' => $title ], $authority )->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'permission', $result['content'][0]['text'] );
		$this->assertTrue(
			$this->getServiceContainer()->getTitleFactory()->newFromText( $title )->exists(),
			'the page must survive a refused delete'
		);
	}

	public function testRejectsEmptyTitle(): void {
		$result = $this->newTool()->execute( [ 'title' => '' ], $this->fullAuthority() )->toArray();
		$this->assertTrue( $result['isError'] );
	}

	public function testCustomReasonGetsMcpSignatureAppended(): void {
		$title = 'DeleteSummarySigTest-' . __FUNCTION__;
		$this->insertPage( $title, 'x' );

		$this->newTool()->execute(
			[ 'title' => $title, 'reason' => 'My custom reason' ],
			$this->fullAuthority()
		);

		// The deletion log entry's comment carries the reason. Same
		// "moved page...: reason" style wrapping risk as move-page — check
		// containment, not exact equality, in case core wraps this comment
		// too. Verify against real behaviour rather than assuming either way.
		$dbr = $this->getServiceContainer()->getConnectionProvider()->getReplicaDatabase();
		$comment = $dbr->newSelectQueryBuilder()
			->select( 'comment_text' )
			->from( 'logging' )
			->join( 'comment', null, [ 'comment_id = log_comment_id' ] )
			->where( [ 'log_type' => 'delete' ] )
			->orderBy( 'log_id', 'DESC' )
			->caller( __METHOD__ )
			->fetchField();

		$this->assertStringContainsString( 'My custom reason (via MCP)', $comment );
	}
}
