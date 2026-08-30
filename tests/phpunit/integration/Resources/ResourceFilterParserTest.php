<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Resources;

use MediaWiki\Extension\Mcp\Resources\ResourceFilterParser;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Resources\ResourceFilterParser
 */
class ResourceFilterParserTest extends MediaWikiIntegrationTestCase {

	private function parse( array $rawFilters ): array {
		return ResourceFilterParser::parse(
			$rawFilters,
			$this->getServiceContainer()->getNamespaceInfo(),
			$this->getServiceContainer()->getTitleFactory()
		);
	}

	public function testDoubleStarMeansAllPages(): void {
		$result = $this->parse( [ '**' ] );
		$this->assertTrue( $result['allPages'] );
	}

	public function testSingleStarMeansContentNamespaces(): void {
		$result = $this->parse( [ '*' ] );
		$this->assertFalse( $result['allPages'] );
		$this->assertTrue( $result['contentNamespaces'] );
	}

	public function testNamespaceWildcardResolvesACanonicalNamespaceName(): void {
		$result = $this->parse( [ 'Category:*' ] );
		$this->assertSame( [ NS_CATEGORY ], $result['namespaces'] );
	}

	public function testUnrecognizedNamespaceWildcardIsIgnoredNotFatal(): void {
		$result = $this->parse( [ 'NotARealNamespace:*' ] );
		$this->assertSame( [], $result['namespaces'] );
		$this->assertSame( [], $result['tags'] );
	}

	public function testAnyOtherStringIsATagName(): void {
		$result = $this->parse( [ 'MCP Resource', 'Another Tag' ] );
		$this->assertSame( [ 'MCP Resource', 'Another Tag' ], $result['tags'] );
	}

	public function testEmptyAndNonStringEntriesAreSkipped(): void {
		$result = $this->parse( [ '', 123, null, 'Category:*' ] );
		$this->assertSame( [ NS_CATEGORY ], $result['namespaces'] );
	}

	public function testTagPagePropNameIsLowercasedAndTrimmed(): void {
		$this->assertSame( 'mcp-resource:foo bar', ResourceFilterParser::tagPagePropName( '  Foo Bar  ' ) );
	}
}
