<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\TitleFactory;

final class CreatePageTool implements Tool, WriteTool {

	private TitleFactory $titleFactory;
	private WikiPageFactory $wikiPageFactory;
	private EditSummarySignature $editSummarySignature;

	public function __construct(
		TitleFactory $titleFactory,
		WikiPageFactory $wikiPageFactory,
		EditSummarySignature $editSummarySignature
	) {
		$this->titleFactory = $titleFactory;
		$this->wikiPageFactory = $wikiPageFactory;
		$this->editSummarySignature = $editSummarySignature;
	}

	public function getName(): string {
		return 'create-page';
	}

	public function getDescription(): string {
		return 'Create a new wiki page with the given title and wikitext content. '
			. 'Fails if a page with that title already exists — use update-page instead. '
			. 'Requires authentication.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'title' => [
					'type' => 'string',
					'description' => 'Title of the page to create, e.g. "Sandbox/Draft".',
				],
				'content' => [
					'type' => 'string',
					'description' => 'Wikitext content of the new page.',
				],
				'summary' => [
					'type' => 'string',
					'description' => 'Edit summary. '
						. $this->editSummarySignature->describeDefault( 'Created' ),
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
		if ( $title === null ) {
			return ToolResult::error( "Invalid title: $titleText" );
		}

		if ( $title->exists() ) {
			return ToolResult::error( "Page already exists: $titleText. Use update-page to change it." );
		}

		if ( !$authority->authorizeWrite( 'edit', $title ) ) {
			return ToolResult::error( 'You do not have permission to create this page.' );
		}

		$summary = $arguments['summary'] ?? null;
		$summaryText = is_string( $summary ) && $summary !== ''
			? $this->editSummarySignature->append( $summary )
			: $this->editSummarySignature->defaultFor( 'Created' );

		$updater = $this->wikiPageFactory->newFromTitle( $title )->newPageUpdater( $authority );
		$updater->setContent( SlotRecord::MAIN, new WikitextContent( $content ) );
		$revision = $updater->saveRevision( CommentStoreComment::newUnsavedComment( $summaryText ), EDIT_NEW );

		if ( $revision === null ) {
			return ToolResult::error(
				"Failed to create $titleText: " . $updater->getStatus()->getMessage()->text()
			);
		}

		return ToolResult::text( "Created $titleText (revision " . $revision->getId() . ').' );
	}
}
