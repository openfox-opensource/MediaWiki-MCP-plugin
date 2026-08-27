<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Cache\BacklinkCacheFactory;
use MediaWiki\Permissions\Authority;
use MediaWiki\Title\TitleFactory;

final class GetLinksHereTool implements Tool {

	private const DEFAULT_LIMIT = 50;
	private const MAX_LIMIT = 200;

	private TitleFactory $titleFactory;
	private BacklinkCacheFactory $backlinkCacheFactory;

	public function __construct( TitleFactory $titleFactory, BacklinkCacheFactory $backlinkCacheFactory ) {
		$this->titleFactory = $titleFactory;
		$this->backlinkCacheFactory = $backlinkCacheFactory;
	}

	public function getName(): string {
		return 'get-links-here';
	}

	public function getDescription(): string {
		return 'List pages that link to the given page via an ordinary wikilink.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'title' => [
					'type' => 'string',
					'description' => 'Page title, e.g. "Main Page".',
				],
				'limit' => [
					'type' => 'integer',
					'minimum' => 1,
					'maximum' => self::MAX_LIMIT,
					'default' => self::DEFAULT_LIMIT,
					'description' => 'Maximum number of linking pages to return.',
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

		$limit = $arguments['limit'] ?? self::DEFAULT_LIMIT;
		if ( !is_int( $limit ) || $limit < 1 ) {
			return ToolResult::error( '"limit" must be a positive integer.' );
		}
		$limit = min( $limit, self::MAX_LIMIT );

		$title = $this->titleFactory->newFromText( $titleText );
		if ( $title === null || !$title->exists() || !$authority->definitelyCan( 'read', $title ) ) {
			return ToolResult::error( "Page not found: $titleText" );
		}

		$backlinkCache = $this->backlinkCacheFactory->getBacklinkCache( $title );
		$lines = [];
		foreach ( $backlinkCache->getLinkPages( 'pagelinks', false, false, $limit ) as $pageIdentity ) {
			$linkingTitle = $this->titleFactory->newFromPageIdentity( $pageIdentity );
			if ( $authority->definitelyCan( 'read', $linkingTitle ) ) {
				$lines[] = $linkingTitle->getPrefixedText();
			}
			if ( count( $lines ) >= $limit ) {
				break;
			}
		}

		if ( $lines === [] ) {
			return ToolResult::text( "No pages link to \"$titleText\"." );
		}

		return ToolResult::text( $title->getPrefixedText() . " is linked from:\n" . implode( "\n", $lines ) );
	}
}
