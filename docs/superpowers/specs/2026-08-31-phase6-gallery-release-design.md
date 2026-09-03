# Phase 6 — Gallery Release Prep (1.0.0)

**Status:** approved design, not yet implemented. Elaborates TODO.md's
Phase 6 bullets (`Assess the whole codebase according to the official best
practice...`, `Prepare and publish the extension to the MediaWiki
extension gallery...`, `README.md install/config story independent of
this specific host`, `LICENSE/i18n completeness check`, `Confirm... Route
B vs Route C auto-detection... on a wiki this project's author doesn't
control`) into a concrete, ordered task list.

## 1. Problem

TODO.md's Phase 6 section names five broad goals but no mechanism for any
of them: "assess against best practice" doesn't say which practices apply
to a self-hosted, single-operator MediaWiki extension vs. which apply only
to Wikimedia's own production cluster; "publish to the gallery" doesn't
say which of two very different processes that means; and none of the
five bullets is scoped precisely enough to hand to an implementer.

This spec is the result of auditing the codebase against
[mediawiki.org's actual "Best practices for extensions" guide](https://www.mediawiki.org/wiki/Best_practices_for_extensions)
(fetched in full 2026-08-31) and its two "further reading" links, then
resolving every genuine ambiguity found during that audit through direct
discussion. It replaces TODO.md's five vague bullets with the ordered
task list in §3, backed by the full compliance matrix in §4.

## 2. Decisions

**"The gallery" means the mediawiki.org `Extension:Mcp` page, not
`Special:ExtensionDistributor`.** The guide's own "further reading" link,
"Writing an extension for deployment," turned out to describe Wikimedia's
*production-cluster onboarding* process end to end — a WMF-team
stewardship commitment, a Gerrit/Phabricator project, Beta Cluster
staging, a production tracking task, `make-wmf-branch` — none of which
applies to a third-party, self-hosted extension not seeking adoption by
Wikimedia's own wikis. Separately, `Special:ExtensionDistributor` itself
turned out to be populated from extensions hosted in Wikimedia's own
Gerrit (`gerrit.wikimedia.org`, `mediawiki/extensions/*`), which is the
same heavyweight process by another door. The guide's actual, achievable
MUST — "create a summary page for your extension on the wiki to let
people know about the extension, and where to download it" — is what
"gallery" means here: an `Extension:Mcp` page on mediawiki.org pointing at
this project's existing GitHub Releases (already automated by
`.github/workflows/release.yml`).

**Task order runs from fully-self-contained to externally-dependent.**
Every task below except the last (§3.6) is code, config, or docs this
repo fully controls and can verify itself. The `Extension:Mcp` page is
the one task with an external dependency — it needs a human to paste it
into mediawiki.org — and it should describe an extension that has already
finished the rest of this list, not one that's still catching up to its
own documentation. So it runs last regardless of the guide's own section
ordering, and the two i18n/CI SHOULDs that share code-area with an
adjacent MUST are folded into that MUST's task rather than deferred to a
separate pass (§3.2, §3.3).

**Two items from TODO.md's original Phase 6 bullets are explicitly
deferred, not dropped:**
- Live-verifying Route B's auto-detection needs a second MediaWiki
  install without `Extension:OAuth` — `wiki.example` has OAuth
  installed, so it only ever exercises Route C. No such second wiki is
  available right now. Route B stays unit/integration tested (already
  the case — `RequestAuthenticatorTest`) but not live-verified on a real
  non-OAuth wiki. Reopen when a second wiki becomes available.
- `Special:ExtensionDistributor` listing itself (the Gerrit-hosted path)
  stays out of scope entirely — a possible future project, not part of
  1.0.0.

