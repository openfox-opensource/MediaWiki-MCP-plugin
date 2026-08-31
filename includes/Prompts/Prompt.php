<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Prompts;

/**
 * One reusable MCP prompt template. Mirrors Tools\Tool's shape. Unlike a
 * Tool, a Prompt never touches Authority — it returns static instruction
 * text; the tools it instructs the model to call still enforce permissions
 * normally when actually invoked (Phase 5 design spec §3.5).
 */
interface Prompt {

	/** Prompt name as exposed over MCP. */
	public function getName(): string;

	/** Human-readable description shown to the client in prompts/list. */
	public function getDescription(): string;

	/** @return array[] List of {name, description, required} argument specs. */
	public function getArguments(): array;

	/**
	 * @param array $arguments Decoded "arguments" object from prompts/get.
	 *   Required arguments (per getArguments()) are already validated
	 *   present by the time this is called.
	 * @return array[] List of {role, content: {type, text}} PromptMessage objects.
	 */
	public function getMessages( array $arguments ): array;
}
