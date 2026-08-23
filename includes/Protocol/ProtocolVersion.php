<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Protocol;

use MediaWiki\Rest\HttpException;

/**
 * MCP-Protocol-Version negotiation. Kept isolated here, per AGENTS.md, so
 * that a future protocol revision (e.g. 2026-07-28, which drops the
 * initialize handshake and sessions) only requires changing this file.
 */
final class ProtocolVersion {

	/** The version this server advertises in `initialize` responses. */
	public const LATEST = '2025-06-18';

	/** Assumed when the client sends no MCP-Protocol-Version header at all. */
	public const ASSUMED_DEFAULT = '2025-03-26';

	private const SUPPORTED = [ self::ASSUMED_DEFAULT, self::LATEST ];

	private function __construct() {
	}

	/**
	 * @param string|null $headerValue The raw MCP-Protocol-Version header value, or null/empty if absent.
	 * @return string The negotiated protocol version.
	 * @throws HttpException 400 if the header carries an unsupported value.
	 */
	public static function negotiate( ?string $headerValue ): string {
		if ( $headerValue === null || $headerValue === '' ) {
			return self::ASSUMED_DEFAULT;
		}
		if ( !in_array( $headerValue, self::SUPPORTED, true ) ) {
			throw new HttpException(
				"Unsupported MCP-Protocol-Version: $headerValue",
				400
			);
		}
		return $headerValue;
	}
}
