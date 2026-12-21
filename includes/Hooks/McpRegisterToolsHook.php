<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Hooks;

use MediaWiki\Extension\Mcp\Tools\ToolRegistry;
use MediaWiki\Permissions\Authority;

/**
 * Lets extensions add, replace or filter the tools of a standard request.
 *
 * Use HookRunner::onMcpRegisterTools() to run this hook.
 *
 * @stable to implement
 */
interface McpRegisterToolsHook {

	/**
	 * Runs after the built-in tools are registered and before dispatch.
	 * Both tools/list and tools/call use the resulting registry.
	 * To filter tools, assign a new registry containing the tools to keep.
	 * Not run for isolated requests.
	 *
	 * @param ToolRegistry &$registry
	 * @param Authority $authority The authenticated caller, possibly anonymous
	 * @return void This hook must not abort, it must return no value
	 */
	public function onMcpRegisterTools( ToolRegistry &$registry, Authority $authority ): void;
}
