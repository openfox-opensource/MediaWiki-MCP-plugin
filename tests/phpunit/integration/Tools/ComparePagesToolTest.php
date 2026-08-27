<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Tools;

use MediaWiki\Extension\Mcp\Tools\ComparePagesTool;
use MediaWiki\Page\PageIdentity;
use MediaWiki\Permissions\Authority;
use MediaWiki\Permissions\PermissionStatus;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\ComparePagesTool
 * @group Database
 */
class ComparePagesToolTest extends MediaWikiIntegrationTestCase {

	private function newTool(): ComparePagesTool {
		return new ComparePagesTool(
			$this->getServiceContainer()->getRevisionLookup(),
			$this->getServiceContainer()->getTitleFactory()
		);
	}

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [ 'read' ] );
	}

	/**
	 * A real, discriminating Authority: allows 'read' everywhere except on
	 * the one page named, where it denies it. Used to prove the tool checks
	 * permissions independently for the "from" and "to" revisions, rather
	 * than e.g. reusing one check's result for both.
	 */
	private function newAuthorityDenyingPage( PageIdentity $deniedPage ): Authority {
		return new class( $deniedPage ) extends SimpleAuthority {
			private PageIdentity $deniedPage;

			public function __construct( PageIdentity $deniedPage ) {
				parent::__construct( new UserIdentityValue( 0, 'Restricted' ), [ 'read' ] );
				$this->deniedPage = $deniedPage;
			}

			public function definitelyCan(
				string $action,
				PageIdentity $target,
				?PermissionStatus $status = null
			): bool {
				if ( $action === 'read' && $target->isSamePageAs( $this->deniedPage ) ) {
					return false;
				}
				return parent::definitelyCan( $action, $target, $status );
			}
		};
	}

	public function testShowsAUnifiedDiffBetweenTwoRevisions(): void {
		$title = 'CompareTest-' . __FUNCTION__;
		$firstStatus = $this->editPage( $title, "Line one.\nLine two.\n" );
		$secondStatus = $this->editPage( $title, "Line one.\nLine TWO changed.\n" );
		$fromId = $firstStatus->getNewRevision()->getId();
		$toId = $secondStatus->getNewRevision()->getId();

		$result = $this->newTool()
			->execute( [ 'fromRevisionId' => $fromId, 'toRevisionId' => $toId ], $this->newAuthority() )
			->toArray();

		$this->assertFalse( $result['isError'], $result['content'][0]['text'] );
		$text = $result['content'][0]['text'];
		$this->assertStringContainsString( '-Line two.', $text );
		$this->assertStringContainsString( '+Line TWO changed.', $text );
	}

	public function testIdenticalRevisionsReportNoDifferences(): void {
		$title = 'CompareSameTest-' . __FUNCTION__;
		$status = $this->editPage( $title, 'Unchanging content.' );
		$id = $status->getNewRevision()->getId();

		$result = $this->newTool()
			->execute( [ 'fromRevisionId' => $id, 'toRevisionId' => $id ], $this->newAuthority() )
			->toArray();

		$this->assertFalse( $result['isError'] );
		$this->assertStringContainsString( 'No differences', $result['content'][0]['text'] );
	}

	public function testMissingRevisionIsAnError(): void {
		$title = 'CompareMissingTest-' . __FUNCTION__;
		$status = $this->editPage( $title, 'Content.' );
		$id = $status->getNewRevision()->getId();

		$result = $this->newTool()
			->execute( [ 'fromRevisionId' => $id, 'toRevisionId' => 999999999 ], $this->newAuthority() )
			->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'not found', $result['content'][0]['text'] );
	}

	public function testUnreadableRevisionIsAnError(): void {
		$title = 'CompareHiddenTest-' . __FUNCTION__;
		$status = $this->editPage( $title, 'Secret.' );
		$id = $status->getNewRevision()->getId();
		$blindAuthority = new SimpleAuthority( new UserIdentityValue( 0, 'Blind' ), [] );

		$result = $this->newTool()
			->execute( [ 'fromRevisionId' => $id, 'toRevisionId' => $id ], $blindAuthority )
			->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'not found', $result['content'][0]['text'] );
	}

	public function testFromRevisionOnUnreadablePageIsAnError(): void {
		$deniedTitle = 'CompareFromDenied-' . __FUNCTION__;
		$allowedTitle = 'CompareFromAllowed-' . __FUNCTION__;
		$deniedStatus = $this->editPage( $deniedTitle, 'Denied side content.' );
		$allowedStatus = $this->editPage( $allowedTitle, 'Allowed side content.' );
		$fromId = $deniedStatus->getNewRevision()->getId();
		$toId = $allowedStatus->getNewRevision()->getId();

		$authority = $this->newAuthorityDenyingPage(
			$this->getServiceContainer()->getTitleFactory()->newFromText( $deniedTitle )
		);

		$result = $this->newTool()
			->execute( [ 'fromRevisionId' => $fromId, 'toRevisionId' => $toId ], $authority )
			->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( "not found: $fromId", $result['content'][0]['text'] );
	}

	public function testToRevisionOnUnreadablePageIsAnError(): void {
		$allowedTitle = 'CompareToAllowed-' . __FUNCTION__;
		$deniedTitle = 'CompareToDenied-' . __FUNCTION__;
		$allowedStatus = $this->editPage( $allowedTitle, 'Allowed side content.' );
		$deniedStatus = $this->editPage( $deniedTitle, 'Denied side content.' );
		$fromId = $allowedStatus->getNewRevision()->getId();
		$toId = $deniedStatus->getNewRevision()->getId();

		$authority = $this->newAuthorityDenyingPage(
			$this->getServiceContainer()->getTitleFactory()->newFromText( $deniedTitle )
		);

		$result = $this->newTool()
			->execute( [ 'fromRevisionId' => $fromId, 'toRevisionId' => $toId ], $authority )
			->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( "not found: $toId", $result['content'][0]['text'] );
	}

	public function testRejectsNonIntegerRevisionId(): void {
		$result = $this->newTool()
			->execute( [ 'fromRevisionId' => 'x', 'toRevisionId' => 1 ], $this->newAuthority() )
			->toArray();
		$this->assertTrue( $result['isError'] );
	}
}
