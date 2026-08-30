<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Permissions\Authority;
use MediaWiki\Title\TitleFactory;
use RepoGroup;

final class GetFileDataTool implements Tool {

	/** Base64 inflates size by ~33%; this caps the raw file, not the encoded output. */
	private const MAX_BYTES = 5_000_000;

	private TitleFactory $titleFactory;
	private RepoGroup $repoGroup;

	public function __construct( TitleFactory $titleFactory, RepoGroup $repoGroup ) {
		$this->titleFactory = $titleFactory;
		$this->repoGroup = $repoGroup;
	}

	public function getName(): string {
		return 'get-file-data';
	}

	public function getDescription(): string {
		return 'Fetch the actual content of a file, returned as an image. Only image files '
			. '(image/* MIME types) are supported currently; other file types return an '
			. 'error. Files over ' . self::MAX_BYTES . ' bytes are rejected. Use get-file '
			. 'first to check a file\'s type and size.';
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

		$mimeType = $file->getMimeType();
		if ( !str_starts_with( $mimeType, 'image/' ) ) {
			return ToolResult::error(
				"$titleText is a $mimeType file. get-file-data only supports image files currently."
			);
		}

		$size = $file->getSize();
		if ( $size !== false && $size > self::MAX_BYTES ) {
			return ToolResult::error(
				"$titleText is $size bytes, over the " . self::MAX_BYTES . '-byte limit for get-file-data.'
			);
		}

		$localPath = $file->getLocalRefPath();
		if ( $localPath === false ) {
			return ToolResult::error( "Content of $titleText is not accessible." );
		}

		$data = file_get_contents( $localPath );
		if ( $data === false ) {
			return ToolResult::error( "Content of $titleText is not accessible." );
		}

		return ToolResult::image( base64_encode( $data ), $mimeType );
	}
}
