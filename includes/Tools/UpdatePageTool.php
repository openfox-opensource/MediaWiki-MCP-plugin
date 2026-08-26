<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\TitleFactory;

final class UpdatePageTool implements Tool, WriteTool {

	private TitleFactory $titleFactory;
	private WikiPageFactory $wikiPageFactory;

	public function __construct(
		TitleFactory $titleFactory,
		WikiPageFactory $wikiPageFactory
	) {
		$this->titleFactory = $titleFactory;
		$this->wikiPageFactory = $wikiPageFactory;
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

		// Build the updater up front and use grabParentRevision() — rather than a
		// RevisionLookup read, which hits a replica — as the source of truth for the
		// conflict check below. grabParentRevision() reads the primary DB and memoizes
		// the result as the same compare-and-swap token saveRevision() itself will use,
		// so the conflict check stays consistent with the actual save.
		$updater = $this->wikiPageFactory->newFromTitle( $title )->newPageUpdater( $authority );
		$parentRevision = $updater->grabParentRevision();
		if ( $parentRevision === null ) {
			return ToolResult::error( "Page not found: $titleText" );
		}

		if ( array_key_exists( 'baseRevisionId', $arguments ) ) {
			$baseRevisionId = $arguments['baseRevisionId'];
			if ( !is_int( $baseRevisionId ) || $baseRevisionId < 1 ) {
				return ToolResult::error( '"baseRevisionId" must be a positive integer.' );
			}
			if ( $baseRevisionId !== $parentRevision->getId() ) {
				return ToolResult::error(
					"Edit conflict: $titleText has been modified since revision $baseRevisionId "
					. '(current revision is ' . $parentRevision->getId() . '). '
					. 'Re-fetch the page and try again.'
				);
			}
		}

		if ( !$authority->authorizeWrite( 'edit', $title ) ) {
			return ToolResult::error( 'You do not have permission to edit this page.' );
		}

		$summary = $arguments['summary'] ?? null;
		$summaryText = is_string( $summary ) && $summary !== ''
			? $summary . ' (via MCP)'
			: 'Updated via MCP';

		$updater->setContent( SlotRecord::MAIN, new WikitextContent( $content ) );
		$updater->saveRevision( CommentStoreComment::newUnsavedComment( $summaryText ), EDIT_UPDATE );
		$status = $updater->getStatus();

		if ( !$status->isOK() ) {
			return ToolResult::error( "Failed to update $titleText: " . $status->getMessage()->text() );
		}

		if ( !$updater->wasRevisionCreated() ) {
			// A "null edit": the submitted content is identical to the current revision, so
			// PageUpdater took the no-change branch. This is a successful no-op, not a failure.
			return ToolResult::text(
				"No change to $titleText — submitted content is identical to the current revision."
			);
		}

		$revision = $status->getNewRevision();
		return ToolResult::text( "Updated $titleText (revision " . $revision->getId() . ').' );
	}
}
