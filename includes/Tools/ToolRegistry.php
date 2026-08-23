<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

/**
 * The set of tools this server exposes. One dispatcher-facing lookup point,
 * rather than a switch statement — see AGENTS.md's "prefer many small tool
 * classes" style rule.
 */
final class ToolRegistry {

	/** @var array<string, Tool> */
	private array $tools = [];

	public function register( Tool $tool ): void {
		$this->tools[$tool->getName()] = $tool;
	}

	public function has( string $name ): bool {
		return isset( $this->tools[$name] );
	}

	public function get( string $name ): Tool {
		if ( !isset( $this->tools[$name] ) ) {
			throw new \OutOfBoundsException( "Unknown tool: $name" );
		}
		return $this->tools[$name];
	}

	/** @return Tool[] */
	public function list(): array {
		return array_values( $this->tools );
	}
}
