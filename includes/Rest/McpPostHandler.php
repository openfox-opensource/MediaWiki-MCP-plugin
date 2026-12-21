<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Rest;

use Config;
use MediaWiki\Cache\BacklinkCacheFactory;
use MediaWiki\Extension\Mcp\Auth\AuthenticationOutcome;
use MediaWiki\Extension\Mcp\Auth\RequestAuthenticator;
use MediaWiki\Extension\Mcp\Hooks\HookRunner;
use MediaWiki\Extension\Mcp\Prompts\PromptRegistry;
use MediaWiki\Extension\Mcp\Prompts\ResearchTopicPrompt;
use MediaWiki\Extension\Mcp\Prompts\SummarizePagePrompt;
use MediaWiki\Extension\Mcp\Protocol\Dispatcher;
use MediaWiki\Extension\Mcp\Protocol\ErrorCode;
use MediaWiki\Extension\Mcp\Protocol\ProtocolVersion;
use MediaWiki\Extension\Mcp\Protocol\RpcException;
use MediaWiki\Extension\Mcp\Resources\ResourceRegistry;
use MediaWiki\Extension\Mcp\Resources\WikiPageResourceProvider;
use MediaWiki\Extension\Mcp\Skills\SkillRegistry;
use MediaWiki\Extension\Mcp\Skills\SkillResourceProvider;
use MediaWiki\Extension\Mcp\Tools\ComparePagesTool;
use MediaWiki\Extension\Mcp\Tools\CreatePageTool;
use MediaWiki\Extension\Mcp\Tools\DeletePageTool;
use MediaWiki\Extension\Mcp\Tools\EditSummarySignature;
use MediaWiki\Extension\Mcp\Tools\GetCategoryMembersTool;
use MediaWiki\Extension\Mcp\Tools\GetFileDataTool;
use MediaWiki\Extension\Mcp\Tools\GetFileTool;
use MediaWiki\Extension\Mcp\Tools\GetLinksHereTool;
use MediaWiki\Extension\Mcp\Tools\GetPageHistoryTool;
use MediaWiki\Extension\Mcp\Tools\GetPagesTool;
use MediaWiki\Extension\Mcp\Tools\GetPageTool;
use MediaWiki\Extension\Mcp\Tools\GetRecentChangesTool;
use MediaWiki\Extension\Mcp\Tools\GetRevisionTool;
use MediaWiki\Extension\Mcp\Tools\GetSiteInfoTool;
use MediaWiki\Extension\Mcp\Tools\MovePageTool;
use MediaWiki\Extension\Mcp\Tools\ParseWikitextTool;
use MediaWiki\Extension\Mcp\Tools\SearchPageByPrefixTool;
use MediaWiki\Extension\Mcp\Tools\SearchPageTool;
use MediaWiki\Extension\Mcp\Tools\ToolRegistry;
use MediaWiki\Extension\Mcp\Tools\UndeletePageTool;
use MediaWiki\Extension\Mcp\Tools\UpdateFileFromUrlTool;
use MediaWiki\Extension\Mcp\Tools\UpdateFileTool;
use MediaWiki\Extension\Mcp\Tools\UpdatePageTool;
use MediaWiki\Extension\Mcp\Tools\UploadFileFromUrlTool;
use MediaWiki\Extension\Mcp\Tools\UploadFileTool;
use MediaWiki\Extension\Mcp\Tools\WhoamiTool;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\Page\DeletePageFactory;
use MediaWiki\Page\MovePageFactory;
use MediaWiki\Page\UndeletePageFactory;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\Parser\ParserFactory;
use MediaWiki\Permissions\Authority;
use MediaWiki\Permissions\RateLimiter;
use MediaWiki\Permissions\RateLimitSubject;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Rest\Handler;
use MediaWiki\Rest\HttpException;
use MediaWiki\Rest\RequestInterface;
use MediaWiki\Rest\Response;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Search\TitleMatcher;
use MediaWiki\Title\NamespaceInfo;
use MediaWiki\Title\TitleFactory;
use MediaWiki\User\UserIdentityValue;
use Psr\Log\LoggerInterface;
use RepoGroup;
use SearchEngineFactory;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * The MCP Streamable HTTP endpoint: POST /mcp/v0. One JSON-RPC request in,
 * one JSON-RPC response out — see AGENTS.md's hard constraints. GET on this
 * path is handled automatically by MediaWiki's REST router, which returns
 * 405 when a path has routes registered for other methods but not the one
 * requested.
 */
