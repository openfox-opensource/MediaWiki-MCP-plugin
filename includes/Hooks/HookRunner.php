<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Hooks;

use MediaWiki\Extension\Mcp\Tools\ToolRegistry;
use MediaWiki\HookContainer\HookContainer;
use MediaWiki\Permissions\Authority;

/**
 * Runs the hooks this extension defines.
 *
 * @internal For use by the Mcp extension only
 */
class HookRunner implements
	McpAuthorizeRequestHook,
	McpRegisterToolsHook,
	McpResolveIsolatedToolsHook
{

	public function __construct( private readonly HookContainer $hookContainer ) {
	}

	/** @inheritDoc */
	public function onMcpAuthorizeRequest( Authority $authority, ?ToolRegistry &$tools, ToolRegistry $registry ) {
		return $this->hookContainer->run( 'McpAuthorizeRequest', [ $authority, &$tools, $registry ] );
	}

	/** @inheritDoc */
	public function onMcpRegisterTools( ToolRegistry &$registry, Authority $authority ): void {
		$this->hookContainer->run( 'McpRegisterTools', [ &$registry, $authority ], [ 'abortable' => false ] );
	}

	/** @inheritDoc */
	public function onMcpResolveIsolatedTools( ?string $authorization, ?ToolRegistry &$tools ) {
		return $this->hookContainer->run( 'McpResolveIsolatedTools', [ $authorization, &$tools ] );
	}
}
