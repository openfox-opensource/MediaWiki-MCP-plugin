<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Resources;

/**
 * One "contents" entry of an MCP resources/read result.
 */
final class ResourceContent {

	private string $uri;
	private string $mimeType;
	private string $text;

	private function __construct( string $uri, string $mimeType, string $text ) {
		$this->uri = $uri;
		$this->mimeType = $mimeType;
		$this->text = $text;
	}

	public static function text( string $uri, string $mimeType, string $text ): self {
		return new self( $uri, $mimeType, $text );
	}

	public function toArray(): array {
		return [
			'uri' => $this->uri,
			'mimeType' => $this->mimeType,
			'text' => $this->text,
		];
	}
}
