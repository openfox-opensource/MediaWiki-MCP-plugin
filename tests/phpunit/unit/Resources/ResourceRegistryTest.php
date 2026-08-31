<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tests\Unit\Resources;

use MediaWiki\Extension\Mcp\Resources\ResourceContent;
use MediaWiki\Extension\Mcp\Resources\ResourceProvider;
use MediaWiki\Extension\Mcp\Resources\ResourceRegistry;
use MediaWiki\Permissions\Authority;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Mcp\Resources\ResourceRegistry
 */
class ResourceRegistryTest extends MediaWikiUnitTestCase {

	private function newAuthority(): Authority {
		return new SimpleAuthority( new UserIdentityValue( 0, 'Test' ), [] );
	}

	public function testReadReturnsNullWhenNoProviderMatches(): void {
		$registry = new ResourceRegistry();
		$this->assertNull( $registry->read( 'bogus://x', $this->newAuthority() ) );
	}

	public function testReadDispatchesToTheFirstMatchingProvider(): void {
		$provider = new class implements ResourceProvider {
			public function supportsUri( string $uri ): bool {
				return str_starts_with( $uri, 'test://' );
			}

			public function read( string $uri, Authority $authority ): ?ResourceContent {
				return ResourceContent::text( $uri, 'text/plain', 'hello' );
			}
		};

		$registry = new ResourceRegistry();
		$registry->register( $provider );

		$content = $registry->read( 'test://a', $this->newAuthority() );
		$this->assertNotNull( $content );
		$this->assertSame(
			[ 'uri' => 'test://a', 'mimeType' => 'text/plain', 'text' => 'hello' ],
			$content->toArray()
		);
	}

	public function testListReturnsAnEmptyPageWhenNoListableProviderIsRegistered(): void {
		$registry = new ResourceRegistry();
		$this->assertSame(
			[ 'resources' => [], 'nextCursor' => null ],
			$registry->list( 50, null, $this->newAuthority() )
		);
	}
}