**Full `phpunit`/`phpunit:integration` stays out of CI.** `composer test`
(parallel-lint, minus-x, phpcs) needs nothing beyond this repo's own
`vendor/`. The PHPUnit suites need a `mediawiki-core/` checkout inside the
CI runner — `DEV-SETUP.md` already documents that this checkout's own
`composer install` and Git clone routinely hit registry/host flakiness
even from a normal dev machine; reproducing that flakiness inside CI
without anyone present to route around it (the "try `git clone` from
GitHub instead of `codeload.github.com`" kind of workaround this project
has already needed once) is a cost this phase doesn't need to take on.
`composer test` alone still satisfies the guide's actual SHOULD ("run
MediaWiki-CodeSniffer... in CI").

## 3. Tasks

### 3.1 Write-tool CSRF gate (security fix)

**Finding.** `McpPostHandler` never overrides `Handler::requireSafeAgainstCsrf()`
(defaults to `false` in MediaWiki core — `mediawiki-core/includes/Rest/Handler.php:1175`).
`ToolsCallMethod::handle()` gates write tools purely on
`$authority->isRegistered()` (`includes/Protocol/Methods/ToolsCallMethod.php:48`),
with no awareness of *how* that `Authority` was authenticated. When
neither Route B nor Route C applies — Route B unconfigured, or a request
simply omits `Authorization` even when Route B *is* configured
(`includes/Auth/RequestAuthenticator.php:35-42`) — the resolved `Authority`
is `Handler::getAuthority()`'s ambient session, which per
`RequestAuthenticator`'s own docblock is "the caller's ordinary session
Authority": a ordinary logged-in cookie session, not necessarily
anonymous. A registered user's browser, cookie-authenticated, can
currently call `create-page`/`update-page`/`delete-page`/`move-page`/
`undelete-page` with no CSRF token of any kind.

**Why not just flip `requireSafeAgainstCsrf()`.** `Handler::checkSession()`
(`mediawiki-core/includes/Rest/Handler.php:450-457`) enforces it at the
framework level, before `execute()` runs, by checking
`$this->session->getProvider()->safeAgainstCsrf()` — and
`SessionProvider::safeAgainstCsrf()` defaults to `false`
(`mediawiki-core/includes/Session/SessionProvider.php:664-666`), a default
`CookieSessionProvider` never overrides. Route B's shared bearer token
isn't a registered `SessionProvider` at all — it's parsed by this
extension's own `RequestAuthenticator`, entirely inside `execute()`, which
only runs *after* `checkSession()` has already passed. A bare `curl`
Route B request (no cookie) still resolves its ambient session through
the default `CookieSessionProvider` before `RequestAuthenticator` ever
sees the bearer token — so turning `requireSafeAgainstCsrf()` on would
hard-reject every Route B request with a 400 before the extension's own
auth logic runs, breaking every wiki relying on Route B (any install
without `Extension:OAuth`).

**Fix: gate at the application level, not the framework level.** Only
Route A's *ambient* fallback is the CSRF-exposed path — Route B and
Route C both require a caller to present a credential (a shared secret,
or an OAuth token) that a forged cross-site request can't produce. So the
fix threads a second signal alongside `Authority` end to end, and the
`WriteTool` gate checks both.

`AuthenticationOutcome` (`includes/Auth/AuthenticationOutcome.php`) gains
a required second constructor/factory argument:

```php
public static function success( Authority $authority, bool $isExplicitlyAuthenticated ): self
public function isExplicitlyAuthenticated(): bool
```

Call sites, each declaring which route it represents:
- `RequestAuthenticator::authenticate()` line 37 (Route B not configured →
  ambient fallback): `success( $fallback, false )`.
- Same method, line 41 (Route B configured but header absent → ambient
  fallback): `success( $fallback, false )`.
- Same method, line 74 (Route B token verified): `success( $serviceUser, true )`.
- `McpPostHandler::resolveOAuthAuthority()` line 428: its single success
  return currently covers two cases under one path — genuine Route C
  (the OAuth `SessionProvider` engaged and validated the token) and the
  "OAuth extension loaded but this particular request didn't use it,
  ordinary Route A applies" fallback its own docblock describes
  (lines 402-412). The already-computed `$isOAuthSession` boolean is
  exactly the right value: `success( $authority, $isOAuthSession )`.

