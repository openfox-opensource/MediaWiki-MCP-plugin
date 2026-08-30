<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Resources;

use MediaWiki\Permissions\Authority;

/**
 * The set of ResourceProviders this server exposes, dispatched by URI
 * scheme for resources/read. Only one provider (WikiPageResourceProvider)
 * supports resources/list — skills are discovered via skills/list instead
 * (see the Phase 5 design spec) — so list() delegates to whichever
 * registered provider is listable, or returns an empty page if none is.
 */
final class ResourceRegistry {

	/** @var ResourceProvider[] */
	private array $providers = [];

	private ?WikiPageResourceProvider $listableProvider = null;

	public function register( ResourceProvider $provider ): void {
		$this->providers[] = $provider;
		if ( $provider instanceof WikiPageResourceProvider ) {
			$this->listableProvider = $provider;
		}
	}

	public function read( string $uri, Authority $authority ): ?ResourceContent {
		foreach ( $this->providers as $provider ) {
			if ( $provider->supportsUri( $uri ) ) {
				return $provider->read( $uri, $authority );
			}
		}
		return null;
	}

	/** @return array{resources: array[], nextCursor: string|null} */
	public function list( int $limit, ?int $afterPageId, Authority $authority ): array {
		if ( $this->listableProvider === null ) {
			return [ 'resources' => [], 'nextCursor' => null ];
		}
		return $this->listableProvider->list( $limit, $afterPageId, $authority );
	}
}
