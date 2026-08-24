<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Auth;

use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\Mcp\Auth\RequestAuthenticator;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Auth\RequestAuthenticator
 */
class RequestAuthenticatorTest extends MediaWikiUnitTestCase {

	private function newAuthenticator(
		string $token,
		string $serviceUsername,
		?UserFactory $userFactory = null
	): RequestAuthenticator {
		$config = new HashConfig( [
			'McpBearerToken' => $token,
			'McpServiceUsername' => $serviceUsername,
		] );
		return new RequestAuthenticator( $config, $userFactory ?? $this->createMock( UserFactory::class ) );
	}

	private function fallback(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Anonymous' ), [] );
	}

	public function testDisabledTokenAlwaysReturnsFallback(): void {
		$authenticator = $this->newAuthenticator( '', '' );
		$fallback = $this->fallback();

		$this->assertSame( $fallback, $authenticator->authenticate( 'Bearer anything', $fallback ) );
		$this->assertSame( $fallback, $authenticator->authenticate( null, $fallback ) );
	}

	public function testNoHeaderReturnsFallback(): void {
		$authenticator = $this->newAuthenticator( 'secret', 'McpBot' );
		$fallback = $this->fallback();

		$this->assertSame( $fallback, $authenticator->authenticate( null, $fallback ) );
		$this->assertSame( $fallback, $authenticator->authenticate( '', $fallback ) );
	}

	public function testMalformedHeaderIsRejected(): void {
		$authenticator = $this->newAuthenticator( 'secret', 'McpBot' );
		$this->assertNull( $authenticator->authenticate( 'secret', $this->fallback() ) );
		$this->assertNull( $authenticator->authenticate( 'Basic secret', $this->fallback() ) );
	}

	public function testWrongTokenIsRejected(): void {
		$authenticator = $this->newAuthenticator( 'secret', 'McpBot' );
		$this->assertNull( $authenticator->authenticate( 'Bearer wrong', $this->fallback() ) );
	}

	public function testCorrectTokenWithMisconfiguredServiceUsernameIsRejected(): void {
		$authenticator = $this->newAuthenticator( 'secret', '' );
		$this->assertNull( $authenticator->authenticate( 'Bearer secret', $this->fallback() ) );
	}

	public function testCorrectTokenWithUnknownServiceUserIsRejected(): void {
		$userFactory = $this->createMock( UserFactory::class );
		$userFactory->method( 'newFromName' )->willReturn( null );
		$authenticator = $this->newAuthenticator( 'secret', 'GhostUser', $userFactory );

		$this->assertNull( $authenticator->authenticate( 'Bearer secret', $this->fallback() ) );
	}

	public function testCorrectTokenWithUnregisteredServiceUserIsRejected(): void {
		$unregistered = $this->createMock( User::class );
		$unregistered->method( 'isRegistered' )->willReturn( false );
		$userFactory = $this->createMock( UserFactory::class );
		$userFactory->method( 'newFromName' )->willReturn( $unregistered );
		$authenticator = $this->newAuthenticator( 'secret', 'GhostUser', $userFactory );

		$this->assertNull( $authenticator->authenticate( 'Bearer secret', $this->fallback() ) );
	}

	public function testCorrectTokenWithValidServiceUserReturnsThatAuthority(): void {
		$serviceUser = $this->createMock( User::class );
		$serviceUser->method( 'isRegistered' )->willReturn( true );
		$userFactory = $this->createMock( UserFactory::class );
		$userFactory->method( 'newFromName' )->with( 'McpBot' )->willReturn( $serviceUser );
		$authenticator = $this->newAuthenticator( 'secret', 'McpBot', $userFactory );

		$this->assertSame( $serviceUser, $authenticator->authenticate( 'Bearer secret', $this->fallback() ) );
	}

	public function testCaseInsensitiveBearerScheme(): void {
		$serviceUser = $this->createMock( User::class );
		$serviceUser->method( 'isRegistered' )->willReturn( true );
		$userFactory = $this->createMock( UserFactory::class );
		$userFactory->method( 'newFromName' )->willReturn( $serviceUser );
		$authenticator = $this->newAuthenticator( 'secret', 'McpBot', $userFactory );

		$this->assertSame( $serviceUser, $authenticator->authenticate( 'bearer secret', $this->fallback() ) );
	}
}
