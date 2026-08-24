<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Rest;

use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\Mcp\Rest\McpPostHandler;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Rest\HttpException;
use MediaWiki\Rest\RequestData;
use MediaWiki\Tests\Rest\Handler\HandlerTestTrait;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;
use Psr\Log\LoggerInterface;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * @covers \MediaWiki\Extension\Mcp\Rest\McpPostHandler
 */
class McpPostHandlerTest extends MediaWikiUnitTestCase {

	use HandlerTestTrait;

	private function newHandler(
		array $configOverrides = [],
		?HashBagOStuff $cache = null,
		?LoggerInterface $logger = null
	): McpPostHandler {
		$config = new HashConfig( $configOverrides + [
			'McpAllowedOrigins' => [],
			'McpRateLimit' => 3,
			'McpRateLimitWindow' => 60,
		] );

		return new McpPostHandler(
			$this->createMock( \MediaWiki\Revision\RevisionLookup::class ),
			$this->createMock( \SearchEngineFactory::class ),
			$this->createMock( \MediaWiki\Title\TitleFactory::class ),
			$config,
			$this->createMock( IConnectionProvider::class ),
			$cache ?? new HashBagOStuff(),
			$logger
		);
	}

	/**
	 * A logger mock that appends every info() context to $contexts, so a test
	 * can assert on log calls made on a path that also throws.
	 *
	 * @param array<int,array> &$contexts
	 */
	private function newCapturingLogger( array &$contexts ): LoggerInterface {
		$logger = $this->createMock( LoggerInterface::class );
		$logger->method( 'info' )
			->willReturnCallback( static function ( $message, array $context = [] ) use ( &$contexts ): void {
				$contexts[] = $context;
			} );

		return $logger;
	}

	private function newRequest(): RequestData {
		return new RequestData( [
			'method' => 'POST',
			'headers' => [ 'Content-Type' => 'application/json' ],
			'bodyContents' => json_encode( [ 'jsonrpc' => '2.0', 'method' => 'ping', 'id' => 1 ] ),
		] );
	}

	private function newSessionFromIp( string $ip ) {
		$fauxRequest = new FauxRequest();
		$fauxRequest->setIP( $ip );

		$session = $this->getSession( true );
		$session->method( 'getRequest' )->willReturn( $fauxRequest );

		return $session;
	}

	public function testRequestsUnderTheLimitSucceed(): void {
		$cache = new HashBagOStuff();
		$session = $this->newSessionFromIp( '10.0.0.1' );
		$authority = new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );

