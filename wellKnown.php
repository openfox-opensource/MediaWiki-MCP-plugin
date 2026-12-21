<?php
/**
 * Serves the OAuth discovery documents at the site root, per wiki.
 *
 * MCP clients look for the authorization server metadata at
 * https://<host>/.well-known/oauth-authorization-server, outside the REST
 * path. update.php writes static copies there (SchemaHooks), but a wiki farm
 * shares one document root among wikis, so each host needs its own answer.
 * Point the web server at this file instead, for example with Apache:
 *
 *   RewriteRule "^/\.well-known/(oauth-protected-resource|oauth-authorization-server)$" \
 *     "/w/extensions/Mcp/wellKnown.php?document=$1" [PT,L]
 *
 * Answers 404 unless Extension:OAuth is loaded.
 */

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Mcp\Rest\OAuthDiscoveryDocuments;
use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;

define( 'MW_NO_SESSION', 1 );
define( 'MW_ENTRY_POINT', 'mcp-well-known' );

$IP = getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 2 );
require "$IP/includes/WebStart.php";

$document = RequestContext::getMain()->getRequest()->getVal( 'document', '' );
$config = MediaWikiServices::getInstance()->getMainConfig();

header( 'Content-Type: application/json' );
header( 'Access-Control-Allow-Origin: *' );
header( 'Cache-Control: public, max-age=3600' );

$extensions = ExtensionRegistry::getInstance();
if ( !$extensions->isLoaded( 'Mcp' ) || !$extensions->isLoaded( 'OAuth' ) ) {
	http_response_code( 404 );
	echo json_encode( [ 'message' => 'MCP OAuth discovery is disabled.' ] );
} elseif ( $document === 'oauth-protected-resource' ) {
	echo json_encode( OAuthDiscoveryDocuments::protectedResource( $config ), JSON_UNESCAPED_SLASHES );
} elseif ( $document === 'oauth-authorization-server' ) {
	echo json_encode( OAuthDiscoveryDocuments::authorizationServer( $config ), JSON_UNESCAPED_SLASHES );
} else {
	http_response_code( 404 );
	echo json_encode( [ 'message' => 'Unknown document.' ] );
}
