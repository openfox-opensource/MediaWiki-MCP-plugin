<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Protocol;

use MediaWiki\Extension\Mcp\Prompts\PromptRegistry;
use MediaWiki\Extension\Mcp\Protocol\Methods\InitializeMethod;
use MediaWiki\Extension\Mcp\Protocol\Methods\PromptsGetMethod;
use MediaWiki\Extension\Mcp\Protocol\Methods\PromptsListMethod;
use MediaWiki\Extension\Mcp\Protocol\Methods\ResourcesListMethod;
use MediaWiki\Extension\Mcp\Protocol\Methods\ResourcesReadMethod;
use MediaWiki\Extension\Mcp\Protocol\Methods\SkillsGetMethod;
use MediaWiki\Extension\Mcp\Protocol\Methods\SkillsListMethod;
use MediaWiki\Extension\Mcp\Protocol\Methods\ToolsCallMethod;
use MediaWiki\Extension\Mcp\Protocol\Methods\ToolsListMethod;
use MediaWiki\Extension\Mcp\Resources\ResourceRegistry;
use MediaWiki\Extension\Mcp\Skills\SkillRegistry;
use MediaWiki\Extension\Mcp\Tools\ToolRegistry;
use MediaWiki\Permissions\Authority;

/**
 * Routes one already-decoded JSON-RPC envelope to a method handler.
 * Does not touch the raw request body or HTTP concerns — see
 * Rest\McpPostHandler for body decoding, headers, and status codes.
 */
final class Dispatcher {

	private ToolRegistry $toolRegistry;
	private ResourceRegistry $resourceRegistry;
	private SkillRegistry $skillRegistry;
	private PromptRegistry $promptRegistry;
	private string $negotiatedProtocolVersion;
	private string $serverVersion;

	public function __construct(
		ToolRegistry $toolRegistry,
		ResourceRegistry $resourceRegistry,
		SkillRegistry $skillRegistry,
		PromptRegistry $promptRegistry,
		string $negotiatedProtocolVersion,
		string $serverVersion,
		private bool $toolsOnly = false
	) {
		$this->toolRegistry = $toolRegistry;
		$this->resourceRegistry = $resourceRegistry;
		$this->skillRegistry = $skillRegistry;
		$this->promptRegistry = $promptRegistry;
		$this->negotiatedProtocolVersion = $negotiatedProtocolVersion;
		$this->serverVersion = $serverVersion;
	}

	/**
	 * @param array $decoded The decoded JSON-RPC request object (never a batch array — the caller rejects those).
	 * @param Authority $authority The requesting user.
	 * @param bool $isExplicitlyAuthenticated True only for Route B/C's
	 *   explicit credentials, false for Route A's ambient session — see
	 *   ToolsCallMethod's WriteTool gate.
	 * @return array|null The response payload, minus the "jsonrpc" key
	 *   (i.e. ['id' => ..., 'result' => ...]), or null if this envelope
	 *   needs only a 202 Accepted with no body — a notification, or a
	 *   response/notification sent *by* the client.
	 * @throws RpcException on a malformed envelope, unknown method, or
	 *   invalid params.
	 */
	public function dispatch( array $decoded, Authority $authority, bool $isExplicitlyAuthenticated = false ): ?array {
		if ( ( $decoded['jsonrpc'] ?? null ) !== '2.0' ) {
			throw new RpcException( ErrorCode::INVALID_REQUEST, 'Missing or invalid "jsonrpc" version' );
		}

		if ( !array_key_exists( 'method', $decoded ) ) {
			// No "method" means this is a response or notification sent *by*
			// the client, not a request to us. We never send server-initiated
			// requests, so there's nothing to correlate it to — acknowledge
			// with 202 and do nothing.
			return null;
		}

		$method = $decoded['method'];
		if ( !is_string( $method ) || $method === '' ) {
			throw new RpcException( ErrorCode::INVALID_REQUEST, '"method" must be a non-empty string' );
		}

		$params = $decoded['params'] ?? [];
		if ( !is_array( $params ) ) {
			throw new RpcException( ErrorCode::INVALID_PARAMS, '"params" must be an object or array' );
		}

		// A request carries an "id" key (even if its value is null); a
		// notification omits the key entirely.
		$isNotification = !array_key_exists( 'id', $decoded );

		$result = $this->call( $method, $params, $authority, $isExplicitlyAuthenticated );

		if ( $isNotification ) {
			return null;
		}

		return [
			'id' => $decoded['id'],
			'result' => $result,
		];
	}

	private function call(
		string $method,
		array $params,
		Authority $authority,
		bool $isExplicitlyAuthenticated
	): array {
		switch ( $method ) {
			case 'initialize':
				$initializeMethod = new InitializeMethod( $this->negotiatedProtocolVersion, $this->serverVersion );
				$hello = $initializeMethod->handle( $params, $authority );
				if ( $this->toolsOnly ) {
					$hello['capabilities'] = [ 'tools' => $hello['capabilities']['tools'] ];
					unset( $hello['instructions'] );
				}
				return $hello;
			case 'notifications/initialized':
				// No-op: acknowledged, but for a notification the caller
				// discards this result anyway (see $isNotification above).
				return [];
			case 'ping':
				return [];
			case 'tools/list':
				return ( new ToolsListMethod( $this->toolRegistry ) )->handle( $params, $authority );
			case 'tools/call':
				return ( new ToolsCallMethod( $this->toolRegistry ) )
					->handle( $params, $authority, $isExplicitlyAuthenticated );
		}
		if ( $this->toolsOnly ) {
			throw new RpcException( ErrorCode::METHOD_NOT_FOUND, 'Method not found' );
		}
		switch ( $method ) {
			case 'resources/list':
				return ( new ResourcesListMethod( $this->resourceRegistry ) )->handle( $params, $authority );
			case 'resources/read':
				return ( new ResourcesReadMethod( $this->resourceRegistry ) )->handle( $params, $authority );
			case 'skills/list':
				return ( new SkillsListMethod( $this->skillRegistry ) )->handle( $params, $authority );
			case 'skills/get':
				return ( new SkillsGetMethod( $this->skillRegistry ) )->handle( $params, $authority );
			case 'prompts/list':
				return ( new PromptsListMethod( $this->promptRegistry ) )->handle( $params, $authority );
			case 'prompts/get':
				return ( new PromptsGetMethod( $this->promptRegistry ) )->handle( $params, $authority );
			default:
				throw new RpcException( ErrorCode::METHOD_NOT_FOUND, "Method not found: $method" );
		}
	}
}
