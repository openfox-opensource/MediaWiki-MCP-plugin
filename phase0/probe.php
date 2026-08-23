<?php
/**
 * Phase 0 throwaway WAF/limits probe. NOT part of Extension:Mcp.
 *
 * Purpose: confirm that 20i's edge / ModSecurity WAF passes a JSON-RPC
 * shaped POST body through to PHP untouched, and record the execution
 * limits every MCP tool will have to live within. See PLAN.md, "Phase 0 —
 * Host reality check".
 *
 * Deploy: copy this single file to the wiki's docroot, alongside
 * index.php / rest.php — e.g. https://wiki.example/probe.php
 * It has no dependency on MediaWiki and does not need the extension
 * installed.
 *
 * Test — does the WAF let a JSON-RPC POST through?
 *   curl -i -X POST https://wiki.example/probe.php \
 *     -H 'Content-Type: application/json' \
 *     -d '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{}}'
 *
 * A 403/406 (or any HTML error page) here, instead of the JSON below,
 * means ModSecurity is blocking the request before PHP even runs.
 * Contact 20i support for a whitelist before writing any extension code.
 *
 * Also check — does 20i intercept /.well-known/? (needed for Phase 3):
 *   curl -i https://wiki.example/.well-known/test.json
 * (drop a throwaway test.json next to this file's docroot dir first)
 *
 * Record the "php" block from the JSON response in PLAN.md / TODO.md —
 * that's the max_execution_time / memory_limit / post_max_size row in
 * the constraints table.
 *
 * DELETE THIS FILE from the docroot once Phase 0 is done. It has no
 * authentication and echoes back whatever is POSTed to it.
 */

declare( strict_types = 1 );

header( 'Content-Type: application/json' );
header( 'Cache-Control: no-store' );

$body = file_get_contents( 'php://input' );
$body = $body === false ? null : $body;

$decoded = null;
$jsonValid = false;
if ( $body !== null && $body !== '' ) {
	$decoded = json_decode( $body, true );
	$jsonValid = ( json_last_error() === JSON_ERROR_NONE );
}

$response = [
	'ok' => true,
	'request' => [
		'method' => $_SERVER['REQUEST_METHOD'] ?? null,
		'content_type' => $_SERVER['CONTENT_TYPE'] ?? ( $_SERVER['HTTP_CONTENT_TYPE'] ?? null ),
		'content_length' => $_SERVER['CONTENT_LENGTH'] ?? null,
		'origin' => $_SERVER['HTTP_ORIGIN'] ?? null,
		'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? null,
	],
	'body' => [
		'raw' => $body,
		'length' => $body === null ? 0 : strlen( $body ),
		'json_valid' => $jsonValid,
		'decoded' => $jsonValid ? $decoded : null,
	],
	'php' => [
		'version' => PHP_VERSION,
		'sapi' => PHP_SAPI,
		'max_execution_time' => ini_get( 'max_execution_time' ),
		'memory_limit' => ini_get( 'memory_limit' ),
		'post_max_size' => ini_get( 'post_max_size' ),
		'upload_max_filesize' => ini_get( 'upload_max_filesize' ),
	],
	'headers' => function_exists( 'getallheaders' ) ? getallheaders() : [],
	'server_time_utc' => gmdate( 'c' ),
];

echo json_encode( $response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
