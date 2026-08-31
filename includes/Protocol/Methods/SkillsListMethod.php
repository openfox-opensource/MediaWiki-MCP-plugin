<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Protocol\Methods;

use MediaWiki\Extension\Mcp\Skills\SkillRegistry;
use MediaWiki\Permissions\Authority;

/**
 * Handles "skills/list" per the draft io.modelcontextprotocol/skills
 * extension SEP. No pagination — the skill set, like the tool set, is
 * small and fixed per request.
 */
final class SkillsListMethod {

	private SkillRegistry $skillRegistry;

	public function __construct( SkillRegistry $skillRegistry ) {
		$this->skillRegistry = $skillRegistry;
	}

	public function handle( array $params, Authority $authority ): array {
		$skills = [];
		foreach ( $this->skillRegistry->list() as $skill ) {
			$skills[] = $skill->toArray();
		}
		return [ 'skills' => $skills ];
	}
}
