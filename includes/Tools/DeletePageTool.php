<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Page\DeletePageFactory;
use MediaWiki\Permissions\Authority;
use MediaWiki\Status\Status;
use MediaWiki\Title\TitleFactory;

final class DeletePageTool implements Tool, WriteTool {

	private TitleFactory $titleFactory;
	private DeletePageFactory $deletePageFactory;
	private EditSummarySignature $editSummarySignature;

	public function __construct(
		TitleFactory $titleFactory,
		DeletePageFactory $deletePageFactory,
		EditSummarySignature $editSummarySignature
	) {
		$this->titleFactory = $titleFactory;
		$this->deletePageFactory = $deletePageFactory;
		$this->editSummarySignature = $editSummarySignature;
	}

	public function getName(): string {
		return 'delete-page';
	}

	public function getDescription(): string {
		return 'Delete a wiki page. This is destructive — MediaWiki keeps the deleted page '
			. 'in an archive that undelete-page can restore, but the page disappears from '
			. 'normal view immediately. Requires authentication and the delete permission.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'title' => [
					'type' => 'string',
					'description' => 'Title of the page to delete, e.g. "Sandbox/Draft".',
				],
				'reason' => [
					'type' => 'string',
					'description' => 'Deletion reason, recorded in the deletion log. '
						. $this->editSummarySignature->describeDefault( 'Deleted' ),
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
			return ToolResult::error( "Page not found: $titleText" );
		}

		if ( !$authority->definitelyCan( 'delete', $title ) ) {
			return ToolResult::error( 'You do not have permission to delete this page.' );
		}

		$reason = $arguments['reason'] ?? null;
		$reasonText = is_string( $reason ) && $reason !== ''
			? $this->editSummarySignature->append( $reason )
			: $this->editSummarySignature->defaultFor( 'Deleted' );

		// DeletePageFactory::newDeletePage() requires a ProperPageIdentity, not the
		// plain PageIdentity that Title implements — Title::toPageIdentity() is
		// core's documented conversion (throws only for non-proper pages such as
		// special/interwiki titles, which $title->exists() above already excludes).
		$deletePage = $this->deletePageFactory->newDeletePage( $title->toPageIdentity(), $authority );
		$batched = $deletePage->isBatchedDelete();
		$status = Status::wrap( $deletePage->deleteIfAllowed( $reasonText ) );

		if ( !$status->isGood() ) {
			return ToolResult::error( "Failed to delete $titleText: " . $status->getMessage()->text() );
		}

		if ( $batched ) {
			return ToolResult::text(
				"Deletion of $titleText has been queued (large page history) and will "
				. 'complete shortly rather than immediately.'
			);
		}

		return ToolResult::text( "Deleted $titleText." );
	}
}
