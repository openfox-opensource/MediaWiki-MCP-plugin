<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Protocol\Methods;

use MediaWiki\Extension\Mcp\Protocol\ErrorCode;
use MediaWiki\Extension\Mcp\Protocol\RpcException;
use MediaWiki\Extension\Mcp\Skills\SkillRegistry;
use MediaWiki\Permissions\Authority;

/** Handles "skills/get" — a URI alone is enough to read a skill's entry. */
final class SkillsGetMethod {

	private SkillRegistry $skillRegistry;

	public function __construct( SkillRegistry $skillRegistry ) {
		$this->skillRegistry = $skillRegistry;
	}

	public function handle( array $params, Authority $authority ): array {
		$uri = $params['uri'] ?? null;
		if ( !is_string( $uri ) || $uri === '' ) {
			throw new RpcException( ErrorCode::INVALID_PARAMS, 'A non-empty "uri" parameter is required.' );
		}

		$skill = $this->skillRegistry->get( $uri );
		if ( $skill === null ) {
			throw new RpcException( ErrorCode::INVALID_PARAMS, "Unknown skill: $uri" );
		}

		return $skill->toArray();
	}
}
