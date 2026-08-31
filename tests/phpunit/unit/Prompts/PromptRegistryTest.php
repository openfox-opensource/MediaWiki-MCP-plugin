<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Prompts;

use MediaWiki\Extension\Mcp\Prompts\PromptRegistry;
use MediaWiki\Extension\Mcp\Prompts\SummarizePagePrompt;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Prompts\PromptRegistry
 */
class PromptRegistryTest extends MediaWikiUnitTestCase {

	public function testRegisteredPromptIsRetrievableByName(): void {
		$registry = new PromptRegistry();
		$registry->register( new SummarizePagePrompt() );

		$this->assertTrue( $registry->has( 'summarize-page' ) );
		$this->assertSame( 'summarize-page', $registry->get( 'summarize-page' )->getName() );
		$this->assertCount( 1, $registry->list() );
	}

	public function testUnknownNameThrows(): void {
		$this->expectException( \OutOfBoundsException::class );
		( new PromptRegistry() )->get( 'no-such-prompt' );
	}
}
