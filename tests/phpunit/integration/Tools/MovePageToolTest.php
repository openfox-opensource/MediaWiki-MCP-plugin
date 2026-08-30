<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Tools;

use MediaWiki\Extension\Mcp\Tools\EditSummarySignature;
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
			$this->getServiceContainer()->getMovePageFactory(),
			new EditSummarySignature( 'via MCP' )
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
		$comment = $page->getRevisionRecord()->getComment()->text;
		$this->assertStringEndsWith( 'My custom reason (via MCP)', $comment );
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
		$comment = $page->getRevisionRecord()->getComment()->text;
		$this->assertStringEndsWith( 'Moved via MCP', $comment );
	}
}
