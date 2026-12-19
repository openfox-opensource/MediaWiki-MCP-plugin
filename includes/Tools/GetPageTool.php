<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Content\TextContent;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\TitleFactory;

final class GetPageTool implements Tool {

	private TitleFactory $titleFactory;
	private RevisionLookup $revisionLookup;
	private int $defaultMaxBytes;
	private int $maxBytesCeiling;

	public function __construct(
		TitleFactory $titleFactory,
		RevisionLookup $revisionLookup,
		int $defaultMaxBytes,
		int $maxBytesCeiling
	) {
		$this->titleFactory = $titleFactory;
		$this->revisionLookup = $revisionLookup;
		// A misconfigured default above the ceiling would advertise a schema maximum
		// lower than the truncation callers actually get by default; keep them consistent.
		$this->defaultMaxBytes = min( $defaultMaxBytes, $maxBytesCeiling );
		$this->maxBytesCeiling = $maxBytesCeiling;
	}

	public function getName(): string {
		return 'get-page';
	}

	public function getDescription(): string {
		return 'Fetch the current wikitext of a page by title. Optionally return a single '
			. 'section instead of the whole page. Large pages are truncated to '
			. "maxBytes (default $this->defaultMaxBytes) — this is a tool safety limit, not a "
			. 'MediaWiki restriction. For a large page, prefer reading it one section at a '
			. "time; maxBytes (up to $this->maxBytesCeiling) is for the rare case of a single "
			. 'section that is itself oversized.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'title' => [
					'type' => 'string',
					'description' => 'Page title, e.g. "Main Page".',
				],
				'section' => [
					'type' => 'integer',
					'minimum' => 0,
					'description' => 'Section index to return instead of the whole page. '
						. '0 = lead (text before the first heading; may be empty), '
						. '1..N = heading sections in order.',
				],
				'maxBytes' => [
					'type' => 'integer',
					'minimum' => 1,
					'maximum' => $this->maxBytesCeiling,
					'description' => "Override the default $this->defaultMaxBytes-byte truncation "
						. "cap for this call, up to $this->maxBytesCeiling.",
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

		$title = $this->titleFactory->newFromText( $titleText );
		if ( $title === null || !$title->exists() || !$authority->definitelyCan( 'read', $title ) ) {
			// Same message whether the page is missing or merely
			// unreadable by this Authority, to avoid leaking which.
			return ToolResult::error( "Page not found: $titleText" );
		}

		$revision = $this->revisionLookup->getRevisionByTitle( $title );
		if ( $revision === null ) {
			return ToolResult::error( "Page not found: $titleText" );
		}

		$content = $revision->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC, $authority );
		if ( $content === null ) {
			return ToolResult::error( "Content of $titleText is not accessible." );
		}

		if ( array_key_exists( 'section', $arguments ) ) {
			$section = $arguments['section'];
			if ( !is_int( $section ) || $section < 0 ) {
				return ToolResult::error( '"section" must be a non-negative integer.' );
			}
			$sectionContent = $content->getSection( (string)$section );
			if ( !$sectionContent ) {
				return ToolResult::error( "Section $section not found in $titleText." );
			}
			$content = $sectionContent;
		}

		$maxBytes = $this->defaultMaxBytes;
		if ( array_key_exists( 'maxBytes', $arguments ) ) {
			$maxBytes = $arguments['maxBytes'];
			if ( !is_int( $maxBytes ) || $maxBytes < 1 ) {
				return ToolResult::error( '"maxBytes" must be a positive integer.' );
			}
			if ( $maxBytes > $this->maxBytesCeiling ) {
				return ToolResult::error(
					"\"maxBytes\" cannot exceed $this->maxBytesCeiling."
				);
			}
		}

		$text = $content instanceof TextContent ? $content->getText() : $content->serialize();

		$truncated = strlen( $text ) > $maxBytes;
		if ( $truncated ) {
			// Cut on a UTF-8 character boundary.
			$text = mb_strcut( $text, 0, $maxBytes, 'UTF-8' );
		}

		$header = $title->getPrefixedText() . ' (revision ' . $revision->getId() . ")\n\n";
		if ( $truncated ) {
			$header .= "[Content truncated to $maxBytes bytes]\n\n";
		}

		return ToolResult::text( $header . $text );
	}
}
