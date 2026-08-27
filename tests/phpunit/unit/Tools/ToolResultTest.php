<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Tools;

use MediaWiki\Extension\Mcp\Tools\ToolResult;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\ToolResult
 */
class ToolResultTest extends MediaWikiUnitTestCase {

	public function testTextIsNotAnError(): void {
		$result = ToolResult::text( 'hello' )->toArray();
		$this->assertFalse( $result['isError'] );
		$this->assertSame( [ [ 'type' => 'text', 'text' => 'hello' ] ], $result['content'] );
	}

	public function testErrorIsAnError(): void {
		$result = ToolResult::error( 'oops' )->toArray();
		$this->assertTrue( $result['isError'] );
	}

	public function testImageIsNotAnError(): void {
		$result = ToolResult::image( 'YmFzZTY0', 'image/png' )->toArray();
		$this->assertFalse( $result['isError'] );
		$this->assertSame(
			[ [ 'type' => 'image', 'data' => 'YmFzZTY0', 'mimeType' => 'image/png' ] ],
			$result['content']
		);
	}
}
