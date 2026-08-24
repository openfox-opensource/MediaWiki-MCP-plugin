<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Permissions\Authority;
use SearchEngineFactory;

final class SearchPageTool implements Tool {

	private const DEFAULT_LIMIT = 10;
	private const MAX_LIMIT = 50;

	private SearchEngineFactory $searchEngineFactory;

	public function __construct( SearchEngineFactory $searchEngineFactory ) {
		$this->searchEngineFactory = $searchEngineFactory;
	}

	public function getName(): string {
		return 'search-page';
	}

	public function getDescription(): string {
		return 'Full-text search across the wiki. Returns matching page titles with snippets.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'query' => [
					'type' => 'string',
					'description' => 'Search query.',
				],
				'limit' => [
					'type' => 'integer',
					'minimum' => 1,
					'maximum' => self::MAX_LIMIT,
					'default' => self::DEFAULT_LIMIT,
					'description' => 'Maximum number of results.',
				],
				'offset' => [
					'type' => 'integer',
					'minimum' => 0,
					'default' => 0,
					'description' => 'Result offset, for pagination.',
				],
			],
			'required' => [ 'query' ],
		];
	}

	public function execute( array $arguments, Authority $authority ): ToolResult {
		$query = $arguments['query'] ?? null;
		if ( !is_string( $query ) || $query === '' ) {
			return ToolResult::error( 'A non-empty "query" argument is required.' );
		}

		$limit = $arguments['limit'] ?? self::DEFAULT_LIMIT;
		if ( !is_int( $limit ) || $limit < 1 ) {
			return ToolResult::error( '"limit" must be a positive integer.' );
		}
		$limit = min( $limit, self::MAX_LIMIT );

		$offset = $arguments['offset'] ?? 0;
		if ( !is_int( $offset ) || $offset < 0 ) {
			return ToolResult::error( '"offset" must be a non-negative integer.' );
		}

		$searchEngine = $this->searchEngineFactory->create();
		$searchEngine->setLimitOffset( $limit, $offset );
		$searchEngine->setShowSuggestion( false );

		$matches = $searchEngine->searchText( $query );
		// searchText() can return a result set, null, or (on backend
		// failure) a Status object — guard duck-typed rather than assuming
		// an exact class, since the precise return type varies by search
		// backend and MediaWiki version.
		if ( !is_object( $matches ) || !method_exists( $matches, 'numRows' ) ) {
			return ToolResult::error( 'Search is currently unavailable.' );
		}
		if ( $matches->numRows() === 0 ) {
			return ToolResult::text( "No results for \"$query\"." );
		}

		$lines = [];
		foreach ( $matches as $match ) {
			$title = $match->getTitle();
			if ( $title === null || !$authority->definitelyCan( 'read', $title ) ) {
				continue;
			}
			// getTextSnippet() returns HTML (highlight markup plus entities
			// like &#039;); strip the tags, then decode the entities so
			// e.g. an apostrophe doesn't come back as literal "&#039;".
			$snippet = trim( html_entity_decode( strip_tags( $match->getTextSnippet() ), ENT_QUOTES | ENT_HTML5 ) );
			$lines[] = $title->getPrefixedText() . ( $snippet !== '' ? " — $snippet" : '' );
		}

		if ( $lines === [] ) {
			return ToolResult::text( "No results for \"$query\"." );
		}

		return ToolResult::text( implode( "\n", $lines ) );
	}
}
