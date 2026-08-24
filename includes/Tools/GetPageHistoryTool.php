<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\TitleFactory;

final class GetPageHistoryTool implements Tool {

	private const DEFAULT_LIMIT = 10;
	private const MAX_LIMIT = 50;

	private TitleFactory $titleFactory;
	private RevisionLookup $revisionLookup;

	public function __construct( TitleFactory $titleFactory, RevisionLookup $revisionLookup ) {
		$this->titleFactory = $titleFactory;
		$this->revisionLookup = $revisionLookup;
	}

	public function getName(): string {
		return 'get-page-history';
	}

	public function getDescription(): string {
		return 'List the most recent revisions of a page, newest first.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'title' => [
					'type' => 'string',
					'description' => 'Page title, e.g. "Main Page".',
				],
				'limit' => [
					'type' => 'integer',
					'minimum' => 1,
					'maximum' => self::MAX_LIMIT,
					'default' => self::DEFAULT_LIMIT,
					'description' => 'Maximum number of revisions to return.',
				],
			],
			'required' => [ 'title' ],
		];
	}

	public function execute( array $arguments, Authority $authority ): ToolResult {
		$titleText = $arguments['title'] ?? null;
		if ( !is_string( $titleText ) || $titleText === '' ) {
			return ToolResult::error( 'A non-empty "title" argument is required.' );
		}

		$limit = $arguments['limit'] ?? self::DEFAULT_LIMIT;
		if ( !is_int( $limit ) || $limit < 1 ) {
			return ToolResult::error( '"limit" must be a positive integer.' );
		}
		$limit = min( $limit, self::MAX_LIMIT );

		$title = $this->titleFactory->newFromText( $titleText );
		if ( $title === null || !$title->exists() || !$authority->definitelyCan( 'read', $title ) ) {
			return ToolResult::error( "Page not found: $titleText" );
		}

		$revision = $this->revisionLookup->getRevisionByTitle( $title );
		$lines = [];
		while ( $revision !== null && count( $lines ) < $limit ) {
			$lines[] = $this->describeRevision( $revision );
			$revision = $this->revisionLookup->getPreviousRevision( $revision );
		}

		if ( $lines === [] ) {
			return ToolResult::error( "No revisions found for $titleText." );
		}

		return ToolResult::text( $title->getPrefixedText() . ":\n" . implode( "\n", $lines ) );
	}

	private function describeRevision( RevisionRecord $revision ): string {
		$user = $revision->getUser( RevisionRecord::FOR_PUBLIC );
		$username = $user !== null ? $user->getName() : '(hidden)';
		$comment = $revision->getComment( RevisionRecord::FOR_PUBLIC );
		$commentText = $comment !== null ? $comment->text : '';
		return sprintf(
			'#%d — %s by %s%s',
			$revision->getId(),
			// getTimestamp() is raw TS_MW (e.g. 20260329132318); ISO 8601
			// is unambiguous to any consumer without string surgery.
			wfTimestamp( TS_ISO_8601, $revision->getTimestamp() ),
			$username,
			$commentText !== '' ? " ($commentText)" : ''
		);
	}
}
