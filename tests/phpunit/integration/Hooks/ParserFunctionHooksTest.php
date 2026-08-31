<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Hooks;

use MediaWiki\Extension\Mcp\Resources\ResourceFilterParser;
use MediaWiki\Parser\ParserOptions;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Hooks\ParserFunctionHooks
 * @group Database
 */
class ParserFunctionHooksTest extends MediaWikiIntegrationTestCase {

	public function testBareInvocationSetsTheDefaultTagPageProperty(): void {
		$services = $this->getServiceContainer();
		$title = $services->getTitleFactory()->newFromText( 'ParserFuncTest-' . __FUNCTION__ );
		$output = $services->getParserFactory()->create()->parse(
			'{{#mcpresource:}}',
			$title,
			ParserOptions::newFromAnon()
		);

		$this->assertSame(
			1,
			$output->getPageProperty( ResourceFilterParser::tagPagePropName( ResourceFilterParser::DEFAULT_TAG ) )
		);
	}

	public function testArgumentSetsANamedTagPageProperty(): void {
		$services = $this->getServiceContainer();
		$title = $services->getTitleFactory()->newFromText( 'ParserFuncTest-' . __FUNCTION__ );
		$output = $services->getParserFactory()->create()->parse(
			'{{#mcpresource:Public Docs}}',
			$title,
			ParserOptions::newFromAnon()
		);

		$this->assertSame( 1, $output->getPageProperty( ResourceFilterParser::tagPagePropName( 'Public Docs' ) ) );
		$this->assertNull(
			$output->getPageProperty( ResourceFilterParser::tagPagePropName( ResourceFilterParser::DEFAULT_TAG ) )
		);
	}

	public function testRendersAsEmptyString(): void {
		$services = $this->getServiceContainer();
		$title = $services->getTitleFactory()->newFromText( 'ParserFuncTest-' . __FUNCTION__ );
		$output = $services->getParserFactory()->create()->parse(
			'Before{{#mcpresource:}}After',
			$title,
			ParserOptions::newFromAnon()
		);

		$this->assertStringContainsString( 'BeforeAfter', str_replace( "\n", '', $output->getRawText() ) );
	}
}
