<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Protocol;

use RuntimeException;

/**
 * A JSON-RPC-level failure: malformed envelope, unknown method, or invalid
 * params. Carries a JSON-RPC error code (see ErrorCode) rather than an HTTP
 * status — per the MCP spec, these are reported as HTTP 200 responses with
 * a JSON-RPC error object in the body, not as HTTP error statuses.
 *
 * A tool failing for a *domain* reason (e.g. page not found) is not an
 * RpcException — see Tools\ToolResult::error() instead.
 */
final class RpcException extends RuntimeException {

	private mixed $data;

	// phpcs:ignore MediaWiki.Usage.NullableType.ExplicitNullableTypes -- `mixed` already includes null; `?mixed` is a PHP fatal error, not valid syntax to fix this to.
	public function __construct( int $code, string $message, mixed $data = null ) {
		parent::__construct( $message, $code );
		$this->data = $data;
	}

	public function getData(): mixed {
		return $this->data;
	}

	/**
	 * @param mixed $id The JSON-RPC request id this error responds to, or null.
	 * @return array The JSON-RPC "error" response body, minus the "jsonrpc" key.
	 */
	public function toResponseArray( mixed $id ): array {
		$error = [
			'code' => $this->getCode(),
			'message' => $this->getMessage(),
		];
		if ( $this->data !== null ) {
			$error['data'] = $this->data;
		}
		return [
			'id' => $id,
			'error' => $error,
		];
	}
}
