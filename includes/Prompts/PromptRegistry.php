<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Prompts;

/** The set of prompts this server exposes. Mirrors Tools\ToolRegistry. */
final class PromptRegistry {

	/** @var array<string, Prompt> */
	private array $prompts = [];

	public function register( Prompt $prompt ): void {
		$this->prompts[$prompt->getName()] = $prompt;
	}

	public function has( string $name ): bool {
		return isset( $this->prompts[$name] );
	}

	public function get( string $name ): Prompt {
		if ( !isset( $this->prompts[$name] ) ) {
			throw new \OutOfBoundsException( "Unknown prompt: $name" );
		}
		return $this->prompts[$name];
	}

	/** @return Prompt[] */
	public function list(): array {
		return array_values( $this->prompts );
	}
}
