<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Tools;

use MediaWiki\Extension\Mcp\Tools\GetCategoryMembersTool;
use MediaWiki\Permissions\Authority;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\Title\TitleFactory;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\GetCategoryMembersTool
 */
class GetCategoryMembersToolTest extends MediaWikiUnitTestCase {

	private function newTool(): GetCategoryMembersTool {
		// None of the cases below reach the DB, so an unconfigured mock is fine.
		return new GetCategoryMembersTool(
			$this->createMock( TitleFactory::class ),
			$this->createMock( IConnectionProvider::class )
		);
	}

	private function newAuthority(): Authority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );
	}

	public function testMissingCategoryIsAnError(): void {
		$result = $this->newTool()->execute( [], $this->newAuthority() )->toArray();
		$this->assertTrue( $result['isError'] );
	}

	public function testEmptyCategoryIsAnError(): void {
		$result = $this->newTool()->execute( [ 'category' => '' ], $this->newAuthority() )->toArray();
		$this->assertTrue( $result['isError'] );
	}

	public function testNonIntegerLimitIsAnError(): void {
		$result = $this->newTool()
			->execute( [ 'category' => 'Foo', 'limit' => 'lots' ], $this->newAuthority() )
			->toArray();
		$this->assertTrue( $result['isError'] );
	}

	public function testNonStringOffsetIsAnError(): void {
		$result = $this->newTool()
			->execute( [ 'category' => 'Foo', 'offset' => 42 ], $this->newAuthority() )
			->toArray();
		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'offset', $result['content'][0]['text'] );
	}

	/**
	 * The cursor is "<hex-encoded cl_sortkey>:<cl_from>"; anything else must
	 * be rejected outright rather than hex2bin()'d/cast into garbage and
	 * silently treated as "start from the beginning".
	 *
	 * @dataProvider provideMalformedOffsets
	 */
	public function testMalformedHexOffsetIsAnError( string $offset ): void {
		$result = $this->newTool()
			->execute( [ 'category' => 'Foo', 'offset' => $offset ], $this->newAuthority() )
			->toArray();
		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'offset', $result['content'][0]['text'] );
	}

	public static function provideMalformedOffsets(): array {
		return [
			'not hex at all' => [ 'not-a-cursor' ],
			'odd number of hex digits' => [ 'abc:1' ],
			'hex with a trailing newline' => [ "4142:1\n" ],
			'hex with whitespace' => [ '41 42:1' ],
			'missing cl_from tie-breaker' => [ '4142' ],
			'non-numeric cl_from' => [ '4142:abc' ],
			'missing sortkey half' => [ ':1' ],
		];
	}
}
