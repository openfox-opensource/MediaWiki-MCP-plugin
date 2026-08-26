<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Hooks;

use MediaWiki\Extension\Mcp\Hooks\SchemaHooks;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Hooks\SchemaHooks
 */
class SchemaHooksTest extends MediaWikiUnitTestCase {

	public function testSiteRootWithEmptyScriptPathReturnsInstallPathUnchanged(): void {
		$this->assertSame(
			'/var/www/wiki',
			SchemaHooks::siteRootFromInstallPath( '/var/www/wiki', '' )
		);
	}

	public function testSiteRootWithOneSegmentScriptPathClimbsOneLevel(): void {
		$this->assertSame(
			'/var/www',
			SchemaHooks::siteRootFromInstallPath( '/var/www/w', '/w' )
		);
	}

	public function testSiteRootWithMultiSegmentScriptPathClimbsMultipleLevels(): void {
		$this->assertSame(
			'/var/www',
			SchemaHooks::siteRootFromInstallPath( '/var/www/wiki/prod', '/wiki/prod' )
		);
	}

	public function testSiteRootIgnoresLeadingAndTrailingSlashes(): void {
		$this->assertSame(
			'/var/www',
			SchemaHooks::siteRootFromInstallPath( '/var/www/w', '/w/' )
		);
	}

	public function testWriteDocumentsCreatesFilesWithCorrectContent(): void {
		$dir = sys_get_temp_dir() . '/mcp-schema-hooks-test-' . uniqid();

		try {
			$failures = SchemaHooks::writeDocuments( $dir, [
				'foo' => [ 'a' => 1 ],
				'bar' => [ 'b' => 2 ],
			] );

			$this->assertSame( [], $failures );
			$this->assertSame( "{\"a\":1}\n", file_get_contents( "$dir/foo" ) );
			$this->assertSame( "{\"b\":2}\n", file_get_contents( "$dir/bar" ) );
		} finally {
			foreach ( glob( "$dir/*" ) ?: [] as $file ) {
				unlink( $file );
			}
			if ( is_dir( $dir ) ) {
				rmdir( $dir );
			}
		}
	}

	public function testWriteDocumentsCreatesTheDirectoryIfMissing(): void {
		$parent = sys_get_temp_dir() . '/mcp-schema-hooks-test-' . uniqid();
		$dir = "$parent/.well-known";

		try {
			$this->assertFalse( is_dir( $dir ) );

			$failures = SchemaHooks::writeDocuments( $dir, [ 'foo' => [ 'a' => 1 ] ] );

			$this->assertSame( [], $failures );
			$this->assertTrue( is_dir( $dir ) );
		} finally {
			foreach ( glob( "$dir/*" ) ?: [] as $file ) {
				unlink( $file );
			}
			if ( is_dir( $dir ) ) {
				rmdir( $dir );
			}
			if ( is_dir( $parent ) ) {
				rmdir( $parent );
			}
		}
	}

	public function testWriteDocumentsReportsAFailureWhenTheDirectoryCannotBeCreated(): void {
		// A file (not a directory) at this path makes mkdir() fail beneath it.
		$blocker = sys_get_temp_dir() . '/mcp-schema-hooks-test-blocker-' . uniqid();
		file_put_contents( $blocker, 'not a directory' );

		try {
			$failures = SchemaHooks::writeDocuments( "$blocker/.well-known", [ 'foo' => [ 'a' => 1 ] ] );

			$this->assertCount( 1, $failures );
			$this->assertStringContainsString( 'could not create directory', $failures[0] );
		} finally {
			unlink( $blocker );
		}
	}
}
