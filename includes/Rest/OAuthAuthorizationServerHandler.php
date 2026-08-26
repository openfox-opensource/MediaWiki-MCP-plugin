<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Rest;

use Config;
use MediaWiki\Rest\Handler;

/**
 * Serves /.well-known/oauth-authorization-server (RFC 8414), pointing at
 * Extension:OAuth's own /rest.php/oauth2/{authorize,access_token} endpoints
 * — that extension implements the actual OAuth 2.1 flow; this document
 * only advertises where it lives. See
 * docs/superpowers/specs/2026-08-25-oauth-route-c-design.md §3.2.
 */
final class OAuthAuthorizationServerHandler extends Handler {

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
			'issuer' => $server,
			'authorization_endpoint' => "$server$scriptPath/rest.php/oauth2/authorize",
			'token_endpoint' => "$server$scriptPath/rest.php/oauth2/access_token",
			'code_challenge_methods_supported' => [ 'S256' ],
			'response_types_supported' => [ 'code' ],
			'grant_types_supported' => [ 'authorization_code', 'refresh_token' ],
		] );
	}
}
