<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Protocol\Methods;

use MediaWiki\Extension\Mcp\Protocol\Methods\SkillsListMethod;
use MediaWiki\Extension\Mcp\Skills\SkillRegistry;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Protocol\Methods\SkillsListMethod
 */
class SkillsListMethodTest extends MediaWikiUnitTestCase {

	public function testListsEverySkillInTheRegistry(): void {
		$fixtureDir = dirname( __DIR__, 2 ) . '/Skills/fixtures/well-formed';
		$method = new SkillsListMethod( new SkillRegistry( $fixtureDir ) );

		$result = $method->handle( [], new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ) );

		$this->assertCount( 2, $result['skills'] );
	}

	public function testEmptyRegistryReturnsEmptyList(): void {
		$method = new SkillsListMethod( new SkillRegistry( '/nonexistent' ) );
		$result = $method->handle( [], new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] ) );
		$this->assertSame( [ 'skills' => [] ], $result );
	}
}
