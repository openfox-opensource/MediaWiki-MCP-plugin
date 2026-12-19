<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Hooks;

use MediaWiki\Extension\Mcp\Tools\ToolRegistry;

/**
 * Lets extensions serve an isolated tools-only endpoint with their own
 * credentials, before built-in authentication runs.
 *
 * Use HookRunner::onMcpResolveIsolatedTools() to run this hook.
 *
 * @stable to implement
 */
interface McpResolveIsolatedToolsHook {

	/**
	 * Assigning a registry replaces built-in authentication and the
	 * McpAuthorizeRequest hook for this request. The tools then receive the
	 * ambient session Authority, which they must not rely on. They must be
	 * read-only and enforce their own access policy.
	 * Never log the Authorization value.
	 *
	 * @param string|null $authorization Raw Authorization header, or null
	 * @param ToolRegistry|null &$tools Leave null for normal dispatch
	 * @return bool|void False to deny the request with HTTP 401
	 */
	public function onMcpResolveIsolatedTools( ?string $authorization, ?ToolRegistry &$tools );
}
