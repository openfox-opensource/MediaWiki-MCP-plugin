<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Skills;

use MediaWiki\Extension\Mcp\Resources\ResourceContent;
use MediaWiki\Extension\Mcp\Resources\ResourceProvider;
use MediaWiki\Permissions\Authority;

/**
 * Serves bundled skill files as MCP resources under the "skill://" URI
 * scheme, so resources/read can fetch a skill's SKILL.md the same way it
 * fetches a wiki page — see the Phase 5 design spec §3.4.
 */
final class SkillResourceProvider implements ResourceProvider {

	private SkillRegistry $skillRegistry;

	public function __construct( SkillRegistry $skillRegistry ) {
		$this->skillRegistry = $skillRegistry;
	}

	public function supportsUri( string $uri ): bool {
		return str_starts_with( $uri, 'skill://' );
	}

	public function read( string $uri, Authority $authority ): ?ResourceContent {
		$skill = $this->skillRegistry->get( $uri );
		if ( $skill === null ) {
			return null;
		}
		return ResourceContent::text( $uri, 'text/markdown', $skill->getRawContent() );
	}
}
