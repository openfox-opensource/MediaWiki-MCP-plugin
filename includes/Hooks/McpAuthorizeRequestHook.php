<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Hooks;

use MediaWiki\Extension\Mcp\Tools\ToolRegistry;
use MediaWiki\Permissions\Authority;

/**
 * Lets extensions deny or restrict a request after built-in authentication.
 *
 * Use HookRunner::onMcpAuthorizeRequest() to run this hook.
 *
 * @stable to implement
 */
interface McpAuthorizeRequestHook {

	/**
	 * Runs after McpRegisterTools.
	 *
	 * @param Authority $authority The authenticated caller, possibly anonymous
	 * @param ToolRegistry|null &$tools Assign a registry to limit the request to
	 *  those tools. Resources, skills and prompts are then disabled.
	 * @param ToolRegistry $registry The tools this request would get otherwise,
	 *  to reuse in $tools. Do not modify it.
	 * @return bool|void False to deny the whole request: HTTP 401 for an
	 *  anonymous caller, so clients can authenticate, otherwise 403
	 */
	public function onMcpAuthorizeRequest( Authority $authority, ?ToolRegistry &$tools, ToolRegistry $registry );
}
