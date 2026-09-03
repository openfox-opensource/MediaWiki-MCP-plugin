<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Auth;

use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\Mcp\Auth\RequestAuthenticator;
use MediaWiki\Extension\Mcp\Rest\VerboseErrorReason;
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

		$outcome1 = $authenticator->authenticate( 'Bearer anything', $fallback );
		$this->assertSame( $fallback, $outcome1->getAuthority() );
		$this->assertFalse( $outcome1->isExplicitlyAuthenticated() );

		$outcome2 = $authenticator->authenticate( null, $fallback );
		$this->assertSame( $fallback, $outcome2->getAuthority() );
		$this->assertFalse( $outcome2->isExplicitlyAuthenticated() );
	}

	public function testNoHeaderReturnsFallback(): void {
		$authenticator = $this->newAuthenticator( 'secret', 'McpBot' );
		$fallback = $this->fallback();

		$outcome1 = $authenticator->authenticate( null, $fallback );
		$this->assertSame( $fallback, $outcome1->getAuthority() );
		$this->assertFalse( $outcome1->isExplicitlyAuthenticated() );

		$outcome2 = $authenticator->authenticate( '', $fallback );
		$this->assertSame( $fallback, $outcome2->getAuthority() );
		$this->assertFalse( $outcome2->isExplicitlyAuthenticated() );
	}

	public function testMalformedHeaderIsRejectedWithMalformedHeaderReason(): void {
		$authenticator = $this->newAuthenticator( 'secret', 'McpBot' );

		$outcome = $authenticator->authenticate( 'secret', $this->fallback() );
		$this->assertNull( $outcome->getAuthority() );
		$this->assertSame( VerboseErrorReason::ROUTE_B_MALFORMED_HEADER, $outcome->getFailureReason() );
		$this->assertSame(
			'Authorization header did not match the expected "Bearer <token>" format.',
			$outcome->getFailureDetail()
		);

		$outcome2 = $authenticator->authenticate( 'Basic secret', $this->fallback() );
		$this->assertNull( $outcome2->getAuthority() );
		$this->assertSame( VerboseErrorReason::ROUTE_B_MALFORMED_HEADER, $outcome2->getFailureReason() );
	}

	public function testWrongTokenIsRejectedWithTokenMismatchReason(): void {
		$authenticator = $this->newAuthenticator( 'secret', 'McpBot' );
		$outcome = $authenticator->authenticate( 'Bearer wrong', $this->fallback() );

		$this->assertNull( $outcome->getAuthority() );
		$this->assertSame( VerboseErrorReason::ROUTE_B_TOKEN_MISMATCH, $outcome->getFailureReason() );
		$this->assertSame(
			'Bearer token did not match the configured secret.',
			$outcome->getFailureDetail()
		);
	}

	public function testCorrectTokenWithMisconfiguredServiceUsernameIsRejectedWithServiceUserReason(): void {
		$authenticator = $this->newAuthenticator( 'secret', '' );
		$outcome = $authenticator->authenticate( 'Bearer secret', $this->fallback() );

		$this->assertNull( $outcome->getAuthority() );
		$this->assertSame( VerboseErrorReason::ROUTE_B_SERVICE_USER_MISCONFIGURED, $outcome->getFailureReason() );
		$this->assertSame(
			'McpServiceUsername is not configured or does not name a registered account — check LocalSettings.php.',
			$outcome->getFailureDetail()
		);
	}

	public function testCorrectTokenWithUnknownServiceUserIsRejectedWithServiceUserReason(): void {
		$userFactory = $this->createMock( UserFactory::class );
		$userFactory->method( 'newFromName' )->willReturn( null );
		$authenticator = $this->newAuthenticator( 'secret', 'GhostUser', $userFactory );

		$outcome = $authenticator->authenticate( 'Bearer secret', $this->fallback() );
		$this->assertNull( $outcome->getAuthority() );
		$this->assertSame( VerboseErrorReason::ROUTE_B_SERVICE_USER_MISCONFIGURED, $outcome->getFailureReason() );
		$this->assertSame(
			'McpServiceUsername is not configured or does not name a registered account — check LocalSettings.php.',
			$outcome->getFailureDetail()
		);
	}

	public function testCorrectTokenWithUnregisteredServiceUserIsRejectedWithServiceUserReason(): void {
		$unregistered = $this->createMock( User::class );
		$unregistered->method( 'isRegistered' )->willReturn( false );
		$userFactory = $this->createMock( UserFactory::class );
		$userFactory->method( 'newFromName' )->willReturn( $unregistered );
		$authenticator = $this->newAuthenticator( 'secret', 'GhostUser', $userFactory );

		$outcome = $authenticator->authenticate( 'Bearer secret', $this->fallback() );
		$this->assertNull( $outcome->getAuthority() );
		$this->assertSame( VerboseErrorReason::ROUTE_B_SERVICE_USER_MISCONFIGURED, $outcome->getFailureReason() );
		$this->assertSame(
			'McpServiceUsername is not configured or does not name a registered account — check LocalSettings.php.',
			$outcome->getFailureDetail()
		);
	}

	public function testCorrectTokenWithValidServiceUserReturnsThatAuthority(): void {
		$serviceUser = $this->createMock( User::class );
		$serviceUser->method( 'isRegistered' )->willReturn( true );
		$userFactory = $this->createMock( UserFactory::class );
		$userFactory->method( 'newFromName' )->with( 'McpBot' )->willReturn( $serviceUser );
		$authenticator = $this->newAuthenticator( 'secret', 'McpBot', $userFactory );

		$outcome = $authenticator->authenticate( 'Bearer secret', $this->fallback() );
		$this->assertSame( $serviceUser, $outcome->getAuthority() );
		$this->assertNull( $outcome->getFailureReason() );
		$this->assertTrue( $outcome->isExplicitlyAuthenticated() );
	}

	public function testCaseInsensitiveBearerScheme(): void {
		$serviceUser = $this->createMock( User::class );
		$serviceUser->method( 'isRegistered' )->willReturn( true );
		$userFactory = $this->createMock( UserFactory::class );
		$userFactory->method( 'newFromName' )->willReturn( $serviceUser );
		$authenticator = $this->newAuthenticator( 'secret', 'McpBot', $userFactory );

		$outcome = $authenticator->authenticate( 'bearer secret', $this->fallback() );
		$this->assertSame( $serviceUser, $outcome->getAuthority() );
		$this->assertTrue( $outcome->isExplicitlyAuthenticated() );
	}
}
