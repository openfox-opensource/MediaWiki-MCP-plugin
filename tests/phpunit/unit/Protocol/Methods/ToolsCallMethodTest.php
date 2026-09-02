<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Protocol\Methods;

use MediaWiki\Extension\Mcp\Protocol\Methods\ToolsCallMethod;
use MediaWiki\Extension\Mcp\Tools\Tool;
use MediaWiki\Extension\Mcp\Tools\ToolRegistry;
use MediaWiki\Extension\Mcp\Tools\ToolResult;
use MediaWiki\Extension\Mcp\Tools\WriteTool;
use MediaWiki\Permissions\Authority;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Protocol\Methods\ToolsCallMethod
 */
class ToolsCallMethodTest extends MediaWikiUnitTestCase {

	private function registryWithWriteTool(): ToolRegistry {
		$tool = new class implements Tool, WriteTool {
			public function getName(): string {
				return 'fake-write';
			}

			public function getDescription(): string {
				return 'A fake write tool for testing.';
			}

			public function getInputSchema(): array {
				return [ 'type' => 'object' ];
			}

			public function execute( array $arguments, Authority $authority ): ToolResult {
				return ToolResult::text( 'wrote it' );
			}
		};

		$registry = new ToolRegistry();
		$registry->register( $tool );
		return $registry;
	}

	public function testAnonymousAuthorityIsRefusedForAWriteTool(): void {
		$method = new ToolsCallMethod( $this->registryWithWriteTool() );
		$anonymous = new SimpleAuthority( new UserIdentityValue( 0, 'Anon' ), [] );

		$result = $method->handle( [ 'name' => 'fake-write', 'arguments' => [] ], $anonymous, true );

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'authentication', $result['content'][0]['text'] );
	}

	public function testRegisteredAuthorityCanCallAWriteTool(): void {
		$method = new ToolsCallMethod( $this->registryWithWriteTool() );
		$registered = new SimpleAuthority( new UserIdentityValue( 1, 'RegisteredUser' ), [] );

		$result = $method->handle( [ 'name' => 'fake-write', 'arguments' => [] ], $registered, true );

		$this->assertFalse( $result['isError'] );
		$this->assertSame( 'wrote it', $result['content'][0]['text'] );
	}

	public function testRegisteredButAmbientAuthorityIsRefusedForAWriteTool(): void {
		// The actual CSRF fix: a registered user's Route A ambient/cookie
		// session must not be enough to authorize a write, only Route B/C's
		// explicit credentials — see PLAN.md §5 and this project's Phase 6
		// design spec §3.1.
		$method = new ToolsCallMethod( $this->registryWithWriteTool() );
		$registered = new SimpleAuthority( new UserIdentityValue( 1, 'RegisteredUser' ), [] );

		$result = $method->handle( [ 'name' => 'fake-write', 'arguments' => [] ], $registered, false );

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'authentication', $result['content'][0]['text'] );
	}
}
