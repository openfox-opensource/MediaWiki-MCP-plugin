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

**Known Composer 2.9+ friction:** `composer install` can fail at the
dependency-resolution stage (not the post-install audit step, so
`--no-audit` doesn't help) because `mediawiki/mediawiki-codesniffer ^45.0`
transitively requires a `squizlabs/php_codesniffer` release flagged with a
known security advisory (`PKSA-rdkp-vv9z-mjkg`), and Composer blocks
installing flagged packages by default. This repo's `composer.json`
already sets `config.audit.block-insecure: false` to allow the install —
scoped to this repo only, since `mediawiki-codesniffer` is dev-only
tooling that never ships with the extension (see AGENTS.md's "no runtime
Composer dependencies" constraint). **Never** work around this instead by
running `composer config --global audit.block-insecure false` — that's a
persistent, machine-wide change affecting every other Composer project on
the machine, not just this one.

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
# From this repo's own root — runs this extension's whole unit-test
# directory as a group (nothing core's or any other extension's):
composer phpunit

cd mediawiki-core

# One file directly (fastest for iterating on a single test):
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit/Protocol/DispatcherTest.php

# Same trick, pointed at the whole unit/ directory instead of one file —
# this is what the composer script above runs, just from mediawiki-core/:
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/unit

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

Verified 2026-08-30: this repo's own `composer phpunit` (the
directory-scoped invocation above, run from this repo's root) passes
98/98 tests, 227 assertions, against a freshly set-up `mediawiki-core/`.
`tests/phpunit/phpunit.php` prints its own `DEPRECATED: ... Use `composer
phpunit` instead` notice when invoked directly — that's mediawiki-core's
own composer script it's pointing at, not this repo's; harmless either
way and expected on every run.

## Running this extension's PHPUnit integration tests

`tests/phpunit/integration/` tests touch real `MediaWikiServices` (a DB
connection, page creation, job queue) instead of pure logic. Unlike the
unit tests above, they need an actually-*installed* wiki — a stub
`LocalSettings.php` that merely points at a SQLite path is not enough;
MediaWiki clones the real schema's tables to build each test's isolated
copy, and cloning fails with `InvalidArgumentException: Empty list of
tables to clone` if that schema was never created. If your
`mediawiki-core/LocalSettings.php` is still the minimal one from the unit
test section above, install a real wiki over it first:

```bash
cd mediawiki-core
php maintenance/install.php \
  --dbtype sqlite \
  --dbpath "$(pwd -W)/.mw-test-db" \
  --dbname testwiki \
  --scriptpath "" \
  --server "http://localhost" \
  --lang en \
  --pass "TestPassword1234" \
  "TestWiki" "Admin"
```

This overwrites `mediawiki-core/LocalSettings.php` with a fully generated
one (real secret keys, the SQLite path baked in, etc.) — append
`wfLoadExtension( 'Mcp' );` (and, optionally,
`error_reporting( E_ALL & ~E_DEPRECATED );`) back onto the end of it
afterwards, same as the unit-test recipe does.

**Windows note:** don't use `/tmp/...` for `--dbpath` (or `$wgSQLiteDataDir`
generally) on Windows. Git Bash's `/tmp` and native `php.exe`'s idea of
`/tmp` are different directories (`C:\Program Files\Git\tmp` vs `C:\tmp`),
so a path that looks fine from Git Bash silently doesn't exist for PHP,
producing a confusing `DBConnectionError: No database connection` with no
mention of the path problem. Use an absolute path under `mediawiki-core/`
instead, as above.

**Windows note:** this PHP build ships `pdo_sqlite`, `sqlite3`, `fileinfo`,
and `intl` as available-but-disabled extensions (commented out in
`php.ini`). `composer install` needs `fileinfo`/`intl`; any
`@group Database` test needs `pdo_sqlite`/`sqlite3`. Uncomment all four
`extension=...` lines in the `php.ini` reported by `php --ini` (a
machine-wide file, not part of this repo) if `composer install` fails on
missing extensions or a DB test fails with `No database connection` even
after fixing the path above.

Once the wiki is installed, run the tests:

```bash
# From this repo's own root — runs this extension's whole integration-test
# directory as a group:
composer phpunit:integration

cd mediawiki-core

# One file directly:
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration/Tools/GetCategoryMembersToolTest.php

# The whole integration/ directory as a group — what the composer script
# above runs, just from mediawiki-core/:
php tests/phpunit/phpunit.php extensions/Mcp/tests/phpunit/integration

# One file via vendor/bin/phpunit directly, with readable per-test output:
php vendor/bin/phpunit -c phpunit.xml.dist extensions/Mcp/tests/phpunit/integration/Tools/GetCategoryMembersToolTest.php --testdox
```

Verified 2026-08-24 (Windows): both `GetCategoryMembersToolTest` files pass
this way — 5/5 unit, 4/4 integration (3 written tests plus PHPUnit's
`@covers`-validity check in each). The full `extensions:unit` suite via
`php vendor/bin/phpunit -c phpunit.xml.dist --testsuite=extensions:unit`
also stays green (27 tests).

Verified 2026-08-30: this repo's own `composer phpunit:integration` (the
directory-scoped invocation above, run from this repo's root) passes
84/84 tests, 199 assertions, against a freshly installed test wiki (SQLite,
via `maintenance/install.php` as above). Same benign `DEPRECATED:` notice
as the unit-test run.

**Known gap, not specific to this extension — do not confuse with the
commands above:** *this checkout's own* `phpunit.xml.dist` (i.e.
mediawiki-core's, not this repo's `composer.json`) only declares an
`integration` testsuite (core's own `tests/phpunit/integration/`) — there
is no `extensions:integration`, `core:integration`, or `skins:integration`
testsuite, even though mediawiki-core's own `composer.json` has a
`phpunit:integration` script (and the equivalent direct
`--testsuite=extensions:integration` invocation) that reference exactly
those names. Both silently report "No tests executed!" rather than
erroring. This is a different script from *this repo's* `composer
phpunit:integration` above (a different `composer.json`, run from a
different directory) — ours sidesteps the gap entirely by pointing
`phpunit.php` straight at this extension's own `integration/` directory
instead of relying on the missing testsuite name. Don't rely on
mediawiki-core's `composer phpunit:integration` (run from inside
`mediawiki-core/`) to have executed this extension's integration tests —
use this repo's own `composer phpunit:integration`, or one of the direct
`phpunit.php` invocations above, which were verified to actually execute
them.

**Windows note:** if this machine has `core.autocrlf=true` set in git config
(a personal/global setting, not something this repo controls or should
change), `composer test`'s `phpcs` step will report
`Generic.Files.LineEndings.InvalidEOLChar` on files across the entire repo,
including ones you never touched — git rewrites LF to CRLF on checkout for
every file, but the *committed* blobs stay pure LF (verify with `git
show HEAD:<path>` vs. the on-disk copy, or `git cat-file -p
:<path>` for a staged file). This is not a real defect; three separate
implementation sessions independently rediscovered and confirmed this before
it was written down here. To check only the files you actually changed:
`vendor/bin/phpcs <files...>` (bypassing the repo-wide `phpcs -sp` in
`composer test`), or `vendor/bin/phpcs -sp --exclude=Generic.Files.LineEndings`
to see everything else cleanly. Do not change `core.autocrlf` to fix
this — it's a machine-wide git setting outside this repo's scope.

Local credentials for live testing might be found in @docs/CREDENTIALS.md,
but the file is referenced in .gitignore so may not always be present.
