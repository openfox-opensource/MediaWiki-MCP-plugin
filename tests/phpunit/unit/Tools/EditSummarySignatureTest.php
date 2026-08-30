<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Tools;

use MediaWiki\Extension\Mcp\Tools\EditSummarySignature;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\EditSummarySignature
 */
class EditSummarySignatureTest extends MediaWikiUnitTestCase {

	public function testAppendUsesTheDefaultSignature(): void {
		$signature = new EditSummarySignature( 'via MCP' );
		$this->assertSame( 'Fixed typo (via MCP)', $signature->append( 'Fixed typo' ) );
	}

	public function testDefaultForUsesTheDefaultSignature(): void {
		$signature = new EditSummarySignature( 'via MCP' );
		$this->assertSame( 'Created via MCP', $signature->defaultFor( 'Created' ) );
	}

	public function testDescribeDefaultQuotesTheDefaultSummary(): void {
		$signature = new EditSummarySignature( 'via MCP' );
		$this->assertSame(
			'Defaults to "Created via MCP" if omitted.',
			$signature->describeDefault( 'Created' )
		);
	}

	public function testCustomSignatureReplacesTheDefaultTag(): void {
		$signature = new EditSummarySignature( 'via Claude' );
		$this->assertSame( 'Fixed typo (via Claude)', $signature->append( 'Fixed typo' ) );
		$this->assertSame( 'Created via Claude', $signature->defaultFor( 'Created' ) );
	}

	public function testEmptySignatureDisablesTheTagEntirely(): void {
		$signature = new EditSummarySignature( '' );
		$this->assertSame( 'Fixed typo', $signature->append( 'Fixed typo' ) );
		$this->assertSame( 'Created', $signature->defaultFor( 'Created' ) );
		$this->assertSame( 'Defaults to "Created" if omitted.', $signature->describeDefault( 'Created' ) );
	}

	public function testWhitespaceOnlySignatureIsTreatedAsDisabled(): void {
		$signature = new EditSummarySignature( '   ' );
		$this->assertSame( 'Fixed typo', $signature->append( 'Fixed typo' ) );
	}
}
