<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Resources;

use MediaWiki\Content\TextContent;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\NamespaceInfo;
use MediaWiki\Title\TitleFactory;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDatabase;

/**
 * Serves wiki pages as MCP resources under the "page://" URI scheme,
 * gated by $wgMcpResourceFilters. See the Phase 5 design spec §3.2 for the
 * bounded-scan permission-filtering rationale in list().
 */
final class WikiPageResourceProvider implements ResourceProvider {

	private const URI_PREFIX = 'page://';
	private const MAX_LIST_LIMIT = 200;
	private const SCAN_MULTIPLIER = 5;

	private TitleFactory $titleFactory;
	private RevisionLookup $revisionLookup;
	private IConnectionProvider $connectionProvider;
	private int $defaultMaxBytes;
	private ?string $whereClause;

	public function __construct(
		TitleFactory $titleFactory,
		RevisionLookup $revisionLookup,
		IConnectionProvider $connectionProvider,
		NamespaceInfo $namespaceInfo,
		array $rawFilters,
		int $defaultMaxBytes
	) {
		$this->titleFactory = $titleFactory;
		$this->revisionLookup = $revisionLookup;
		$this->connectionProvider = $connectionProvider;
		$this->defaultMaxBytes = $defaultMaxBytes;
		$this->whereClause = self::buildWhereClause(
			ResourceFilterParser::parse( $rawFilters, $namespaceInfo, $titleFactory ),
			$namespaceInfo,
			$connectionProvider->getReplicaDatabase()
		);
	}

	public function supportsUri( string $uri ): bool {
		return str_starts_with( $uri, self::URI_PREFIX );
	}

	public function read( string $uri, Authority $authority ): ?ResourceContent {
		$titleText = substr( $uri, strlen( self::URI_PREFIX ) );
		$title = $titleText !== '' ? $this->titleFactory->newFromText( $titleText ) : null;
		if ( $title === null || !$title->exists() || !$authority->definitelyCan( 'read', $title ) ) {
			return null;
		}

		$revision = $this->revisionLookup->getRevisionByTitle( $title );
		if ( $revision === null ) {
			return null;
		}

		$content = $revision->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC, $authority );
		if ( $content === null ) {
			return null;
		}

		$text = $content instanceof TextContent ? $content->getText() : $content->serialize();
		if ( strlen( $text ) > $this->defaultMaxBytes ) {
			$text = substr( $text, 0, $this->defaultMaxBytes )
				. "\n\n[Content truncated to $this->defaultMaxBytes bytes]";
		}

		return ResourceContent::text( $uri, 'text/x-wiki', $text );
	}

	/** @return array{resources: array[], nextCursor: string|null} */
	public function list( int $limit, ?int $afterPageId, Authority $authority ): array {
		if ( $this->whereClause === null ) {
			return [ 'resources' => [], 'nextCursor' => null ];
		}

		$limit = min( max( $limit, 1 ), self::MAX_LIST_LIMIT );
		$scanCap = $limit * self::SCAN_MULTIPLIER;

		$items = [];
		$cursor = $afterPageId;
		$examined = 0;
		$moreRowsExist = false;

		do {
			$rows = $this->fetchBatch( $cursor, $limit );
			$moreRowsExist = count( $rows ) > $limit;
			if ( $moreRowsExist ) {
				array_pop( $rows );
			}
			if ( $rows === [] ) {
				break;
			}
			foreach ( $rows as $index => $row ) {
				$examined++;
				$cursor = (int)$row->page_id;
				$title = $this->titleFactory->makeTitle( (int)$row->page_namespace, $row->page_title );
				if ( $authority->definitelyCan( 'read', $title ) ) {
					$items[] = [
						'uri' => self::URI_PREFIX . $title->getPrefixedDBkey(),
						'name' => $title->getPrefixedText(),
						'mimeType' => 'text/x-wiki',
					];
					if ( count( $items ) >= $limit ) {
						// More rows exist either because this batch's own lookahead
						// row already confirmed rows past the batch, or because the
						// batch itself still has unconsumed rows after the one that
						// just filled the page.
						$moreRowsExist = $moreRowsExist || ( $index < count( $rows ) - 1 );
						break 2;
					}
				}
			}
		} while ( count( $items ) < $limit && $moreRowsExist && $examined < $scanCap );

		return [
			'resources' => $items,
			'nextCursor' => $moreRowsExist ? (string)$cursor : null,
		];
	}

	private function fetchBatch( ?int $afterPageId, int $limit ): array {
		$dbr = $this->connectionProvider->getReplicaDatabase();
		$queryBuilder = $dbr->newSelectQueryBuilder()
			->select( [ 'page_id', 'page_namespace', 'page_title' ] )
			->from( 'page' )
			->where( $this->whereClause )
			->orderBy( 'page_id' )
			->limit( $limit + 1 );
		if ( $afterPageId !== null ) {
			$queryBuilder->andWhere( $dbr->buildComparison( '>', [ 'page_id' => $afterPageId ] ) );
		}
		return iterator_to_array( $queryBuilder->caller( __METHOD__ )->fetchResultSet() );
	}

	private static function buildWhereClause( array $filters, NamespaceInfo $namespaceInfo, IDatabase $dbr ): ?string {
		if ( $filters['allPages'] ) {
			return '1=1';
		}

		$namespaces = $filters['namespaces'];
		if ( $filters['contentNamespaces'] ) {
			$namespaces = array_merge( $namespaces, $namespaceInfo->getContentNamespaces() );
		}
		$namespaces = array_values( array_unique( $namespaces ) );

		$conditions = [];
		if ( $namespaces !== [] ) {
			$conditions[] = 'page_namespace IN (' . $dbr->makeList( $namespaces ) . ')';
		}
		if ( $filters['tags'] !== [] ) {
			$propNames = array_map( [ ResourceFilterParser::class, 'tagPagePropName' ], $filters['tags'] );
			$conditions[] = 'page_id IN (SELECT pp_page FROM ' . $dbr->tableName( 'page_props' )
				. ' WHERE pp_propname IN (' . $dbr->makeList( $propNames ) . '))';
		}

		if ( $conditions === [] ) {
			return null;
		}

		return $dbr->makeList( $conditions, IDatabase::LIST_OR );
	}
}
