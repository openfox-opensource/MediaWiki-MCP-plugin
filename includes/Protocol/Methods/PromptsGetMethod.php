<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Protocol\Methods;

use MediaWiki\Extension\Mcp\Prompts\PromptRegistry;
use MediaWiki\Extension\Mcp\Protocol\ErrorCode;
use MediaWiki\Extension\Mcp\Protocol\RpcException;
use MediaWiki\Permissions\Authority;

/** Handles "prompts/get": validates required arguments, then renders messages. */
final class PromptsGetMethod {

	private PromptRegistry $promptRegistry;

	public function __construct( PromptRegistry $promptRegistry ) {
		$this->promptRegistry = $promptRegistry;
	}

	public function handle( array $params, Authority $authority ): array {
		$name = $params['name'] ?? null;
		if ( !is_string( $name ) || $name === '' || !$this->promptRegistry->has( $name ) ) {
			throw new RpcException(
				ErrorCode::INVALID_PARAMS,
				'Unknown prompt: ' . ( is_string( $name ) ? $name : '(missing)' )
			);
		}
		$prompt = $this->promptRegistry->get( $name );

		$arguments = $params['arguments'] ?? [];
		if ( !is_array( $arguments ) ) {
			throw new RpcException( ErrorCode::INVALID_PARAMS, '"arguments" must be an object.' );
		}

		foreach ( $prompt->getArguments() as $argSpec ) {
			if ( ( $argSpec['required'] ?? false ) && !array_key_exists( $argSpec['name'], $arguments ) ) {
				throw new RpcException(
					ErrorCode::INVALID_PARAMS,
					'Missing required argument "' . $argSpec['name'] . '" for prompt "' . $name . '".'
				);
			}
		}

		return [
			'description' => $prompt->getDescription(),
			'messages' => $prompt->getMessages( $arguments ),
		];
	}
}
