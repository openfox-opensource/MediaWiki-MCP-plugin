<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Permissions\Authority;
use MediaWiki\Search\TitleMatcher;
use MediaWiki\Status\Status;
use SearchEngineFactory;

final class SearchPageTool implements Tool {

	private const DEFAULT_LIMIT = 10;
	private const MAX_LIMIT = 50;

	private SearchEngineFactory $searchEngineFactory;
	private TitleMatcher $titleMatcher;
	private string $queryFilter;

	/**
	 * @param SearchEngineFactory $searchEngineFactory
	 * @param TitleMatcher $titleMatcher
	 * @param string $queryFilter Search-engine keywords put before every
	 *  full-text query, such as CirrusSearch's pageid: or -pageid:, so that
	 *  paging counts only the pages a caller may see. Not shown to callers
	 *  and not used for the title near match.
	 */
	public function __construct(
		SearchEngineFactory $searchEngineFactory,
		TitleMatcher $titleMatcher,
		string $queryFilter = ''
	) {
		$this->searchEngineFactory = $searchEngineFactory;
		$this->titleMatcher = $titleMatcher;
		$this->queryFilter = $queryFilter;
	}

	public function getName(): string {
		return 'search-page';
	}

	public function getDescription(): string {
		return 'Full-text search across the wiki. Returns matching page titles with snippets. '
			. "On the first page of results (offset 0), a page whose title exactly or nearly "
			. 'matches the query — e.g. differing only in case or punctuation — is listed first, '
			. 'even if full-text ranking would place it lower or miss it entirely.';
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
				'namespaces' => [
					'type' => 'array',
					'items' => [ 'type' => 'integer', 'minimum' => 0 ],
					'maxItems' => 50,
					'description' => 'Namespace IDs to search. Defaults to the wiki default search namespaces.',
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

		$namespaces = $arguments['namespaces'] ?? null;
		if ( $namespaces !== null && ( !is_array( $namespaces ) || !array_is_list( $namespaces )
			|| count( $namespaces ) > 50
			|| array_filter( $namespaces, static fn ( $ns ) => !is_int( $ns ) || $ns < 0 ) )
		) {
			return ToolResult::error( '"namespaces" must be a list of up to 50 namespace IDs.' );
		}

		$searchEngine = $this->searchEngineFactory->create();
		$searchEngine->setLimitOffset( $limit, $offset );
		if ( $namespaces ) {
			$searchEngine->setNamespaces( $namespaces );
		}
		$searchEngine->setShowSuggestion( false );

		// The filter goes first, so an unbalanced quote in the query cannot absorb it.
		$matches = $searchEngine->searchText(
			$this->queryFilter === '' ? $query : "{$this->queryFilter} $query"
		);
		// CirrusSearch wraps its result set in a Status, as ApiQuerySearch expects.
		if ( $matches instanceof Status ) {
			$matches = $matches->isOK() ? $matches->getValue() : null;
		}
		// searchText() can return a result set, null, or (on backend
		// failure) a Status object — guard duck-typed rather than assuming
		// an exact class, since the precise return type varies by search
		// backend and MediaWiki version. A wiki with no full-text search
		// backend configured (e.g. SQLite without the FTS3 module) always
		// hits this branch — the near-match lookup below is independent of
		// it and still works, so this is a degraded result, not a hard
		// failure, unless near-match comes up empty too.
		$textSearchAvailable = is_object( $matches ) && method_exists( $matches, 'numRows' );

		$lines = [];
		// Only on the first page: a near/exact title match reappearing at
		// the top of every subsequent page would be confusing, and
		// TitleMatcher::getNearMatch() returns at most one title anyway.
		$nearMatchPrefixedText = null;
		if ( $offset === 0 ) {
			$nearMatchTitle = $this->titleMatcher->getNearMatch( $query );
			if ( $nearMatchTitle !== null && $authority->definitelyCan( 'read', $nearMatchTitle )
				&& ( !$namespaces || in_array( $nearMatchTitle->getNamespace(), $namespaces, true ) )
			) {
				$nearMatchPrefixedText = $nearMatchTitle->getPrefixedText();
				$lines[] = $nearMatchPrefixedText . ' — page title matches the query';
			}
		}

		if ( $textSearchAvailable ) {
			foreach ( $matches as $match ) {
				$title = $match->getTitle();
				if ( $title === null || !$authority->definitelyCan( 'read', $title ) ) {
					continue;
				}
				if ( $title->getPrefixedText() === $nearMatchPrefixedText ) {
					// Already listed above.
					continue;
				}
				// getTextSnippet() returns HTML (highlight markup plus entities
				// like &#039;); strip the tags, then decode the entities so
				// e.g. an apostrophe doesn't come back as literal "&#039;".
				$snippet = trim(
					html_entity_decode( strip_tags( $match->getTextSnippet() ), ENT_QUOTES | ENT_HTML5 )
				);
				$lines[] = $title->getPrefixedText() . ( $snippet !== '' ? " — $snippet" : '' );
			}
		} elseif ( $lines === [] ) {
			return ToolResult::error( 'Search is currently unavailable.' );
		}

		if ( $lines === [] ) {
			return ToolResult::text( "No results for \"$query\"." );
		}

		return ToolResult::text( implode( "\n", $lines ) );
	}
}