`McpPostHandler::execute()` (around line 278, where
`$authority = $outcome->getAuthority();` already lives) also captures
`$isExplicitlyAuthenticated = $outcome->isExplicitlyAuthenticated();` and
passes it into `Dispatcher::dispatch()`.

`Dispatcher::dispatch( array $decoded, Authority $authority, bool $isExplicitlyAuthenticated ): ?array`
and its private `call( string $method, array $params, Authority $authority, bool $isExplicitlyAuthenticated ): array`
both gain the parameter. Only the `tools/call` case in `call()`'s switch
actually uses it — the other nine method constructions (`tools/list`,
`resources/list`, `resources/read`, `skills/list`, `skills/get`,
`prompts/list`, `prompts/get`, `initialize`, `notifications/initialized`/
`ping`) keep their existing two-argument `handle( $params, $authority )`
signature unchanged.

`ToolsCallMethod::handle( array $params, Authority $authority, bool $isExplicitlyAuthenticated ): array`
gate becomes:

```php
if ( $tool instanceof WriteTool && ( !$authority->isRegistered() || !$isExplicitlyAuthenticated ) ) {
    return ToolResult::error( 'This tool requires authentication.' )->toArray();
}
```

Same client-visible error either way — an ambient-session-only caller is
treated identically to an unauthenticated one for writes, matching the
existing message so no client-facing behavior contract changes except the
newly-closed gap itself. Read-only tools are entirely unaffected: they
never reach this branch, so Route A keeps working for reads exactly as
today.

**Tests to add:**
- `AuthenticationOutcomeTest`: `isExplicitlyAuthenticated()` reflects the
  factory argument for both success cases.
- `RequestAuthenticatorTest`: both ambient-fallback paths (Route B
  unconfigured; header absent) assert `isExplicitlyAuthenticated() ===
  false`; the verified-token path asserts `true`.
- A new regression test (in `ToolsCallMethodTest` or
  `McpPostHandlerTest`, whichever already has the lighter-weight fixture
  for constructing a registered, non-explicit `Authority`): a registered
  user's `Authority` with `isExplicitlyAuthenticated: false` gets the
  same `"This tool requires authentication."` rejection from a write
  tool that an anonymous caller gets, while the identical `Authority`
  still succeeds against a read-only tool.
- `DispatcherTest`: update every existing `dispatch()`/`call()` call site
  for the new parameter; add a case proving the flag reaches
  `ToolsCallMethod` (e.g. a registered-but-not-explicit `Authority`
  calling a write tool through the full `Dispatcher`, asserting the same
  rejection end to end).
- Existing Route B/C write-tool integration tests
  (`CreatePageToolTest`/`UpdatePageToolTest`/etc., and anything in
  `McpPostHandlerTest` exercising a full authenticated write) must still
  pass unchanged — they're the proof this fix doesn't regress the two
  legitimate write paths.

**Docs:** add a note to `PLAN.md` §5 documenting this as a deliberate
decision — Route A is read-only by design; only Route B or Route C can
authorize a write tool — so a future reader (or a security reviewer)
finds the reasoning next to the auth design it modifies, not just in this
spec.

### 3.2 CI: `composer test` + banana-checker

Add `.github/workflows/test.yml`: on push and pull_request, install this
repo's own dev `vendor/` (`composer install`) and run `composer test`
(parallel-lint, minus-x, phpcs — exactly the local command from
`AGENTS.md`, no new script needed). This alone satisfies the guide's
"SHOULD run MediaWiki-CodeSniffer... in CI" for the parts that don't need
`mediawiki-core/` (see §2 for why the PHPUnit suites stay out).

