<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Protocol\Methods;

use MediaWiki\Extension\Mcp\Protocol\ErrorCode;
use MediaWiki\Extension\Mcp\Protocol\Methods\SkillsGetMethod;
use MediaWiki\Extension\Mcp\Protocol\RpcException;
use MediaWiki\Extension\Mcp\Skills\SkillRegistry;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Protocol\Methods\SkillsGetMethod
 */
class SkillsGetMethodTest extends MediaWikiUnitTestCase {

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );
	}

	public function testReturnsTheMatchingSkillEntry(): void {
		$fixtureDir = dirname( __DIR__, 2 ) . '/Skills/fixtures/well-formed';
		$method = new SkillsGetMethod( new SkillRegistry( $fixtureDir ) );

		$result = $method->handle( [ 'uri' => 'skill://well-formed/SKILL.md' ], $this->newAuthority() );

		$this->assertSame( 'skill://well-formed/SKILL.md', $result['uri'] );
	}

	public function testMissingUriThrowsInvalidParams(): void {
		$this->expectException( RpcException::class );
		$this->expectExceptionCode( ErrorCode::INVALID_PARAMS );
		( new SkillsGetMethod( new SkillRegistry( '/nonexistent' ) ) )->handle( [], $this->newAuthority() );
	}

	public function testUnknownUriThrowsInvalidParams(): void {
		$this->expectException( RpcException::class );
		$this->expectExceptionCode( ErrorCode::INVALID_PARAMS );
		( new SkillsGetMethod( new SkillRegistry( '/nonexistent' ) ) )->handle(
			[ 'uri' => 'skill://nope/SKILL.md' ],
			$this->newAuthority()
		);
	}
}
