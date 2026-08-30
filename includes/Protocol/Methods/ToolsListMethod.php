<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Protocol\Methods;

use MediaWiki\Extension\Mcp\Tools\Tool;
use MediaWiki\Extension\Mcp\Tools\ToolRegistry;
use MediaWiki\Extension\Mcp\Tools\WriteTool;
use MediaWiki\Permissions\Authority;

/**
 * Handles "tools/list". No pagination: the tool set is small and fixed
 * per request (see PLAN.md's tool-count guidance), so a single page is
 * always returned and no "nextCursor" is emitted.
 */
final class ToolsListMethod {

	/**
	 * Per-tool overrides for the two write-tool annotation hints whose spec
	 * default (destructiveHint: true, idempotentHint: false) is wrong for
	 * that tool. Only listed here when the default doesn't fit — every
	 * other WriteTool keeps the spec default untouched.
	 *
	 * create-page/upload-file/upload-file-from-url fail outright rather
	 * than overwrite when the target already exists, and move-page/
	 * undelete-page relocate or restore content rather than lose it — none
	 * of the five can destroy existing data the way update-page,
	 * delete-page, and update-file/update-file-from-url can.
	 */
	private const WRITE_TOOL_HINT_OVERRIDES = [
		'create-page' => [ 'destructiveHint' => false ],
		'move-page' => [ 'destructiveHint' => false ],
		'undelete-page' => [ 'destructiveHint' => false ],
		'upload-file' => [ 'destructiveHint' => false ],
		'upload-file-from-url' => [ 'destructiveHint' => false ],
	];

	/**
	 * Tools that fetch an arbitrary caller-supplied URL rather than only
	 * ever touching the configured wiki — openWorldHint true (the spec
	 * default) fits them; every other tool here is bounded to the wiki
	 * itself, so gets an explicit false instead of the default true.
	 */
	private const OPEN_WORLD_TOOL_NAMES = [
		'upload-file-from-url',
		'update-file-from-url',
	];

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
				'annotations' => $this->getAnnotations( $tool ),
			];
		}
		return [ 'tools' => $tools ];
	}

	/**
	 * Builds the MCP "annotations" hint object for one tool. These are
	 * hints, not enforced guarantees — see the MCP spec's ToolAnnotations.
	 * readOnlyHint is derived from the WriteTool marker interface (the
	 * same signal ToolsCallMethod itself gates on); destructiveHint and
	 * idempotentHint are meaningless when readOnlyHint is true, so read
	 * tools omit both rather than carry a value nobody should read.
	 */
	private function getAnnotations( Tool $tool ): array {
		$readOnly = !( $tool instanceof WriteTool );
		$annotations = [ 'readOnlyHint' => $readOnly ];

		if ( !$readOnly ) {
			$annotations += self::WRITE_TOOL_HINT_OVERRIDES[$tool->getName()] ?? [];
			$annotations += [
				'destructiveHint' => true,
				'idempotentHint' => false,
			];
		}

		$annotations['openWorldHint'] = in_array( $tool->getName(), self::OPEN_WORLD_TOOL_NAMES, true );

		return $annotations;
	}
}
