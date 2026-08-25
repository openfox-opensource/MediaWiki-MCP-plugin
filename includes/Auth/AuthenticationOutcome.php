<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Auth;

use MediaWiki\Permissions\Authority;

/**
 * The result of resolving a request's Authority via either Route B
 * (RequestAuthenticator) or Route C (McpPostHandler::resolveOAuthAuthority()).
 * Mirrors Tools\ToolResult's success/error factory pattern: a private
 * constructor plus named factories, since "authority XOR failure reason" is
 * a genuine sum type, not something a single nullable return value can
 * carry cleanly once a failure needs to distinguish *why*.
 */
final class AuthenticationOutcome {

	private ?Authority $authority;
	private ?int $failureReason;
	private ?string $failureDetail;

	private function __construct( ?Authority $authority, ?int $failureReason, ?string $failureDetail ) {
		$this->authority = $authority;
		$this->failureReason = $failureReason;
		$this->failureDetail = $failureDetail;
	}

	public static function success( Authority $authority ): self {
		return new self( $authority, null, null );
	}

	public static function failure( int $reasonCode, ?string $detail = null ): self {
		return new self( null, $reasonCode, $detail );
	}

	public function getAuthority(): ?Authority {
		return $this->authority;
	}

	public function getFailureReason(): ?int {
		return $this->failureReason;
	}

	public function getFailureDetail(): ?string {
		return $this->failureDetail;
	}
}
