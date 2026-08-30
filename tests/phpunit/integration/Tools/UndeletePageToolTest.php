<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Tools;

use MediaWiki\Extension\Mcp\Tools\DeletePageTool;
use MediaWiki\Extension\Mcp\Tools\EditSummarySignature;
use MediaWiki\Extension\Mcp\Tools\UndeletePageTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\UndeletePageTool
 * @group Database
 */
class UndeletePageToolTest extends MediaWikiIntegrationTestCase {

	private function newTool(): UndeletePageTool {
		return new UndeletePageTool(
			$this->getServiceContainer()->getTitleFactory(),
			$this->getServiceContainer()->getUndeletePageFactory(),
			new EditSummarySignature( 'via MCP' )
		);
	}

	private function fullAuthority(): SimpleAuthority {
		return new SimpleAuthority(
			$this->getTestSysop()->getUser(),
			[ 'read', 'delete', 'undelete', 'createpage', 'edit' ]
		);
	}

	private function deleteTestPage( string $title ): void {
		$this->insertPage( $title, 'Content to delete then restore.' );
		$deleteTool = new DeletePageTool(
			$this->getServiceContainer()->getTitleFactory(),
			$this->getServiceContainer()->getDeletePageFactory(),
			new EditSummarySignature( 'via MCP' )
		);
		$result = $deleteTool->execute( [ 'title' => $title ], $this->fullAuthority() )->toArray();
		$this->assertFalse(
			$result['isError'],
			'fixture setup: delete must succeed — ' . ( $result['content'][0]['text'] ?? '' )
		);
	}

	public function testRestoresADeletedPage(): void {
		$title = 'UndeleteTest-' . __FUNCTION__;
		$this->deleteTestPage( $title );

		$result = $this->newTool()->execute( [ 'title' => $title ], $this->fullAuthority() )->toArray();

		$this->assertFalse( $result['isError'], $result['content'][0]['text'] );
		$this->assertTrue(
			$this->getServiceContainer()->getTitleFactory()->newFromText( $title )->exists()
		);
	}

	public function testFailsIfTitleCurrentlyExists(): void {
		$title = 'UndeleteExistsTest-' . __FUNCTION__;
		$this->insertPage( $title, 'Still here.' );

		$result = $this->newTool()->execute( [ 'title' => $title ], $this->fullAuthority() )->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'already exists', $result['content'][0]['text'] );
	}

	public function testRefusesWithoutUndeletePermission(): void {
		$title = 'UndeleteNoPermTest-' . __FUNCTION__;
		$this->deleteTestPage( $title );
		$authority = new SimpleAuthority( $this->getTestSysop()->getUser(), [ 'read' ] );

		$result = $this->newTool()->execute( [ 'title' => $title ], $authority )->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'permission', $result['content'][0]['text'] );
		$this->assertFalse(
			$this->getServiceContainer()->getTitleFactory()->newFromText( $title )->exists()
		);
	}

	public function testRejectsEmptyTitle(): void {
		$result = $this->newTool()->execute( [ 'title' => '' ], $this->fullAuthority() )->toArray();
		$this->assertTrue( $result['isError'] );
	}
}
