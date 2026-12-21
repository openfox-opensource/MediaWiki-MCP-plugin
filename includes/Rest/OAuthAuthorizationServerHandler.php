<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Rest;

use Config;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Rest\Handler;
use MediaWiki\Rest\Response;

/**
 * Serves /.well-known/oauth-authorization-server (RFC 8414), pointing at
 * Extension:OAuth's own /rest.php/oauth2/{authorize,access_token} endpoints
 * — that extension implements the actual OAuth 2.1 flow; this document
 * only advertises where it lives.
 *
 * Also served as a static file at the literal site root by
 * Hooks\SchemaHooks (regenerated on every maintenance/update.php run) —
 * live testing found that a real client's RFC 8414 second-hop discovery
 * resolves relative to the bare authorization-server issuer, not wherever
 * this REST route happens to live, so the root-level copy is load-bearing,
 * not just a convenience. See
 * docs/superpowers/specs/2026-08-25-oauth-route-c-design.md §3.2.
 */
final class OAuthAuthorizationServerHandler extends Handler {

	private Config $config;
	private bool $oauthExtensionLoaded;

	public function __construct( Config $config, ?bool $oauthExtensionLoaded = null ) {
		$this->config = $config;
		$this->oauthExtensionLoaded = $oauthExtensionLoaded
			?? ExtensionRegistry::getInstance()->isLoaded( 'OAuth' );
	}

	public function needsReadAccess(): bool {
		return false;
	}

	/**
	 * Serves the discovery document as JSON.
	 *
	 * @return Response
	 */
	public function execute() {
		if ( !$this->oauthExtensionLoaded ) {
			// Advertise no authorization server that does not exist.
			return $this->getResponseFactory()->createHttpError( 404, [ 'message' => 'OAuth is not enabled.' ] );
		}
		return $this->getResponseFactory()->createJson(
			OAuthDiscoveryDocuments::authorizationServer( $this->config )
		);
	}
}
