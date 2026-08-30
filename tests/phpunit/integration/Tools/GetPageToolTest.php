<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Tools;

use MediaWiki\Extension\Mcp\Tools\GetPageTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\GetPageTool
 * @group Database
 */
class GetPageToolTest extends MediaWikiIntegrationTestCase {

	private function newTool( int $defaultMaxBytes = 20000, int $maxBytesCeiling = 100000 ): GetPageTool {
		return new GetPageTool(
			$this->getServiceContainer()->getTitleFactory(),
			$this->getServiceContainer()->getRevisionLookup(),
			$defaultMaxBytes,
			$maxBytesCeiling
		);
	}

	private function readAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Anon' ), [ 'read' ] );
	}

	public function testFetchesTheWholePage(): void {
		$title = 'GetPageTest-' . __FUNCTION__;
		$this->insertPage( $title, 'Hello world.' );

		$result = $this->newTool()->execute( [ 'title' => $title ], $this->readAuthority() )->toArray();

		$this->assertFalse( $result['isError'], $result['content'][0]['text'] );
		$this->assertStringContainsString( 'Hello world.', $result['content'][0]['text'] );
	}

	public function testMissingPageIsAnError(): void {
		$result = $this->newTool()->execute(
			[ 'title' => 'GetPageMissingTest-' . __FUNCTION__ ],
			$this->readAuthority()
		)->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'not found', $result['content'][0]['text'] );
	}

	public function testSectionReturnsJustThatSection(): void {
		$title = 'GetPageSectionTest-' . __FUNCTION__;
		$this->insertPage( $title, "Lead.\n\n== One ==\nBody one.\n\n== Two ==\nBody two." );

		$result = $this->newTool()->execute(
			[ 'title' => $title, 'section' => 1 ],
			$this->readAuthority()
		)->toArray();

		$this->assertFalse( $result['isError'], $result['content'][0]['text'] );
		$this->assertStringContainsString( 'Body one.', $result['content'][0]['text'] );
		$this->assertStringNotContainsString( 'Body two.', $result['content'][0]['text'] );
	}

	public function testTruncatesToTheDefaultMaxBytes(): void {
		$title = 'GetPageTruncateTest-' . __FUNCTION__;
		$this->insertPage( $title, str_repeat( 'x', 30 ) );

		$result = $this->newTool( 10, 100000 )
			->execute( [ 'title' => $title ], $this->readAuthority() )
			->toArray();

		$this->assertFalse( $result['isError'], $result['content'][0]['text'] );
		$this->assertStringContainsString( 'truncated to 10 bytes', $result['content'][0]['text'] );
	}

	public function testMaxBytesOverrideAllowsALargerRead(): void {
		$title = 'GetPageMaxBytesOverrideTest-' . __FUNCTION__;
		$this->insertPage( $title, str_repeat( 'x', 30 ) );

		$result = $this->newTool( 10, 100000 )
			->execute( [ 'title' => $title, 'maxBytes' => 30 ], $this->readAuthority() )
			->toArray();

		$this->assertFalse( $result['isError'], $result['content'][0]['text'] );
		$this->assertStringNotContainsString( 'truncated', $result['content'][0]['text'] );
		$this->assertStringContainsString( str_repeat( 'x', 30 ), $result['content'][0]['text'] );
	}

	public function testMaxBytesCannotExceedTheConfiguredCeiling(): void {
		$title = 'GetPageMaxBytesCeilingTest-' . __FUNCTION__;
		$this->insertPage( $title, 'Hello.' );

		$result = $this->newTool( 20000, 50 )
			->execute( [ 'title' => $title, 'maxBytes' => 51 ], $this->readAuthority() )
			->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'cannot exceed 50', $result['content'][0]['text'] );
	}

	public function testMaxBytesMustBePositive(): void {
		$title = 'GetPageMaxBytesZeroTest-' . __FUNCTION__;
		$this->insertPage( $title, 'Hello.' );

		$result = $this->newTool()
			->execute( [ 'title' => $title, 'maxBytes' => 0 ], $this->readAuthority() )
			->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'positive integer', $result['content'][0]['text'] );
	}
}
