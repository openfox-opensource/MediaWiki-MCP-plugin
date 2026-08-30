<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Permissions\Authority;

/**
 * Shared base for the four file-transfer tools this server advertises for
 * API-discovery parity with ProfessionalWiki's MCP server but does not yet
 * implement. Deliberately one shared base rather than four independent
 * copies — the four subclasses have zero behavioural divergence beyond
 * name and description text, unlike every other tool pair in this
 * codebase. `getInputSchema()` is intentionally argument-free: a minimal
 * schema keeps these tools' token cost near zero for a client that loads
 * every tool's schema into context regardless of whether it ever calls it.
 */
abstract class NotImplementedFileTool implements Tool, WriteTool {

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => (object)[],
		];
	}

	public function execute( array $arguments, Authority $authority ): ToolResult {
		return ToolResult::error( $this->getDescription() );
	}
}