Bundle the i18n-lint SHOULD ("lint message files using banana-checker")
into this same workflow, since it's the same "add automated checking"
task and touches the same file. banana-checker
(`gerrit.wikimedia.org/g/mediawiki/tools/banana-checker`) is an npm tool,
and `AGENTS.md` states "No Node.js" as a project-wide constraint — but
`.gitignore`'s existing comment on `node_modules/` ("only ever used for
the Inspector CLI during dev; never a runtime dep") already establishes
that Node.js is tolerated for dev-time tooling, just never shipped or
required at runtime. Run it via `npx` as a CI-only step (`npx
banana-checker i18n/en.json` or whatever its actual current invocation
turns out to be once installed — verify against its real CLI at
implementation time rather than guessing the flag here) — nothing added
to this repo's own dependency tree, no `package.json`, consistent with
the existing Inspector-CLI precedent.

### 3.3 Internationalization & Accessibility pass

This extension has almost no traditional wiki-UI message surface:
`i18n/en.json` has exactly one real key (`mcp-desc`), already 1:1 matched
with `qqq.json` (verified 2026-08-31 — zero keys missing either
direction). Nearly everything else a caller sees — tool names,
descriptions, JSON-RPC error text — is MCP protocol content consumed by
an LLM client, not wiki chrome rendered to a human visitor, which is why
`wfMessage()` doesn't apply to it the way it would to a normal
extension's UI strings. That's a real, defensible design position, but
it's never been written down anywhere a reviewer would find it — so it
reads as an oversight instead of a decision. Write it into `PLAN.md`
(near the protocol/architecture sections) as an explicit note: this
extension's message surface is deliberately minimal because its output
is machine-consumed protocol content, not rendered UI, with `mcp-desc`
(the `Special:Version` description) as the one genuine exception.

Two guide SHOULDs get a real answer instead of a skip:
- "Document whether functions accept wikitext vs. HTML" — audit every
  tool's `inputSchema` description in `includes/Tools/*.php` for content
  parameters (`create-page`'s `content`, `update-page`'s equivalent, and
  any others taking page body text) and confirm each explicitly says
  "wikitext." Spot-checked during this spec's own research:
  `CreatePageTool::getInputSchema()`'s `content` property already reads
  "Wikitext content of the new page." — the pattern exists; this task is
  confirming it holds for every write tool, not introducing it.
