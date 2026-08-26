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
// and instanceof behave correctly in this test file. The guard below calls
// class_exists() with its default one-argument form — i.e. autoloading IS
// attempted — so on an environment where a real Extension:OAuth install is
// present, the autoloader finds and loads the real class first and this
// stub is never declared; the real class is used instead, and PHPUnit's
// createMock() against it works normally since mocks don't invoke the real
// constructor. Only when no real install is autoloadable does this stub get
// declared.
if ( !class_exists( SessionProvider::class ) ) {
	// phpcs:ignore MediaWiki.Files.ClassMatchesFilename.NotMatch -- must match the real class name, explained above.
	class SessionProvider {
	}
}
