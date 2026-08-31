<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Prompts;

use MediaWiki\Extension\Mcp\Prompts\ResearchTopicPrompt;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Prompts\ResearchTopicPrompt
 */
class ResearchTopicPromptTest extends MediaWikiUnitTestCase {

	public function testNameIsResearchTopic(): void {
		$this->assertSame( 'research-topic', ( new ResearchTopicPrompt() )->getName() );
	}

	public function testTopicArgumentIsRequired(): void {
		$args = ( new ResearchTopicPrompt() )->getArguments();
		$this->assertSame( 'topic', $args[0]['name'] );
		$this->assertTrue( $args[0]['required'] );
	}

	public function testMessagesReferenceTheGivenTopicAndSearchPage(): void {
		$messages = ( new ResearchTopicPrompt() )->getMessages( [ 'topic' => 'dragons' ] );
		$this->assertStringContainsString( 'dragons', $messages[0]['content']['text'] );
		$this->assertStringContainsString( 'search-page', $messages[0]['content']['text'] );
	}
}
