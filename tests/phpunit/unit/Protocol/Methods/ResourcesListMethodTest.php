<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Protocol\Methods;

use MediaWiki\Extension\Mcp\Protocol\ErrorCode;
use MediaWiki\Extension\Mcp\Protocol\Methods\ResourcesListMethod;
use MediaWiki\Extension\Mcp\Protocol\RpcException;
use MediaWiki\Extension\Mcp\Resources\ResourceRegistry;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Protocol\Methods\ResourcesListMethod
 */
class ResourcesListMethodTest extends MediaWikiUnitTestCase {

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );
	}

	public function testReturnsAnEmptyListWhenNoProviderIsRegistered(): void {
		$result = ( new ResourcesListMethod( new ResourceRegistry() ) )->handle( [], $this->newAuthority() );
		$this->assertSame( [ 'resources' => [] ], $result );
	}

	public function testNonNumericCursorThrowsInvalidParams(): void {
		$this->expectException( RpcException::class );
		$this->expectExceptionCode( ErrorCode::INVALID_PARAMS );
		( new ResourcesListMethod( new ResourceRegistry() ) )->handle(
			[ 'cursor' => 'not-a-number' ],
			$this->newAuthority()
		);
	}
}
