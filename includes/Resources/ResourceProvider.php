<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Resources;

use MediaWiki\Permissions\Authority;

/**
 * One source of readable MCP resources, keyed by URI scheme (e.g. "page://",
 * "skill://"). Mirrors Tools\Tool's role for tools/call.
 */
interface ResourceProvider {

	/** Whether this provider handles the given resource URI. */
	public function supportsUri( string $uri ): bool;

	/**
	 * @param string $uri A URI this provider's supportsUri() returned true for.
	 * @param Authority $authority The requesting user; every permission
	 *   check and read must go through this.
	 * @return ResourceContent|null Null if the resource doesn't exist or
	 *   isn't readable by $authority — never an exception for that case.
	 */
	public function read( string $uri, Authority $authority ): ?ResourceContent;
}
