<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Tools;

use MediaWiki\Extension\Mcp\Tools\GetRecentChangesTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\GetRecentChangesTool
 * @group Database
 */
class GetRecentChangesToolTest extends MediaWikiIntegrationTestCase {

	private function newTool(): GetRecentChangesTool {
		return new GetRecentChangesTool(
			$this->getServiceContainer()->getConnectionProvider(),
			$this->getServiceContainer()->getTitleFactory()
		);
	}

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [ 'read' ] );
	}

	public function testListsARecentEdit(): void {
		$title = 'RcTest-' . __FUNCTION__;
		$this->insertPage( $title, 'Some content.', NS_MAIN, $this->getTestUser()->getUser() );

		$result = $this->newTool()->execute( [], $this->newAuthority() )->toArray();

		$this->assertFalse( $result['isError'] );
		$this->assertStringContainsString( $title, $result['content'][0]['text'] );
	}

	public function testRespectsLimit(): void {
		for ( $i = 0; $i < 3; $i++ ) {
			$this->insertPage( 'RcLimitTest-' . __FUNCTION__ . "-$i", 'x' );
		}

		$result = $this->newTool()->execute( [ 'limit' => 1 ], $this->newAuthority() )->toArray();
		$lines = array_filter( explode( "\n", $result['content'][0]['text'] ) );
		// One header line plus exactly one change line.
		$this->assertCount( 2, $lines );
	}

	public function testUnreadablePageIsExcluded(): void {
		$title = 'RcHiddenTest-' . __FUNCTION__;
		$this->insertPage( $title, 'Secret content.' );

		$blindAuthority = new SimpleAuthority( new UserIdentityValue( 0, 'Blind' ), [] );
		$result = $this->newTool()->execute( [ 'limit' => 50 ], $blindAuthority )->toArray();

		$this->assertStringNotContainsString( $title, $result['content'][0]['text'] );
	}

	public function testDeletedRowIsExcludedWithoutDeletedhistory(): void {
		$title = 'RcDeletedTest-' . __FUNCTION__;
		$this->insertPage( $title, 'x' );

		$this->getDb()->newUpdateQueryBuilder()
			->update( 'recentchanges' )
			->set( [ 'rc_deleted' => 1 ] )
			->where( [ 'rc_title' => $title ] )
			->caller( __METHOD__ )
			->execute();

		$result = $this->newTool()->execute( [ 'limit' => 50 ], $this->newAuthority() )->toArray();

		$this->assertStringNotContainsString( $title, $result['content'][0]['text'] );
	}

	public function testNonIntegerLimitIsAnError(): void {
		$result = $this->newTool()->execute( [ 'limit' => 'lots' ], $this->newAuthority() )->toArray();
		$this->assertTrue( $result['isError'] );
	}

	public function testZeroLimitIsAnError(): void {
		$result = $this->newTool()->execute( [ 'limit' => 0 ], $this->newAuthority() )->toArray();
		$this->assertTrue( $result['isError'] );
	}
}
