<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Rest;

use LogicException;
use MediaWiki\Config\HashConfig;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\Extension\Mcp\Auth\RequestAuthenticator;
use MediaWiki\Extension\Mcp\Rest\McpPostHandler;
use MediaWiki\Extension\Mcp\Tools\Tool;
use MediaWiki\Extension\Mcp\Tools\ToolRegistry;
use MediaWiki\Permissions\RateLimiter;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Rest\RequestData;
use MediaWiki\Tests\Rest\Handler\HandlerTestTrait;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserGroupManager;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;
use Psr\Log\LoggerInterface;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\WRStats\BagOStuffStatsStore;
use Wikimedia\WRStats\WRStatsFactory;

require_once __DIR__ . '/OAuthSessionProviderFixture.php';

/**
 * @covers \MediaWiki\Extension\Mcp\Rest\McpPostHandler
 */
class McpPostHandlerTest extends MediaWikiUnitTestCase {

	use HandlerTestTrait;

	/**
	 * WikiPageResourceProvider builds its filter WHERE clause eagerly in its
	 * constructor (called from McpPostHandler::buildResourceRegistry() on
	 * every execute()), which needs a few IDatabase methods to return real
	 * strings — a bare IConnectionProvider mock auto-generates an
	 * IReadableDatabase stub that doesn't satisfy IDatabase's type hint.
	 */
	private function newConnectionProviderMock(): IConnectionProvider {
		$dbr = $this->createMock( IDatabase::class );
		$dbr->method( 'tableName' )->willReturn( 'page_props' );
		$dbr->method( 'makeList' )->willReturn( '' );

		$connectionProvider = $this->createMock( IConnectionProvider::class );
		$connectionProvider->method( 'getReplicaDatabase' )->willReturn( $dbr );
		return $connectionProvider;
	}

	/**
	 * A real core RateLimiter with $wgRateLimits['mcp']['ip-all'] = [ $max, $window ].
	 * A max of 0 leaves MCP unlimited, as when the action is not configured.
	 */
	private function newRateLimiter( int $max, int $window, HashBagOStuff $cache ): RateLimiter {
		return new RateLimiter(
			new ServiceOptions( RateLimiter::CONSTRUCTOR_OPTIONS, [
				'RateLimits' => $max > 0 ? [ 'mcp' => [ 'ip-all' => [ $max, $window ] ] ] : [],
				'RateLimitsExcludedIPs' => [],
			] ),
			new WRStatsFactory( new BagOStuffStatsStore( $cache ) ),
			null,
			$this->createMock( UserFactory::class ),
			$this->createMock( UserGroupManager::class ),
			$this->createHookContainer()
		);
	}