final class McpPostHandler extends Handler {
	public const ISOLATED_TOOLS_HOOK = 'McpResolveIsolatedTools';
	public const AUTHORIZATION_HOOK = 'McpAuthorizeRequest';

	/** The $wgRateLimits action for MCP requests. */
	public const RATE_LIMIT_ACTION = 'mcp';

	/** Safety cap on request bodies, well under the host's post_max_size. */
	private const MAX_BODY_BYTES = 262144;

	private RevisionLookup $revisionLookup;
	private SearchEngineFactory $searchEngineFactory;
	private TitleFactory $titleFactory;
	private Config $config;
	private NamespaceInfo $namespaceInfo;
	private BacklinkCacheFactory $backlinkCacheFactory;
	private MovePageFactory $movePageFactory;
	private ParserFactory $parserFactory;
	private RepoGroup $repoGroup;
	private DeletePageFactory $deletePageFactory;
	private UndeletePageFactory $undeletePageFactory;
	private IConnectionProvider $connectionProvider;
	private RateLimiter $rateLimiter;
	private WikiPageFactory $wikiPageFactory;
	private RequestAuthenticator $requestAuthenticator;
	private TitleMatcher $titleMatcher;
	private LoggerInterface $logger;
	private bool $oauthExtensionLoaded;
	private string $serverVersion;
	private ?SkillRegistry $skillRegistry = null;

	public function __construct(
		RevisionLookup $revisionLookup,
		SearchEngineFactory $searchEngineFactory,
		TitleFactory $titleFactory,
		Config $config,
		NamespaceInfo $namespaceInfo,
		BacklinkCacheFactory $backlinkCacheFactory,
		MovePageFactory $movePageFactory,
		ParserFactory $parserFactory,
		RepoGroup $repoGroup,
		DeletePageFactory $deletePageFactory,
		UndeletePageFactory $undeletePageFactory,
		IConnectionProvider $connectionProvider,
		RateLimiter $rateLimiter,
		WikiPageFactory $wikiPageFactory,
		RequestAuthenticator $requestAuthenticator,
		TitleMatcher $titleMatcher,
		?LoggerInterface $logger = null,
		?bool $oauthExtensionLoaded = null,
		?string $serverVersion = null
	) {
		$this->revisionLookup = $revisionLookup;
		$this->searchEngineFactory = $searchEngineFactory;
		$this->titleFactory = $titleFactory;
		$this->config = $config;
		$this->namespaceInfo = $namespaceInfo;
		$this->backlinkCacheFactory = $backlinkCacheFactory;
		$this->movePageFactory = $movePageFactory;
		$this->parserFactory = $parserFactory;
		$this->repoGroup = $repoGroup;
		$this->deletePageFactory = $deletePageFactory;
		$this->undeletePageFactory = $undeletePageFactory;
		$this->connectionProvider = $connectionProvider;
		$this->rateLimiter = $rateLimiter;
		$this->wikiPageFactory = $wikiPageFactory;
		$this->requestAuthenticator = $requestAuthenticator;
		$this->titleMatcher = $titleMatcher;
		$this->logger = $logger ?? LoggerFactory::getInstance( 'Mcp' );
		$this->oauthExtensionLoaded = $oauthExtensionLoaded
			?? ExtensionRegistry::getInstance()->isLoaded( 'OAuth' );
		$this->serverVersion = $serverVersion
			?? ( ExtensionRegistry::getInstance()->getAllThings()['Mcp']['version'] ?? 'unknown' );
	}

	public function needsReadAccess(): bool {
		// The endpoint itself is public (Route A, see PLAN.md); each tool
		// checks the requesting Authority's permissions on the specific
		// page(s) it touches.
		return false;
	}

	public function getSupportedRequestTypes(): array {
		return [ 'application/json' ];
	}

	/**
	 * MediaWiki parses application/json bodies before execute() runs, which
	 * mangles polymorphic JSON-RPC payloads (see AGENTS.md). Disable that
	 * and read the raw body ourselves below.
	 */
	public function parseBodyData( RequestInterface $request ): ?array {
		return null;
	}

