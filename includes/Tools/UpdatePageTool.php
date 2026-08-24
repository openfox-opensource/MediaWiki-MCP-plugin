<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\TitleFactory;

final class UpdatePageTool implements Tool, WriteTool {

	private TitleFactory $titleFactory;
	private WikiPageFactory $wikiPageFactory;
	private RevisionLookup $revisionLookup;

	public function __construct(
		TitleFactory $titleFactory,
		WikiPageFactory $wikiPageFactory,
		RevisionLookup $revisionLookup
	) {
		$this->titleFactory = $titleFactory;
		$this->wikiPageFactory = $wikiPageFactory;
		$this->revisionLookup = $revisionLookup;
	}

	public function getName(): string {
		return 'update-page';
	}

	public function getDescription(): string {
		return 'Replace the content of an existing wiki page with new wikitext. '
			. 'Fails if the page does not exist — use create-page instead. '
			. 'Pass baseRevisionId (from get-page or get-revision) to detect and refuse '
			. 'an edit conflict if the page changed since you last read it. Requires authentication.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'title' => [
					'type' => 'string',
					'description' => 'Title of the page to update, e.g. "Sandbox/Draft".',
				],
				'content' => [
					'type' => 'string',
					'description' => 'New wikitext content, replacing the page entirely.',
				],
				'summary' => [
					'type' => 'string',
					'description' => 'Edit summary. Defaults to "Updated via MCP" if omitted.',
				],
				'baseRevisionId' => [
					'type' => 'integer',
					'minimum' => 1,
					'description' => 'Revision ID this edit is based on. If the page\'s current '
						. 'revision differs, the edit is refused as a conflict instead of silently '
						. 'overwriting a newer change.',
				],
			],
			'required' => [ 'title', 'content' ],
		];
	}

	public function execute( array $arguments, Authority $authority ): ToolResult {
		$titleText = $arguments['title'] ?? null;
		if ( !is_string( $titleText ) || $titleText === '' ) {
			return ToolResult::error( 'A non-empty "title" argument is required.' );
		}

		$content = $arguments['content'] ?? null;
		if ( !is_string( $content ) || $content === '' ) {
			return ToolResult::error( 'A non-empty "content" argument is required.' );
		}

		$title = $this->titleFactory->newFromText( $titleText );
		if ( $title === null || !$title->exists() ) {
			return ToolResult::error( "Page not found: $titleText" );
		}

		$currentRevision = $this->revisionLookup->getRevisionByTitle( $title );
		if ( $currentRevision === null ) {
			return ToolResult::error( "Page not found: $titleText" );
		}

		if ( array_key_exists( 'baseRevisionId', $arguments ) ) {
			$baseRevisionId = $arguments['baseRevisionId'];
			if ( !is_int( $baseRevisionId ) || $baseRevisionId < 1 ) {
				return ToolResult::error( '"baseRevisionId" must be a positive integer.' );
			}
			if ( $baseRevisionId !== $currentRevision->getId() ) {
				return ToolResult::error(
					"Edit conflict: $titleText has been modified since revision $baseRevisionId "
					. '(current revision is ' . $currentRevision->getId() . '). '
					. 'Re-fetch the page and try again.'
				);
			}
		}

		if ( !$authority->authorizeWrite( 'edit', $title ) ) {
			return ToolResult::error( 'You do not have permission to edit this page.' );
		}

		$summary = $arguments['summary'] ?? null;
		$summaryText = is_string( $summary ) && $summary !== '' ? $summary : 'Updated via MCP';

		$updater = $this->wikiPageFactory->newFromTitle( $title )->newPageUpdater( $authority );
		$updater->setContent( SlotRecord::MAIN, new WikitextContent( $content ) );
		$revision = $updater->saveRevision( CommentStoreComment::newUnsavedComment( $summaryText ), EDIT_UPDATE );

		if ( $revision === null ) {
			return ToolResult::error(
				"Failed to update $titleText: " . $updater->getStatus()->getMessage()->text()
			);
		}

		return ToolResult::text( "Updated $titleText (revision " . $revision->getId() . ').' );
	}
}
