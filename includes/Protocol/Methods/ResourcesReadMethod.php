<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Protocol\Methods;

use MediaWiki\Extension\Mcp\Protocol\ErrorCode;
use MediaWiki\Extension\Mcp\Protocol\RpcException;
use MediaWiki\Extension\Mcp\Resources\ResourceRegistry;
use MediaWiki\Permissions\Authority;

/**
 * Handles "resources/read" for any registered ResourceProvider (wiki pages,
 * skills), dispatched by URI scheme.
 */
final class ResourcesReadMethod {

	private ResourceRegistry $resourceRegistry;

	public function __construct( ResourceRegistry $resourceRegistry ) {
		$this->resourceRegistry = $resourceRegistry;
	}

	public function handle( array $params, Authority $authority ): array {
		$uri = $params['uri'] ?? null;
		if ( !is_string( $uri ) || $uri === '' ) {
			throw new RpcException( ErrorCode::INVALID_PARAMS, 'A non-empty "uri" parameter is required.' );
		}

		$content = $this->resourceRegistry->read( $uri, $authority );
		if ( $content === null ) {
			throw new RpcException( ErrorCode::INVALID_PARAMS, "Unknown or unreadable resource: $uri" );
		}

		return [ 'contents' => [ $content->toArray() ] ];
	}
}
