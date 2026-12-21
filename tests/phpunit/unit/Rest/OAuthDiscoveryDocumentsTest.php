<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Rest;

use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\Mcp\Rest\OAuthDiscoveryDocuments;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Rest\OAuthDiscoveryDocuments
 */
class OAuthDiscoveryDocumentsTest extends MediaWikiUnitTestCase {

	private function newConfig(): HashConfig {
		return new HashConfig( [
			'CanonicalServer' => 'https://wiki.example',
			'RestPath' => '/rest.php',
		] );
	}

	public function testProtectedResource(): void {
		$this->assertSame(
			[
				'resource' => 'https://wiki.example/rest.php/mcp/v0',
				'authorization_servers' => [ 'https://wiki.example' ],
			],
			OAuthDiscoveryDocuments::protectedResource( $this->newConfig() )
		);
	}

	public function testAuthorizationServer(): void {
		$this->assertSame(
			[
				'issuer' => 'https://wiki.example',
				'authorization_endpoint' => 'https://wiki.example/rest.php/oauth2/authorize',
				'token_endpoint' => 'https://wiki.example/rest.php/oauth2/access_token',
				'token_endpoint_auth_methods_supported' => [ 'client_secret_post', 'client_secret_basic', 'none' ],
				'code_challenge_methods_supported' => [ 'S256' ],
				'response_types_supported' => [ 'code' ],
				'grant_types_supported' => [ 'authorization_code', 'refresh_token' ],
			],
			OAuthDiscoveryDocuments::authorizationServer( $this->newConfig() )
		);
	}
}
