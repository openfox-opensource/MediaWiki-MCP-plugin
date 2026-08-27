<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Tools;

use MediaWiki\Extension\Mcp\Tools\GetFileTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\GetFileTool
 * @group Database
 */
class GetFileToolTest extends MediaWikiIntegrationTestCase {

	private function newTool(): GetFileTool {
		return new GetFileTool(
			$this->getServiceContainer()->getTitleFactory(),
			$this->getServiceContainer()->getRepoGroup()
		);
	}

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [ 'read' ] );
	}

	private function uploadTestFile( string $name ): void {
		$this->overrideConfigValues( [ 'EnableUploads' => true ] );
		$path = $this->getNewTempFile();
		// A minimal valid 1x1 PNG, so getWidth()/getHeight() have something
		// real to report rather than failing on a garbage file.
		file_put_contents(
			$path,
			base64_decode(
				'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='
			)
		);
		$upload = new \UploadFromFile();
		$upload->initializePathInfo( $name, $path, filesize( $path ) );
		$status = $upload->performUpload(
			'Test upload',
			'',
			false,
			$this->getTestSysop()->getUser()
		);
		$this->assertStatusGood( $status, 'test file upload must succeed for this test to be meaningful' );
	}

	public function testReportsMetadataForAnExistingFile(): void {
		$name = 'GetFileTest-' . __FUNCTION__ . '.png';
		$this->uploadTestFile( $name );

		$result = $this->newTool()->execute( [ 'title' => $name ], $this->newAuthority() )->toArray();

		$this->assertFalse( $result['isError'], $result['content'][0]['text'] );
		$text = $result['content'][0]['text'];
		$this->assertStringContainsString( 'image/png', $text );
		$this->assertStringContainsString( '1x1', $text );
	}

	public function testMissingFileIsAnError(): void {
		$result = $this->newTool()
			->execute( [ 'title' => 'GetFileMissing-' . __FUNCTION__ . '.png' ], $this->newAuthority() )
			->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'not found', $result['content'][0]['text'] );
	}

	public function testUnreadableFileIsSameMessageAsMissing(): void {
		$name = 'GetFileHidden-' . __FUNCTION__ . '.png';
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
