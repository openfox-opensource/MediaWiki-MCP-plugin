<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\OAuth;

// Test-only stand-in for Extension:OAuth's real SessionProvider class.
// McpPostHandler::resolveOAuthAuthority() checks
// `class_exists( '\MediaWiki\Extension\OAuth\SessionProvider' )` before an
// `instanceof` test — class_exists() returns false for a class that isn't
// actually loaded, regardless of what a PHPUnit mock claims to be, so
// mocking the real (uninstalled) class would fatal with "class does not
// exist" rather than behave like a normal mock. Declaring a minimal real
// class with the exact same fully-qualified name makes both class_exists()
// and instanceof behave correctly in this test file. Guarded so it never
// redeclares if a real Extension:OAuth install is ever present in the same
// test run.
if ( !class_exists( SessionProvider::class, false ) ) {
	// phpcs:ignore MediaWiki.Files.ClassMatchesFilename.NotMatch -- must match the real class name, explained above.
	class SessionProvider {
	}
}
