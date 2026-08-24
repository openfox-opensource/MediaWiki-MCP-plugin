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
API signatures — but deliberately *not*:

- `mediawiki-core/vendor/` — core's own Composer dependencies, needed to
  actually bootstrap MediaWiki or run its PHPUnit test runner
  (`tests/phpunit/phpunit.php`). `composer install` inside `mediawiki-core/`
  works (see network note below); the alternative, `git submodule update
  --init vendor`, pulls from `gerrit.wikimedia.org`, which was unreachable
  in the sandbox this was built in.
- Extension/skin submodules (AbuseFilter, VisualEditor, Vector, etc.) —
  irrelevant to this extension; not initialized.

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
