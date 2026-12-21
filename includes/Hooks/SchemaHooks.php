<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Hooks;

use MediaWiki\Extension\Mcp\Rest\OAuthDiscoveryDocuments;
use MediaWiki\Installer\DatabaseUpdater;
use MediaWiki\Installer\Hook\LoadExtensionSchemaUpdatesHook;
use MediaWiki\MediaWikiServices;
use Wikimedia\AtEase\AtEase;

/**
 * Regenerates the root-level static copies of the OAuth discovery documents
 * every time maintenance/update.php runs, so a real MCP client's RFC 8414
 * second-hop discovery (which resolves relative to the bare authorization
 * server issuer, not wherever our REST routes happen to live) finds them at
 * the site root — see docs/superpowers/specs/2026-08-25-oauth-route-c-design.md
 * §3.2 for why the REST-routed copies alone aren't enough.
 *
 * This hook fires in a context where the global service locator is not
 * fully initialised and the "services"/"optional_services" ObjectFactory
 * options are unavailable for its handler (see
 * LoadExtensionSchemaUpdatesHook's own docs) — so, like LoggerFactory's
 * static-factory exemption elsewhere in this codebase, MediaWikiServices::
 * getInstance() is used directly here rather than injected.
 */
final class SchemaHooks implements LoadExtensionSchemaUpdatesHook {

	/**
	 * @param DatabaseUpdater $updater
	 */
	public function onLoadExtensionSchemaUpdates( $updater ) {
		$updater->addExtensionUpdate( [ [ self::class, 'generateWellKnownFiles' ] ] );
	}

	public static function generateWellKnownFiles( DatabaseUpdater $updater ): bool {
		// phpcs:ignore MediaWiki.NamingConventions.ValidGlobalName.allowedPrefix -- $IP is a standard MediaWiki global (the install path), not one this extension defines.
		global $IP;

		$config = MediaWikiServices::getInstance()->getMainConfig();
		if ( !$config->get( 'McpWriteDiscoveryFiles' ) ) {
			return true;
		}
		$siteRoot = self::siteRootFromInstallPath( $IP, (string)$config->get( 'ScriptPath' ) );

		$failures = self::writeDocuments( "$siteRoot/.well-known", [
			'oauth-protected-resource' => OAuthDiscoveryDocuments::protectedResource( $config ),
			'oauth-authorization-server' => OAuthDiscoveryDocuments::authorizationServer( $config ),
		] );

		foreach ( $failures as $failure ) {
			$updater->output( "Mcp: $failure — OAuth discovery may not work for clients that " .
				"require root-level .well-known/ documents.\n" );
		}

		return true;
	}

	/**
	 * Derives the site's document root from MediaWiki's own install path
	 * and $wgScriptPath: $wgScriptPath is the URL path from the site root
	 * to this install, so climbing that many directory levels up from $IP
	 * recovers the site root on the filesystem — assuming a direct,
	 * unrewritten correspondence between URL path and directory nesting
	 * (true for a plain subdirectory install; not guaranteed under a
	 * reverse proxy or custom rewrite rules). $_SERVER['DOCUMENT_ROOT'],
	 * which MediaWiki's own installer prefers when available (see
	 * SqliteInstaller::getGlobalDefaults()), isn't set at all in this
	 * hook's context — update.php runs from the CLI, with no web request
	 * behind it — so this is the best signal available here.
	 */
	public static function siteRootFromInstallPath( string $installPath, string $scriptPath ): string {
		$segments = array_values( array_filter(
			explode( '/', trim( $scriptPath, '/' ) ),
			static fn ( string $segment ): bool => $segment !== ''
		) );

		return $segments === [] ? $installPath : dirname( $installPath, count( $segments ) );
	}

	/**
	 * @param string $directory Directory to write into, created if missing.
	 * @param array<string,array> $documents Filename => JSON-encodable content.
	 * @return string[] Human-readable failure messages, one per file that
	 *   could not be created or written; empty if everything succeeded.
	 */
	public static function writeDocuments( string $directory, array $documents ): array {
		// mkdir() emits a PHP warning on failure in addition to returning
		// false (e.g. a file already occupying part of the path) — this
		// codebase's test environment promotes that warning to an
		// uncaught error, so it's suppressed via MediaWiki's own AtEase
		// wrapper (not a bare @, which mediawiki-codesniffer flags) and
		// handled entirely via the checked return value / is_dir()
		// re-check below.
		if ( !is_dir( $directory ) ) {
			AtEase::suppressWarnings();
			$created = mkdir( $directory, 0755, true );
			AtEase::restoreWarnings();
			if ( !$created && !is_dir( $directory ) ) {
				return [ "could not create directory $directory" ];
			}
		}

		$failures = [];
		foreach ( $documents as $filename => $content ) {
			$path = "$directory/$filename";
			if ( file_put_contents( $path, json_encode( $content, JSON_UNESCAPED_SLASHES ) . "\n" ) === false ) {
				$failures[] = "could not write $path";
			}
		}

		return $failures;
	}
}
