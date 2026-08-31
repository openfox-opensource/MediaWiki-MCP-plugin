<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Protocol\Methods;

use MediaWiki\Extension\Mcp\Protocol\ErrorCode;
use MediaWiki\Extension\Mcp\Protocol\RpcException;
use MediaWiki\Extension\Mcp\Resources\ResourceRegistry;
use MediaWiki\Permissions\Authority;

/**
 * Handles "resources/list" — wiki-page resources only; skills are
 * discovered via skills/list instead (Phase 5 design spec §3.4).
 */
final class ResourcesListMethod {

	private const DEFAULT_LIMIT = 50;

	private ResourceRegistry $resourceRegistry;

	public function __construct( ResourceRegistry $resourceRegistry ) {
		$this->resourceRegistry = $resourceRegistry;
	}

	public function handle( array $params, Authority $authority ): array {
		$cursor = $params['cursor'] ?? null;
		$afterPageId = null;
		if ( $cursor !== null ) {
			if ( !is_string( $cursor ) || !ctype_digit( $cursor ) ) {
				throw new RpcException(
					ErrorCode::INVALID_PARAMS,
					'"cursor" must be a numeric string returned by a previous response.'
				);
			}
			$afterPageId = (int)$cursor;
		}

		$page = $this->resourceRegistry->list( self::DEFAULT_LIMIT, $afterPageId, $authority );

		$result = [ 'resources' => $page['resources'] ];
		if ( $page['nextCursor'] !== null ) {
			$result['nextCursor'] = $page['nextCursor'];
		}
		return $result;
	}
}
