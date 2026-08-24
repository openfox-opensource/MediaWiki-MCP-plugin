<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Category\Category;
use MediaWiki\Permissions\Authority;
use MediaWiki\Title\TitleFactory;

final class GetCategoryMembersTool implements Tool {

	private const DEFAULT_LIMIT = 50;
	private const MAX_LIMIT = 200;

	private TitleFactory $titleFactory;

	public function __construct( TitleFactory $titleFactory ) {
		$this->titleFactory = $titleFactory;
	}

	public function getName(): string {
		return 'get-category-members';
	}

	public function getDescription(): string {
		return 'List pages belonging to a category.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'category' => [
					'type' => 'string',
					'description' => 'Category name, with or without the "Category:" prefix.',
				],
				'limit' => [
					'type' => 'integer',
					'minimum' => 1,
					'maximum' => self::MAX_LIMIT,
					'default' => self::DEFAULT_LIMIT,
					'description' => 'Maximum number of members to return.',
				],
			],
			'required' => [ 'category' ],
		];
	}

	public function execute( array $arguments, Authority $authority ): ToolResult {
		$categoryText = $arguments['category'] ?? null;
		if ( !is_string( $categoryText ) || $categoryText === '' ) {
			return ToolResult::error( 'A non-empty "category" argument is required.' );
		}

		$limit = $arguments['limit'] ?? self::DEFAULT_LIMIT;
		if ( !is_int( $limit ) || $limit < 1 ) {
			return ToolResult::error( '"limit" must be a positive integer.' );
		}
		$limit = min( $limit, self::MAX_LIMIT );

		$categoryTitle = $this->titleFactory->newFromText( $categoryText, NS_CATEGORY );
		if ( $categoryTitle === null ) {
			return ToolResult::error( "Invalid category name: $categoryText" );
		}

		$category = Category::newFromTitle( $categoryTitle );
		$members = $category->getMembers( $limit );

		$lines = [];
		foreach ( $members as $memberTitle ) {
			if ( !$authority->definitelyCan( 'read', $memberTitle ) ) {
				continue;
			}
			$lines[] = $memberTitle->getPrefixedText();
			if ( count( $lines ) >= $limit ) {
				break;
			}
		}

		if ( $lines === [] ) {
			// $lines is only what survived the read-permission filter above
			// — it can be empty either because the category truly has no
			// members, or because it has members that are all unreadable
			// by this Authority. Never assert "no members"; only "no
			// visible members" is actually established here.
			//
			// Likewise, checking exists() alone would leak a restricted
			// page's existence to a requester who can't read it, so
			// "doesn't exist" and "exists but unreadable" collapse into
			// the same response — matching GetPageTool::execute()'s "same
			// message whether missing or unreadable" pattern.
			if ( !$categoryTitle->exists() || !$authority->definitelyCan( 'read', $categoryTitle ) ) {
				return ToolResult::text(
					"Category \"$categoryText\" has no visible members, and its description "
						. 'page does not exist or is not accessible.'
				);
			}
			return ToolResult::text( "No visible members found in category \"$categoryText\"." );
		}

		return ToolResult::text( $categoryTitle->getPrefixedText() . ":\n" . implode( "\n", $lines ) );
	}
}
