<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Resources;

use MediaWiki\Title\NamespaceInfo;
use MediaWiki\Title\TitleFactory;

/**
 * Parses $wgMcpResourceFilters entries into structured filter conditions —
 * see the Phase 5 design spec's §3.2 table for the four pattern kinds.
 */
final class ResourceFilterParser {

	/** The tag name applied by a bare {{#mcpresource:}} with no argument. */
	public const DEFAULT_TAG = 'MCP Resource';

	private function __construct() {
	}

	/** The page_props key a given tag name is stored/queried under. */
	public static function tagPagePropName( string $tag ): string {
		return 'mcp-resource:' . strtolower( trim( $tag ) );
	}

	/**
	 * @param array $rawFilters $wgMcpResourceFilters as configured.
	 * @param NamespaceInfo $namespaceInfo
	 * @param TitleFactory $titleFactory Unused: namespace resolution goes
	 *   through NamespaceInfo::getCanonicalIndex() rather than the design
	 *   spec's originally-prescribed TitleFactory::newFromText() approach
	 *   (see §3.2's table) — an unrecognized prefix passed to
	 *   newFromText() silently resolves into the Main namespace with a
	 *   colon-containing title rather than failing, which would incorrectly
	 *   treat an unrecognized namespace wildcard as valid (see
	 *   testUnrecognizedNamespaceWildcardIsIgnoredNotFatal). This
	 *   deliberately narrows support to canonical English namespace names
	 *   only — localized/alias names are not resolved, a known v1 gap.
	 *   $titleFactory is kept unused so closing that gap later (with the
	 *   NS_MAIN-collision guard this comment describes) isn't a signature
	 *   change.
	 * @return array{allPages: bool, contentNamespaces: bool, namespaces: int[], tags: string[]}
	 */
	public static function parse(
		array $rawFilters,
		NamespaceInfo $namespaceInfo,
		TitleFactory $titleFactory
	): array {
		$result = [
			'allPages' => false,
			'contentNamespaces' => false,
			'namespaces' => [],
			'tags' => [],
		];

		foreach ( $rawFilters as $entry ) {
			if ( !is_string( $entry ) || $entry === '' ) {
				continue;
			}

			if ( $entry === '**' ) {
				$result['allPages'] = true;
			} elseif ( $entry === '*' ) {
				$result['contentNamespaces'] = true;
			} elseif ( str_ends_with( $entry, ':*' ) ) {
				$nsName = substr( $entry, 0, -2 );
				$normalized = strtolower( str_replace( ' ', '_', $nsName ) );
				$nsId = $namespaceInfo->getCanonicalIndex( $normalized );
				if ( $nsId !== null ) {
					$result['namespaces'][] = $nsId;
				}
			} else {
				$result['tags'][] = $entry;
			}
		}

		return $result;
	}
}