	private function newHandler(
		array $configOverrides = [],
		?HashBagOStuff $cache = null,
		?LoggerInterface $logger = null,
		?RequestAuthenticator $requestAuthenticator = null,
		// Defaults to false, not null: null would fall through to the real
		// ExtensionRegistry::getInstance()->isLoaded('OAuth') check, which
		// MediaWikiUnitTestCase deliberately disables for unit tests
		// (ExtensionRegistry::disableForTest()) and throws. Tests that need
		// Route C behaviour pass true explicitly.
		bool $oauthExtensionLoaded = false,
		// Same reasoning as $oauthExtensionLoaded above: a non-null default
		// avoids the real ExtensionRegistry::getAllThings() lookup.
		string $serverVersion = '0.0.0-test'
	): McpPostHandler {
		$config = new HashConfig( $configOverrides + [
			'McpAllowedOrigins' => [],
			'TestRateLimit' => 3,
			'TestRateLimitWindow' => 60,
			'McpBearerToken' => '',
			'McpServiceUsername' => '',
			'McpVerboseErrors' => false,
			'McpGetPageDefaultMaxBytes' => 20000,
			'McpGetPageMaxBytesCeiling' => 100000,
			'McpEditSummarySignature' => 'via MCP',
			'McpResourceFilters' => [ 'MCP Resource' ],
		] );

		return new McpPostHandler(
			$this->createMock( \MediaWiki\Revision\RevisionLookup::class ),
			$this->createMock( \SearchEngineFactory::class ),
			$this->createMock( \MediaWiki\Title\TitleFactory::class ),
			$config,
			$this->createMock( \MediaWiki\Title\NamespaceInfo::class ),
			$this->createMock( \MediaWiki\Cache\BacklinkCacheFactory::class ),
			$this->createMock( \MediaWiki\Page\MovePageFactory::class ),
			$this->createMock( \MediaWiki\Parser\ParserFactory::class ),
			$this->createMock( \RepoGroup::class ),
			$this->createMock( \MediaWiki\Page\DeletePageFactory::class ),
			$this->createMock( \MediaWiki\Page\UndeletePageFactory::class ),
			$this->newConnectionProviderMock(),
			$this->newRateLimiter(
				$config->get( 'TestRateLimit' ),
				$config->get( 'TestRateLimitWindow' ),
				$cache ?? new HashBagOStuff()
			),
			$this->createMock( \MediaWiki\Page\WikiPageFactory::class ),
			$requestAuthenticator ?? new RequestAuthenticator( $config, $this->createMock( UserFactory::class ) ),
			$this->createMock( \MediaWiki\Search\TitleMatcher::class ),
			$logger,
			$oauthExtensionLoaded,
			$serverVersion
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

	private function newRequest( array $headers = [] ): RequestData {
		return new RequestData( [
			'method' => 'POST',
			'headers' => $headers + [ 'Content-Type' => 'application/json' ],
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

	private function newOAuthSession( string $ip, bool $resolvesToRealUser ) {
		$fauxRequest = new FauxRequest();
		$fauxRequest->setIP( $ip );

		// Built directly rather than via $this->getSession(true): PHPUnit
		// resolves multiple same-method stubs on first-match-wins, not
		// last-configured, so re-stubbing getProvider() after getSession()
		// already stubbed it would silently keep returning getSession()'s
		// generic SessionProviderInterface mock instead of the OAuth one.
		$session = $this->createMock( \MediaWiki\Session\Session::class );
		$session->method( 'getSessionId' )->willReturn( new \MediaWiki\Session\SessionId( 'test' ) );
		$session->method( 'isPersistent' )->willReturn( true );
		$session->method( 'getRequest' )->willReturn( $fauxRequest );
		$session->method( 'getProvider' )->willReturn(
			$this->createMock( \MediaWiki\Extension\OAuth\SessionProvider::class )
		);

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

		// The 4th call — which must reuse the same IP and cache as the first
		// three to observe the trip — returns the 429 directly (not thrown)
		// so a "no-store" header can be attached to it.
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
		$this->assertSame( 429, $response->getStatusCode() );
		$this->assertSame( 'no-store', $response->getHeaderLine( 'Cache-Control' ) );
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
				$this->newHandler( [ 'TestRateLimit' => 0 ], $cache ),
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
				'TestRateLimit' => 0,
				'TestRateLimitWindow' => 60,
				'McpBearerToken' => '',
				'McpServiceUsername' => '',
				'McpVerboseErrors' => false,
				'McpGetPageDefaultMaxBytes' => 20000,
				'McpGetPageMaxBytesCeiling' => 100000,
				'McpEditSummarySignature' => 'via MCP',
				'McpResourceFilters' => [ 'MCP Resource' ],
			] ),
			$this->createMock( \MediaWiki\Title\NamespaceInfo::class ),
			$this->createMock( \MediaWiki\Cache\BacklinkCacheFactory::class ),
			$this->createMock( \MediaWiki\Page\MovePageFactory::class ),
			$this->createMock( \MediaWiki\Parser\ParserFactory::class ),
			$this->createMock( \RepoGroup::class ),
			$this->createMock( \MediaWiki\Page\DeletePageFactory::class ),
			$this->createMock( \MediaWiki\Page\UndeletePageFactory::class ),
			$this->newConnectionProviderMock(),
			$this->newRateLimiter( 0, 60, new HashBagOStuff() ),
			$this->createMock( \MediaWiki\Page\WikiPageFactory::class ),
			new RequestAuthenticator(
				new HashConfig( [ 'McpBearerToken' => '', 'McpServiceUsername' => '' ] ),
				$this->createMock( UserFactory::class )
			),
			$this->createMock( \MediaWiki\Search\TitleMatcher::class ),
			$logger,
			false,
			'0.0.0-test'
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
				'TestRateLimit' => 0,
				'TestRateLimitWindow' => 60,
				'McpBearerToken' => '',
				'McpServiceUsername' => '',
				'McpVerboseErrors' => false,
				'McpGetPageDefaultMaxBytes' => 20000,
				'McpGetPageMaxBytesCeiling' => 100000,
				'McpEditSummarySignature' => 'via MCP',
			] ),
			$this->createMock( \MediaWiki\Title\NamespaceInfo::class ),
			$this->createMock( \MediaWiki\Cache\BacklinkCacheFactory::class ),
			$this->createMock( \MediaWiki\Page\MovePageFactory::class ),
			$this->createMock( \MediaWiki\Parser\ParserFactory::class ),
			$this->createMock( \RepoGroup::class ),
			$this->createMock( \MediaWiki\Page\DeletePageFactory::class ),
			$this->createMock( \MediaWiki\Page\UndeletePageFactory::class ),
			$this->createMock( IConnectionProvider::class ),
			$this->newRateLimiter( 0, 60, new HashBagOStuff() ),
			$this->createMock( \MediaWiki\Page\WikiPageFactory::class ),
			new RequestAuthenticator(
				new HashConfig( [ 'McpBearerToken' => '', 'McpServiceUsername' => '' ] ),
				$this->createMock( UserFactory::class )
			),
			$this->createMock( \MediaWiki\Search\TitleMatcher::class ),
			$logger,
			false,
			'0.0.0-test'
		);

		// McpPostHandler::MAX_BODY_BYTES is 262144; one byte over trips the
		// 413 rejection.
		$oversizedRequest = new RequestData( [
			'method' => 'POST',
			'headers' => [ 'Content-Type' => 'application/json' ],
			'bodyContents' => str_repeat( 'a', 262145 ),
		] );

		$response = $this->executeHandler(
			$handler,
			$oversizedRequest,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.1.3' )
		);
		$this->assertSame( 413, $response->getStatusCode() );
		$this->assertSame( 'no-store', $response->getHeaderLine( 'Cache-Control' ) );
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

		$response = $this->executeHandler(
			$this->newHandler( [ 'TestRateLimit' => 0 ], null, $this->newCapturingLogger( $contexts ) ),
			$request,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.1.4' )
		);

		$this->assertSame( 400, $response->getStatusCode() );
		$this->assertSame( 'no-store', $response->getHeaderLine( 'Cache-Control' ) );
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

		$response = $this->executeHandler(
			$this->newHandler( [ 'TestRateLimit' => 0 ], null, $this->newCapturingLogger( $contexts ) ),
			$request,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.1.5' )
		);

		$this->assertSame( 403, $response->getStatusCode() );
		$this->assertSame( 'no-store', $response->getHeaderLine( 'Cache-Control' ) );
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
		// the limiter and must still be logged before the 429 is returned.
		$response = null;
		for ( $i = 0; $i < 2; $i++ ) {
			$response = $this->executeHandler(
				$this->newHandler(
					[ 'TestRateLimit' => 1 ],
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
		}

		$this->assertSame( 429, $response->getStatusCode() );
		$this->assertSame( 'no-store', $response->getHeaderLine( 'Cache-Control' ) );
		$this->assertCount( 2, $contexts );
		$this->assertSame( 'ping', $contexts[0]['method'] );
		$this->assertNull( $contexts[1]['method'] );
		$this->assertSame( '10.0.1.6', $contexts[1]['ip'] );
	}

	public function testOmittedLoggerDefaultsWithoutError(): void {
		// No explicit logger passed — must fall back to LoggerFactory
		// rather than fatal on a missing required argument.
		$handler = $this->newHandler( [ 'TestRateLimit' => 0 ] );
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

	public function testValidBearerTokenReachesDispatcherAsServiceUser(): void {
		$serviceUser = $this->createMock( \MediaWiki\User\User::class );
		$serviceUser->method( 'isRegistered' )->willReturn( true );
		$userFactory = $this->createMock( UserFactory::class );
		$userFactory->method( 'newFromName' )->with( 'McpBot' )->willReturn( $serviceUser );

		$config = new HashConfig( [
			'McpAllowedOrigins' => [],
			'TestRateLimit' => 0,
			'TestRateLimitWindow' => 60,
			'McpBearerToken' => 'secret-token',
			'McpServiceUsername' => 'McpBot',
		] );
		$authenticator = new RequestAuthenticator( $config, $userFactory );

		$request = new RequestData( [
			'method' => 'POST',
			'headers' => [
				'Content-Type' => 'application/json',
				'Authorization' => 'Bearer secret-token',
			],
			'bodyContents' => json_encode( [ 'jsonrpc' => '2.0', 'method' => 'ping', 'id' => 1 ] ),
		] );

		$response = $this->executeHandler(
			$this->newHandler(
				[ 'McpBearerToken' => 'secret-token', 'McpServiceUsername' => 'McpBot' ],
				null,
				null,
				$authenticator
			),
			$request,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.2.1' )
		);

		$this->assertSame( 200, $response->getStatusCode() );
	}

	public function testInvalidBearerTokenIsRejectedWith401(): void {
		$config = new HashConfig( [
			'McpAllowedOrigins' => [],
			'TestRateLimit' => 0,
			'TestRateLimitWindow' => 60,
			'McpBearerToken' => 'secret-token',
			'McpServiceUsername' => 'McpBot',
		] );
		$authenticator = new RequestAuthenticator( $config, $this->createMock( UserFactory::class ) );

		$request = new RequestData( [
			'method' => 'POST',
			'headers' => [
				'Content-Type' => 'application/json',
				'Authorization' => 'Bearer wrong-token',
			],
			'bodyContents' => json_encode( [ 'jsonrpc' => '2.0', 'method' => 'ping', 'id' => 1 ] ),
		] );

		$response = $this->executeHandler(
			$this->newHandler(
				[ 'McpBearerToken' => 'secret-token', 'McpServiceUsername' => 'McpBot' ],
				null,
				null,
				$authenticator
			),
			$request,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.2.2' )
		);

		$this->assertSame( 401, $response->getStatusCode() );
		$this->assertSame( 'Bearer realm="mcp"', $response->getHeaderLine( 'WWW-Authenticate' ) );
		$this->assertSame( 'no-store', $response->getHeaderLine( 'Cache-Control' ) );
	}

	public function testDisallowedOriginMessageStaysPlainWhenVerboseIsOff(): void {
		$request = new RequestData( [
			'method' => 'POST',
			'headers' => [
				'Content-Type' => 'application/json',
				'Origin' => 'https://not-allowed.example',
			],
			'bodyContents' => json_encode( [ 'jsonrpc' => '2.0', 'method' => 'ping', 'id' => 1 ] ),
		] );

		$response = $this->executeHandler(
			$this->newHandler( [ 'TestRateLimit' => 0, 'McpVerboseErrors' => false ] ),
			$request,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.3.1' )
		);

		$body = json_decode( (string)$response->getBody(), true );
		$this->assertSame( 'Origin not allowed', $body['message'] );
	}

	public function testDisallowedOriginMessageIncludesReasonWhenVerboseIsOn(): void {
		$request = new RequestData( [
			'method' => 'POST',
			'headers' => [
				'Content-Type' => 'application/json',
				'Origin' => 'https://not-allowed.example',
			],
			'bodyContents' => json_encode( [ 'jsonrpc' => '2.0', 'method' => 'ping', 'id' => 1 ] ),
		] );

		$response = $this->executeHandler(
			$this->newHandler( [ 'TestRateLimit' => 0, 'McpVerboseErrors' => true ] ),
			$request,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.3.2' )
		);

		$body = json_decode( (string)$response->getBody(), true );
		$this->assertSame(
			"Origin not allowed (#1) Origin 'https://not-allowed.example' is not in the configured allowlist.",
			$body['message']
		);
	}

	public function testRateLimitedMessageIncludesReasonWhenVerboseIsOn(): void {
		$cache = new HashBagOStuff();
		$session = $this->newSessionFromIp( '10.0.3.3' );
		$authority = new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );
		$handler = $this->newHandler( [ 'TestRateLimit' => 1, 'McpVerboseErrors' => true ], $cache );

		$this->executeHandler( $handler, $this->newRequest(), [], [], [], [], $authority, $session );
		$response = $this->executeHandler(
			$this->newHandler( [ 'TestRateLimit' => 1, 'McpVerboseErrors' => true ], $cache ),
			$this->newRequest(),
			[],
			[],
			[],
			[],
			$authority,
			$session
		);

		$body = json_decode( (string)$response->getBody(), true );
		$this->assertSame(
			'Too many requests (#2) Rate limit exceeded for this IP. See $wgRateLimits[\'mcp\'].',
			$body['message']
		);
	}

	public function testOversizedRequestMessageIncludesReasonWhenVerboseIsOn(): void {
		$oversizedRequest = new RequestData( [
			'method' => 'POST',
			'headers' => [ 'Content-Type' => 'application/json' ],
			'bodyContents' => str_repeat( 'a', 262145 ),
		] );

		$response = $this->executeHandler(
			$this->newHandler( [ 'TestRateLimit' => 0, 'McpVerboseErrors' => true ] ),
			$oversizedRequest,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.3.4' )
		);

		$body = json_decode( (string)$response->getBody(), true );
		$this->assertSame(
			'Request body too large (#3) Request body was 262145 bytes; limit is 262144 bytes.',
			$body['message']
		);
	}

	public function testAuthenticationFailedMessageIsRouteAgnosticAndVerboseAddsReason(): void {
		$config = new HashConfig( [
			'McpAllowedOrigins' => [],
			'TestRateLimit' => 0,
			'TestRateLimitWindow' => 60,
			'McpBearerToken' => 'secret-token',
			'McpServiceUsername' => 'McpBot',
			'McpVerboseErrors' => true,
		] );
		$authenticator = new RequestAuthenticator( $config, $this->createMock( UserFactory::class ) );

		$request = new RequestData( [
			'method' => 'POST',
			'headers' => [
				'Content-Type' => 'application/json',
				'Authorization' => 'Bearer wrong-token',
			],
			'bodyContents' => json_encode( [ 'jsonrpc' => '2.0', 'method' => 'ping', 'id' => 1 ] ),
		] );

		$response = $this->executeHandler(
			$this->newHandler(
				[
					'McpBearerToken' => 'secret-token',
					'McpServiceUsername' => 'McpBot',
					'McpVerboseErrors' => true,
				],
				null,
				null,
				$authenticator
			),
			$request,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.3.5' )
		);

		$this->assertSame( 401, $response->getStatusCode() );
		$this->assertSame( 'Bearer realm="mcp"', $response->getHeaderLine( 'WWW-Authenticate' ) );
		$body = json_decode( (string)$response->getBody(), true );
		$this->assertSame(
			'Authentication failed. (#9) Bearer token did not match the configured secret.',
			$body['message']
		);
	}

	public function testParseErrorMessageStaysPlainWhenVerboseIsOff(): void {
		$request = new RequestData( [
			'method' => 'POST',
			'headers' => [ 'Content-Type' => 'application/json' ],
			'bodyContents' => 'not json',
		] );

		$response = $this->executeHandler(
			$this->newHandler( [ 'TestRateLimit' => 0, 'McpVerboseErrors' => false ] ),
			$request,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.3.6' )
		);

		$body = json_decode( (string)$response->getBody(), true );
		$this->assertStringStartsWith( 'Parse error: ', $body['error']['message'] );
		$this->assertStringNotContainsString( '(#4)', $body['error']['message'] );
	}

	public function testParseErrorMessageIncludesReasonTagWhenVerboseIsOn(): void {
		$request = new RequestData( [
			'method' => 'POST',
			'headers' => [ 'Content-Type' => 'application/json' ],
			'bodyContents' => 'not json',
		] );

		$response = $this->executeHandler(
			$this->newHandler( [ 'TestRateLimit' => 0, 'McpVerboseErrors' => true ] ),
			$request,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.3.7' )
		);

		$body = json_decode( (string)$response->getBody(), true );
		$this->assertStringContainsString( ' (#4)', $body['error']['message'] );
	}

	public function testBatchRequestMessageIncludesReasonTagWhenVerboseIsOn(): void {
		$request = new RequestData( [
			'method' => 'POST',
			'headers' => [ 'Content-Type' => 'application/json' ],
			'bodyContents' => '[]',
		] );

		$response = $this->executeHandler(
			$this->newHandler( [ 'TestRateLimit' => 0, 'McpVerboseErrors' => true ] ),
			$request,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.3.8' )
		);

		$body = json_decode( (string)$response->getBody(), true );
		$this->assertSame( 'Batch requests are not supported (#5)', $body['error']['message'] );
	}

	public function testOAuthLoadedWithRealAuthorityIsUsedDirectly(): void {
		$realUser = new SimpleAuthority( new UserIdentityValue( 5, 'RealOAuthUser' ), [ 'read' ] );

		$response = $this->executeHandler(
			$this->newHandler( [ 'TestRateLimit' => 0 ], null, null, null, true ),
			$this->newRequest(),
			[],
			[],
			[],
			[],
			$realUser,
			$this->newOAuthSession( '10.0.4.1', true )
		);

		$this->assertSame( 200, $response->getStatusCode() );
	}

	public function testOAuthLoadedWithAnonymousResultReturns401WithResourceMetadata(): void {
		$anonymous = new SimpleAuthority( new UserIdentityValue( 0, '127.0.0.1' ), [] );

		$response = $this->executeHandler(
			$this->newHandler(
				[
					'TestRateLimit' => 0,
					'McpVerboseErrors' => true,
					'CanonicalServer' => 'https://wiki.example',
					'ScriptPath' => '',
					'RestPath' => '/rest.php',
				],
				null,
				null,
				null,
				true
			),
			$this->newRequest(),
			[],
			[],
			[],
			[],
			$anonymous,
			$this->newOAuthSession( '10.0.4.2', false )
		);

		$this->assertSame( 401, $response->getStatusCode() );
		$this->assertSame(
			'Bearer realm="mcp", resource_metadata="https://wiki.example'
				. '/rest.php/.well-known/oauth-protected-resource"',
			$response->getHeaderLine( 'WWW-Authenticate' )
		);
		$body = json_decode( (string)$response->getBody(), true );
		$this->assertSame(
			'Authentication failed. (#11) OAuth token invalid, expired, or unrecognized.',
			$body['message']
		);
	}

	public function testOAuthLoadedButNoOAuthSessionStaysAnonymousRouteA(): void {
		// OAuth is loaded, but this particular request never went through
		// OAuth's SessionProvider at all (e.g. no Authorization header) —
		// must behave exactly like ordinary Route A, not 401.
		$anonymous = new SimpleAuthority( new UserIdentityValue( 0, '127.0.0.1' ), [] );

		$response = $this->executeHandler(
			$this->newHandler( [ 'TestRateLimit' => 0 ], null, null, null, true ),
			$this->newRequest(),
			[],
			[],
			[],
			[],
			$anonymous,
			$this->newSessionFromIp( '10.0.4.3' )
		);

		$this->assertSame( 200, $response->getStatusCode() );
	}

	public function testRejectedBearerCannotUseAmbientSession(): void {
		$response = $this->executeHandler(
			$this->newHandler( [
				'TestRateLimit' => 0,
				'CanonicalServer' => 'https://wiki.example',
				'RestPath' => '/w/rest.php',
			], null, null, null, true ),
			$this->newRequest( [ 'Authorization' => 'Bearer rejected' ] ),
			[], [], [], [],
			new SimpleAuthority( new UserIdentityValue( 5, 'BrowserUser' ), [ 'read' ] ),
			$this->newSessionFromIp( '10.0.4.4' )
		);

		$this->assertSame( 401, $response->getStatusCode() );
	}

	public function testOAuthNotLoadedFallsBackToRouteB(): void {
		// oauthExtensionLoaded explicitly false, and no bearer token
		// configured — must behave exactly like today's Route A.
		$response = $this->executeHandler(
			$this->newHandler( [ 'TestRateLimit' => 0 ], null, null, null, false ),
			$this->newRequest(),
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.4.4' )
		);

		$this->assertSame( 200, $response->getStatusCode() );
	}

	public function testInitializeReportsTheConfiguredServerVersionNotAHardcodedOne(): void {
		$request = new RequestData( [
			'method' => 'POST',
			'headers' => [ 'Content-Type' => 'application/json' ],
			'bodyContents' => json_encode( [ 'jsonrpc' => '2.0', 'method' => 'initialize', 'id' => 1 ] ),
		] );

		$response = $this->executeHandler(
			$this->newHandler( [ 'TestRateLimit' => 0 ], null, null, null, false, '7.8.9' ),
			$request,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.5.3' )
		);

		$this->assertSame( 200, $response->getStatusCode() );
		$body = json_decode( (string)$response->getBody(), true );
		$this->assertSame( '7.8.9', $body['result']['serverInfo']['version'] );
	}

	public function testEditSummarySignatureConfigFlowsThroughToWriteToolSchemas(): void {
		$request = new RequestData( [
			'method' => 'POST',
			'headers' => [ 'Content-Type' => 'application/json' ],
			'bodyContents' => json_encode( [ 'jsonrpc' => '2.0', 'method' => 'tools/list', 'id' => 1 ] ),
		] );

		$response = $this->executeHandler(
			$this->newHandler( [ 'TestRateLimit' => 0, 'McpEditSummarySignature' => 'via Claude' ] ),
			$request,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.5.4' )
		);

		$body = json_decode( (string)$response->getBody(), true );
		$byName = [];
		foreach ( $body['result']['tools'] as $tool ) {
			$byName[$tool['name']] = $tool;
		}

		$this->assertStringContainsString(
			'Defaults to "Created via Claude" if omitted.',
			$byName['create-page']['inputSchema']['properties']['summary']['description']
		);
		$this->assertStringContainsString(
			'Defaults to "Deleted via Claude" if omitted.',
			$byName['delete-page']['inputSchema']['properties']['reason']['description']
		);
	}

	public function testToolsListReturnsExactlyTwentyFourTools(): void {
		$request = new RequestData( [
			'method' => 'POST',
			'headers' => [ 'Content-Type' => 'application/json' ],
			'bodyContents' => json_encode( [ 'jsonrpc' => '2.0', 'method' => 'tools/list', 'id' => 1 ] ),
		] );

		$response = $this->executeHandler(
			$this->newHandler( [ 'TestRateLimit' => 0 ] ),
			$request,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.5.1' )
		);

		$this->assertSame( 200, $response->getStatusCode() );
		$body = json_decode( (string)$response->getBody(), true );
		$this->assertCount( 24, $body['result']['tools'] );
	}

	public function testAmbientSessionCannotCallWriteToolEvenWhenRegistered(): void {
		// The actual CSRF fix, exercised through the full HTTP handler
		// stack: an ordinary registered user's cookie session, with no
		// bearer token and no OAuth, must not be able to call a write
		// tool — only reads. See PLAN.md §5 and this project's Phase 6
		// design spec §3.1.
		$session = $this->newSessionFromIp( '10.0.4.5' );
		$registered = new SimpleAuthority( new UserIdentityValue( 7, 'RegisteredNoToken' ), [] );

		$request = new RequestData( [
			'method' => 'POST',
			'headers' => [ 'Content-Type' => 'application/json' ],
			'bodyContents' => json_encode( [
				'jsonrpc' => '2.0',
				'method' => 'tools/call',
				'id' => 1,
				'params' => [ 'name' => 'create-page', 'arguments' => [ 'title' => 'X', 'content' => 'Y' ] ],
			] ),
		] );

		$response = $this->executeHandler(
			$this->newHandler( [ 'TestRateLimit' => 0 ] ),
			$request,
			[],
			[],
			[],
			[],
			$registered,
			$session
		);

		$this->assertSame( 200, $response->getStatusCode() );
		$body = json_decode( (string)$response->getBody(), true );
		$this->assertTrue( $body['result']['isError'] );
		$this->assertStringContainsString( 'authentication', $body['result']['content'][0]['text'] );

		// The other half of the spec's requirement: the identical Authority
		// (same ambient session, same registered-but-ambient user, no bearer
		// token, no OAuth) must still succeed against a read-only tool — the
		// gate rejects by tool type, not by penalizing the ambient session
		// wholesale.
		$readOnlyRequest = new RequestData( [
			'method' => 'POST',
			'headers' => [ 'Content-Type' => 'application/json' ],
			'bodyContents' => json_encode( [
				'jsonrpc' => '2.0',
				'method' => 'tools/call',
				'id' => 2,
				'params' => [ 'name' => 'whoami', 'arguments' => [] ],
			] ),
		] );

		$readOnlyResponse = $this->executeHandler(
			$this->newHandler( [ 'TestRateLimit' => 0 ] ),
			$readOnlyRequest,
			[],
			[],
			[],
			[],
			$registered,
			$session
		);

		$this->assertSame( 200, $readOnlyResponse->getStatusCode() );
		$readOnlyBody = json_decode( (string)$readOnlyResponse->getBody(), true );
		$this->assertFalse( $readOnlyBody['result']['isError'] );
		// Just enough to prove this succeeded as the same registered user
		// (not an anonymous fallback) — WhoamiTool's exact response wording
		// is WhoamiToolTest's job, not this CSRF-gate test's.
		$this->assertStringContainsString(
			'RegisteredNoToken',
			$readOnlyBody['result']['content'][0]['text']
		);
	}

	public function testExplicitRouteBAuthenticationCanReachAWriteTool(): void {
		// The other half of the fix: Route B's real, explicit bearer
		// token must still work exactly as before — this doesn't get
		// past the gate only to fail on the write itself (services are
		// bare mocks here), it proves the gate itself let it through.
		$session = $this->newSessionFromIp( '10.0.4.6' );
		$serviceUser = $this->createMock( \MediaWiki\User\User::class );
		$serviceUser->method( 'isRegistered' )->willReturn( true );
		$userFactory = $this->createMock( UserFactory::class );
		$userFactory->method( 'newFromName' )->willReturn( $serviceUser );
		$requestAuthenticator = new RequestAuthenticator(
			new HashConfig( [ 'McpBearerToken' => 'secret', 'McpServiceUsername' => 'McpBot' ] ),
			$userFactory
		);

		$request = new RequestData( [
			'method' => 'POST',
			'headers' => [
				'Content-Type' => 'application/json',
				'Authorization' => 'Bearer secret',
			],
			'bodyContents' => json_encode( [
				'jsonrpc' => '2.0',
				'method' => 'tools/call',
				'id' => 1,
				'params' => [ 'name' => 'create-page', 'arguments' => [ 'title' => 'X', 'content' => 'Y' ] ],
			] ),
		] );

		$response = $this->executeHandler(
			$this->newHandler( [ 'TestRateLimit' => 0 ], null, null, $requestAuthenticator ),
			$request,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'AmbientAnon' ), [] ),
			$session
		);

		$body = json_decode( (string)$response->getBody(), true );
		$this->assertStringNotContainsString( 'requires authentication', $body['result']['content'][0]['text'] );
	}

