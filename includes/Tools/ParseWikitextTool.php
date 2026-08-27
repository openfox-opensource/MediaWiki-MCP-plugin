<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Parser\ParserFactory;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Permissions\Authority;
use MediaWiki\Title\TitleFactory;

final class ParseWikitextTool implements Tool {

	private const MAX_BYTES = 20000;

	private ParserFactory $parserFactory;
	private TitleFactory $titleFactory;

	public function __construct( ParserFactory $parserFactory, TitleFactory $titleFactory ) {
		$this->parserFactory = $parserFactory;
		$this->titleFactory = $titleFactory;
	}

	public function getName(): string {
		return 'parse-wikitext';
	}

	public function getDescription(): string {
		return 'Parse wikitext to HTML without saving it anywhere. Optionally give a "title" '
			. 'for context (used to resolve {{PAGENAME}}, templates, etc.) — it does not need '
			. 'to be an existing page.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'wikitext' => [
					'type' => 'string',
					'description' => 'Wikitext to parse.',
				],
				'title' => [
					'type' => 'string',
					'description' => 'Context page title for template/magic-word resolution. '
						. 'Defaults to the wiki\'s main page if omitted. Need not exist.',
				],
			],
			'required' => [ 'wikitext' ],
		];
	}

	public function execute( array $arguments, Authority $authority ): ToolResult {
		$wikitext = $arguments['wikitext'] ?? null;
		if ( !is_string( $wikitext ) || $wikitext === '' ) {
			return ToolResult::error( 'A non-empty "wikitext" argument is required.' );
		}

		$titleText = $arguments['title'] ?? null;
		if ( $titleText !== null && !is_string( $titleText ) ) {
			return ToolResult::error( '"title" must be a string.' );
		}

		if ( is_string( $titleText ) && $titleText !== '' ) {
			$title = $this->titleFactory->newFromText( $titleText );
			if ( $title === null ) {
				return ToolResult::error( "Invalid title: $titleText" );
			}
		} else {
			$title = $this->titleFactory->newMainPage();
		}

		if ( !$authority->isAllowed( 'read' ) ) {
			return ToolResult::error( 'You do not have permission to read this wiki.' );
		}

		$parser = $this->parserFactory->create();
		$output = $parser->parse( $wikitext, $title, ParserOptions::newFromAnon() );
		$html = $output->getText();

		$truncated = strlen( $html ) > self::MAX_BYTES;
		if ( $truncated ) {
			$html = substr( $html, 0, self::MAX_BYTES );
		}

		if ( !$truncated ) {
			return ToolResult::text( $html );
		}

		return ToolResult::text( '[Content truncated to ' . self::MAX_BYTES . " bytes]\n\n" . $html );
	}
}
