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

	/**
	 * Negotiation for the "initialize" handshake itself, per spec: the
	 * server echoes the client-requested version if it's supported,
	 * otherwise responds with its own latest — never a hard failure.
	 *
	 * This intentionally ignores the MCP-Protocol-Version *header* and
	 * never throws. The header is for requests *after* the handshake,
	 * once a version has actually been negotiated; a client can't know
	 * what to put there before that. Real clients have been observed
	 * (Claude connector backend, 2026-08) sending the header on this
	 * very first request anyway, carrying a version newer than this
	 * server implements — `negotiate()` would 400 on that and abort the
	 * handshake before it starts, so `initialize` must use this method
	 * instead, keyed only off the request body.
	 *
	 * @param string|null $requestedVersion The client's params.protocolVersion, or null if absent/non-string.
	 * @return string The negotiated protocol version.
	 */
	public static function negotiateForInitialize( ?string $requestedVersion ): string {
		if ( $requestedVersion !== null && in_array( $requestedVersion, self::SUPPORTED, true ) ) {
			return $requestedVersion;
		}
		return self::LATEST;
	}
}
