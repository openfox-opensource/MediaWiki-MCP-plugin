<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Tools;

use MediaWiki\Extension\Mcp\Tools\UpdateFileFromUrlTool;
use MediaWiki\Extension\Mcp\Tools\UpdateFileTool;
use MediaWiki\Extension\Mcp\Tools\UploadFileFromUrlTool;
use MediaWiki\Extension\Mcp\Tools\UploadFileTool;
use MediaWiki\Extension\Mcp\Tools\WriteTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\NotImplementedFileTool
 * @covers \MediaWiki\Extension\Mcp\Tools\UploadFileTool
 * @covers \MediaWiki\Extension\Mcp\Tools\UploadFileFromUrlTool
 * @covers \MediaWiki\Extension\Mcp\Tools\UpdateFileTool
 * @covers \MediaWiki\Extension\Mcp\Tools\UpdateFileFromUrlTool
 */
class NotImplementedFileToolTest extends MediaWikiUnitTestCase {

	public static function provideTools(): array {
		return [
			'upload-file' => [ new UploadFileTool() ],
			'upload-file-from-url' => [ new UploadFileFromUrlTool() ],
			'update-file' => [ new UpdateFileTool() ],
			'update-file-from-url' => [ new UpdateFileFromUrlTool() ],
		];
	}

	/** @dataProvider provideTools */
	public function testIsAWriteTool( $tool ): void {
		$this->assertInstanceOf( WriteTool::class, $tool );
	}

	/** @dataProvider provideTools */
	public function testSchemaHasNoRequiredArguments( $tool ): void {
		$schema = $tool->getInputSchema();
		$this->assertArrayNotHasKey( 'required', $schema );
		$this->assertSame( '{}', json_encode( $schema['properties'] ) );
	}

	/** @dataProvider provideTools */
	public function testDescriptionSaysNotImplemented( $tool ): void {
		$this->assertStringContainsStringIgnoringCase( 'not implemented', $tool->getDescription() );
	}

	/** @dataProvider provideTools */
	public function testExecuteReturnsErrorMatchingDescription( $tool ): void {
		$authority = new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );
		$result = $tool->execute( [ 'anything' => 'ignored' ], $authority )->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertSame( $tool->getDescription(), $result['content'][0]['text'] );
	}

	public function testToolNamesAreDistinct(): void {
		$names = array_map(
			static fn ( array $case ) => $case[0]->getName(),
			array_values( self::provideTools() )
		);
		$this->assertSame( array_unique( $names ), $names );
	}
}
