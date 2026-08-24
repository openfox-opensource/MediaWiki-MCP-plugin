<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Tools;

use MediaWiki\Extension\Mcp\Tools\GetCategoryMembersTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\GetCategoryMembersTool
 * @group Database
 */
class GetCategoryMembersToolTest extends MediaWikiIntegrationTestCase {

	private function newTool(): GetCategoryMembersTool {
		return new GetCategoryMembersTool(
			$this->getServiceContainer()->getTitleFactory(),
			$this->getServiceContainer()->getConnectionProvider()
		);
	}

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [ 'read' ] );
	}

	public function testEmptyCategoryReportsNoMembers(): void {
		$result = $this->newTool()->execute(
			[ 'category' => 'Nonexistent-' . __FUNCTION__ ],
			$this->newAuthority()
		);

		$this->assertFalse( $result->toArray()['isError'] );
		$this->assertStringContainsString( 'No members found', $result->toArray()['content'][0]['text'] );
	}

	public function testPaginatesAcrossMultipleCalls(): void {
		$category = 'PagingTest-' . __FUNCTION__;
		$this->insertPage( 'PageA-' . __FUNCTION__, "[[Category:$category]]" );
		$this->insertPage( 'PageB-' . __FUNCTION__, "[[Category:$category]]" );
		$this->insertPage( 'PageC-' . __FUNCTION__, "[[Category:$category]]" );
		$this->runJobs();

		$tool = $this->newTool();
		$authority = $this->newAuthority();

		$firstPage = $tool->execute( [ 'category' => $category, 'limit' => 2 ], $authority )->toArray();
		$firstText = $firstPage['content'][0]['text'];
		$this->assertStringContainsString( 'More members available', $firstText );
		$this->assertMatchesRegularExpression( '/offset="([^"]+)"/', $firstText, $firstText );
		preg_match( '/offset="([^"]+)"/', $firstText, $matches );
		$cursor = $matches[1];
		// The cursor is a hex-encoded cl_sortkey: raw binary sortkey bytes
		// would be mangled to U+FFFD by the REST JSON encoder under an ICU
		// collation, corrupting the client's continuation point.
		$this->assertMatchesRegularExpression( '/^(?:[0-9a-f]{2})+$/', $cursor );

		$secondPage = $tool->execute(
			[ 'category' => $category, 'limit' => 2, 'offset' => $cursor ],
			$authority
		)->toArray();
		$secondText = $secondPage['content'][0]['text'];
		$this->assertStringNotContainsString( 'More members available', $secondText );

		// Together, the two pages cover all three inserted pages exactly once.
		$combined = $firstText . "\n" . $secondText;
		$this->assertStringContainsString( 'PageA-' . __FUNCTION__, $combined );
		$this->assertStringContainsString( 'PageB-' . __FUNCTION__, $combined );
		$this->assertStringContainsString( 'PageC-' . __FUNCTION__, $combined );
	}

	public function testUnreadableMembersAreExcludedButCursorStillAdvances(): void {
		$category = 'PermTest-' . __FUNCTION__;
		$this->insertPage( 'Visible-' . __FUNCTION__, "[[Category:$category]]" );
		$this->insertPage( 'Hidden-' . __FUNCTION__, "[[Category:$category]]" );
		$this->runJobs();

		// An authority that can read nothing.
		$blindAuthority = new SimpleAuthority( new UserIdentityValue( 0, 'Blind' ), [] );

		$result = $this->newTool()->execute(
			[ 'category' => $category, 'limit' => 1 ],
			$blindAuthority
		)->toArray();
		$text = $result['content'][0]['text'];
		$this->assertStringContainsString( 'no visible members', $text );
		$this->assertStringContainsString( 'More members available', $text );
	}

	public function testFullyUnreadableLastPageIsIndistinguishableFromAnEmptyCategory(): void {
		$category = 'PermTerminalTest-' . __FUNCTION__;
		$this->insertPage( 'SecretA-' . __FUNCTION__, "[[Category:$category]]" );
		$this->insertPage( 'SecretB-' . __FUNCTION__, "[[Category:$category]]" );
		$this->runJobs();

		$blindAuthority = new SimpleAuthority( new UserIdentityValue( 0, 'Blind' ), [] );

		// A limit large enough to cover every member in one page: nothing is
		// visible and there is no next page, so the response must not leak
		// that the category has content at all.
		$result = $this->newTool()->execute(
			[ 'category' => $category, 'limit' => 50 ],
			$blindAuthority
		)->toArray();

		$this->assertFalse( $result['isError'] );
		$text = $result['content'][0]['text'];
		$this->assertSame( "No members found in category \"$category\".", $text );
		$this->assertStringNotContainsString( 'no visible members', $text );
		$this->assertStringNotContainsString( 'More members available', $text );
	}
}
