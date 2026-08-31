<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Skills;

use MediaWiki\Extension\Mcp\Skills\SkillRegistry;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Skills\SkillRegistry
 * @covers \MediaWiki\Extension\Mcp\Skills\Skill
 */
class SkillRegistryTest extends MediaWikiUnitTestCase {

	private function fixtureDir( string $sub ): string {
		return __DIR__ . "/fixtures/$sub";
	}

	public function testLoadsAWellFormedSkill(): void {
		$registry = new SkillRegistry( $this->fixtureDir( 'well-formed' ) );
		$skill = $registry->get( 'skill://well-formed/SKILL.md' );

		$this->assertNotNull( $skill );
		$this->assertSame( 'well-formed', $skill->getName() );
		$this->assertStringContainsString( 'Body content', $skill->getRawContent() );
	}

	public function testLoadsMultipleSkillsFromSiblingDirectories(): void {
		$registry = new SkillRegistry( $this->fixtureDir( 'well-formed' ) );
		$names = array_map( static fn ( $skill ) => $skill->getName(), $registry->list() );
		sort( $names );
		$this->assertSame( [ 'other-skill', 'well-formed' ], $names );
	}

	public function testSkillToArrayShapeMatchesTheSkillsExtensionSep(): void {
		$registry = new SkillRegistry( $this->fixtureDir( 'well-formed' ) );
		$array = $registry->get( 'skill://well-formed/SKILL.md' )->toArray();

		$this->assertSame( 'skill://well-formed/SKILL.md', $array['uri'] );
		$this->assertSame( 'well-formed', $array['frontmatter']['name'] );
		$this->assertSame( 'A well-formed test skill.', $array['frontmatter']['description'] );
		$this->assertSame( 'skill://well-formed/SKILL.md', $array['resources'][0]['uri'] );
		$this->assertStringStartsWith( 'sha256:', $array['resources'][0]['digest'] );
		$this->assertGreaterThan( 0, $array['resources'][0]['size'] );
	}

	public function testMalformedSkillIsSkippedNotFatal(): void {
		$registry = new SkillRegistry( $this->fixtureDir( 'malformed' ) );
		$this->assertSame( [], $registry->list() );
	}

	public function testNonexistentDirectoryYieldsAnEmptyRegistry(): void {
		$registry = new SkillRegistry( $this->fixtureDir( 'does-not-exist' ) );
		$this->assertSame( [], $registry->list() );
	}

	public function testHasAndGetAgreeOnUnknownUri(): void {
		$registry = new SkillRegistry( $this->fixtureDir( 'well-formed' ) );
		$this->assertFalse( $registry->has( 'skill://nope/SKILL.md' ) );
		$this->assertNull( $registry->get( 'skill://nope/SKILL.md' ) );
	}
}
