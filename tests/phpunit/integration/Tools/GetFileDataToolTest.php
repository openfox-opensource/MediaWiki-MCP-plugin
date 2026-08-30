<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Tools;

use MediaWiki\Extension\Mcp\Tools\GetFileDataTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\GetFileDataTool
 * @group Database
 */
class GetFileDataToolTest extends MediaWikiIntegrationTestCase {

	private const PNG_BASE64 =
		'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

	private function newTool(): GetFileDataTool {
		return new GetFileDataTool(
			$this->getServiceContainer()->getTitleFactory(),
			$this->getServiceContainer()->getRepoGroup()
		);
	}

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [ 'read' ] );
	}

	private function uploadTestFile( string $name, string $base64Content = self::PNG_BASE64 ): void {
		$this->overrideConfigValues( [ 'EnableUploads' => true ] );
		$path = $this->getNewTempFile();
		file_put_contents( $path, base64_decode( $base64Content ) );
		$upload = new \UploadFromFile();
		$upload->initializePathInfo( $name, $path, filesize( $path ) );
		$status = $upload->performUpload( 'Test upload', '', false, $this->getTestSysop()->getUser() );
		$this->assertStatusGood( $status, 'test file upload must succeed for this test to be meaningful' );
	}

	public function testReturnsImageContentForAPngFile(): void {
		$name = 'GetFileDataTest-' . __FUNCTION__ . '.png';
		$this->uploadTestFile( $name );

		$result = $this->newTool()->execute( [ 'title' => $name ], $this->newAuthority() )->toArray();

		$this->assertFalse( $result['isError'], $result['content'][0]['text'] ?? '' );
		$this->assertSame( 'image', $result['content'][0]['type'] );
		$this->assertSame( 'image/png', $result['content'][0]['mimeType'] );
		$this->assertSame( self::PNG_BASE64, $result['content'][0]['data'] );
	}

	public function testMissingFileIsAnError(): void {
		$result = $this->newTool()
			->execute( [ 'title' => 'GetFileDataMissing-' . __FUNCTION__ . '.png' ], $this->newAuthority() )
			->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'not found', $result['content'][0]['text'] );
	}

	public function testUnreadableFileIsSameMessageAsMissing(): void {
		$name = 'GetFileDataHidden-' . __FUNCTION__ . '.png';
		$this->uploadTestFile( $name );
		$blindAuthority = new SimpleAuthority( new UserIdentityValue( 0, 'Blind' ), [] );

		$result = $this->newTool()->execute( [ 'title' => $name ], $blindAuthority )->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'not found', $result['content'][0]['text'] );
	}

	public function testRejectsEmptyTitle(): void {
		$result = $this->newTool()->execute( [ 'title' => '' ], $this->newAuthority() )->toArray();
		$this->assertTrue( $result['isError'] );
	}
}
