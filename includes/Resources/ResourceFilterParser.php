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
	 * @param TitleFactory $titleFactory
	 * @return array{allPages: bool, contentNamespaces: bool, namespaces: int[], tags: string[]}
	 */
	// $titleFactory is unused in this first cut — namespace resolution goes
	// through NamespaceInfo::getCanonicalIndex() directly, which only
	// handles canonical English names (localized namespace aliases are a
	// known v1 gap, not required now — see the design spec). Kept as a
	// parameter so closing that gap later isn't a signature change; if
	// `composer test` flags it as unused, add the real suppression
	// mediawiki-codesniffer wants rather than guessing one here.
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
