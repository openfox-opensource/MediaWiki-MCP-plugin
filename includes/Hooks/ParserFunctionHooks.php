<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Hooks;

use MediaWiki\Extension\Mcp\Resources\ResourceFilterParser;
use MediaWiki\Hook\ParserFirstCallInitHook;
use Parser;

/**
 * Registers {{#mcpresource:TagName}} — the wiki-editable mechanism a page
 * uses to opt into $wgMcpResourceFilters' tag matching (Phase 5 design spec
 * §3.3). TagName defaults to ResourceFilterParser::DEFAULT_TAG when omitted.
 */
final class ParserFunctionHooks implements ParserFirstCallInitHook {

	/**
	 * @param Parser $parser
	 */
	public function onParserFirstCallInit( $parser ) {
		$parser->setFunctionHook( 'mcpresource', [ self::class, 'render' ] );
	}

	/**
	 * @param Parser $parser
	 * @param string $tag Tag name from the parser function's argument;
	 *   empty when the invocation omits it.
	 * @return string Always the empty string — this parser function has no
	 *   visible wikitext output, only the page-property side effect.
	 */
	public static function render( Parser $parser, string $tag = '' ): string {
		$tag = $tag !== '' ? $tag : ResourceFilterParser::DEFAULT_TAG;
		// setPageProperty() deprecated non-string values in MW 1.42; this
		// property's value is never read (WikiPageResourceProvider only
		// checks pp_propname presence — see its tag-filter query), so
		// setNumericPageProperty() is the closest supported replacement
		// that still yields the int 1 stored by page_props.pp_value.
		$parser->getOutput()->setNumericPageProperty( ResourceFilterParser::tagPagePropName( $tag ), 1 );
		return '';
	}
}
