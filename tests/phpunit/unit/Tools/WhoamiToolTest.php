<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Tools;

use MediaWiki\Extension\Mcp\Tools\WhoamiTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\WhoamiTool
 */
class WhoamiToolTest extends MediaWikiUnitTestCase {

	public function testReportsAnonymousRequest(): void {
		$authority = new SimpleAuthority( UserIdentityValue::newAnonymous( '127.0.0.1' ), [] );

		$result = ( new WhoamiTool() )->execute( [], $authority )->toArray();

		$this->assertFalse( $result['isError'] );
		$this->assertStringContainsString( 'Not authenticated', $result['content'][0]['text'] );
	}

	public function testReportsAuthenticatedUser(): void {
		$user = new UserIdentityValue( 42, 'ExampleUser' );
		$authority = new SimpleAuthority( $user, [] );

		$result = ( new WhoamiTool() )->execute( [], $authority )->toArray();

		$this->assertFalse( $result['isError'] );
		$this->assertStringContainsString( 'ExampleUser', $result['content'][0]['text'] );
		$this->assertStringContainsString( '42', $result['content'][0]['text'] );
	}

	public function testInputSchemaHasNoRequiredArguments(): void {
		$schema = ( new WhoamiTool() )->getInputSchema();
		$this->assertArrayNotHasKey( 'required', $schema );
	}
}
