<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Protocol\Methods;

use MediaWiki\Permissions\Authority;

/**
 * Handles the "initialize" method: the MCP handshake. Statelessness matches
 * PHP-FPM exactly (see PLAN.md) — no session or capability negotiation is
 * persisted between requests.
 */
final class InitializeMethod {

	private string $negotiatedProtocolVersion;

	public function __construct( string $negotiatedProtocolVersion ) {
		$this->negotiatedProtocolVersion = $negotiatedProtocolVersion;
	}

	public function handle( array $params, Authority $authority ): array {
		return [
			'protocolVersion' => $this->negotiatedProtocolVersion,
			'capabilities' => [
				'tools' => [ 'listChanged' => false ],
			],
			'serverInfo' => [
				'name' => 'mediawiki-mcp',
				'version' => '0.1.0',
			],
		];
	}
}
