<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Protocol\Methods;

use MediaWiki\Extension\Mcp\Protocol\ErrorCode;
use MediaWiki\Extension\Mcp\Protocol\RpcException;
use MediaWiki\Extension\Mcp\Tools\ToolRegistry;
use MediaWiki\Extension\Mcp\Tools\ToolResult;
use MediaWiki\Extension\Mcp\Tools\WriteTool;
use MediaWiki\Permissions\Authority;
use Throwable;

/**
 * Handles "tools/call". A missing/unknown tool name or malformed arguments
 * is a protocol-level problem (-32602 Invalid params). Anything that goes
 * wrong *inside* a tool — including a tool bug we didn't anticipate — is a
 * domain-level failure and becomes a successful result with isError: true,
 * per AGENTS.md's protocol rules. Tool internals are never leaked to the
 * client on an unexpected exception.
 */
final class ToolsCallMethod {

	private ToolRegistry $toolRegistry;

	public function __construct( ToolRegistry $toolRegistry ) {
		$this->toolRegistry = $toolRegistry;
	}

	public function handle( array $params, Authority $authority, bool $isExplicitlyAuthenticated ): array {
		$name = $params['name'] ?? null;
		if ( !is_string( $name ) || $name === '' ) {
			throw new RpcException( ErrorCode::INVALID_PARAMS, 'Missing or invalid "name" parameter' );
		}

		if ( !$this->toolRegistry->has( $name ) ) {
			throw new RpcException( ErrorCode::INVALID_PARAMS, "Unknown tool: $name" );
		}

		$arguments = $params['arguments'] ?? [];
		if ( !is_array( $arguments ) ) {
			throw new RpcException( ErrorCode::INVALID_PARAMS, '"arguments" must be an object' );
		}

		$tool = $this->toolRegistry->get( $name );

		if ( $tool instanceof WriteTool && ( !$authority->isRegistered() || !$isExplicitlyAuthenticated ) ) {
			return ToolResult::error( 'This tool requires authentication.' )->toArray();
		}

		try {
			$result = $tool->execute( $arguments, $authority );
		} catch ( Throwable $e ) {
			$result = ToolResult::error( 'Tool execution failed unexpectedly.' );
		}

		return $result->toArray();
	}
}
