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
 *
 * $isExplicitlyAuthenticated distinguishes a caller who presented a real
 * credential (Route B's shared token, Route C's OAuth grant) from Route
 * A's ambient/cookie-session fallback — see ToolsCallMethod's WriteTool
 * gate, the one place this matters: an ambient session must never be
 * enough to authorize a write, only to read (PLAN.md §5's original
 * intent for Route A).
 */
final class AuthenticationOutcome {

	private ?Authority $authority;
	private bool $isExplicitlyAuthenticated;
	private ?int $failureReason;
	private ?string $failureDetail;

	private function __construct(
		?Authority $authority,
		bool $isExplicitlyAuthenticated,
		?int $failureReason,
		?string $failureDetail
	) {
		$this->authority = $authority;
		$this->isExplicitlyAuthenticated = $isExplicitlyAuthenticated;
		$this->failureReason = $failureReason;
		$this->failureDetail = $failureDetail;
	}

	public static function success( Authority $authority, bool $isExplicitlyAuthenticated ): self {
		return new self( $authority, $isExplicitlyAuthenticated, null, null );
	}

	public static function failure( int $reasonCode, ?string $detail = null ): self {
		return new self( null, false, $reasonCode, $detail );
	}

	public function getAuthority(): ?Authority {
		return $this->authority;
	}

	public function isExplicitlyAuthenticated(): bool {
		return $this->isExplicitlyAuthenticated;
	}

	public function getFailureReason(): ?int {
		return $this->failureReason;
	}

	public function getFailureDetail(): ?string {
		return $this->failureDetail;
	}
}
