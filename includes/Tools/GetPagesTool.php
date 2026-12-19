<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Content\TextContent;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\TitleFactory;

final class GetPagesTool implements Tool {

	private const MAX_TITLES = 20;
	private const MAX_BYTES_PER_PAGE = 20000;

	private TitleFactory $titleFactory;
	private RevisionLookup $revisionLookup;

	public function __construct( TitleFactory $titleFactory, RevisionLookup $revisionLookup ) {
		$this->titleFactory = $titleFactory;
		$this->revisionLookup = $revisionLookup;
	}

	public function getName(): string {
		return 'get-pages';
	}

	public function getDescription(): string {
		return 'Fetch the current wikitext of multiple pages by title in one call. '
			. 'Equivalent to calling get-page once per title. Large pages are truncated; a '
			. 'missing or unreadable page reports an error inline for that title rather than '
			. 'failing the whole batch. Maximum ' . self::MAX_TITLES . ' titles per call.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'titles' => [
					'type' => 'array',
					'items' => [ 'type' => 'string' ],
					'minItems' => 1,
					'maxItems' => self::MAX_TITLES,
					'description' => 'Page titles to fetch, e.g. ["Main Page", "Sandbox"]. '
						. 'Maximum ' . self::MAX_TITLES . ' per call.',
				],
			],
			'required' => [ 'titles' ],
		];
	}

	public function execute( array $arguments, Authority $authority ): ToolResult {
		$titles = $arguments['titles'] ?? null;
		if ( !is_array( $titles ) || $titles === [] ) {
			return ToolResult::error( 'A non-empty "titles" array argument is required.' );
		}
		if ( count( $titles ) > self::MAX_TITLES ) {
			return ToolResult::error( 'At most ' . self::MAX_TITLES . ' titles are allowed per call.' );
		}

		$sections = [];
		foreach ( $titles as $titleText ) {
			$sections[] = $this->fetchOne( $titleText, $authority );
		}

		return ToolResult::text( implode( "\n\n---\n\n", $sections ) );
	}

	private function fetchOne( mixed $titleText, Authority $authority ): string {
		if ( !is_string( $titleText ) || $titleText === '' ) {
			return '(invalid entry): a non-empty string title is required.';
		}

		$title = $this->titleFactory->newFromText( $titleText );
		if ( $title === null || !$title->exists() || !$authority->definitelyCan( 'read', $title ) ) {
			// Same message whether missing or unreadable, to avoid leaking which — see
			// GetPageTool's identical rule.
			return "Page not found: $titleText";
		}

		$revision = $this->revisionLookup->getRevisionByTitle( $title );
		if ( $revision === null ) {
			return "Page not found: $titleText";
		}

		$content = $revision->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC, $authority );
		if ( $content === null ) {
			return "Content of $titleText is not accessible.";
		}

		$text = $content instanceof TextContent ? $content->getText() : $content->serialize();

		$truncated = strlen( $text ) > self::MAX_BYTES_PER_PAGE;
		if ( $truncated ) {
			// Cut on a UTF-8 character boundary.
			$text = mb_strcut( $text, 0, self::MAX_BYTES_PER_PAGE, 'UTF-8' );
		}

		$header = $title->getPrefixedText() . ' (revision ' . $revision->getId() . ")\n\n";
		if ( $truncated ) {
			$header .= '[Content truncated to ' . self::MAX_BYTES_PER_PAGE . " bytes]\n\n";
		}

		return $header . $text;
	}
}
