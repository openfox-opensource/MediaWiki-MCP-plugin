<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Skills;

use MediaWiki\Extension\Mcp\Skills\SkillRegistry;
use MediaWikiUnitTestCase;

/**
 * Validates the real skills/ directory bundled with this extension —
 * distinct from SkillRegistryTest, which tests the loader logic against
 * fixtures.
 *
 * @covers \MediaWiki\Extension\Mcp\Skills\SkillRegistry
 * @covers \MediaWiki\Extension\Mcp\Skills\Skill
 */
class BundledSkillsTest extends MediaWikiUnitTestCase {

	private function skillsDirectory(): string {
		return dirname( __DIR__, 4 ) . '/skills';
	}

	public function testAtLeastThreeBundledSkillsLoad(): void {
		$registry = new SkillRegistry( $this->skillsDirectory() );
		$this->assertGreaterThanOrEqual( 3, count( $registry->list() ) );
	}

	public function testEveryBundledSkillHasANonEmptyNameAndDescription(): void {
		$registry = new SkillRegistry( $this->skillsDirectory() );
		foreach ( $registry->list() as $skill ) {
			$array = $skill->toArray();
			$this->assertNotSame( '', $array['frontmatter']['name'] );
			$this->assertNotSame( '', $array['frontmatter']['description'] );
		}
	}
}
