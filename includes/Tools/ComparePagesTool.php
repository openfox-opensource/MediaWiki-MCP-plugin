<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Content\TextContent;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\TitleFactory;
use Wikimedia\Diff\Diff;
use Wikimedia\Diff\UnifiedDiffFormatter;

final class ComparePagesTool implements Tool {

	private const MAX_BYTES = 20000;

	private RevisionLookup $revisionLookup;
	private TitleFactory $titleFactory;

	public function __construct( RevisionLookup $revisionLookup, TitleFactory $titleFactory ) {
		$this->revisionLookup = $revisionLookup;
		$this->titleFactory = $titleFactory;
	}

	public function getName(): string {
		return 'compare-pages';
	}

	public function getDescription(): string {
		return 'Show a unified diff of the wikitext between two revisions, by revision ID. '
			. 'Use get-page-history or get-revision to find revision IDs.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'fromRevisionId' => [
					'type' => 'integer',
					'minimum' => 1,
					'description' => 'Revision ID to diff from (the "old" side).',
				],
				'toRevisionId' => [
					'type' => 'integer',
					'minimum' => 1,
					'description' => 'Revision ID to diff to (the "new" side).',
				],
			],
			'required' => [ 'fromRevisionId', 'toRevisionId' ],
		];
	}

	public function execute( array $arguments, Authority $authority ): ToolResult {
		$fromId = $arguments['fromRevisionId'] ?? null;
		if ( !is_int( $fromId ) || $fromId < 1 ) {
			return ToolResult::error( 'A positive integer "fromRevisionId" argument is required.' );
		}

		$toId = $arguments['toRevisionId'] ?? null;
		if ( !is_int( $toId ) || $toId < 1 ) {
			return ToolResult::error( 'A positive integer "toRevisionId" argument is required.' );
		}

		$fromText = $this->fetchRevisionText( $fromId, $authority );
		if ( is_string( $fromText ) === false ) {
			return ToolResult::error( "Revision not found: $fromId" );
		}

		$toText = $this->fetchRevisionText( $toId, $authority );
		if ( is_string( $toText ) === false ) {
			return ToolResult::error( "Revision not found: $toId" );
		}

		$diff = new Diff(
			explode( "\n", str_replace( "\r\n", "\n", $fromText ) ),
			explode( "\n", str_replace( "\r\n", "\n", $toText ) )
		);
		$diffText = ( new UnifiedDiffFormatter() )->format( $diff );

		if ( trim( $diffText ) === '' ) {
			return ToolResult::text( "No differences between revision $fromId and $toId." );
		}

		$truncated = strlen( $diffText ) > self::MAX_BYTES;
		if ( $truncated ) {
			$diffText = substr( $diffText, 0, self::MAX_BYTES );
		}

		$header = "Diff from revision $fromId to $toId:\n\n";
		if ( $truncated ) {
			$header .= '[Diff truncated to ' . self::MAX_BYTES . " bytes]\n\n";
		}

		return ToolResult::text( $header . $diffText );
	}

	/** @return string|false Revision text, or false if missing/unreadable/inaccessible. */
	private function fetchRevisionText( int $revisionId, Authority $authority ) {
		$revision = $this->revisionLookup->getRevisionById( $revisionId );
		if ( $revision === null ) {
			return false;
		}

		$title = $this->titleFactory->newFromLinkTarget( $revision->getPageAsLinkTarget() );
		if ( !$authority->definitelyCan( 'read', $title ) ) {
			return false;
		}

		$content = $revision->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC, $authority );
		if ( $content === null ) {
			return false;
		}

		return $content instanceof TextContent ? $content->getText() : $content->serialize();
	}
}
