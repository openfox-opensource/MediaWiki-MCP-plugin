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
	private string $serverVersion;

	public function __construct( string $negotiatedProtocolVersion, string $serverVersion ) {
		$this->negotiatedProtocolVersion = $negotiatedProtocolVersion;
		$this->serverVersion = $serverVersion;
	}

	public function handle( array $params, Authority $authority ): array {
		return [
			'protocolVersion' => $this->negotiatedProtocolVersion,
			'capabilities' => [
				'tools' => [ 'listChanged' => false ],
				'resources' => [ 'listChanged' => false, 'subscribe' => false ],
				'prompts' => [ 'listChanged' => false ],
				'extensions' => [
					'io.modelcontextprotocol/skills' => [ 'directoryRead' => false ],
				],
			],
			'serverInfo' => [
				'name' => 'mediawiki-mcp',
				'version' => $this->serverVersion,
			],
			'instructions' => 'This server exposes a MediaWiki wiki over MCP. Call skills/list for '
				. 'detailed best-practice guides on using these tools well (search before fetching, '
				. 'editing large pages efficiently, write-tool safety checks, and more).',
		];
	}
}