- "Escape parameters near output, not at source" — audit the same tool
  files (plus `WikiPageResourceProvider` and the parser function hook)
  for any place a caller-supplied string is escaped or sanitized before
  it's stored/returned rather than at the point it's actually rendered
  or embedded. Given this extension deals almost entirely in raw
  wikitext round-tripped as-is (never rendered to HTML by this
  extension itself — `parse-wikitext` is the one exception and already
  delegates to MediaWiki's own `Parser`), this is expected to be a quick
  confirmation, not a rewrite.

The Accessibility guide itself is out of scope by the source guide's own
words — quoted directly in this project's audit: "currently considered
optional pending further discussion" — and doesn't meaningfully apply
regardless, since this extension renders no HTML and ships no JS/CSS;
its entire output is JSON-RPC. Document that reasoning in the compliance
matrix (§4) rather than doing RTL/language-converter/screen-reader work
against a surface that doesn't exist.

### 3.4 `README.md` refresh

Two concrete staleness bugs, not a host-independence rewrite — the
Installation section already uses `<your-wiki>` placeholders throughout
and was never actually host-specific (verified 2026-08-31; the only
`evogamer.co.uk`/wiki-specific text in the whole file is the top status
paragraph reporting *this project's own* live-verification history,
which is correct to keep as-is):

- Installation step 6 (`README.md:104-106`) still says "no OAuth setup
  needed yet, since authentication lands in Phase 3" — stale since Phase
  3 shipped. Replace with real guidance: after `wfLoadExtension('Mcp')`
  and `update.php`, a fresh install is read-only until the operator
  configures either Route B (`$wgMcpBearerToken`/`$wgMcpServiceUsername`)
  or has `Extension:OAuth` already installed (Route C, auto-detected).
  Point at the Configuration section's table for the specific settings.
- The Layout section (`README.md:112-123`) predates Phase 5 — missing
  `includes/Resources/`, `includes/Skills/`, `includes/Prompts/`,
  `skills/`. Bring it in line with `AGENTS.md`'s own layout table
  (already correct as of the Phase 5 branch review), which is the
  canonical version to copy from.

### 3.5 `CHANGELOG.md`

Added at the user's request during spec review — a proper user-facing
release history was missing, and `TODO.md` isn't a substitute: it mixes
completed work with unchecked future phases, manual-verification
checklists, deployment runbooks, and open questions, none of which
belongs in front of someone deciding whether to install this extension.
`TODO.md` stays exactly as-is (explicit decision, made during spec
review) — this is a new, separate, derived artifact, not a replacement.

**Format:** [Keep a Changelog](https://keepachangelog.com/en/1.1.0/)
conventions (`## [version] - date` headers, `### Added`/`Changed`/
`Fixed`/`Security` subsections), adapted for one thing this project's
versioning does that a stock changelog doesn't expect: the odd/even
beta/verified convention `README.md`'s own Releases section already
documents. One entry per git tag, not one entry per phase — every odd
tag is a genuine, separately downloadable GitHub Release (`release.yml`
fires on every tag, not just even ones), so collapsing an odd/even pair
into a single entry would silently drop a real release from the record.
Label each entry's status inline (`(beta)` / `(live-verified)`) rather
than inventing a new heading level for it.

**Source material** — eleven tags exist today, oldest first: `0.4.0`,
`0.5.0`, `v0.5.5`, `v0.6.0`, `v0.7.0`, `v0.7.5`, `v0.7.6`, `v0.7.7`,
`v0.8.0`, `v0.9.0`, `v0.10.0` (`git for-each-ref refs/tags
--sort=creatordate` gives dates and each tag's own already-written
summary message verbatim — every tag message from `v0.6.0` onward is
already a good changelog entry in miniature; earlier ones need slightly
more padding from `TODO.md`'s matching phase section). Cross-reference
each tag against `TODO.md`'s corresponding phase section for the
detail a bare tag message compresses away (e.g. `v0.10.0`'s tag message
doesn't mention the anonymous write-tool regression check by name the
way `TODO.md`'s own entry does — pull that level of detail in, don't
just copy the tag message verbatim). Phase 0/1 predate `0.4.0` (no tag) —
give the changelog a brief untagged preamble entry or fold that history
into `0.4.0`'s own entry rather than inventing a phantom version number
for it; confirm which by reading `TODO.md`'s Phase 0/1 sections at
implementation time.

**Not a moving target:** this task produces the changelog for everything
up to and including `v0.10.0` (already tagged). It does not need to stay
open through the rest of this phase's own tasks (§3.1's fix will
eventually ship as new tags of its own) — those get their own changelog
entries when they're tagged, following the same convention, same as any
future release would.

### 3.6 `Extension:Mcp` mediawiki.org page

Drafted last (see §2 for why), as a file in this repo
(`docs/superpowers/mediawiki-org-extension-page-draft.wikitext`) for you
to paste into a new `Extension:Mcp` page on mediawiki.org yourself — that
page lives on an external wiki under your own account, which this repo
and this project's tooling have no access to. Link to `CHANGELOG.md`
(§3.5) from a "Release history" or "Changelog" section on the page,
rather than duplicating its content there.

Required sections, per the guide's actual MUST ("brief description of
functionality," "documentation of provided hooks," "list of all
dependencies and installation instructions") plus the standard
`{{Extension}}` infobox fields every `Extension:` page carries:

- `{{Extension}}` infobox: name Mcp, status stable, type `other` (matches
  `extension.json`), license BSD-3-Clause, download link to the GitHub
  Releases page, MediaWiki version requirement `>= 1.43.0`.
- A description paragraph (adapted from this repo's own `README.md`
  opening paragraph).
- Installation section (mirrors `README.md`'s, once §3.4 lands).
- Configuration section (the settings table, adapted from `README.md`'s
  — already accurate and host-independent).
- "Hooks used" — `LoadExtensionSchemaUpdates`, `ParserFirstCallInit`
  (both consumed, not provided). Note: this extension defines zero hooks
  of its own for other extensions to consume (confirmed 2026-08-31 — no
  `HookContainer`/`Hooks::run` call anywhere in `includes/`), so the
  guide's "document provided hooks via the ExtensionHook template" MUST
  is vacuously satisfied — say so explicitly on the page rather than
  leaving the section looking incomplete.
- Appropriate `Extension:` page categories (per the guide's MUST) — at
  minimum a MediaWiki-version compatibility category and a functional
  one (e.g. an API/REST-related category); exact category names to be
  confirmed against mediawiki.org's current category tree at
  implementation time rather than guessed here.

## 4. Compliance matrix

Every MUST/SHOULD/OPTIONAL item from the guide, and this codebase's
status against it as of 2026-08-31. This is the artifact that satisfies
TODO.md's "assess the whole codebase according to the official best
practice" bullet — not a task in §3, but the record of having done it.

### Workflow & Distribution
| Item | Status |
| --- | --- |
| MUST: Phabricator + code review + perf/security review before WMF deployment | N/A — not seeking Wikimedia-cluster adoption (see §2) |
| SHOULD: design for any wiki, avoid hardcoded org details | Compliant — grepped `includes/` for `evogamer`/`wiki`/`EvoGamer`/`MCPBot`, zero matches; only appear in test fixtures and docs |
| SHOULD: 2+ co-maintainers | Not met — solo project; accepted limitation, not fixable via code |
| OPTIONAL: Docker/Vagrant setup guides | Skipped — optional, low value for a single-host-targeted extension |

### Required Files & Structure
| Item | Status |
| --- | --- |
| MUST: `extension.json` | Present, complete |
| MUST: `LICENSE`/`COPYING` | Present — full 29-line BSD-3-Clause text, verified not a stub |
| MUST: `i18n/` with localization JSON | Present |
| MUST: `i18n/qqq.json` | Present, 1:1 key match with `en.json` |
| Standard layout: `src`/`includes` | `includes/`, PSR-4 |
| `modules`/`resources` (JS/CSS) | N/A — no JS/CSS, this is a server-side REST API extension |
| `maintenance/` | N/A — no CLI scripts needed |
| `sql/` | N/A — no new database tables (uses core `page`/`page_props` read-only) |
| `tests/` | Present — unit + integration split |
| `README.md` | Present — refreshed per §3.4 |

### Code Quality & Architecture
| Item | Status |
| --- | --- |
| MUST: structured logging, extension-specific channel | Compliant — `LoggerFactory::getInstance('Mcp')`, `includes/Rest/McpPostHandler.php:139` |
| MUST: Wikimedia-Rdbms for all DB access | Compliant — `IConnectionProvider`/`IDatabase` throughout `includes/Resources/` |
| MUST: MediaWiki coding conventions | Enforced continuously via `mediawiki-codesniffer`/`composer test`; now also in CI (§3.2) |
| MUST: `LoadExtensionSchemaUpdates` for DB changes | N/A — no schema changes; hook is registered (`SchemaHooks`) but this extension makes none of its own |
| MUST: `Html`/`Sanitizer` for validation | N/A in the traditional sense — this extension emits JSON and raw wikitext, never constructs HTML itself (`parse-wikitext` delegates entirely to core's own `Parser`) |
| MUST: Composer for third-party PHP libs | Compliant by having none — explicit "no runtime Composer dependencies" constraint (`AGENTS.md`) |
| MUST: hooks instead of workarounds | Compliant — `ParserFirstCallInit` for the `{{#mcpresource:}}` parser function, `LoadExtensionSchemaUpdates` for future-proofing |
| SHOULD: DI with service classes | Compliant — `ServiceWiring.php` |
| SHOULD: same functionality via API and GUI | N/A — this extension *is* an API, there's no parallel GUI surface to keep in sync |
| SHOULD: avoid global state/singletons | Compliant — constructor injection throughout, verified by this project's own testability (185 unit tests with no MediaWiki bootstrap) |
| SHOULD: PSR-4 `MediaWiki\Extension\<Name>` | Compliant — `MediaWiki\Extension\Mcp\` |
| SHOULD: one class per file | Compliant |
| SHOULD: CodeSniffer/Phan/ESLint/Stylelint in CI | Partially addressed by §3.2 (phpcs only — no ESLint/Stylelint since there's no JS/CSS; Phan not currently run, out of scope for this phase) |
| SHOULD: PHPUnit/QUnit coverage | PHPUnit: strong (339 tests across unit+integration as of 0.10.0). QUnit: N/A, no JS |
| SHOULD: parser tests for parser functions | Not present in MediaWiki's own `.txt` ParserTest format — `{{#mcpresource:}}`'s behavior is instead covered by `ParserFunctionHooksTest` (PHPUnit integration test). Judged sufficient; a formal ParserTest file is low marginal value for one simple registration-marker function. Not added in this phase. |

### Internationalization & Accessibility
Addressed in full by §3.3.

### Security
| Item | Status |
| --- | --- |
| MUST: escape shell arguments | N/A — no shell/process-execution calls anywhere in `includes/` (grepped, zero matches) |
| MUST: CSRF protection on writes | Gap found and fixed — §3.1 |
| MUST: preserve privacy handling (checkuser/suppression/deletion) | Compliant — `delete-page`/`undelete-page` go through MediaWiki's own `DeletePageFactory`/`UndeletePageFactory`, inheriting core's own suppression/visibility handling rather than reimplementing it |
| SHOULD: standard CSRF token system | Superseded by §3.1's route-based gate — a token system doesn't fit an API meant for non-browser/service callers as the primary case |
| SHOULD: avoid regex on sanitized HTML | N/A — no HTML sanitization performed by this extension |
| SHOULD: load resources locally, no external domains | Compliant — no external network calls anywhere in `includes/` |
| SHOULD: community discussion before new user rights/groups | N/A — this extension defines no new user rights or groups |

### Documentation Requirements
| Item | Status |
| --- | --- |
| MUST: `Extension:Mcp` page | Addressed by §3.6 |
| MUST: proper categories | Addressed by §3.6 |
| MUST: brief functionality description | Addressed by §3.6 |
| MUST: document provided hooks | Vacuously satisfied — this extension provides zero hooks of its own; noted explicitly on the page (§3.6) |
| MUST: dependency list + install instructions | Compliant via `README.md` (§3.4) and the mirrored mediawiki.org page |
| SHOULD: compatibility policy statement | Compliant — `extension.json`'s `requires.MediaWiki` plus `AGENTS.md`'s explicit "do not use APIs added after 1.43" |
| SHOULD: centralized config docs | Compliant — `README.md`'s Configuration table, mirrored to `extension.json`'s own `config` descriptions |
| SHOULD: README with install guidance | Compliant, refreshed by §3.4 |
| SHOULD: `foreign-resources.yaml` | N/A — no vendored frontend third-party assets |
| OPTIONAL: help pages, screenshots, WikiApiary listing | Skipped — this extension has no end-user-facing UI to screenshot; WikiApiary listing is a possible future step, not blocking 1.0.0 |

### Database & Performance
| Item | Status |
| --- | --- |
| MUST: `LoadExtensionSchemaUpdates` for schema changes | N/A — no schema changes |
| MUST: Rdbms for all DB ops | Compliant (see above) |
| MUST: never modify core tables | Compliant — read-only queries against `page`/`page_props` only |
| SHOULD: distributed environment support | Compliant by construction — no local filesystem/in-process state assumed anywhere; `$wgMcpRateLimit` uses `MainObjectStash`, not a local cache |
| SHOULD: indexes/primary keys | N/A — no new tables |
| SHOULD: caching where necessary | N/A / already minimal — this is a thin pass-through API; MediaWiki's own revision/page caching applies underneath it |
| SHOULD: abstract schema approach | N/A — no schema |
| SHOULD: uninstall maintenance script | N/A — nothing this extension creates (no tables, no persistent state) needs an uninstall script |

### Testing Requirements
Covered above (Code Quality & Architecture, PHPUnit row).

### Additional Guidelines
| Item | Status |
| --- | --- |
| Use `WebRequest`, not `$_GET`/`$_POST` | Compliant — `$this->getRequest()` (the REST `Handler`'s own request object) used throughout |
| Prefer hooks over novel mechanisms | Compliant |
| `ExtensionRegistry::getInstance()` for paths (don't assume `/extensions`) | N/A — this extension reads no filesystem paths relative to its own install location at runtime, other than the bundled `skills/*/SKILL.md` files, which `SkillRegistry` locates via `__DIR__`-relative resolution, not a hardcoded `/extensions/Mcp` assumption — confirmed safe for a differently-named or differently-located install |
| Avoid very large files / excessive nesting | Compliant — largest files are `McpPostHandler.php` and `TODO.md`'s own tracking; no `includes/` class file has grown unwieldy |

## 5. Testing/verification plan

- §3.1: unit tests as listed in that section; full local `composer
  phpunit`/`phpunit:integration` run before considering the task done;
  live-verify the actual rejection against `wiki.example`
  (an ambient-session request — i.e. one with no `Authorization` header —
  against a write tool should get the same `"This tool requires
  authentication."` result it already gets for a fully anonymous
  request) once deployed. Also live-verify that a Route C
  (OAuth)-authorized write (e.g. `update-page`) still succeeds — the fix
  relies on a hard `instanceof \MediaWiki\Extension\OAuth\SessionProvider`
  check (`includes/Rest/McpPostHandler.php` around lines 419-420) that
  this repo can't fully exercise from source alone, since
  `Extension:OAuth` isn't vendored in this repo's
  `mediawiki-core/extensions/`; a false negative here (OAuth writes
  silently breaking) is exactly the kind of regression only a live check
  would catch.
- §3.2: confirm the new workflow actually runs and goes green on a real
  PR before merging it (not just reading the YAML).
- §3.3: no new automated test — this is an audit-and-document task;
  "done" means the `PLAN.md` note exists and every write tool's content
  parameter description was actually re-read, not assumed compliant.
- §3.4: no automated test — proofread the refreshed sections against the
  actual current feature set (Phase 3 through 5) before considering done.
- §3.5: no automated test — cross-check every entry against its actual
  tag message and `TODO.md` section (`git for-each-ref` output is the
  ground truth for versions and dates); done means all eleven existing
  tags have an entry, not just the recent, easy-to-summarize ones.
- §3.6: the draft file existing in this repo is the deliverable; actually
  publishing it to mediawiki.org is yours to do (external account), not
  something to mark done on this repo's behalf.

## 6. Out of scope (explicit, so it isn't relitigated)

Phabricator/Gerrit/WMF stewardship, Beta Cluster staging,
`Special:ExtensionDistributor` listing (the Gerrit-hosted path),
Translatewiki.net formal message-translation submission (optional per the
guide; this extension's one real message key doesn't justify the
onboarding overhead), RTL/language-converter testing (no rendered UI to
test), Docker/Vagrant setup guides (optional), QUnit (no JS to test),
Selenium/browser tests (optional, no UI), a formal MediaWiki ParserTest
file for `{{#mcpresource:}}` (judged low marginal value — see the Testing
row above), and live Route B verification on a second wiki (deferred per
§2, not dropped).