		for ( $i = 0; $i < 3; $i++ ) {
			$response = $this->executeHandler(
				$this->newHandler( [], $cache ),
				$this->newRequest(),
				[],
				[],
				[],
				[],
				$authority,
				$session
			);
			$this->assertSame( 200, $response->getStatusCode() );
		}
	}

	public function testExceedingTheLimitReturns429(): void {
		$cache = new HashBagOStuff();
		$session = $this->newSessionFromIp( '10.0.0.2' );
		$authority = new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );

		for ( $i = 0; $i < 3; $i++ ) {
			$this->executeHandler(
				$this->newHandler( [], $cache ),
				$this->newRequest(),
				[],
				[],
				[],
				[],
				$authority,
				$session
			);
		}

		// executeHandlerAndGetHttpException() doesn't accept a session/authority
		// override, so the 4th call — which must reuse the same IP and cache as
		// the first three to observe the trip — is made directly instead.
		$this->expectException( HttpException::class );
		$this->expectExceptionCode( 429 );
		$this->executeHandler(
			$this->newHandler( [], $cache ),
			$this->newRequest(),
			[],
			[],
			[],
			[],
			$authority,
			$session
		);
	}

	public function testDifferentIpsAreLimitedIndependently(): void {
		$cache = new HashBagOStuff();
		$authority = new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );

		for ( $i = 0; $i < 3; $i++ ) {
			$this->executeHandler(
				$this->newHandler( [], $cache ),
				$this->newRequest(),
				[],
				[],
				[],
				[],
				$authority,
				$this->newSessionFromIp( '10.0.0.3' )
			);
		}

		// A different IP, same cache, is unaffected by 10.0.0.3's usage.
		$response = $this->executeHandler(
			$this->newHandler( [], $cache ),
			$this->newRequest(),
			[],
			[],
			[],
			[],
			$authority,
			$this->newSessionFromIp( '10.0.0.4' )
		);
		$this->assertSame( 200, $response->getStatusCode() );
	}

	public function testZeroLimitDisablesRateLimiting(): void {
		$cache = new HashBagOStuff();
		$session = $this->newSessionFromIp( '10.0.0.5' );
		$authority = new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );

		for ( $i = 0; $i < 10; $i++ ) {
			$response = $this->executeHandler(
				$this->newHandler( [ 'McpRateLimit' => 0 ], $cache ),
				$this->newRequest(),
				[],
				[],
				[],
				[],
				$authority,
				$session
			);
			$this->assertSame( 200, $response->getStatusCode() );
		}
	}

	public function testSuccessfulPingIsLogged(): void {
		$logger = $this->createMock( LoggerInterface::class );
		$logger->expects( $this->once() )
			->method( 'info' )
			->with(
				$this->anything(),
				$this->callback( static function ( array $context ): bool {
					return $context['method'] === 'ping'
						&& $context['tool'] === null
						&& $context['isError'] === null
						&& $context['ip'] === '10.0.1.1';
				} )
			);

		$handler = new McpPostHandler(
			$this->createMock( \MediaWiki\Revision\RevisionLookup::class ),
			$this->createMock( \SearchEngineFactory::class ),
			$this->createMock( \MediaWiki\Title\TitleFactory::class ),
			new HashConfig( [
				'McpAllowedOrigins' => [],
				'McpRateLimit' => 0,
				'McpRateLimitWindow' => 60,
			] ),
			$this->createMock( IConnectionProvider::class ),
			new HashBagOStuff(),
			$logger
		);

		$this->executeHandler(
			$handler,
			$this->newRequest(),
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.1.1' )
		);
	}

	public function testOversizedRequestIsLoggedAndRejectedWith413(): void {
		$logger = $this->createMock( LoggerInterface::class );
		$logger->expects( $this->once() )
			->method( 'info' )
			->with(
				$this->anything(),
				$this->callback( static function ( array $context ): bool {
					return $context['method'] === null
						&& $context['tool'] === null
						&& $context['isError'] === null
						&& $context['ip'] === '10.0.1.3';
				} )
			);

		$handler = new McpPostHandler(
			$this->createMock( \MediaWiki\Revision\RevisionLookup::class ),
			$this->createMock( \SearchEngineFactory::class ),
			$this->createMock( \MediaWiki\Title\TitleFactory::class ),
			new HashConfig( [
				'McpAllowedOrigins' => [],
				'McpRateLimit' => 0,
				'McpRateLimitWindow' => 60,
			] ),
			$this->createMock( IConnectionProvider::class ),
			new HashBagOStuff(),
			$logger
		);

		// McpPostHandler::MAX_BODY_BYTES is 262144; one byte over trips the
		// 413 rejection.
		$oversizedRequest = new RequestData( [
			'method' => 'POST',
			'headers' => [ 'Content-Type' => 'application/json' ],
			'bodyContents' => str_repeat( 'a', 262145 ),
		] );

		$this->expectException( HttpException::class );
		$this->expectExceptionCode( 413 );
		$this->executeHandler(
			$handler,
			$oversizedRequest,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.1.3' )
		);
	}

	public function testUnsupportedProtocolVersionIsLoggedAndRejectedWith400(): void {
		$contexts = [];
		$request = new RequestData( [
			'method' => 'POST',
			'headers' => [
				'Content-Type' => 'application/json',
				'MCP-Protocol-Version' => '1999-01-01',
			],
			'bodyContents' => json_encode( [ 'jsonrpc' => '2.0', 'method' => 'ping', 'id' => 1 ] ),
		] );

		$exception = null;
		try {
			$this->executeHandler(
				$this->newHandler( [ 'McpRateLimit' => 0 ], null, $this->newCapturingLogger( $contexts ) ),
				$request,
				[],
				[],
				[],
				[],
				new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
				$this->newSessionFromIp( '10.0.1.4' )
			);
		} catch ( HttpException $e ) {
			$exception = $e;
		}

		$this->assertInstanceOf( HttpException::class, $exception );
		$this->assertSame( 400, $exception->getCode() );
		$this->assertCount( 1, $contexts );
		$this->assertSame( 'ping', $contexts[0]['method'] );
		$this->assertNull( $contexts[0]['tool'] );
		$this->assertNull( $contexts[0]['isError'] );
		$this->assertSame( '10.0.1.4', $contexts[0]['ip'] );
	}

	public function testDisallowedOriginIsLoggedAndRejectedWith403(): void {
		$contexts = [];
		$request = new RequestData( [
			'method' => 'POST',
			'headers' => [
				'Content-Type' => 'application/json',
				'Origin' => 'https://not-allowed.example',
			],
			'bodyContents' => json_encode( [ 'jsonrpc' => '2.0', 'method' => 'ping', 'id' => 1 ] ),
		] );

		$exception = null;
		try {
			$this->executeHandler(
				$this->newHandler( [ 'McpRateLimit' => 0 ], null, $this->newCapturingLogger( $contexts ) ),
				$request,
				[],
				[],
				[],
				[],
				new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
				$this->newSessionFromIp( '10.0.1.5' )
			);
		} catch ( HttpException $e ) {
			$exception = $e;
		}

		$this->assertInstanceOf( HttpException::class, $exception );
		$this->assertSame( 403, $exception->getCode() );
		$this->assertCount( 1, $contexts );
		$this->assertNull( $contexts[0]['method'] );
		$this->assertSame( '10.0.1.5', $contexts[0]['ip'] );
	}

	public function testRateLimitedRequestIsLogged(): void {
		$contexts = [];
		$cache = new HashBagOStuff();
		$session = $this->newSessionFromIp( '10.0.1.6' );
		$authority = new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );

		// The first request uses up the single allowed slot; the second trips
		// the limiter and must still be logged before the 429 is thrown.
		$exception = null;
		for ( $i = 0; $i < 2; $i++ ) {
			try {
				$this->executeHandler(
					$this->newHandler(
						[ 'McpRateLimit' => 1 ],
						$cache,
						$this->newCapturingLogger( $contexts )
					),
					$this->newRequest(),
					[],
					[],
					[],
					[],
					$authority,
					$session
				);
			} catch ( HttpException $e ) {
				$exception = $e;
			}
		}

		$this->assertInstanceOf( HttpException::class, $exception );
		$this->assertSame( 429, $exception->getCode() );
		$this->assertCount( 2, $contexts );
		$this->assertSame( 'ping', $contexts[0]['method'] );
		$this->assertNull( $contexts[1]['method'] );
		$this->assertSame( '10.0.1.6', $contexts[1]['ip'] );
	}

	public function testOmittedLoggerDefaultsWithoutError(): void {
		// No explicit logger passed — must fall back to LoggerFactory
		// rather than fatal on a missing required argument.
		$handler = $this->newHandler( [ 'McpRateLimit' => 0 ] );
		$response = $this->executeHandler(
			$handler,
			$this->newRequest(),
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.1.2' )
		);
		$this->assertSame( 200, $response->getStatusCode() );
	}
}
