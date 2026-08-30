<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

/**
 * The result of a tools/call, per the MCP spec's CallToolResult shape:
 * a list of content blocks plus an isError flag. A domain-level failure
 * (page not found, bad argument) is still a *successful* JSON-RPC response
 * with isError: true — never a JSON-RPC error.
 */
final class ToolResult {

	/** @var array[] */
	private array $content;
	private bool $isError;

	private function __construct( array $content, bool $isError ) {
		$this->content = $content;
		$this->isError = $isError;
	}

	public static function text( string $text ): self {
		return new self( [ [ 'type' => 'text', 'text' => $text ] ], false );
	}

	public static function error( string $message ): self {
		return new self( [ [ 'type' => 'text', 'text' => $message ] ], true );
	}

	public static function image( string $base64Data, string $mimeType ): self {
		return new self( [ [ 'type' => 'image', 'data' => $base64Data, 'mimeType' => $mimeType ] ], false );
	}

	public function toArray(): array {
		return [
			'content' => $this->content,
			'isError' => $this->isError,
		];
	}
}
