<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Permissions\Authority;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFactory;
use Wikimedia\Rdbms\IConnectionProvider;

final class GetCategoryMembersTool implements Tool {

	private const DEFAULT_LIMIT = 50;
	private const MAX_LIMIT = 200;

	private TitleFactory $titleFactory;
	private IConnectionProvider $connectionProvider;

	public function __construct( TitleFactory $titleFactory, IConnectionProvider $connectionProvider ) {
		$this->titleFactory = $titleFactory;
		$this->connectionProvider = $connectionProvider;
	}

	public function getName(): string {
		return 'get-category-members';
	}

	public function getDescription(): string {
		return 'List pages belonging to a category. Paginated: when more members exist, '
			. 'the response ends with a line containing offset="<cursor>"; pass that '
			. 'cursor value back as the "offset" argument to continue.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'category' => [
					'type' => 'string',
					'description' => 'Category name, with or without the "Category:" prefix.',
				],
				'limit' => [
					'type' => 'integer',
					'minimum' => 1,
					'maximum' => self::MAX_LIMIT,
					'default' => self::DEFAULT_LIMIT,
					'description' => 'Maximum number of members to return.',
				],
				'offset' => [
					'type' => 'string',
					'description' => 'Opaque continuation cursor returned in a previous '
						. 'response. Omit to start from the first member.',
				],
			],
			'required' => [ 'category' ],
		];
	}

	public function execute( array $arguments, Authority $authority ): ToolResult {
		$categoryText = $arguments['category'] ?? null;
		if ( !is_string( $categoryText ) || $categoryText === '' ) {
			return ToolResult::error( 'A non-empty "category" argument is required.' );
		}

		$limit = $arguments['limit'] ?? self::DEFAULT_LIMIT;
		if ( !is_int( $limit ) || $limit < 1 ) {
			return ToolResult::error( '"limit" must be a positive integer.' );
		}
		$limit = min( $limit, self::MAX_LIMIT );

		$offset = $arguments['offset'] ?? '';
		if ( !is_string( $offset ) ) {
			return ToolResult::error( '"offset" must be a string.' );
		}
		// The cursor is "<hex-encoded cl_sortkey>:<cl_from>" — cl_from is a
		// tie-breaker (see fetchMembers()'s ORDER BY): cl_sortkey alone isn't
		// unique, so a page boundary landing on a group of members that share
		// a sortkey (e.g. several pages using the same explicit sort key)
		// would otherwise skip every tied row after the first one examined.
		// Reject anything that isn't well-formed rather than letting
		// hex2bin() return false / (int) coerce garbage and silently
		// restart or misbehave.
		if ( $offset !== '' && !preg_match( '/^((?:[0-9a-fA-F]{2})+):([0-9]+)$/D', $offset, $offsetParts ) ) {
			return ToolResult::error(
				'"offset" must be a continuation cursor returned by a previous response.'
			);
		}
		$offsetSortkey = $offset === '' ? '' : (string)hex2bin( $offsetParts[1] );
		$offsetFrom = $offset === '' ? 0 : (int)$offsetParts[2];

		$categoryTitle = $this->titleFactory->newFromText( $categoryText, NS_CATEGORY );
		if ( $categoryTitle === null ) {
			return ToolResult::error( "Invalid category name: $categoryText" );
		}

		[ $lines, $lastSortkey, $lastFrom, $hasMore ] = $this->fetchMembers(
			$categoryTitle, $limit, $offset !== '', $offsetSortkey, $offsetFrom, $authority
		);

		if ( $lastSortkey === null ) {
			return ToolResult::text( "No members found in category \"$categoryText\"." );
		}

		// Nothing visible *and* no further pages: report exactly what a
		// genuinely empty category reports, so an unprivileged caller can't
		// tell a restricted category from an empty one. When more pages
		// remain the "(no visible members…)" + continuation footer below is
		// kept — the client structurally needs the cursor to keep paging.
		if ( $lines === [] && !$hasMore ) {
			return ToolResult::text( "No members found in category \"$categoryText\"." );
		}

		$header = $categoryTitle->getPrefixedText() . ":\n";
		$body = $lines !== [] ? implode( "\n", $lines ) : '(no visible members on this page)';
		$cursor = bin2hex( $lastSortkey ) . ':' . $lastFrom;
		$footer = $hasMore ? "\n\n[More members available. Continue with offset=\"$cursor\"]" : '';

		return ToolResult::text( $header . $body . $footer );
	}

	/**
	 * Fetch up to $limit category members starting after ($offsetSortkey,
	 * $offsetFrom) — a decoded raw cl_sortkey plus its cl_from tie-breaker,
	 * ignored when $hasOffset is false (the first page). The cursor exposed
	 * to clients is "<hex cl_sortkey>:<cl_from>". Queries categorylinks
	 * directly instead of using Category::getMembers(), which doesn't
	 * expose cl_sortkey and so can't produce a continuation cursor.
	 *
	 * Orders and continues by (cl_sortkey, cl_from) as a composite key, not
	 * cl_sortkey alone: cl_sortkey isn't unique (e.g. several pages sharing
	 * an explicit `[[Category:Foo|SameKey]]` sort key), so a page boundary
	 * landing inside such a tied group would otherwise permanently skip
	 * every tied row after the first one examined on the earlier page —
	 * cl_from (unique per row) makes the ordering total.
	 *
	 * Returns a 4-tuple: the visible member titles; the sortkey of the last
	 * *examined* row, or null if the category had no members past the
	 * offset (distinct from all examined rows being permission-filtered out
	 * of the first element); that row's cl_from; and whether more members
	 * exist beyond it.
	 *
	 * @return array{0: string[], 1: string|null, 2: int|null, 3: bool}
	 */
	private function fetchMembers(
		Title $categoryTitle,
		int $limit,
		bool $hasOffset,
		string $offsetSortkey,
		int $offsetFrom,
		Authority $authority
	): array {
		$dbr = $this->connectionProvider->getReplicaDatabase();
		$queryBuilder = $dbr->newSelectQueryBuilder()
			->select( [ 'page_namespace', 'page_title', 'cl_sortkey', 'cl_from' ] )
			->from( 'categorylinks' )
			->join( 'page', null, [ 'cl_from = page_id' ] )
			->where( [ 'cl_to' => $categoryTitle->getDBkey() ] )
			->orderBy( [ 'cl_sortkey', 'cl_from' ] )
			->limit( $limit + 1 );
		if ( $hasOffset ) {
			$queryBuilder->andWhere( $dbr->buildComparison( '>', [
				'cl_sortkey' => $offsetSortkey,
				'cl_from' => $offsetFrom,
			] ) );
		}

		$lines = [];
		$lastSortkey = null;
		$lastFrom = null;
		$hasMore = false;
		$examined = 0;

		foreach ( $queryBuilder->caller( __METHOD__ )->fetchResultSet() as $row ) {
			$examined++;
			if ( $examined > $limit ) {
				$hasMore = true;
				break;
			}
			$lastSortkey = $row->cl_sortkey;
			$lastFrom = (int)$row->cl_from;
			$memberTitle = $this->titleFactory->makeTitle( (int)$row->page_namespace, $row->page_title );
			if ( $authority->definitelyCan( 'read', $memberTitle ) ) {
				$lines[] = $memberTitle->getPrefixedText();
			}
		}

		return [ $lines, $lastSortkey, $lastFrom, $hasMore ];
	}
}
