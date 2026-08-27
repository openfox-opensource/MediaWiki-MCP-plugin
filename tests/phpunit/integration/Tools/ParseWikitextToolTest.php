<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Tools;

use MediaWiki\Extension\Mcp\Tools\ParseWikitextTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\ParseWikitextTool
 * @group Database
 */
class ParseWikitextToolTest extends MediaWikiIntegrationTestCase {

	private function newTool(): ParseWikitextTool {
		return new ParseWikitextTool(
			$this->getServiceContainer()->getParserFactory(),
			$this->getServiceContainer()->getTitleFactory()
		);
	}

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [ 'read' ] );
	}

	public function testParsesBoldWikitextToHtml(): void {
		$result = $this->newTool()
			->execute( [ 'wikitext' => "'''bold text'''" ], $this->newAuthority() )
			->toArray();

		$this->assertFalse( $result['isError'] );
		$this->assertStringContainsString( '<b>bold text</b>', $result['content'][0]['text'] );
	}

	public function testResolvesTemplateContextFromGivenTitle(): void {
		$this->insertPage( 'Template:GreetTest', 'Hello from a template.' );

		$result = $this->newTool()
			->execute(
				[ 'wikitext' => '{{GreetTest}}', 'title' => 'ParseContextTest-' . __FUNCTION__ ],
				$this->newAuthority()
			)
			->toArray();

		$this->assertFalse( $result['isError'] );
		$this->assertStringContainsString( 'Hello from a template.', $result['content'][0]['text'] );
	}

	public function testWorksWithoutAnExplicitTitle(): void {
		$result = $this->newTool()
			->execute( [ 'wikitext' => 'Plain text.' ], $this->newAuthority() )
			->toArray();

		$this->assertFalse( $result['isError'] );
		$this->assertStringContainsString( 'Plain text.', $result['content'][0]['text'] );
	}

	public function testRejectsEmptyWikitext(): void {
		$result = $this->newTool()->execute( [ 'wikitext' => '' ], $this->newAuthority() )->toArray();
		$this->assertTrue( $result['isError'] );
	}

	public function testRejectsMissingWikitextArgument(): void {
		$result = $this->newTool()->execute( [], $this->newAuthority() )->toArray();
		$this->assertTrue( $result['isError'] );
	}

	public function testRejectsInvalidTitle(): void {
		$result = $this->newTool()
			->execute( [ 'wikitext' => 'x', 'title' => '<>' ], $this->newAuthority() )
			->toArray();
		$this->assertTrue( $result['isError'] );
	}

	public function testRefusesWithoutReadPermission(): void {
		$authority = new SimpleAuthority( new UserIdentityValue( 0, 'Blind' ), [] );

		$result = $this->newTool()
			->execute( [ 'wikitext' => "'''bold text'''" ], $authority )
			->toArray();

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'permission', $result['content'][0]['text'] );
	}
}