	public function testToolsListAnnotatesEveryToolWithReadOnlyAndOpenWorldHints(): void {
		$request = new RequestData( [
			'method' => 'POST',
			'headers' => [ 'Content-Type' => 'application/json' ],
			'bodyContents' => json_encode( [ 'jsonrpc' => '2.0', 'method' => 'tools/list', 'id' => 1 ] ),
		] );

		$response = $this->executeHandler(
			$this->newHandler( [ 'TestRateLimit' => 0 ] ),
			$request,
			[],
			[],
			[],
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ),
			$this->newSessionFromIp( '10.0.5.2' )
		);

		$body = json_decode( (string)$response->getBody(), true );
		$byName = [];
		foreach ( $body['result']['tools'] as $tool ) {
			$byName[$tool['name']] = $tool['annotations'];
			// Every tool declares readOnlyHint and openWorldHint...
			$this->assertArrayHasKey( 'readOnlyHint', $tool['annotations'] );
			$this->assertArrayHasKey( 'openWorldHint', $tool['annotations'] );
			// ...but destructiveHint/idempotentHint only make sense for write tools.
			$this->assertSame(
				!$tool['annotations']['readOnlyHint'],
				array_key_exists( 'destructiveHint', $tool['annotations'] )
			);
		}

		$this->assertTrue( $byName['get-page']['readOnlyHint'] );
		$this->assertFalse( $byName['delete-page']['readOnlyHint'] );
		$this->assertTrue( $byName['delete-page']['destructiveHint'] );
		$this->assertFalse( $byName['create-page']['destructiveHint'] );
		$this->assertFalse( $byName['upload-file']['destructiveHint'] );
		$this->assertTrue( $byName['upload-file-from-url']['openWorldHint'] );
		$this->assertFalse( $byName['get-page']['openWorldHint'] );
	}

	private function newRpcRequest( string $method, ?string $authorization = null ): RequestData {
		$headers = [ 'Content-Type' => 'application/json' ];
		if ( $authorization !== null ) {
			$headers['Authorization'] = $authorization;
		}
		return new RequestData( [
			'method' => 'POST',
			'headers' => $headers,
			'bodyContents' => json_encode( [ 'jsonrpc' => '2.0', 'method' => $method, 'id' => 1 ] ),
		] );
	}

	private function newFixtureRegistry(): ToolRegistry {
		$tool = $this->createMock( Tool::class );
		$tool->method( 'getName' )->willReturn( 'fixture-tool' );
		$tool->method( 'getDescription' )->willReturn( 'Fixture.' );
		$tool->method( 'getInputSchema' )->willReturn( [ 'type' => 'object' ] );
		$registry = new ToolRegistry();
		$registry->register( $tool );
		return $registry;
	}

	private function executeWithHooks(
		string $method,
		array $hooks,
		string $ip,
		?string $authorization = null,
		?SimpleAuthority $authority = null,
		bool $oauthExtensionLoaded = false
	) {
		$response = $this->executeHandler(
			$this->newHandler(
				[ 'TestRateLimit' => 0, 'CanonicalServer' => 'https://wiki.example', 'RestPath' => '/w/rest.php' ],
				null, null, null, $oauthExtensionLoaded
			),
			$this->newRpcRequest( $method, $authorization ),
			[],
			$hooks,
			[],
			[],
			$authority ?? new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [ 'read' ] ),
			$this->newSessionFromIp( $ip )
		);
		return [
			$response->getStatusCode(),
			json_decode( (string)$response->getBody(), true ),
			$response->getHeaderLine( 'WWW-Authenticate' ),
		];
	}

	public function testIsolatedToolsHookCanDeny(): void {
		$seen = [];
		[ $status ] = $this->executeWithHooks( 'tools/list', [
			'McpResolveIsolatedTools' => static function ( $authorization, &$tools ) use ( &$seen ) {
				$seen[] = $authorization;
				return false;
			},
		], '10.0.9.1', 'Bearer abc' );
		$this->assertSame( 401, $status );
		$this->assertSame( [ 'Bearer abc' ], $seen );
	}

	public function testIsolatedToolsHookServesToolsOnly(): void {
		$registry = $this->newFixtureRegistry();
		$hooks = [
			'McpResolveIsolatedTools' => static function ( $authorization, &$tools ) use ( $registry ) {
				$tools = $registry;
				return true;
			},
			'McpAuthorizeRequest' => static function () {
				throw new LogicException( 'Isolated requests skip authorization' );
			},
		];
		[ $status, $body ] = $this->executeWithHooks( 'tools/list', $hooks, '10.0.9.2' );
		$this->assertSame( 200, $status );
		$this->assertSame( [ 'fixture-tool' ], array_column( $body['result']['tools'], 'name' ) );

		[ , $body ] = $this->executeWithHooks( 'resources/list', $hooks, '10.0.9.2' );
		$this->assertSame( -32601, $body['error']['code'] );
		[ , $body ] = $this->executeWithHooks( 'initialize', $hooks, '10.0.9.2' );
		$this->assertSame( [ 'tools' ], array_keys( $body['result']['capabilities'] ) );
	}

	public function testAuthorizeHookCanDenyOrRestrict(): void {
		$deny = [ 'McpAuthorizeRequest' => static fn () => false ];
		[ $status, , $header ] = $this->executeWithHooks( 'tools/list', $deny, '10.0.9.3' );
		$this->assertSame( 401, $status, 'an anonymous caller is asked to authenticate' );
		$this->assertSame( 'Bearer realm="mcp"', $header );

		[ $status, , $header ] = $this->executeWithHooks( 'tools/list', $deny, '10.0.9.3', null, null, true );
		$this->assertSame( 401, $status );
		$this->assertSame( 'Bearer realm="mcp", resource_metadata="https://wiki.example/w/rest.php'
			. '/.well-known/oauth-protected-resource"', $header, 'starts the OAuth flow' );

		[ $status ] = $this->executeWithHooks( 'tools/list', $deny, '10.0.9.3', null,
			new SimpleAuthority( new UserIdentityValue( 5, 'Reader' ), [ 'read' ] ) );
		$this->assertSame( 403, $status, 'a logged-in caller is refused' );

		$registry = $this->newFixtureRegistry();
		[ , $body ] = $this->executeWithHooks( 'tools/list', [
			'McpAuthorizeRequest' => static function ( $authority, &$tools ) use ( $registry ) {
				$tools = $registry;
				return true;
			},
		], '10.0.9.3' );
		$this->assertSame( [ 'fixture-tool' ], array_column( $body['result']['tools'], 'name' ) );
	}

	public function testRegisterToolsHookReplacesTheRegistry(): void {
		$registry = $this->newFixtureRegistry();
		[ , $body ] = $this->executeWithHooks( 'tools/list', [
			'McpRegisterTools' => static function ( &$tools ) use ( $registry ) {
				$tools = $registry;
			},
		], '10.0.9.4' );
		$this->assertSame( [ 'fixture-tool' ], array_column( $body['result']['tools'], 'name' ) );
	}

	public function testAuthorizeHookSeesTheCallersRegistry(): void {
		$seen = [];
		$fixture = $this->newFixtureRegistry()->get( 'fixture-tool' );
		[ , $body ] = $this->executeWithHooks( 'tools/list', [
			'McpRegisterTools' => static function ( &$tools, $authority ) use ( &$seen, $fixture ) {
				$seen[] = $authority->getUser()->getName();
				$tools->register( $fixture );
			},
			'McpAuthorizeRequest' => static function ( $authority, &$tools, $registry ) {
				$tools = new ToolRegistry();
				$tools->register( $registry->get( 'fixture-tool' ) );
				return true;
			},
		], '10.0.9.5', null, new SimpleAuthority( new UserIdentityValue( 7, 'Editor' ), [ 'read' ] ) );
		$this->assertSame( [ 'Editor' ], $seen );
		$this->assertSame( [ 'fixture-tool' ], array_column( $body['result']['tools'], 'name' ) );
	}
}
