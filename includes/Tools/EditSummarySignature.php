<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

/**
 * The "(via MCP)"-style tag every write tool appends to a caller-supplied
 * edit summary/reason, and builds its own default summary/reason around
 * when none is supplied — configurable via $wgMcpEditSummarySignature so an
 * operator can change or brand it (e.g. "via Claude"), or disable it
 * entirely with an empty string.
 */
final class EditSummarySignature {

	private string $signature;

	public function __construct( string $signature ) {
		$this->signature = trim( $signature );
	}

	/**
	 * Appends the signature to a caller-supplied summary/reason, e.g.
	 * "Fixed typo" -> "Fixed typo (via MCP)". Returns $summary unchanged
	 * if the signature is disabled (empty).
	 */
	public function append( string $summary ): string {
		return $this->signature === '' ? $summary : "$summary ({$this->signature})";
	}

	/**
	 * Builds this tool's own default summary/reason from a verb, e.g.
	 * "Created" -> "Created via MCP". Returns just $verb if the signature
	 * is disabled (empty).
	 */
	public function defaultFor( string $verb ): string {
		return $this->signature === '' ? $verb : "$verb {$this->signature}";
	}

	/**
	 * The "Defaults to ... if omitted." sentence a tool's schema
	 * description embeds for its summary/reason parameter, kept truthful
	 * when the signature is configured away from the "via MCP" default.
	 */
	public function describeDefault( string $verb ): string {
		return 'Defaults to "' . $this->defaultFor( $verb ) . '" if omitted.';
	}
}
