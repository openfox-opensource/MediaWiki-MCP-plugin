<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Permissions\Authority;
use MediaWiki\Title\TitleFactory;
use RepoGroup;

final class GetFileTool implements Tool {

	private TitleFactory $titleFactory;
	private RepoGroup $repoGroup;

	public function __construct( TitleFactory $titleFactory, RepoGroup $repoGroup ) {
		$this->titleFactory = $titleFactory;
		$this->repoGroup = $repoGroup;
	}

	public function getName(): string {
		return 'get-file';
	}

	public function getDescription(): string {
		return 'Fetch metadata about a file: size, MIME type, dimensions (for images), and '
			. 'upload timestamp. Does not return the file\'s actual content — use '
			. 'get-file-data for that.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'title' => [
					'type' => 'string',
					'description' => 'File name, with or without the "File:" prefix, '
						. 'e.g. "Example.png".',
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

		$title = $this->titleFactory->newFromText( $titleText, NS_FILE );
		if ( $title === null || !$authority->definitelyCan( 'read', $title ) ) {
			return ToolResult::error( "File not found: $titleText" );
		}

		$file = $this->repoGroup->findFile( $title );
		if ( $file === false || !$file->exists() ) {
			return ToolResult::error( "File not found: $titleText" );
		}

		$lines = [
			$title->getPrefixedText(),
			'Size: ' . $file->getSize() . ' bytes',
			'MIME type: ' . $file->getMimeType(),
		];

		$width = $file->getWidth();
		$height = $file->getHeight();
		if ( $width !== false && $height !== false && $width > 0 && $height > 0 ) {
			$lines[] = "Dimensions: {$width}x{$height}";
		}

		$timestamp = $file->getTimestamp();
		if ( $timestamp !== false ) {
			$lines[] = 'Uploaded: ' . wfTimestamp( TS_ISO_8601, $timestamp );
		}

		return ToolResult::text( implode( "\n", $lines ) );
	}
}
