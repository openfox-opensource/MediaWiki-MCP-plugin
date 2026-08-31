<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Protocol\Methods;

use MediaWiki\Extension\Mcp\Protocol\ErrorCode;
use MediaWiki\Extension\Mcp\Protocol\Methods\ResourcesReadMethod;
use MediaWiki\Extension\Mcp\Protocol\RpcException;
use MediaWiki\Extension\Mcp\Resources\ResourceRegistry;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Protocol\Methods\ResourcesReadMethod
 */
class ResourcesReadMethodTest extends MediaWikiUnitTestCase {

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );
	}

	public function testMissingUriThrowsInvalidParams(): void {
		$this->expectException( RpcException::class );
		$this->expectExceptionCode( ErrorCode::INVALID_PARAMS );
		( new ResourcesReadMethod( new ResourceRegistry() ) )->handle( [], $this->newAuthority() );
	}

	public function testUnknownUriThrowsInvalidParams(): void {
		$this->expectException( RpcException::class );
		$this->expectExceptionCode( ErrorCode::INVALID_PARAMS );
		( new ResourcesReadMethod( new ResourceRegistry() ) )->handle(
			[ 'uri' => 'page://Nope' ],
			$this->newAuthority()
		);
	}
}
