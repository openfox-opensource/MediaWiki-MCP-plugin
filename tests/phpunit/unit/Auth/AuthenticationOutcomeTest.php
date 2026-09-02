<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Auth;

use MediaWiki\Extension\Mcp\Auth\AuthenticationOutcome;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Auth\AuthenticationOutcome
 */
class AuthenticationOutcomeTest extends MediaWikiUnitTestCase {

	public function testSuccessCarriesTheAuthorityAndNoFailureReason(): void {
		$authority = new SimpleAuthority( new UserIdentityValue( 1, 'Test' ), [] );
		$outcome = AuthenticationOutcome::success( $authority, true );

		$this->assertSame( $authority, $outcome->getAuthority() );
		$this->assertNull( $outcome->getFailureReason() );
		$this->assertNull( $outcome->getFailureDetail() );
		$this->assertTrue( $outcome->isExplicitlyAuthenticated() );
	}

	public function testSuccessCanCarryAnAmbientNonExplicitAuthority(): void {
		$authority = new SimpleAuthority( new UserIdentityValue( 1, 'Test' ), [] );
		$outcome = AuthenticationOutcome::success( $authority, false );

		$this->assertFalse( $outcome->isExplicitlyAuthenticated() );
	}

	public function testFailureWithDetailCarriesBothAndNoAuthority(): void {
		$outcome = AuthenticationOutcome::failure( 9, 'Bearer token did not match the configured secret.' );

		$this->assertNull( $outcome->getAuthority() );
		$this->assertSame( 9, $outcome->getFailureReason() );
		$this->assertSame( 'Bearer token did not match the configured secret.', $outcome->getFailureDetail() );
	}

	public function testFailureWithoutDetailLeavesDetailNull(): void {
		$outcome = AuthenticationOutcome::failure( 11 );

		$this->assertNull( $outcome->getAuthority() );
		$this->assertSame( 11, $outcome->getFailureReason() );
		$this->assertNull( $outcome->getFailureDetail() );
	}
}
