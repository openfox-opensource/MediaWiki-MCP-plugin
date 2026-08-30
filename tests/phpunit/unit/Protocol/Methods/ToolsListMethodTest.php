<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Protocol\Methods;

use MediaWiki\Extension\Mcp\Protocol\Methods\ToolsListMethod;
use MediaWiki\Extension\Mcp\Tools\ComparePagesTool;
use MediaWiki\Extension\Mcp\Tools\CreatePageTool;
use MediaWiki\Extension\Mcp\Tools\EditSummarySignature;
use MediaWiki\Extension\Mcp\Tools\GetCategoryMembersTool;
use MediaWiki\Extension\Mcp\Tools\GetLinksHereTool;
use MediaWiki\Extension\Mcp\Tools\GetPageHistoryTool;
use MediaWiki\Extension\Mcp\Tools\GetPagesTool;
use MediaWiki\Extension\Mcp\Tools\GetPageTool;
use MediaWiki\Extension\Mcp\Tools\GetRecentChangesTool;
use MediaWiki\Extension\Mcp\Tools\GetRevisionTool;
use MediaWiki\Extension\Mcp\Tools\GetSiteInfoTool;
use MediaWiki\Extension\Mcp\Tools\MovePageTool;
use MediaWiki\Extension\Mcp\Tools\ParseWikitextTool;
use MediaWiki\Extension\Mcp\Tools\SearchPageByPrefixTool;
use MediaWiki\Extension\Mcp\Tools\SearchPageTool;
use MediaWiki\Extension\Mcp\Tools\ToolRegistry;
use MediaWiki\Extension\Mcp\Tools\UpdatePageTool;
use MediaWiki\Extension\Mcp\Tools\WhoamiTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Protocol\Methods\ToolsListMethod
 */
class ToolsListMethodTest extends MediaWikiUnitTestCase {

	public function testAdvertisesEveryRegisteredTool(): void {
		$registry = new ToolRegistry();
		$registry->register( new GetPageTool(
			$this->createMock( \MediaWiki\Title\TitleFactory::class ),
			$this->createMock( \MediaWiki\Revision\RevisionLookup::class ),
			20000,
			100000
		) );
		$registry->register( new SearchPageTool(
			$this->createMock( \SearchEngineFactory::class ),
			$this->createMock( \MediaWiki\Search\TitleMatcher::class )
		) );
		$registry->register( new SearchPageByPrefixTool( $this->createMock( \SearchEngineFactory::class ) ) );
		$registry->register( new GetPageHistoryTool(
			$this->createMock( \MediaWiki\Title\TitleFactory::class ),
			$this->createMock( \MediaWiki\Revision\RevisionLookup::class )
		) );
		$registry->register( new GetRevisionTool(
			$this->createMock( \MediaWiki\Revision\RevisionLookup::class ),
			$this->createMock( \MediaWiki\Title\TitleFactory::class )
		) );
		$registry->register( new GetCategoryMembersTool(
			$this->createMock( \MediaWiki\Title\TitleFactory::class ),
			$this->createMock( \Wikimedia\Rdbms\IConnectionProvider::class )
		) );
		$editSummarySignature = new EditSummarySignature( 'via MCP' );
		$registry->register( new CreatePageTool(
			$this->createMock( \MediaWiki\Title\TitleFactory::class ),
			$this->createMock( \MediaWiki\Page\WikiPageFactory::class ),
			$editSummarySignature
		) );
		$registry->register( new UpdatePageTool(
			$this->createMock( \MediaWiki\Title\TitleFactory::class ),
			$this->createMock( \MediaWiki\Page\WikiPageFactory::class ),
			$this->createMock( \MediaWiki\Parser\ParserFactory::class ),
			$editSummarySignature
		) );
		$registry->register( new WhoamiTool() );
		$registry->register( new GetSiteInfoTool(
			$this->createMock( \Config::class ),
			$this->createMock( \MediaWiki\Title\NamespaceInfo::class )
		) );
		$registry->register( new GetPagesTool(
			$this->createMock( \MediaWiki\Title\TitleFactory::class ),
			$this->createMock( \MediaWiki\Revision\RevisionLookup::class )
		) );
		$registry->register( new GetRecentChangesTool(
			$this->createMock( \Wikimedia\Rdbms\IConnectionProvider::class ),
			$this->createMock( \MediaWiki\Title\TitleFactory::class )
		) );
		$registry->register( new GetLinksHereTool(
			$this->createMock( \MediaWiki\Title\TitleFactory::class ),
			$this->createMock( \MediaWiki\Cache\BacklinkCacheFactory::class )
		) );
		$registry->register( new MovePageTool(
			$this->createMock( \MediaWiki\Title\TitleFactory::class ),
			$this->createMock( \MediaWiki\Page\MovePageFactory::class ),
			$editSummarySignature
		) );
		$registry->register( new ComparePagesTool(
			$this->createMock( \MediaWiki\Revision\RevisionLookup::class ),
			$this->createMock( \MediaWiki\Title\TitleFactory::class )
		) );
		$registry->register( new ParseWikitextTool(
			$this->createMock( \MediaWiki\Parser\ParserFactory::class ),
			$this->createMock( \MediaWiki\Title\TitleFactory::class )
		) );

		$method = new ToolsListMethod( $registry );
		$authority = new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );
		$result = $method->handle( [], $authority );

		$this->assertCount( 16, $result['tools'] );
	}
}
