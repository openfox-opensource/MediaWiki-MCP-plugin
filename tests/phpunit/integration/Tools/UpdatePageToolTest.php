<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Tools;

use MediaWiki\Extension\Mcp\Tools\UpdatePageTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\Revision\SlotRecord;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\UpdatePageTool
 * @group Database
 */
class UpdatePageToolTest extends MediaWikiIntegrationTestCase {

	private function newTool(): UpdatePageTool {
		return new UpdatePageTool(
			$this->getServiceContainer()->getTitleFactory(),
			$this->getServiceContainer()->getWikiPageFactory(),
			$this->getServiceContainer()->getRevisionLookup()
		);
	}

	private function fullAuthority(): SimpleAuthority {
		return new SimpleAuthority( $this->getTestUser()->getUser(), [ 'read', 'create', 'edit' ] );
	}

	public function testUpdatesExistingPageAndAttributesToTheAuthority(): void {
		$title = 'UpdateTest-' . __FUNCTION__;
		$this->insertPage( $title, 'Old content.' );
		$authority = $this->fullAuthority();

		$result = $this->newTool()->execute(
			[ 'title' => $title, 'content' => 'New content.' ],
			$authority
		)->toArray();

		$this->assertFalse( $result['isError'], $result['content'][0]['text'] );
		$this->assertStringContainsString( "Updated $title", $result['content'][0]['text'] );

		$page = $this->getServiceContainer()->getWikiPageFactory()
			->newFromTitle( $this->getServiceContainer()->getTitleFactory()->newFromText( $title ) );
		$revision = $page->getRevisionRecord();
		$this->assertSame( 'New content.', $revision->getContent( SlotRecord::MAIN )->getText() );
		$this->assertSame( $authority->getUser()->getName(), $revision->getUser()->getName() );
	}

	public function testFailsIfPageDoesNotExist(): void {
		$title = 'MissingUpdateTest-' . __FUNCTION__;
		$result = $this->newTool()->execute(
			[ 'title' => $title, 'content' => 'x' ],
			$this->fullAuthority()
		)->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'not found', $result['content'][0]['text'] );
	}

	public function testMatchingBaseRevisionIdSucceeds(): void {
		$title = 'BaseRevOkTest-' . __FUNCTION__;
		$this->insertPage( $title, 'Old content.' );
		$currentId = $this->getServiceContainer()->getRevisionLookup()
			->getRevisionByTitle( $this->getServiceContainer()->getTitleFactory()->newFromText( $title ) )
			->getId();

		$result = $this->newTool()->execute(
			[ 'title' => $title, 'content' => 'New content.', 'baseRevisionId' => $currentId ],
			$this->fullAuthority()
		)->toArray();

		$this->assertFalse( $result['isError'], $result['content'][0]['text'] );
	}

	public function testStaleBaseRevisionIdIsRefusedAsAConflict(): void {
		$title = 'BaseRevConflictTest-' . __FUNCTION__;
		$this->insertPage( $title, 'Version 1.' );
		$titleObj = $this->getServiceContainer()->getTitleFactory()->newFromText( $title );
		$staleId = $this->getServiceContainer()->getRevisionLookup()->getRevisionByTitle( $titleObj )->getId();

		// A second edit lands in between, moving the page past $staleId.
		$this->editPage( $titleObj, 'Version 2.' );

		$result = $this->newTool()->execute(
			[
				'title' => $title,
				'content' => 'Version 3, based on stale read.',
				'baseRevisionId' => $staleId,
			],
			$this->fullAuthority()
		)->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'Edit conflict', $result['content'][0]['text'] );

		$page = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $titleObj );
		$this->assertSame( 'Version 2.', $page->getRevisionRecord()->getContent( SlotRecord::MAIN )->getText() );
	}

	public function testRefusesWithoutEditPermission(): void {
		$title = 'NoPermUpdateTest-' . __FUNCTION__;
		$this->insertPage( $title, 'Untouched.' );
		$authority = new SimpleAuthority( $this->getTestUser()->getUser(), [ 'read' ] );

		$result = $this->newTool()->execute(
			[ 'title' => $title, 'content' => 'Should not save.' ],
			$authority
		)->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'permission', $result['content'][0]['text'] );

		$page = $this->getServiceContainer()->getWikiPageFactory()
			->newFromTitle( $this->getServiceContainer()->getTitleFactory()->newFromText( $title ) );
		$this->assertSame( 'Untouched.', $page->getRevisionRecord()->getContent( SlotRecord::MAIN )->getText() );
	}
}
