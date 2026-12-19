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
	 * @param Authority $authority The authenticated caller, possibly anonymous
	 * @param ToolRegistry|null &$tools Assign a registry to limit the request to
	 *  those tools. Resources, skills and prompts are then disabled.
	 * @return bool|void False to deny the whole request with HTTP 403
	 */
	public function onMcpAuthorizeRequest( Authority $authority, ?ToolRegistry &$tools );
}
