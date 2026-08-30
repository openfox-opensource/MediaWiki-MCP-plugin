<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Page\MovePageFactory;
use MediaWiki\Permissions\Authority;
use MediaWiki\Title\TitleFactory;

final class MovePageTool implements Tool, WriteTool {

	private TitleFactory $titleFactory;
	private MovePageFactory $movePageFactory;
	private EditSummarySignature $editSummarySignature;

	public function __construct(
		TitleFactory $titleFactory,
		MovePageFactory $movePageFactory,
		EditSummarySignature $editSummarySignature
	) {
		$this->titleFactory = $titleFactory;
		$this->movePageFactory = $movePageFactory;
		$this->editSummarySignature = $editSummarySignature;
	}

	public function getName(): string {
		return 'move-page';
	}

	public function getDescription(): string {
		return 'Move (rename) a wiki page to a new title, leaving a redirect behind by default. '
			. 'Requires authentication.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'from' => [
					'type' => 'string',
					'description' => 'Title of the page to move, e.g. "Sandbox/Draft".',
				],
				'to' => [
					'type' => 'string',
					'description' => 'New title for the page.',
				],
				'reason' => [
					'type' => 'string',
					'description' => 'Move reason, recorded in the move log. '
						. $this->editSummarySignature->describeDefault( 'Moved' ),
				],
				'noRedirect' => [
					'type' => 'boolean',
					'default' => false,
					'description' => 'If true, do not leave a redirect at the old title. '
						. 'Requires the suppressredirect permission — otherwise a redirect '
						. 'is left regardless.',
				],
			],
			'required' => [ 'from', 'to' ],
		];
	}

	public function execute( array $arguments, Authority $authority ): ToolResult {
		$fromText = $arguments['from'] ?? null;
		if ( !is_string( $fromText ) || $fromText === '' ) {
			return ToolResult::error( 'A non-empty "from" argument is required.' );
		}

		$toText = $arguments['to'] ?? null;
		if ( !is_string( $toText ) || $toText === '' ) {
			return ToolResult::error( 'A non-empty "to" argument is required.' );
		}

		$fromTitle = $this->titleFactory->newFromText( $fromText );
		if ( $fromTitle === null || !$fromTitle->exists() || !$authority->definitelyCan( 'read', $fromTitle ) ) {
			return ToolResult::error( "Page not found: $fromText" );
		}

		$toTitle = $this->titleFactory->newFromText( $toText );
		if ( $toTitle === null ) {
			return ToolResult::error( "Invalid title: $toText" );
		}

		$noRedirect = $arguments['noRedirect'] ?? false;
		if ( !is_bool( $noRedirect ) ) {
			return ToolResult::error( '"noRedirect" must be a boolean.' );
		}

		if ( !$authority->definitelyCan( 'move', $fromTitle ) ) {
			return ToolResult::error( 'You do not have permission to move this page.' );
		}

		$reason = $arguments['reason'] ?? null;
		$reasonText = is_string( $reason ) && $reason !== ''
			? $this->editSummarySignature->append( $reason )
			: $this->editSummarySignature->defaultFor( 'Moved' );

		$movePage = $this->movePageFactory->newMovePage( $fromTitle, $toTitle );
		$status = $movePage->moveIfAllowed( $authority, $reasonText, !$noRedirect );

		if ( !$status->isOK() ) {
			return ToolResult::error(
				"Failed to move $fromText to $toText: " . $status->getMessage()->text()
			);
		}

		return ToolResult::text( "Moved $fromText to $toText." );
	}
}
