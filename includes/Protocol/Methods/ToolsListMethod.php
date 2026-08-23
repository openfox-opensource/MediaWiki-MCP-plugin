<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Protocol\Methods;

use MediaWiki\Extension\Mcp\Tools\ToolRegistry;
use MediaWiki\Permissions\Authority;

/**
 * Handles "tools/list". No pagination: the tool set is small and fixed
 * per request (see PLAN.md's tool-count guidance), so a single page is
 * always returned and no "nextCursor" is emitted.
 */
final class ToolsListMethod {

	private ToolRegistry $toolRegistry;

	public function __construct( ToolRegistry $toolRegistry ) {
		$this->toolRegistry = $toolRegistry;
	}

	public function handle( array $params, Authority $authority ): array {
		$tools = [];
		foreach ( $this->toolRegistry->list() as $tool ) {
			$tools[] = [
				'name' => $tool->getName(),
				'description' => $tool->getDescription(),
				'inputSchema' => $tool->getInputSchema(),
			];
		}
		return [ 'tools' => $tools ];
	}
}
