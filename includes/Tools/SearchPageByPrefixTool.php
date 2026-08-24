<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Permissions\Authority;
use SearchEngineFactory;

final class SearchPageByPrefixTool implements Tool {

	private const DEFAULT_LIMIT = 10;
	private const MAX_LIMIT = 50;

	private SearchEngineFactory $searchEngineFactory;

	public function __construct( SearchEngineFactory $searchEngineFactory ) {
		$this->searchEngineFactory = $searchEngineFactory;
	}

	public function getName(): string {
		return 'search-page-by-prefix';
	}

	public function getDescription(): string {
		return 'Find page titles starting with a given prefix. Cheap; good for '
			. 'disambiguation and autocomplete-style lookups.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'prefix' => [
					'type' => 'string',
					'description' => 'Title prefix to search for.',
				],
				'limit' => [
					'type' => 'integer',
					'minimum' => 1,
					'maximum' => self::MAX_LIMIT,
					'default' => self::DEFAULT_LIMIT,
					'description' => 'Maximum number of results.',
				],
			],
			'required' => [ 'prefix' ],
		];
	}

	public function execute( array $arguments, Authority $authority ): ToolResult {
		$prefix = $arguments['prefix'] ?? null;
		if ( !is_string( $prefix ) || $prefix === '' ) {
			return ToolResult::error( 'A non-empty "prefix" argument is required.' );
		}

		$limit = $arguments['limit'] ?? self::DEFAULT_LIMIT;
		if ( !is_int( $limit ) || $limit < 1 ) {
			return ToolResult::error( '"limit" must be a positive integer.' );
		}
		$limit = min( $limit, self::MAX_LIMIT );

		$searchEngine = $this->searchEngineFactory->create();
		// SearchEngine::$limit defaults to 10 and bounds the backend query
		// itself (completionSearchBackend()), not just the result count —
		// without this, a $limit above 10 silently returns only the first
		// 10 backend matches, no error, no indication of the truncation.
		$searchEngine->setLimitOffset( $limit );
		$suggestions = $searchEngine->completionSearch( $prefix );

		$lines = [];
		foreach ( $suggestions->getSuggestions() as $suggestion ) {
			$title = $suggestion->getSuggestedTitle();
			if ( $title === null || !$authority->definitelyCan( 'read', $title ) ) {
				continue;
			}
			$lines[] = $title->getPrefixedText();
			if ( count( $lines ) >= $limit ) {
				break;
			}
		}

		if ( $lines === [] ) {
			return ToolResult::text( "No titles found starting with \"$prefix\"." );
		}

		return ToolResult::text( implode( "\n", $lines ) );
	}
}
