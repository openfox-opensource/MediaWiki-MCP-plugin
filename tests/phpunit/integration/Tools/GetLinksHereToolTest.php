<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Tools;

use MediaWiki\Extension\Mcp\Tools\GetLinksHereTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\GetLinksHereTool
 * @group Database
 */
class GetLinksHereToolTest extends MediaWikiIntegrationTestCase {

	private function newTool(): GetLinksHereTool {
		return new GetLinksHereTool(
			$this->getServiceContainer()->getTitleFactory(),
			$this->getServiceContainer()->getBacklinkCacheFactory()
		);
	}

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [ 'read' ] );
	}

	public function testListsAPageThatLinksToTheTarget(): void {
		$target = 'LinkTarget-' . __FUNCTION__;
		$source = 'LinkSource-' . __FUNCTION__;
		$this->insertPage( $target, 'The target page.' );
		$this->insertPage( $source, "See also [[$target]]." );
		$this->runJobs();

		$result = $this->newTool()->execute( [ 'title' => $target ], $this->newAuthority() )->toArray();

		$this->assertFalse( $result['isError'] );
		$this->assertStringContainsString( $source, $result['content'][0]['text'] );
	}

	public function testReportsNoBacklinks(): void {
		$target = 'NoBacklinksTarget-' . __FUNCTION__;
		$this->insertPage( $target, 'Nobody links here.' );

		$result = $this->newTool()->execute( [ 'title' => $target ], $this->newAuthority() )->toArray();

		$this->assertFalse( $result['isError'] );
		$this->assertStringContainsString( 'No pages link to', $result['content'][0]['text'] );
	}

	public function testMissingPageIsAnError(): void {
		$result = $this->newTool()
			->execute( [ 'title' => 'DoesNotExist-' . __FUNCTION__ ], $this->newAuthority() )
			->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'Page not found', $result['content'][0]['text'] );
	}

	public function testRejectsEmptyTitle(): void {
		$result = $this->newTool()->execute( [ 'title' => '' ], $this->newAuthority() )->toArray();
		$this->assertTrue( $result['isError'] );
	}

	public function testNonIntegerLimitIsAnError(): void {
		$target = 'LimitErrTarget-' . __FUNCTION__;
		$this->insertPage( $target, 'x' );
		$result = $this->newTool()
			->execute( [ 'title' => $target, 'limit' => 'lots' ], $this->newAuthority() )
			->toArray();
		$this->assertTrue( $result['isError'] );
	}

	public function testUnreadableTargetIsSameMessageAsMissing(): void {
		$target = 'UnreadableTargetTest-' . __FUNCTION__;
		$this->insertPage( $target, 'Secret content.' );
		$blindAuthority = new SimpleAuthority( new UserIdentityValue( 0, 'Blind' ), [] );

		$result = $this->newTool()->execute( [ 'title' => $target ], $blindAuthority )->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( "Page not found: $target", $result['content'][0]['text'] );
	}

	public function testUnreadableLinkingPageIsExcluded(): void {
		$target = 'ExclusionTarget-' . __FUNCTION__;
		$visibleSource = 'VisibleSource-' . __FUNCTION__;
		$hiddenSource = 'HiddenSource-' . __FUNCTION__;
		$this->insertPage( $target, 'The target page.' );
		$this->insertPage( $visibleSource, "See also [[$target]]." );
		$this->insertPage( $hiddenSource, "Also links to [[$target]]." );
		$this->runJobs();

		$authority = $this->createMock( \MediaWiki\Permissions\Authority::class );
		$authority->method( 'definitelyCan' )->willReturnCallback(
			static function ( string $action, $page ) use ( $hiddenSource ) {
				// Deny only the hidden source page; allow everything else (target + visible source).
				return $page->getDBkey() !== str_replace( ' ', '_', $hiddenSource );
			}
		);

		$result = $this->newTool()->execute( [ 'title' => $target ], $authority )->toArray();

		$this->assertFalse( $result['isError'] );
		$text = $result['content'][0]['text'];
		$this->assertStringContainsString( $visibleSource, $text );
		$this->assertStringNotContainsString( $hiddenSource, $text );
	}
}
