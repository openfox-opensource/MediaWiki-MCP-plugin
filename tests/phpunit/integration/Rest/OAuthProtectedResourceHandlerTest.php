<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Rest;

use MediaWiki\Extension\Mcp\Rest\OAuthProtectedResourceHandler;
use MediaWiki\Rest\RequestData;
use MediaWiki\Tests\Rest\Handler\HandlerTestTrait;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Rest\OAuthProtectedResourceHandler
 */
class OAuthProtectedResourceHandlerTest extends MediaWikiIntegrationTestCase {

	use HandlerTestTrait;

	public function testReturnsResourceAndAuthorizationServers(): void {
		$config = $this->getServiceContainer()->getMainConfig();
		$handler = new OAuthProtectedResourceHandler( $config );

		$response = $this->executeHandler( $handler, new RequestData( [ 'method' => 'GET' ] ) );

		$this->assertSame( 200, $response->getStatusCode() );
		$body = json_decode( (string)$response->getBody(), true );

		$server = $config->get( 'CanonicalServer' );
		$scriptPath = $config->get( 'ScriptPath' );

		$this->assertSame( "$server$scriptPath/rest.php/mcp/v0", $body['resource'] );
		$this->assertSame( [ $server ], $body['authorization_servers'] );
	}
}