	/**
	 * Handles one JSON-RPC request: origin, rate limit, authentication, then dispatch.
	 *
	 * @return Response
	 */
	public function execute() {
		$startTime = microtime( true );

		// Resolved up front so that every exit point below — including the
		// two that reject before the body is even read — can be logged with
		// the caller's IP.
		$clientIp = $this->getSession()->getRequest()->getIP();

		$origin = $this->getRequest()->getHeaderLine( 'Origin' );
		if ( $origin !== '' && !$this->isAllowedOrigin( $origin ) ) {
			$this->logRequest( null, null, null, $clientIp, $startTime );
			return $this->httpErrorResponse(
				403,
				'Origin not allowed',
				VerboseErrorReason::ORIGIN_REJECTED,
				"Origin '$origin' is not in the configured allowlist."
			);
		}

		if ( $this->isRateLimited( $clientIp ) ) {
			$this->logRequest( null, null, null, $clientIp, $startTime );
			return $this->httpErrorResponse(
				429,
				'Too many requests',
				VerboseErrorReason::RATE_LIMITED,
				'Rate limit exceeded for this IP. See $wgRateLimits[\'' . self::RATE_LIMIT_ACTION . '\'].'
			);
		}

		$rawBody = $this->getRequest()->getBody()->getContents();
		if ( strlen( $rawBody ) > self::MAX_BODY_BYTES ) {
			$this->logRequest( null, null, null, $clientIp, $startTime );
			return $this->httpErrorResponse(
				413,
				'Request body too large',
				VerboseErrorReason::BODY_TOO_LARGE,
				'Request body was ' . strlen( $rawBody ) . ' bytes; limit is ' . self::MAX_BODY_BYTES . ' bytes.'
			);
		}

		try {
			$decoded = $this->decodeBody( $rawBody );
		} catch ( RpcException $e ) {
			$this->logRequest( null, null, null, $clientIp, $startTime );
			return $this->rpcErrorResponse( $e, null );
		}

		$id = $decoded['id'] ?? null;
		$method = is_string( $decoded['method'] ?? null ) ? $decoded['method'] : null;
		$toolName = null;
		if ( $method === 'tools/call' && is_array( $decoded['params'] ?? null )
			&& is_string( $decoded['params']['name'] ?? null )
		) {
			$toolName = $decoded['params']['name'];
		}

		// The MCP-Protocol-Version header applies to requests *after* the
		// initialize handshake — a client can't know the negotiated version
		// before that response comes back. "initialize" itself negotiates
		// from its own request body instead and never hard-fails (see
		// ProtocolVersion::negotiateForInitialize). Kept as the one place
		// protocol-version behaviour lives (AGENTS.md).
		//
		// Only the logging wrapper below is new: negotiate() throws a 400 on
		// an unsupported header, which must be logged like every other exit.
		try {
			if ( ( $decoded['method'] ?? null ) === 'initialize' ) {
				$initializeParams = $decoded['params'] ?? [];
				$requestedVersion = is_array( $initializeParams )
					? ( $initializeParams['protocolVersion'] ?? null )
					: null;
				$protocolVersion = ProtocolVersion::negotiateForInitialize(
					is_string( $requestedVersion ) ? $requestedVersion : null
				);
			} else {
				$protocolVersion = ProtocolVersion::negotiate(
					$this->getRequest()->getHeaderLine( 'MCP-Protocol-Version' ) ?: null
				);
			}
		} catch ( HttpException $e ) {
			$this->logRequest( $method, $toolName, null, $clientIp, $startTime );
			return $this->httpErrorResponse(
				(int)$e->getCode(),
				$e->getMessage(),
				VerboseErrorReason::UNSUPPORTED_PROTOCOL_VERSION
			);
		}

		$header = $this->getRequest()->getHeaderLine( 'Authorization' );
		$bearerHeader = $header === '' ? null : $header;
		$isolated = null;
		$tools = null;
		if ( $this->getMcpHookRunner()->onMcpResolveIsolatedTools( $bearerHeader, $isolated ) === false ) {
			$this->logRequest( $method, $toolName, null, $clientIp, $startTime );
			$response = $this->httpErrorResponse( 401, 'Authentication failed.' );
			$response->setHeader( 'WWW-Authenticate', 'Bearer realm="mcp"' );
			return $response;
		}
		if ( $isolated !== null ) {
			$authority = $this->getAuthority();
			$isExplicitlyAuthenticated = false;
		} else {
			$outcome = $this->oauthExtensionLoaded
				? $this->resolveOAuthAuthority( $bearerHeader )
				: $this->requestAuthenticator->authenticate( $bearerHeader, $this->getAuthority() );
			if ( $outcome->getAuthority() === null ) {
				$this->logRequest( $method, $toolName, null, $clientIp, $startTime );
				return $this->authenticationRequiredResponse(
					'Authentication failed.',
					$outcome->getFailureReason(),
					$outcome->getFailureDetail()
				);
			}
			$authority = $outcome->getAuthority();
			$tools = $this->buildToolRegistry( $authority );
			if ( $this->getMcpHookRunner()->onMcpAuthorizeRequest( $authority, $isolated, $tools ) === false ) {
				$this->logRequest( $method, $toolName, null, $clientIp, $startTime );
				// An anonymous caller may be allowed after logging in, so point
				// MCP clients at authentication rather than refusing outright.
				return $authority->isRegistered()
					? $this->httpErrorResponse( 403, 'Access denied.' )
					: $this->authenticationRequiredResponse( 'Authentication required.' );
			}
			$isExplicitlyAuthenticated = $outcome->isExplicitlyAuthenticated();
		}

		try {
			$dispatcher = new Dispatcher(
				$isolated ?? $tools,
				$this->buildResourceRegistry(),
				$this->buildSkillRegistry(),
				$this->buildPromptRegistry(),
				$protocolVersion,
				$this->serverVersion,
				$isolated !== null
			);
			$result = $dispatcher->dispatch( $decoded, $authority, $isExplicitlyAuthenticated );
		} catch ( RpcException $e ) {
			$this->logRequest( $method, $toolName, null, $clientIp, $startTime );
			return $this->rpcErrorResponse( $e, $id );
		}

		if ( $result === null ) {
			// Notification, or a response/notification sent by the client.
			$this->logRequest( $method, $toolName, null, $clientIp, $startTime );
			$response = $this->getResponseFactory()->create();
			$response->setStatus( 202 );
			$response->setHeader( 'Cache-Control', 'no-store' );
			return $response;
		}

		$toolResult = is_array( $result['result'] ?? null ) ? $result['result'] : null;
		$isError = is_bool( $toolResult['isError'] ?? null ) ? $toolResult['isError'] : null;
		$this->logRequest( $method, $toolName, $isError, $clientIp, $startTime );

		$response = $this->getResponseFactory()->createJson( [ 'jsonrpc' => '2.0' ] + $result );
		$response->setHeader( 'Cache-Control', 'no-store' );
		return $response;
	}

