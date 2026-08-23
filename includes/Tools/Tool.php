<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Permissions\Authority;

/**
 * One MCP tool. Implementations run as the requesting Authority and must
 * respect its permission checks — no tool bypasses them.
 *
 * A tool never throws for a domain-level failure (page not found, bad
 * argument, permission denied): it returns ToolResult::error() instead, so
 * the dispatcher can report a successful tools/call with isError: true, per
 * the MCP spec. Only truly unexpected exceptions propagate, and even those
 * are caught and converted by the tools/call method handler before they
 * reach the client.
 */
interface Tool {

	/** Tool name as exposed over MCP. Must be <= 64 characters. */
	public function getName(): string;

	/** Human-readable description shown to the model in tools/list. */
	public function getDescription(): string;

	/** JSON Schema (object) describing the tool's arguments. */
	public function getInputSchema(): array;

	/**
	 * @param array $arguments Decoded "arguments" object from tools/call.
	 * @param Authority $authority The requesting user; every permission
	 *   check and read must go through this.
	 */
	public function execute( array $arguments, Authority $authority ): ToolResult;
}
