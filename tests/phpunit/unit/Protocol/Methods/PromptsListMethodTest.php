<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Protocol\Methods;

use MediaWiki\Extension\Mcp\Prompts\PromptRegistry;
use MediaWiki\Extension\Mcp\Prompts\SummarizePagePrompt;
use MediaWiki\Extension\Mcp\Protocol\Methods\PromptsListMethod;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Protocol\Methods\PromptsListMethod
 */
class PromptsListMethodTest extends MediaWikiUnitTestCase {

	public function testListsEveryRegisteredPrompt(): void {
		$registry = new PromptRegistry();
		$registry->register( new SummarizePagePrompt() );

		$result = ( new PromptsListMethod( $registry ) )->handle(
			[],
			new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] )
		);

		$this->assertCount( 1, $result['prompts'] );
		$this->assertSame( 'summarize-page', $result['prompts'][0]['name'] );
	}
}
