<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Content\TextContent;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\TitleFactory;

final class GetRevisionTool implements Tool {

	private const MAX_BYTES = 20000;

	private RevisionLookup $revisionLookup;
	private TitleFactory $titleFactory;

	public function __construct( RevisionLookup $revisionLookup, TitleFactory $titleFactory ) {
		$this->revisionLookup = $revisionLookup;
		$this->titleFactory = $titleFactory;
	}

	public function getName(): string {
		return 'get-revision';
	}

	public function getDescription(): string {
		return 'Fetch the wikitext of a specific page revision by its revision ID.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'revisionId' => [
					'type' => 'integer',
					'minimum' => 1,
					'description' => 'Revision ID.',
				],
			],
			'required' => [ 'revisionId' ],
		];
	}

	public function execute( array $arguments, Authority $authority ): ToolResult {
		$revisionId = $arguments['revisionId'] ?? null;
		if ( !is_int( $revisionId ) || $revisionId < 1 ) {
			return ToolResult::error( 'A positive integer "revisionId" argument is required.' );
		}

		$revision = $this->revisionLookup->getRevisionById( $revisionId );
		if ( $revision === null ) {
			return ToolResult::error( "Revision not found: $revisionId" );
		}

		$title = $this->titleFactory->newFromLinkTarget( $revision->getPageAsLinkTarget() );
		if ( !$authority->definitelyCan( 'read', $title ) ) {
			// Same message as a missing revision, to avoid leaking existence.
			return ToolResult::error( "Revision not found: $revisionId" );
		}

		$content = $revision->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC, $authority );
		if ( $content === null ) {
			return ToolResult::error( "Content of revision $revisionId is not accessible." );
		}

		$text = $content instanceof TextContent ? $content->getText() : $content->serialize();

		$truncated = strlen( $text ) > self::MAX_BYTES;
		if ( $truncated ) {
			// Cut on a UTF-8 character boundary.
			$text = mb_strcut( $text, 0, self::MAX_BYTES, 'UTF-8' );
		}

		$header = $title->getPrefixedText()
			. " — revision $revisionId ("
			// Same fix as GetPageHistoryTool::describeRevision(): raw
			// TS_MW (20260322184958) forces string surgery on consumers,
			// ISO 8601 doesn't.
			. wfTimestamp( TS_ISO_8601, $revision->getTimestamp() )
			. ")\n\n";
		if ( $truncated ) {
			$header .= '[Content truncated to ' . self::MAX_BYTES . " bytes]\n\n";
		}

		return ToolResult::text( $header . $text );
	}
}
