<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Protocol\Methods;

use MediaWiki\Extension\Mcp\Prompts\PromptRegistry;
use MediaWiki\Extension\Mcp\Prompts\SummarizePagePrompt;
use MediaWiki\Extension\Mcp\Protocol\ErrorCode;
use MediaWiki\Extension\Mcp\Protocol\Methods\PromptsGetMethod;
use MediaWiki\Extension\Mcp\Protocol\RpcException;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Protocol\Methods\PromptsGetMethod
 */
class PromptsGetMethodTest extends MediaWikiUnitTestCase {

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );
	}

	private function newRegistry(): PromptRegistry {
		$registry = new PromptRegistry();
		$registry->register( new SummarizePagePrompt() );
		return $registry;
	}

	public function testReturnsMessagesForAKnownPromptWithItsRequiredArgument(): void {
		$result = ( new PromptsGetMethod( $this->newRegistry() ) )->handle(
			[ 'name' => 'summarize-page', 'arguments' => [ 'title' => 'Main Page' ] ],
			$this->newAuthority()
		);

		$this->assertStringContainsString( 'Main Page', $result['messages'][0]['content']['text'] );
	}

	public function testUnknownNameThrowsInvalidParams(): void {
		$this->expectException( RpcException::class );
		$this->expectExceptionCode( ErrorCode::INVALID_PARAMS );
		( new PromptsGetMethod( $this->newRegistry() ) )->handle(
			[ 'name' => 'no-such-prompt' ],
			$this->newAuthority()
		);
	}

	public function testMissingRequiredArgumentThrowsInvalidParams(): void {
		$this->expectException( RpcException::class );
		$this->expectExceptionCode( ErrorCode::INVALID_PARAMS );
		( new PromptsGetMethod( $this->newRegistry() ) )->handle(
			[ 'name' => 'summarize-page', 'arguments' => [] ],
			$this->newAuthority()
		);
	}
}
