<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Prompts;

use MediaWiki\Extension\Mcp\Prompts\SummarizePagePrompt;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Prompts\SummarizePagePrompt
 */
class SummarizePagePromptTest extends MediaWikiUnitTestCase {

	public function testNameIsSummarizePage(): void {
		$this->assertSame( 'summarize-page', ( new SummarizePagePrompt() )->getName() );
	}

	public function testTitleArgumentIsRequired(): void {
		$args = ( new SummarizePagePrompt() )->getArguments();
		$this->assertSame( 'title', $args[0]['name'] );
		$this->assertTrue( $args[0]['required'] );
	}

	public function testMessagesReferenceTheGivenTitleAndGetPage(): void {
		$messages = ( new SummarizePagePrompt() )->getMessages( [ 'title' => 'Main Page' ] );
		$this->assertSame( 'user', $messages[0]['role'] );
		$this->assertStringContainsString( 'Main Page', $messages[0]['content']['text'] );
		$this->assertStringContainsString( 'get-page', $messages[0]['content']['text'] );
	}
}
