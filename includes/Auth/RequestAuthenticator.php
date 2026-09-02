<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Auth;

use Config;
use MediaWiki\Extension\Mcp\Rest\VerboseErrorReason;
use MediaWiki\Permissions\Authority;
use MediaWiki\User\UserFactory;

/**
 * Resolves the effective Authority for an MCP request from its Authorization
 * header — Route B (PLAN.md §5): a single shared-secret bearer token mapped
 * to one configured service-account Authority. Route A (no header) passes
 * the caller's ordinary session Authority through unchanged.
 *
 * A failure result means the header was present but invalid — the caller
 * (McpPostHandler) must reject the request with 401, not silently fall back
 * to anonymous, so a misconfigured or expired token is visible rather than
 * quietly downgrading to a read-only session.
 */
final class RequestAuthenticator {

	private Config $config;
	private UserFactory $userFactory;

	public function __construct( Config $config, UserFactory $userFactory ) {
		$this->config = $config;
		$this->userFactory = $userFactory;
	}

	public function authenticate( ?string $authorizationHeader, Authority $fallback ): AuthenticationOutcome {
		$configuredToken = $this->config->get( 'McpBearerToken' );
		if ( !is_string( $configuredToken ) || $configuredToken === '' ) {
			// Route B not configured: bearer auth is off, ignore any header.
			return AuthenticationOutcome::success( $fallback, false );
		}

		if ( $authorizationHeader === null || $authorizationHeader === '' ) {
			return AuthenticationOutcome::success( $fallback, false );
		}

		if ( !preg_match( '/^Bearer\s+(.+)$/i', $authorizationHeader, $matches ) ) {
			return AuthenticationOutcome::failure(
				VerboseErrorReason::ROUTE_B_MALFORMED_HEADER,
				'Authorization header did not match the expected "Bearer <token>" format.'
			);
		}

		if ( !hash_equals( $configuredToken, $matches[1] ) ) {
			return AuthenticationOutcome::failure(
				VerboseErrorReason::ROUTE_B_TOKEN_MISMATCH,
				'Bearer token did not match the configured secret.'
			);
		}

		$serviceUsername = $this->config->get( 'McpServiceUsername' );
		if ( !is_string( $serviceUsername ) || $serviceUsername === '' ) {
			return AuthenticationOutcome::failure(
				VerboseErrorReason::ROUTE_B_SERVICE_USER_MISCONFIGURED,
				'McpServiceUsername is not configured or does not name a registered account — check LocalSettings.php.'
			);
		}

		$serviceUser = $this->userFactory->newFromName( $serviceUsername );
		if ( $serviceUser === null || !$serviceUser->isRegistered() ) {
			return AuthenticationOutcome::failure(
				VerboseErrorReason::ROUTE_B_SERVICE_USER_MISCONFIGURED,
				'McpServiceUsername is not configured or does not name a registered account — check LocalSettings.php.'
			);
		}

		return AuthenticationOutcome::success( $serviceUser, true );
	}
}
