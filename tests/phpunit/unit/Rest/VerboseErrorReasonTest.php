<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Rest;

use MediaWiki\Extension\Mcp\Rest\VerboseErrorReason;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Rest\VerboseErrorReason
 */
class VerboseErrorReasonTest extends MediaWikiUnitTestCase {

	public function testFormatWithDetailIncludesBothNumberAndDetail(): void {
		$this->assertSame(
			' (#1) Origin \'https://evil.example\' is not in the configured allowlist.',
			VerboseErrorReason::format(
				VerboseErrorReason::ORIGIN_REJECTED,
				"Origin 'https://evil.example' is not in the configured allowlist."
			)
		);
	}

	public function testFormatWithoutDetailIncludesOnlyTheNumber(): void {
		$this->assertSame(
			' (#4)',
			VerboseErrorReason::format( VerboseErrorReason::PARSE_ERROR )
		);
	}

	public function testReasonCodesAreDistinctIntegers(): void {
		$codes = [
			VerboseErrorReason::ORIGIN_REJECTED,
			VerboseErrorReason::RATE_LIMITED,
			VerboseErrorReason::BODY_TOO_LARGE,
			VerboseErrorReason::PARSE_ERROR,
			VerboseErrorReason::INVALID_REQUEST_SHAPE,
			VerboseErrorReason::UNSUPPORTED_PROTOCOL_VERSION,
			VerboseErrorReason::ROUTE_B_MALFORMED_HEADER,
			VerboseErrorReason::ROUTE_B_TOKEN_MISMATCH,
			VerboseErrorReason::ROUTE_B_SERVICE_USER_MISCONFIGURED,
			VerboseErrorReason::ROUTE_C_OAUTH_TOKEN_INVALID,
		];
		$this->assertSame( $codes, array_unique( $codes ) );
	}
}
