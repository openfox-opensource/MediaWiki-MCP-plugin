<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Skills;

use MediaWiki\Extension\Mcp\Skills\SkillRegistry;
use MediaWiki\Extension\Mcp\Skills\SkillResourceProvider;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Skills\SkillResourceProvider
 */
class SkillResourceProviderTest extends MediaWikiUnitTestCase {

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );
	}

	public function testSupportsUriOnlyMatchesTheSkillScheme(): void {
		$provider = new SkillResourceProvider( new SkillRegistry( __DIR__ . '/fixtures/well-formed' ) );
		$this->assertTrue( $provider->supportsUri( 'skill://well-formed/SKILL.md' ) );
		$this->assertFalse( $provider->supportsUri( 'page://Main_Page' ) );
	}

	public function testReadReturnsTheSkillsRawContentAsMarkdown(): void {
		$provider = new SkillResourceProvider( new SkillRegistry( __DIR__ . '/fixtures/well-formed' ) );
		$content = $provider->read( 'skill://well-formed/SKILL.md', $this->newAuthority() );

		$this->assertNotNull( $content );
		$array = $content->toArray();
		$this->assertSame( 'text/markdown', $array['mimeType'] );
		$this->assertStringContainsString( 'Body content', $array['text'] );
	}

	public function testReadReturnsNullForAnUnknownSkill(): void {
		$provider = new SkillResourceProvider( new SkillRegistry( __DIR__ . '/fixtures/well-formed' ) );
		$this->assertNull( $provider->read( 'skill://nope/SKILL.md', $this->newAuthority() ) );
	}
}
