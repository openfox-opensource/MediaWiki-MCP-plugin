<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use Config;
use MediaWiki\Permissions\Authority;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Title\NamespaceInfo;

final class GetSiteInfoTool implements Tool {

	private Config $config;
	private NamespaceInfo $namespaceInfo;

	public function __construct( Config $config, NamespaceInfo $namespaceInfo ) {
		$this->config = $config;
		$this->namespaceInfo = $namespaceInfo;
	}

	public function getName(): string {
		return 'get-site-info';
	}

	public function getDescription(): string {
		return 'Report general information about this wiki: MediaWiki version, site name, '
			. 'configured namespaces, and installed extensions.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => (object)[],
		];
	}

	public function execute( array $arguments, Authority $authority ): ToolResult {
		$namespaces = [];
		foreach ( $this->namespaceInfo->getCanonicalNamespaces() as $id => $name ) {
			$namespaces[] = $id . ':' . ( $name !== '' ? $name : '(Main)' );
		}

		$extensions = array_keys( ExtensionRegistry::getInstance()->getAllThings() );
		sort( $extensions );

		$lines = [
			'MediaWiki version: ' . MW_VERSION,
			'Site name: ' . $this->config->get( 'Sitename' ),
			'Namespaces: ' . implode( ', ', $namespaces ),
			'Installed extensions/skins: ' . ( $extensions !== [] ? implode( ', ', $extensions ) : '(none)' ),
		];

		return ToolResult::text( implode( "\n", $lines ) );
	}
}
