<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Protocol;

use MediaWiki\Extension\Mcp\Protocol\ProtocolVersion;
use MediaWiki\Rest\HttpException;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Protocol\ProtocolVersion
 */
class ProtocolVersionTest extends MediaWikiUnitTestCase {

	public function testNegotiateReturnsAssumedDefaultWhenHeaderAbsent(): void {
		$this->assertSame( ProtocolVersion::ASSUMED_DEFAULT, ProtocolVersion::negotiate( null ) );
		$this->assertSame( ProtocolVersion::ASSUMED_DEFAULT, ProtocolVersion::negotiate( '' ) );
	}

	public function testNegotiateEchoesASupportedHeaderValue(): void {
		$this->assertSame( ProtocolVersion::LATEST, ProtocolVersion::negotiate( ProtocolVersion::LATEST ) );
	}

	public function testNegotiateThrowsOnAnUnsupportedHeaderValue(): void {
		$this->expectException( HttpException::class );
		ProtocolVersion::negotiate( '2026-07-28' );
	}

	public function testNegotiateForInitializeEchoesASupportedRequestedVersion(): void {
		$this->assertSame(
			ProtocolVersion::ASSUMED_DEFAULT,
			ProtocolVersion::negotiateForInitialize( ProtocolVersion::ASSUMED_DEFAULT )
		);
	}

	public function testNegotiateForInitializeFallsBackToLatestWhenRequestedVersionIsUnsupported(): void {
		// Observed live (Claude connector backend, 2026-08): a client may
		// request a protocol version newer than this server implements.
		// The handshake must degrade gracefully, not fail outright.
		$this->assertSame(
			ProtocolVersion::LATEST,
			ProtocolVersion::negotiateForInitialize( '2026-07-28' )
		);
	}

	public function testNegotiateForInitializeFallsBackToLatestWhenRequestedVersionIsAbsent(): void {
		$this->assertSame( ProtocolVersion::LATEST, ProtocolVersion::negotiateForInitialize( null ) );
	}
}
