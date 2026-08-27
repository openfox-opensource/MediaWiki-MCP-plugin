<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Integration\Tools;

use MediaWiki\Extension\Mcp\Tools\GetSiteInfoTool;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Tools\GetSiteInfoTool
 */
class GetSiteInfoToolTest extends MediaWikiIntegrationTestCase {

	private function newTool(): GetSiteInfoTool {
		return new GetSiteInfoTool(
			$this->getServiceContainer()->getMainConfig(),
			$this->getServiceContainer()->getNamespaceInfo()
		);
	}

	private function newAuthority(): SimpleAuthority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );
	}

	public function testReportsMediaWikiVersion(): void {
		$result = $this->newTool()->execute( [], $this->newAuthority() )->toArray();

		$this->assertFalse( $result['isError'] );
		$this->assertStringContainsString( MW_VERSION, $result['content'][0]['text'] );
	}

	public function testReportsMainNamespaceAsUnnamed(): void {
		$result = $this->newTool()->execute( [], $this->newAuthority() )->toArray();

		$this->assertStringContainsString( '0:(Main)', $result['content'][0]['text'] );
	}

	public function testReportsThisExtensionAsInstalled(): void {
		$result = $this->newTool()->execute( [], $this->newAuthority() )->toArray();

		$this->assertStringContainsString( 'Mcp', $result['content'][0]['text'] );
	}

	public function testInputSchemaHasNoRequiredArguments(): void {
		$schema = $this->newTool()->getInputSchema();
		$this->assertArrayNotHasKey( 'required', $schema );
	}
}
