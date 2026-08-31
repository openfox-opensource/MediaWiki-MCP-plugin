<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Protocol\Methods;

use MediaWiki\Extension\Mcp\Prompts\PromptRegistry;
use MediaWiki\Permissions\Authority;

/** Handles "prompts/list". No pagination — the prompt set is small and fixed. */
final class PromptsListMethod {

	private PromptRegistry $promptRegistry;

	public function __construct( PromptRegistry $promptRegistry ) {
		$this->promptRegistry = $promptRegistry;
	}

	public function handle( array $params, Authority $authority ): array {
		$prompts = [];
		foreach ( $this->promptRegistry->list() as $prompt ) {
			$prompts[] = [
				'name' => $prompt->getName(),
				'description' => $prompt->getDescription(),
				'arguments' => $prompt->getArguments(),
			];
		}
		return [ 'prompts' => $prompts ];
	}
}
