<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Tools;

use MediaWiki\Extension\Mcp\Tools\GetPagesTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\GetPagesTool
 * @group Database
 */
class GetPagesToolTest extends MediaWikiIntegrationTestCase {

	private function newTool(): GetPagesTool {
		return new GetPagesTool(
			$this->getServiceContainer()->getTitleFactory(),
			$this->getServiceContainer()->getRevisionLookup()
		);
	}

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [ 'read' ] );
	}

	public function testFetchesMultiplePagesInOneCall(): void {
		$titleA = 'PagesTestA-' . __FUNCTION__;
		$titleB = 'PagesTestB-' . __FUNCTION__;
		$this->insertPage( $titleA, 'Content of A.' );
		$this->insertPage( $titleB, 'Content of B.' );

		$result = $this->newTool()->execute(
			[ 'titles' => [ $titleA, $titleB ] ],
			$this->newAuthority()
		)->toArray();

		$this->assertFalse( $result['isError'] );
		$text = $result['content'][0]['text'];
		$this->assertStringContainsString( 'Content of A.', $text );
		$this->assertStringContainsString( 'Content of B.', $text );
	}

	public function testMissingPageReportsInlineWithoutFailingTheBatch(): void {
		$existing = 'PagesExists-' . __FUNCTION__;
		$this->insertPage( $existing, 'Here.' );

		$result = $this->newTool()->execute(
			[ 'titles' => [ $existing, 'PagesMissing-' . __FUNCTION__ ] ],
			$this->newAuthority()
		)->toArray();

		$this->assertFalse( $result['isError'] );
		$text = $result['content'][0]['text'];
		$this->assertStringContainsString( 'Here.', $text );
		$this->assertStringContainsString( 'Page not found', $text );
	}

	public function testRejectsEmptyTitlesArray(): void {
		$result = $this->newTool()->execute( [ 'titles' => [] ], $this->newAuthority() )->toArray();
		$this->assertTrue( $result['isError'] );
	}

	public function testRejectsMissingTitlesArgument(): void {
		$result = $this->newTool()->execute( [], $this->newAuthority() )->toArray();
		$this->assertTrue( $result['isError'] );
	}

	public function testRejectsTooManyTitles(): void {
		$titles = array_map( static fn ( int $i ) => "Page$i", range( 1, 21 ) );
		$result = $this->newTool()->execute( [ 'titles' => $titles ], $this->newAuthority() )->toArray();
		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( '20', $result['content'][0]['text'] );
	}

	public function testRejectsNonStringTitleEntry(): void {
		$result = $this->newTool()->execute( [ 'titles' => [ 42 ] ], $this->newAuthority() )->toArray();
		$this->assertFalse( $result['isError'] );
		$this->assertStringContainsString( 'non-empty string', $result['content'][0]['text'] );
	}

	public function testUnreadablePageReportsSameMessageAsMissing(): void {
		$title = 'PagesUnreadableTest-' . __FUNCTION__;
		$this->insertPage( $title, 'Secret content.' );
		$blindAuthority = new SimpleAuthority( new UserIdentityValue( 0, 'Blind' ), [] );

		$result = $this->newTool()->execute(
			[ 'titles' => [ $title ] ],
			$blindAuthority
		)->toArray();

		$this->assertFalse( $result['isError'] );
		$this->assertStringContainsString( "Page not found: $title", $result['content'][0]['text'] );
	}
}
