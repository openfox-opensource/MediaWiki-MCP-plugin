<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Rest;

use Config;
use MediaWiki\Rest\Handler;

/**
 * Serves /.well-known/oauth-protected-resource (RFC 9728) so an
 * OAuth-capable MCP client can discover this server's authorization server
 * from the resource_metadata URL in a 401's WWW-Authenticate header.
 *
 * Served under /rest.php/ rather than the site root — RFC 9728 §5.1 has the
 * client fetch whatever URL the challenge names literally, so this doesn't
 * need to live at the conventional root-level path. See
 * docs/superpowers/specs/2026-08-25-oauth-route-c-design.md §3.2 for the
 * root-vs-REST-route tradeoff and the plan to verify this live before
 * assuming it's sufficient for every real client.
 */
final class OAuthProtectedResourceHandler extends Handler {

	private Config $config;

	public function __construct( Config $config ) {
		$this->config = $config;
	}

	public function needsReadAccess(): bool {
		return false;
	}

	public function execute() {
		$server = $this->config->get( 'CanonicalServer' );
		$scriptPath = $this->config->get( 'ScriptPath' );

		return $this->getResponseFactory()->createJson( [
			'resource' => "$server$scriptPath/rest.php/mcp/v0",
			'authorization_servers' => [ $server ],
		] );
	}
}
