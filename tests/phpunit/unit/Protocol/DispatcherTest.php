<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Protocol;

use MediaWiki\Extension\Mcp\Prompts\PromptRegistry;
use MediaWiki\Extension\Mcp\Prompts\SummarizePagePrompt;
use MediaWiki\Extension\Mcp\Protocol\Dispatcher;
use MediaWiki\Extension\Mcp\Protocol\ErrorCode;
use MediaWiki\Extension\Mcp\Protocol\RpcException;
use MediaWiki\Extension\Mcp\Resources\ResourceRegistry;
use MediaWiki\Extension\Mcp\Skills\SkillRegistry;
use MediaWiki\Extension\Mcp\Tools\ToolRegistry;
use MediaWiki\Permissions\Authority;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Protocol\Dispatcher
 * @covers \MediaWiki\Extension\Mcp\Protocol\Methods\InitializeMethod
 * @covers \MediaWiki\Extension\Mcp\Protocol\Methods\ToolsListMethod
 * @covers \MediaWiki\Extension\Mcp\Protocol\Methods\ToolsCallMethod
 * @covers \MediaWiki\Extension\Mcp\Protocol\Methods\ResourcesListMethod
 * @covers \MediaWiki\Extension\Mcp\Protocol\Methods\ResourcesReadMethod
 * @covers \MediaWiki\Extension\Mcp\Protocol\Methods\SkillsListMethod
 * @covers \MediaWiki\Extension\Mcp\Protocol\Methods\PromptsListMethod
 */
class DispatcherTest extends MediaWikiUnitTestCase {

