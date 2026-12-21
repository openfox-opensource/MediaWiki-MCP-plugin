<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Rest;

use MediaWiki\Extension\Mcp\Rest\OAuthAuthorizationServerHandler;
use MediaWiki\Rest\RequestData;
use MediaWiki\Tests\Rest\Handler\HandlerTestTrait;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Rest\OAuthAuthorizationServerHandler
 */
class OAuthAuthorizationServerHandlerTest extends MediaWikiIntegrationTestCase {

	use HandlerTestTrait;

	public function testReturnsWellFormedAuthorizationServerMetadata(): void {
		$config = $this->getServiceContainer()->getMainConfig();
		$handler = new OAuthAuthorizationServerHandler( $config, true );

		$response = $this->executeHandler( $handler, new RequestData( [ 'method' => 'GET' ] ) );

		$this->assertSame( 200, $response->getStatusCode() );
		$body = json_decode( (string)$response->getBody(), true );

		$server = $config->get( 'CanonicalServer' );
		$restPath = $config->get( 'RestPath' );

		$this->assertSame( $server, $body['issuer'] );
		$this->assertSame( $server . $restPath . '/oauth2/authorize', $body['authorization_endpoint'] );
		$this->assertSame( $server . $restPath . '/oauth2/access_token', $body['token_endpoint'] );
		$this->assertSame( [ 'S256' ], $body['code_challenge_methods_supported'] );
		$this->assertSame( [ 'code' ], $body['response_types_supported'] );
		$this->assertSame( [ 'authorization_code', 'refresh_token' ], $body['grant_types_supported'] );
	}

	public function testNotFoundWithoutOAuth(): void {
		$handler = new OAuthAuthorizationServerHandler( $this->getServiceContainer()->getMainConfig(), false );

		$response = $this->executeHandler( $handler, new RequestData( [ 'method' => 'GET' ] ) );

		$this->assertSame( 404, $response->getStatusCode(), 'no authorization server is advertised' );
	}
}
