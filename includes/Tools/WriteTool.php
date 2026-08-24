<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

/**
 * Marker interface for tools that write to the wiki. A tool implementing
 * this in addition to Tool is refused by ToolsCallMethod unless the
 * requesting Authority is registered (never anonymous) — see PLAN.md §5.
 * Carries no methods: it exists purely so ToolsCallMethod can gate on
 * `instanceof WriteTool` without every read tool needing to declare a
 * "false" write flag.
 */
interface WriteTool {
}