	private function newAuthority(): Authority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );
	}

	private function newPromptRegistry(): PromptRegistry {
		$registry = new PromptRegistry();
		$registry->register( new SummarizePagePrompt() );
		return $registry;
	}

	private function newDispatcher( ?ToolRegistry $toolRegistry = null ): Dispatcher {
		return new Dispatcher(
			$toolRegistry ?? new ToolRegistry(),
			new ResourceRegistry(),
			new SkillRegistry( '/nonexistent' ),
			$this->newPromptRegistry(),
			'2025-06-18',
			'0.0.0-test'
		);
	}

	public function testMissingJsonrpcKeyThrowsInvalidRequest(): void {
		$this->expectException( RpcException::class );
		$this->expectExceptionCode( ErrorCode::INVALID_REQUEST );
		$this->newDispatcher()->dispatch( [ 'method' => 'ping', 'id' => 1 ], $this->newAuthority() );
	}

	public function testWrongJsonrpcVersionThrowsInvalidRequest(): void {
		$this->expectException( RpcException::class );
		$this->expectExceptionCode( ErrorCode::INVALID_REQUEST );
		$this->newDispatcher()->dispatch(
			[ 'jsonrpc' => '1.0', 'method' => 'ping', 'id' => 1 ],
			$this->newAuthority()
		);
	}

	public function testMissingMethodKeyIsTreatedAsClientResponseAndReturnsNull(): void {
		// No "method" key: this is a response or notification sent *by* the
		// client (e.g. echoing a result), not a request to us — nothing to
		// correlate it to, so it's silently accepted.
		$result = $this->newDispatcher()->dispatch(
			[ 'jsonrpc' => '2.0', 'id' => 1, 'result' => [] ],
			$this->newAuthority()
		);
		$this->assertNull( $result );
	}

	public function testNonStringMethodThrowsInvalidRequest(): void {
		$this->expectException( RpcException::class );
		$this->expectExceptionCode( ErrorCode::INVALID_REQUEST );
		$this->newDispatcher()->dispatch(
			[ 'jsonrpc' => '2.0', 'method' => 123, 'id' => 1 ],
			$this->newAuthority()
		);
	}

	public function testEmptyStringMethodThrowsInvalidRequest(): void {
		$this->expectException( RpcException::class );
		$this->expectExceptionCode( ErrorCode::INVALID_REQUEST );
		$this->newDispatcher()->dispatch(
			[ 'jsonrpc' => '2.0', 'method' => '', 'id' => 1 ],
			$this->newAuthority()
		);
	}

	public function testNonArrayParamsThrowsInvalidParams(): void {
		$this->expectException( RpcException::class );
		$this->expectExceptionCode( ErrorCode::INVALID_PARAMS );
		$this->newDispatcher()->dispatch(
			[ 'jsonrpc' => '2.0', 'method' => 'ping', 'id' => 1, 'params' => 'not-an-array' ],
			$this->newAuthority()
		);
	}

	public function testUnknownMethodThrowsMethodNotFound(): void {
		$this->expectException( RpcException::class );
		$this->expectExceptionCode( ErrorCode::METHOD_NOT_FOUND );
		$this->newDispatcher()->dispatch(
			[ 'jsonrpc' => '2.0', 'method' => 'bogus/method', 'id' => 1 ],
			$this->newAuthority()
		);
	}

	public function testNotificationForKnownMethodReturnsNull(): void {
		// No "id" key at all (as opposed to id: null) makes this a
		// notification — acknowledged with no body, regardless of what the
		// method itself would have returned.
		$result = $this->newDispatcher()->dispatch(
			[ 'jsonrpc' => '2.0', 'method' => 'ping' ],
			$this->newAuthority()
		);
		$this->assertNull( $result );
	}

	public function testRequestWithNullIdIsStillARequestNotANotification(): void {
		// id: null is a valid (if unusual) request id, distinct from a
		// notification that omits the "id" key entirely.
		$result = $this->newDispatcher()->dispatch(
			[ 'jsonrpc' => '2.0', 'method' => 'ping', 'id' => null ],
			$this->newAuthority()
		);
		$this->assertSame( [ 'id' => null, 'result' => [] ], $result );
	}

	public function testPingReturnsEmptyResult(): void {
		$result = $this->newDispatcher()->dispatch(
			[ 'jsonrpc' => '2.0', 'method' => 'ping', 'id' => 7 ],
			$this->newAuthority()
		);
		$this->assertSame( [ 'id' => 7, 'result' => [] ], $result );
	}

	public function testInitializeEchoesTheNegotiatedProtocolVersion(): void {
		$dispatcher = new Dispatcher(
			new ToolRegistry(), new ResourceRegistry(), new SkillRegistry( '/nonexistent' ),
			$this->newPromptRegistry(), '2025-03-26', '0.0.0-test'
		);
		$result = $dispatcher->dispatch(
			[ 'jsonrpc' => '2.0', 'method' => 'initialize', 'id' => 1 ],
			$this->newAuthority()
		);
		$this->assertSame( '2025-03-26', $result['result']['protocolVersion'] );
	}

	public function testInitializeReportsTheServerVersionItWasConstructedWith(): void {
		$dispatcher = new Dispatcher(
			new ToolRegistry(), new ResourceRegistry(), new SkillRegistry( '/nonexistent' ),
			$this->newPromptRegistry(), '2025-03-26', '9.9.9-injected'
		);
		$result = $dispatcher->dispatch(
			[ 'jsonrpc' => '2.0', 'method' => 'initialize', 'id' => 1 ],
			$this->newAuthority()
		);
		$this->assertSame( '9.9.9-injected', $result['result']['serverInfo']['version'] );
	}

	public function testToolsListReturnsEmptyArrayForAnEmptyRegistry(): void {
		$result = $this->newDispatcher()->dispatch(
			[ 'jsonrpc' => '2.0', 'method' => 'tools/list', 'id' => 1 ],
			$this->newAuthority()
		);
		$this->assertSame( [ 'tools' => [] ], $result['result'] );
	}

	public function testToolsCallMissingNameThrowsInvalidParams(): void {
		$this->expectException( RpcException::class );
		$this->expectExceptionCode( ErrorCode::INVALID_PARAMS );
		$this->newDispatcher()->dispatch(
			[ 'jsonrpc' => '2.0', 'method' => 'tools/call', 'id' => 1, 'params' => [] ],
			$this->newAuthority()
		);
	}

	public function testToolsCallUnknownToolThrowsInvalidParams(): void {
		$this->expectException( RpcException::class );
		$this->expectExceptionCode( ErrorCode::INVALID_PARAMS );
		$this->newDispatcher()->dispatch(
			[
				'jsonrpc' => '2.0',
				'method' => 'tools/call',
				'id' => 1,
				'params' => [ 'name' => 'no-such-tool' ],
			],
			$this->newAuthority()
		);
	}

	public function testExplicitlyAuthenticatedFlagReachesToolsCallMethod(): void {
		$tool = new class implements \MediaWiki\Extension\Mcp\Tools\Tool, \MediaWiki\Extension\Mcp\Tools\WriteTool {
			public function getName(): string {
				return 'fake-write';
			}

			public function getDescription(): string {
				return 'A fake write tool for testing.';
			}

			public function getInputSchema(): array {
				return [ 'type' => 'object' ];
			}

			public function execute(
				array $arguments,
				Authority $authority
			): \MediaWiki\Extension\Mcp\Tools\ToolResult {
				return \MediaWiki\Extension\Mcp\Tools\ToolResult::text( 'wrote it' );
			}
		};
		$toolRegistry = new ToolRegistry();
		$toolRegistry->register( $tool );
		$dispatcher = new Dispatcher(
			$toolRegistry, new ResourceRegistry(), new SkillRegistry( '/nonexistent' ),
			$this->newPromptRegistry(), '2025-06-18', '0.0.0-test'
		);
		$registered = new SimpleAuthority( new UserIdentityValue( 1, 'RegisteredUser' ), [] );

		$request = [ 'jsonrpc' => '2.0', 'method' => 'tools/call', 'id' => 1,
			'params' => [ 'name' => 'fake-write', 'arguments' => [] ] ];

		// Default (false, ambient) — refused.
		$ambientResult = $dispatcher->dispatch( $request, $registered );
		$this->assertTrue( $ambientResult['result']['isError'] );

		// Explicit true — succeeds.
		$explicitResult = $dispatcher->dispatch( $request, $registered, true );
		$this->assertFalse( $explicitResult['result']['isError'] );
	}

	public function testResourcesListRoutesToResourcesListMethod(): void {
		$result = $this->newDispatcher()->dispatch(
			[ 'jsonrpc' => '2.0', 'method' => 'resources/list', 'id' => 1 ],
			$this->newAuthority()
		);
		$this->assertSame( [ 'resources' => [] ], $result['result'] );
	}

	public function testResourcesReadUnknownUriThrowsInvalidParams(): void {
		$this->expectException( RpcException::class );
		$this->expectExceptionCode( ErrorCode::INVALID_PARAMS );
		$this->newDispatcher()->dispatch(
			[ 'jsonrpc' => '2.0', 'method' => 'resources/read', 'id' => 1, 'params' => [ 'uri' => 'page://Nope' ] ],
			$this->newAuthority()
		);
	}

	public function testSkillsListRoutesToSkillsListMethod(): void {
		$result = $this->newDispatcher()->dispatch(
			[ 'jsonrpc' => '2.0', 'method' => 'skills/list', 'id' => 1 ],
			$this->newAuthority()
		);
		$this->assertSame( [ 'skills' => [] ], $result['result'] );
	}

	public function testPromptsListRoutesToPromptsListMethod(): void {
		$result = $this->newDispatcher()->dispatch(
			[ 'jsonrpc' => '2.0', 'method' => 'prompts/list', 'id' => 1 ],
			$this->newAuthority()
		);
		$this->assertCount( 1, $result['result']['prompts'] );
	}

	public function testInitializeAdvertisesResourcesPromptsAndSkillsCapabilities(): void {
		$result = $this->newDispatcher()->dispatch(
			[ 'jsonrpc' => '2.0', 'method' => 'initialize', 'id' => 1 ],
			$this->newAuthority()
		);
		$capabilities = $result['result']['capabilities'];

		$this->assertSame( [ 'listChanged' => false, 'subscribe' => false ], $capabilities['resources'] );
		$this->assertSame( [ 'listChanged' => false ], $capabilities['prompts'] );
		$this->assertSame(
			[ 'directoryRead' => false ],
			$capabilities['extensions']['io.modelcontextprotocol/skills']
		);
	}

	public function testInitializeInstructionsMentionsSkillsList(): void {
		$result = $this->newDispatcher()->dispatch(
			[ 'jsonrpc' => '2.0', 'method' => 'initialize', 'id' => 1 ],
			$this->newAuthority()
		);
		$this->assertStringContainsString( 'skills/list', $result['result']['instructions'] );
	}
}
