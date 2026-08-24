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

	private const MAX_BYTES = 20000;

	private TitleFactory $titleFactory;
	private RevisionLookup $revisionLookup;

	public function __construct( TitleFactory $titleFactory, RevisionLookup $revisionLookup ) {
		$this->titleFactory = $titleFactory;
		$this->revisionLookup = $revisionLookup;
	}

	public function getName(): string {
		return 'get-page';
	}

	public function getDescription(): string {
		return 'Fetch the current wikitext of a page by title. Optionally return a single '
			. 'section instead of the whole page. Large pages are truncated.';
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
					'description' => 'Section index to return instead of the whole page, using '
						. 'MediaWiki\'s native section numbering: 0 is the lead (the text before '
						. 'the first heading, which may be empty), 1 is the first heading\'s '
						. 'section, and so on.',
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

		$text = $content instanceof TextContent ? $content->getText() : $content->serialize();

		$truncated = strlen( $text ) > self::MAX_BYTES;
		if ( $truncated ) {
			$text = substr( $text, 0, self::MAX_BYTES );
		}

		$header = $title->getPrefixedText() . ' (revision ' . $revision->getId() . ")\n\n";
		if ( $truncated ) {
			$header .= '[Content truncated to ' . self::MAX_BYTES . " bytes]\n\n";
		}

		return ToolResult::text( $header . $text );
	}
}
