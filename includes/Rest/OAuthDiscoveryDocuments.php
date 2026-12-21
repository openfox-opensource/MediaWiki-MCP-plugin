<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Rest;

use Config;

/**
 * Builds the RFC 9728/8414 discovery document contents. Shared between the
 * REST routes that serve them (OAuthProtectedResourceHandler,
 * OAuthAuthorizationServerHandler) and Hooks\SchemaHooks' generation of the
 * root-level static copies, so the two can never drift out of sync with
 * each other — see docs/superpowers/specs/2026-08-25-oauth-route-c-design.md
 * §3.2 for why both a REST-routed and a root-level copy exist.
 */
final class OAuthDiscoveryDocuments {

	private function __construct() {
	}

	public static function protectedResource( Config $config ): array {
		$server = $config->get( 'CanonicalServer' );
		$restPath = $config->get( 'RestPath' );

		return [
			'resource' => $server . $restPath . '/mcp/v0',
			'authorization_servers' => [ $server ],
		];
	}

	public static function authorizationServer( Config $config ): array {
		$server = $config->get( 'CanonicalServer' );
		$restPath = $config->get( 'RestPath' );

		return [
			'issuer' => $server,
			'authorization_endpoint' => $server . $restPath . '/oauth2/authorize',
			'token_endpoint' => $server . $restPath . '/oauth2/access_token',
			'token_endpoint_auth_methods_supported' => [ 'client_secret_post', 'client_secret_basic', 'none' ],
			'code_challenge_methods_supported' => [ 'S256' ],
			'response_types_supported' => [ 'code' ],
			'grant_types_supported' => [ 'authorization_code', 'refresh_token' ],
		];
	}
}
