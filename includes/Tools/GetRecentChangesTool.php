<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Permissions\Authority;
use MediaWiki\Title\TitleFactory;
use RecentChange;
use Wikimedia\Rdbms\IConnectionProvider;

final class GetRecentChangesTool implements Tool {

	private const DEFAULT_LIMIT = 10;
	private const MAX_LIMIT = 50;

	private IConnectionProvider $connectionProvider;
	private TitleFactory $titleFactory;

	public function __construct( IConnectionProvider $connectionProvider, TitleFactory $titleFactory ) {
		$this->connectionProvider = $connectionProvider;
		$this->titleFactory = $titleFactory;
	}

	public function getName(): string {
		return 'get-recent-changes';
	}

	public function getDescription(): string {
		return 'List the most recent changes across the whole wiki, newest first.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'limit' => [
					'type' => 'integer',
					'minimum' => 1,
					'maximum' => self::MAX_LIMIT,
					'default' => self::DEFAULT_LIMIT,
					'description' => 'Maximum number of changes to return.',
				],
			],
		];
	}

	public function execute( array $arguments, Authority $authority ): ToolResult {
		$limit = $arguments['limit'] ?? self::DEFAULT_LIMIT;
		if ( !is_int( $limit ) || $limit < 1 ) {
			return ToolResult::error( '"limit" must be a positive integer.' );
		}
		$limit = min( $limit, self::MAX_LIMIT );

		$dbr = $this->connectionProvider->getReplicaDatabase();
		$rows = $dbr->newSelectQueryBuilder()
			->queryInfo( RecentChange::getQueryInfo() )
			->orderBy( [ 'rc_timestamp', 'rc_id' ], 'DESC' )
			->limit( $limit )
			->caller( __METHOD__ )
			->fetchResultSet();

		$lines = [];
		foreach ( $rows as $row ) {
			$line = $this->describeChange( RecentChange::newFromRow( $row ), $authority );
			if ( $line !== null ) {
				$lines[] = $line;
			}
		}

		if ( $lines === [] ) {
			return ToolResult::text( 'No recent changes.' );
		}

		return ToolResult::text( "Recent changes:\n" . implode( "\n", $lines ) );
	}

	private function describeChange( RecentChange $rc, Authority $authority ): ?string {
		if ( (int)$rc->getAttribute( 'rc_deleted' ) !== 0 && !$authority->isAllowed( 'deletedhistory' ) ) {
			return null;
		}

		$title = $this->titleFactory->makeTitle(
			(int)$rc->getAttribute( 'rc_namespace' ),
			$rc->getAttribute( 'rc_title' )
		);
		if ( !$authority->definitelyCan( 'read', $title ) ) {
			return null;
		}

		$type = RecentChange::parseFromRCType( (int)$rc->getAttribute( 'rc_type' ) );
		$username = $rc->getAttribute( 'rc_user_text' );
		$comment = (string)$rc->getAttribute( 'rc_comment' );
		$timestamp = wfTimestamp( TS_ISO_8601, $rc->getAttribute( 'rc_timestamp' ) );

		return sprintf(
			'%s (%s) by %s at %s%s',
			$title->getPrefixedText(),
			$type,
			$username,
			$timestamp,
			$comment !== '' ? " ($comment)" : ''
		);
	}
}