	private function logRequest(
		?string $method,
		?string $tool,
		?bool $isError,
		string $ip,
		float $startTime
	): void {
		$this->logger->info( 'MCP request', [
			'method' => $method,
			'tool' => $tool,
			'isError' => $isError,
			'ip' => $ip,
			'durationMs' => (int)round( ( microtime( true ) - $startTime ) * 1000 ),
		] );
	}

	private function rpcErrorResponse( RpcException $e, mixed $id ): Response {
		$response = $this->getResponseFactory()->createJson(
			[ 'jsonrpc' => '2.0' ] + $e->toResponseArray( $id )
		);
		$response->setHeader( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Builds an HTTP error response the same shape the framework would have
	 * produced for a thrown HttpException (see ResponseFactory::createFromException()),
	 * but returned directly rather than thrown, so a "no-store" header can be
	 * attached — every MCP response must carry it (AGENTS.md), including
	 * rejections, and the router's own exception-to-response conversion never
	 * adds it.
	 */
	private function httpErrorResponse(
		int $code,
		string $message,
		?int $reasonCode = null,
		?string $detail = null
	): Response {
		if ( $reasonCode !== null && $this->config->get( 'McpVerboseErrors' ) ) {
			$message .= VerboseErrorReason::format( $reasonCode, $detail );
		}
		$response = $this->getResponseFactory()->createHttpError( $code, [ 'message' => $message ] );
		$response->setHeader( 'Cache-Control', 'no-store' );
		return $response;
	}

	private function decodeBody( string $rawBody ): array {
		$verbose = (bool)$this->config->get( 'McpVerboseErrors' );

		if ( $rawBody === '' ) {
			throw new RpcException(
				ErrorCode::PARSE_ERROR,
				'Empty request body' . ( $verbose ? VerboseErrorReason::format( VerboseErrorReason::PARSE_ERROR ) : '' )
			);
		}

		$decoded = json_decode( $rawBody, true );
		if ( json_last_error() !== JSON_ERROR_NONE ) {
			throw new RpcException(
				ErrorCode::PARSE_ERROR,
				'Parse error: ' . json_last_error_msg()
					. ( $verbose ? VerboseErrorReason::format( VerboseErrorReason::PARSE_ERROR ) : '' )
			);
		}

		// json_decode(..., true) can't tell a JSON object from a JSON array
		// once both decode to a PHP array — `{}` and `[]` are indistinguishable
		// via array_is_list(). Check the top-level shape without the assoc
		// flag instead, so an empty object isn't misclassified as a batch.
		if ( is_array( json_decode( $rawBody ) ) ) {
			// Batching was removed in MCP 2025-06-18 (see PLAN.md §4).
			throw new RpcException(
				ErrorCode::INVALID_REQUEST,
				'Batch requests are not supported'
					. ( $verbose ? VerboseErrorReason::format( VerboseErrorReason::INVALID_REQUEST_SHAPE ) : '' )
			);
		}

		if ( !is_array( $decoded ) ) {
			throw new RpcException(
				ErrorCode::INVALID_REQUEST,
				'Request body must be a JSON object'
					. ( $verbose ? VerboseErrorReason::format( VerboseErrorReason::INVALID_REQUEST_SHAPE ) : '' )
			);
		}

		return $decoded;
	}

	/**
	 * Route C: on a wiki with Extension:OAuth loaded, that extension's own
	 * SessionProvider already resolves $this->getAuthority() to the correct
	 * per-user identity before this code runs (or leaves it anonymous, if
	 * no OAuth attempt was made at all — ordinary Route A applies then).
	 * The one case needing explicit handling: OAuth's SessionProvider
	 * engaged (it matches on the mere presence of an Authorization header,
	 * per the spec's root-cause section) but failed to validate the token,
	 * leaving the ambient Authority anonymous — that must 401, not silently
	 * degrade to an anonymous read-only session, matching Route B's
	 * existing behaviour for a bad token.
	 */
	private function resolveOAuthAuthority( ?string $authorization ): AuthenticationOutcome {
		$authority = $this->getAuthority();
		$provider = $this->getSession()->getProvider();

		$isOAuthSession = class_exists( '\MediaWiki\Extension\OAuth\SessionProvider' )
			&& $provider instanceof \MediaWiki\Extension\OAuth\SessionProvider;

		// A rejected bearer credential must never fall back to a browser session
		// or to public access when the OAuth provider declines the request.
		$hasBearer = $authorization !== null && preg_match( '/^\s*Bearer\b/i', $authorization );
		if ( ( $hasBearer && !$isOAuthSession ) || ( $isOAuthSession && !$authority->isRegistered() ) ) {
			return AuthenticationOutcome::failure(
				VerboseErrorReason::ROUTE_C_OAUTH_TOKEN_INVALID,
				'OAuth token invalid, expired, or unrecognized.'
			);
		}

		return AuthenticationOutcome::success( $authority, $isOAuthSession );
	}

	/**
	 * A 401 that tells MCP clients how to authenticate. With Extension:OAuth
	 * it names the protected-resource metadata, which starts the OAuth flow.
	 */
	private function authenticationRequiredResponse(
		string $message,
		?int $reasonCode = null,
		?string $detail = null
	): Response {
		$response = $this->httpErrorResponse( 401, $message, $reasonCode, $detail );
		$wwwAuthenticate = 'Bearer realm="mcp"';
		if ( $this->oauthExtensionLoaded ) {
			$wwwAuthenticate .= ', resource_metadata="'
				. $this->config->get( 'CanonicalServer' ) . $this->config->get( 'RestPath' )
				. '/.well-known/oauth-protected-resource"';
		}
		$response->setHeader( 'WWW-Authenticate', $wwwAuthenticate );
		return $response;
	}

	private function getMcpHookRunner(): HookRunner {
		return new HookRunner( $this->getHookContainer() );
	}

	private function isAllowedOrigin( string $origin ): bool {
		$allowlist = $this->config->get( 'McpAllowedOrigins' );
		return is_array( $allowlist ) && in_array( $origin, $allowlist, true );
	}

	/**
	 * Core rate limiting, before authentication, so the subject is the client IP.
	 * Configure with $wgRateLimits['mcp'], for example 'ip-all' => [ 60, 60 ].
	 */
	private function isRateLimited( string $ip ): bool {
		return $this->rateLimiter->limit(
			new RateLimitSubject( new UserIdentityValue( 0, $ip ), $ip, [] ),
			self::RATE_LIMIT_ACTION
		);
	}

	private function buildToolRegistry( Authority $authority ): ToolRegistry {
		$registry = new ToolRegistry();
		$editSummarySignature = new EditSummarySignature(
			(string)$this->config->get( 'McpEditSummarySignature' )
		);
		$registry->register( new GetPageTool(
			$this->titleFactory,
			$this->revisionLookup,
			(int)$this->config->get( 'McpGetPageDefaultMaxBytes' ),
			(int)$this->config->get( 'McpGetPageMaxBytesCeiling' )
		) );
		$registry->register( new GetPagesTool( $this->titleFactory, $this->revisionLookup ) );
		$registry->register( new SearchPageTool( $this->searchEngineFactory, $this->titleMatcher ) );
		$registry->register( new SearchPageByPrefixTool( $this->searchEngineFactory ) );
		$registry->register( new GetPageHistoryTool( $this->titleFactory, $this->revisionLookup ) );
		$registry->register( new GetRevisionTool( $this->revisionLookup, $this->titleFactory ) );
		$registry->register( new GetCategoryMembersTool( $this->titleFactory, $this->connectionProvider ) );
		$registry->register(
			new CreatePageTool( $this->titleFactory, $this->wikiPageFactory, $editSummarySignature )
		);
		$registry->register(
			new UpdatePageTool(
				$this->titleFactory,
				$this->wikiPageFactory,
				$this->parserFactory,
				$editSummarySignature
			)
		);
		$registry->register( new WhoamiTool() );
		$registry->register( new GetSiteInfoTool( $this->config, $this->namespaceInfo ) );
		$registry->register(
			new GetRecentChangesTool( $this->connectionProvider, $this->titleFactory )
		);
		$registry->register(
			new GetLinksHereTool( $this->titleFactory, $this->backlinkCacheFactory )
		);
		$registry->register(
			new MovePageTool( $this->titleFactory, $this->movePageFactory, $editSummarySignature )
		);
		$registry->register(
			new ComparePagesTool( $this->revisionLookup, $this->titleFactory )
		);
		$registry->register( new ParseWikitextTool( $this->parserFactory, $this->titleFactory ) );
		$registry->register( new UploadFileTool() );
		$registry->register( new UploadFileFromUrlTool() );
		$registry->register( new UpdateFileTool() );
		$registry->register( new UpdateFileFromUrlTool() );
		$registry->register( new GetFileTool( $this->titleFactory, $this->repoGroup ) );
		$registry->register( new GetFileDataTool( $this->titleFactory, $this->repoGroup ) );
		$registry->register(
			new DeletePageTool( $this->titleFactory, $this->deletePageFactory, $editSummarySignature )
		);
		$registry->register(
			new UndeletePageTool( $this->titleFactory, $this->undeletePageFactory, $editSummarySignature )
		);
		$this->getMcpHookRunner()->onMcpRegisterTools( $registry, $authority );
		return $registry;
	}

	private function buildResourceRegistry(): ResourceRegistry {
		$registry = new ResourceRegistry();
		$registry->register( new WikiPageResourceProvider(
			$this->titleFactory,
			$this->revisionLookup,
			$this->connectionProvider,
			$this->namespaceInfo,
			(array)$this->config->get( 'McpResourceFilters' ),
			(int)$this->config->get( 'McpGetPageDefaultMaxBytes' )
		) );
		$registry->register( new SkillResourceProvider( $this->buildSkillRegistry() ) );
		return $registry;
	}

	private function buildSkillRegistry(): SkillRegistry {
		if ( $this->skillRegistry === null ) {
			$this->skillRegistry = new SkillRegistry( __DIR__ . '/../../skills' );
		}
		return $this->skillRegistry;
	}

	private function buildPromptRegistry(): PromptRegistry {
		$registry = new PromptRegistry();
		$registry->register( new SummarizePagePrompt() );
		$registry->register( new ResearchTopicPrompt() );
		return $registry;
	}
}
