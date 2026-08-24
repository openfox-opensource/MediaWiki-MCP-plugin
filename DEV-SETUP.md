# Dev environment setup

How to get a local MediaWiki core checkout and this extension's own tooling
working — written so a fresh clone, a new sandbox, or a lost environment can
reproduce it without rediscovering the same dead ends. Referenced from
`AGENTS.md`; kept as a separate file so `AGENTS.md` stays focused on how to
work on the code rather than how to set up the machine.

## Local MediaWiki checkout

This repo has no MediaWiki core in it. One is needed to check API usage
against real source rather than memory — grep it before trusting a method
signature. If `mediawiki-core/` doesn't exist (fresh clone, new sandbox,
lost environment), recreate it:

```bash
# Shallow clone of the REL1_43 branch — matches this project's target LTS.
# Gitignored (see .gitignore); never commit it.
git clone --depth 1 --branch REL1_43 https://github.com/wikimedia/mediawiki.git mediawiki-core
```

This gives you `mediawiki-core/includes/` — core source, enough to check
API signatures. It does *not* give you `mediawiki-core/vendor/` — core's
own Composer dependencies, needed to actually bootstrap MediaWiki or run
its PHPUnit test runner. Populate it the same way as this extension's own
`vendor/` below:

```bash
cd mediawiki-core
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-interaction --prefer-dist
```

This is a much bigger dependency tree than this extension's own (phan,
parsoid, guzzle, monolog, remex-html, …) and can take several minutes. The
alternative, `git submodule update --init vendor`, pulls from
`gerrit.wikimedia.org`, which was unreachable in the sandbox this was built
in — `composer install` is the reliable path (see network note below).

Also not initialized, and not needed for this extension: the extension/skin
submodules (AbuseFilter, VisualEditor, Vector, etc.) declared in core's
`.gitmodules`.

**Network note**, in case a future sandbox's egress policy differs:
`codeload.github.com` (tarball/zip downloads) and `gerrit.wikimedia.org`
were both blocked when this was set up, but `github.com` itself (plain
`git clone` over HTTPS) and `repo.packagist.org` (Composer's registry)
were reachable — so `git clone` from GitHub and `composer install` both
worked even though a direct tarball download didn't. If one route is
blocked, try the other before concluding the host won't cooperate.

## This extension's own vendor/

Separate from MediaWiki core: this repo's `composer.json` (dev-only deps —
mediawiki-codesniffer, parallel-lint, minus-x) needs its own `vendor/`
before `composer test`/`composer fix` will run:

```bash
COMPOSER_ALLOW_SUPERUSER=1 composer install   # ALLOW_SUPERUSER only needed running as root
composer test
```

A `Failed to download ... from dist: Could not authenticate against
github.com` line during install is expected without a GitHub token —
Composer falls back to cloning from source automatically and still
succeeds. Only worry if every fallback also fails.

`.phpcs.xml` at the repo root scopes phpcs to this repo, excluding
`vendor/`, `mediawiki-core/`, `node_modules/`, and `phase0/` (throwaway
host probes, not part of the extension — see `phase0/README.md`).

**Known false positive:** `MediaWiki.Usage.NullableType.ExplicitNullableTypes`
(from `mediawiki-codesniffer` v45) flags `mixed $x = null` and wants to
"fix" it to `?mixed $x = null` — but `?mixed` is a PHP fatal error (`mixed`
already includes `null`; the language doesn't allow nullable-prefixing it).
Don't run `composer fix` on a line like that — suppress with
`// phpcs:ignore MediaWiki.Usage.NullableType.ExplicitNullableTypes -- ...`
and a comment explaining why, as done in `includes/Protocol/RpcException.php`.

## Running this extension's PHPUnit unit tests

`tests/phpunit/unit/` needs MediaWiki core's PHPUnit runner — this
extension's own `vendor/` doesn't include PHPUnit itself. Two things are
needed beyond the `mediawiki-core/vendor/` install above, both **outside
this repo, inside `mediawiki-core/`, and not committed anywhere** (harmless
local scaffolding — `mediawiki-core/` is entirely gitignored):

1. **Register the extension** so MediaWiki's test runner can find it:

   ```bash
   ln -s /home/user/MediaWiki-MCP-plugin mediawiki-core/extensions/Mcp
   ```

2. **A minimal `LocalSettings.php`** in `mediawiki-core/`. Unit tests never
   touch a database — MediaWiki's PHPUnit bootstrap detects a unit-only run
   and skips `Setup.php`'s full bootstrap entirely — but a settings file
   still has to *exist* so a subprocess can read which extensions are
   loaded. SQLite config is enough; nothing needs to actually connect:

   ```bash
   mkdir -p /tmp/mw-test-db
   cat > mediawiki-core/LocalSettings.php <<'EOF'
   <?php
   $wgSitename = "TestWiki";
   $wgScriptPath = "";
   $wgServer = "http://localhost";
   $wgArticlePath = "/wiki/$1";
   $wgDBtype = "sqlite";
   $wgDBname = "testwiki";
   $wgSQLiteDataDir = "/tmp/mw-test-db";
   $wgSecretKey = "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcd";
   $wgUpgradeKey = "01234567";
   $wgLanguageCode = "en";
   error_reporting( E_ALL & ~E_DEPRECATED );
   wfLoadExtension( 'Mcp' );
   EOF
   ```

   Sanity-check extension discovery works before running the full suite:

   ```bash
   cd mediawiki-core && php tests/phpunit/getPHPUnitExtensionsAndSkins.php
   # should print extensions/Mcp/extension.json and its tests/phpunit path
   ```

Then run the tests, any of these equivalent ways:

```bash
cd mediawiki-core

# One file directly (fastest for iterating on a single test):
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Protocol/DispatcherTest.php

# The extensions:unit testsuite, filtered to one class:
php vendor/bin/phpunit -c phpunit.xml.dist --testsuite=extensions:unit --filter DispatcherTest --testdox

# Everything (core + all registered extensions' unit tests — ~3000 tests,
# a few seconds; good smoke test that nothing conflicts with core):
COMPOSER_ALLOW_SUPERUSER=1 composer phpunit:unit
```

Verified 2026-08-24: `DispatcherTest` passes 15/15 (14 written tests plus
PHPUnit's own `@covers`-validity check), and the full `composer
phpunit:unit` run (2987 tests across core and this extension) stays green
with the extension registered — no autoload or naming conflicts.
