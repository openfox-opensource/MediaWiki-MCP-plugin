<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Tools;

use MediaWiki\Extension\Mcp\Tools\CreatePageTool;
use MediaWiki\Extension\Mcp\Tools\EditSummarySignature;
use MediaWiki\Extension\Mcp\Tools\WriteTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\Revision\SlotRecord;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\CreatePageTool
 * @group Database
 */
class CreatePageToolTest extends MediaWikiIntegrationTestCase {

	private function newTool(): CreatePageTool {
		return new CreatePageTool(
			$this->getServiceContainer()->getTitleFactory(),
			$this->getServiceContainer()->getWikiPageFactory(),
			new EditSummarySignature( 'via MCP' )
		);
	}

	private function fullAuthority(): SimpleAuthority {
		return new SimpleAuthority( $this->getTestUser()->getUser(), [ 'read', 'create', 'edit' ] );
	}

	public function testCreatesNewPageAndAttributesToTheAuthority(): void {
		$title = 'CreateTest-' . __FUNCTION__;
		$authority = $this->fullAuthority();

		$result = $this->newTool()->execute(
			[ 'title' => $title, 'content' => 'Hello, world.' ],
			$authority
		)->toArray();

		$this->assertFalse( $result['isError'], $result['content'][0]['text'] );
		$this->assertStringContainsString( "Created $title", $result['content'][0]['text'] );

		$page = $this->getServiceContainer()->getWikiPageFactory()
			->newFromTitle( $this->getServiceContainer()->getTitleFactory()->newFromText( $title ) );
		$this->assertTrue( $page->exists() );
		$revision = $page->getRevisionRecord();
		$this->assertSame( $authority->getUser()->getName(), $revision->getUser()->getName() );
		$this->assertSame( 'Hello, world.', $revision->getContent( SlotRecord::MAIN )->getText() );
	}

	public function testFailsIfPageAlreadyExists(): void {
		$title = 'ExistingCreateTest-' . __FUNCTION__;
		$this->insertPage( $title, 'Already here.' );

		$result = $this->newTool()->execute(
			[ 'title' => $title, 'content' => 'New content.' ],
			$this->fullAuthority()
		)->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'already exists', $result['content'][0]['text'] );
	}

	public function testRefusesWithoutCreatePermission(): void {
		$title = 'NoPermCreateTest-' . __FUNCTION__;
		$authority = new SimpleAuthority( $this->getTestUser()->getUser(), [ 'read' ] );

		$result = $this->newTool()->execute(
			[ 'title' => $title, 'content' => 'Should not save.' ],
			$authority
		)->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'permission', $result['content'][0]['text'] );

		$exists = $this->getServiceContainer()->getTitleFactory()->newFromText( $title )->exists();
		$this->assertFalse( $exists );
	}

	public function testRejectsEmptyTitle(): void {
		$result = $this->newTool()->execute(
			[ 'title' => '', 'content' => 'x' ],
			$this->fullAuthority()
		)->toArray();
		$this->assertTrue( $result['isError'] );
	}

	public function testRejectsEmptyContent(): void {
		$title = 'EmptyContentCreateTest-' . __FUNCTION__;
		$result = $this->newTool()->execute(
			[ 'title' => $title, 'content' => '' ],
			$this->fullAuthority()
		)->toArray();
		$this->assertTrue( $result['isError'] );
	}

	public function testRefusesCreateInMediaWikiNamespaceForOrdinaryUserUnderRealAuthority(): void {
		// SimpleAuthority ignores the target page, so it cannot catch a tool checking
		// the wrong permission action (e.g. 'create' instead of 'edit'). A real
		// UserAuthority runs through core's actual PermissionManager, which enforces
		// $wgNamespaceProtection[NS_MEDIAWIKI] = 'editinterface' (set unconditionally
		// by MediaWiki core's SetupDynamicConfig.php) — but only via the checks that
		// PermissionManager's 'edit' branch performs, not its 'create' branch. An
		// ordinary test user has neither 'editinterface' nor any special rights, so
		// this should be refused.
		$title = 'MediaWiki:McpTest-Foo';
		$authority = $this->getTestUser()->getAuthority();

		$result = $this->newTool()->execute(
			[ 'title' => $title, 'content' => 'Should not save.' ],
			$authority
		)->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'permission', $result['content'][0]['text'] );

		$exists = $this->getServiceContainer()->getTitleFactory()->newFromText( $title )->exists();
		$this->assertFalse( $exists );
	}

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

	public function testImplementsWriteTool(): void {
		$this->assertInstanceOf( WriteTool::class, $this->newTool() );
	}
}
