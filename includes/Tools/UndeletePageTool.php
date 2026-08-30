<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Page\UndeletePageFactory;
use MediaWiki\Permissions\Authority;
use MediaWiki\Status\Status;
use MediaWiki\Title\TitleFactory;
use Wikimedia\Rdbms\IDBAccessObject;

final class UndeletePageTool implements Tool, WriteTool {

	private TitleFactory $titleFactory;
	private UndeletePageFactory $undeletePageFactory;
	private EditSummarySignature $editSummarySignature;

	public function __construct(
		TitleFactory $titleFactory,
		UndeletePageFactory $undeletePageFactory,
		EditSummarySignature $editSummarySignature
	) {
		$this->titleFactory = $titleFactory;
		$this->undeletePageFactory = $undeletePageFactory;
		$this->editSummarySignature = $editSummarySignature;
	}

	public function getName(): string {
		return 'undelete-page';
	}

	public function getDescription(): string {
		return 'Restore a previously deleted wiki page from the archive, along with its full '
			. 'revision history. Fails if a page with that title currently exists. Requires '
			. 'authentication and the undelete permission.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'title' => [
					'type' => 'string',
					'description' => 'Title of the page to restore, e.g. "Sandbox/Draft".',
				],
				'reason' => [
					'type' => 'string',
					'description' => 'Restoration reason, recorded in the deletion log. '
						. $this->editSummarySignature->describeDefault( 'Restored' ),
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
		if ( $title === null ) {
			return ToolResult::error( "Invalid title: $titleText" );
		}

		// Title::newFromText() returns a process-cached instance keyed by text, and
		// that instance's mArticleID is memoized once computed. In tests (and any
		// other request that just deleted this exact title moments earlier via the
		// same Title instance), a plain exists() would return the stale pre-delete
		// value. READ_LATEST forces a fresh DB read so this check — and the
		// toPageIdentity() call below, which reuses whatever exists() just cached —
		// reflect the page's real current state.
		if ( $title->exists( IDBAccessObject::READ_LATEST ) ) {
			return ToolResult::error( "Page already exists: $titleText. Cannot undelete over it." );
		}

		if ( !$authority->definitelyCan( 'undelete', $title ) ) {
			return ToolResult::error( 'You do not have permission to restore this page.' );
		}

		$reason = $arguments['reason'] ?? null;
		$reasonText = is_string( $reason ) && $reason !== ''
			? $this->editSummarySignature->append( $reason )
			: $this->editSummarySignature->defaultFor( 'Restored' );

		// UndeletePageFactory::newUndeletePage() requires a ProperPageIdentity, not the
		// plain PageIdentity that Title implements — Title::toPageIdentity() is core's
		// documented conversion. It only throws for titles that can never be proper
		// pages (special/interwiki/section-link targets, per Title::canExist()); that
		// check does not depend on the title *currently* having a page row, so it is
		// safe to call here even though $title does not exist at this point (that's
		// the whole premise of an undelete).
		$undeletePage = $this->undeletePageFactory->newUndeletePage( $title->toPageIdentity(), $authority );
		$status = Status::wrap( $undeletePage->undeleteIfAllowed( $reasonText ) );

		if ( !$status->isGood() ) {
			return ToolResult::error( "Failed to restore $titleText: " . $status->getMessage()->text() );
		}

		// UndeletePage does its actual work through Title objects it builds itself
		// from the ProperPageIdentity above — it has no handle on $title, the
		// process-cached-by-text instance this method holds, to update. Left alone,
		// $title's mArticleID would stay pinned at the pre-restore "doesn't exist"
		// value forever (getArticleID() only re-queries when the cached value is
		// still -1 or the caller forces READ_LATEST), so any later code in this
		// request that calls $title->exists() with default flags — including a
		// caller of this very tool — would wrongly see the page as still missing.
		// Resetting to -1 ("unknown") makes the next such call query fresh instead.
		$title->resetArticleID( false );

		return ToolResult::text( "Restored $titleText." );
	}
}
