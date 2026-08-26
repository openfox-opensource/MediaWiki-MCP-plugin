<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Rest;

/**
 * Stable, append-only reason numbers surfaced in error responses when
 * $wgMcpVerboseErrors is enabled — see
 * docs/superpowers/specs/2026-08-25-oauth-route-c-design.md §6 for the full
 * taxonomy and rationale. Never renumber an existing constant; add new ones
 * past the highest in use.
 */
final class VerboseErrorReason {

	public const ORIGIN_REJECTED = 1;
	public const RATE_LIMITED = 2;
	public const BODY_TOO_LARGE = 3;
	public const PARSE_ERROR = 4;
	public const INVALID_REQUEST_SHAPE = 5;
	public const UNSUPPORTED_PROTOCOL_VERSION = 6;
	// 7 is deliberately unused: "no Authorization header, falls through to
	// Route A" is not an error and never produces a reason code.
	public const ROUTE_B_MALFORMED_HEADER = 8;
	public const ROUTE_B_TOKEN_MISMATCH = 9;
	public const ROUTE_B_SERVICE_USER_MISCONFIGURED = 10;
	public const ROUTE_C_OAUTH_TOKEN_INVALID = 11;

	private function __construct() {
	}

	public static function format( int $reasonCode, ?string $detail = null ): string {
		return $detail === null
			? " (#$reasonCode)"
			: " (#$reasonCode) $detail";
	}
}
