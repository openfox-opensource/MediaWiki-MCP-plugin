# Phase 5 — Resources, Skills, and a Prompts Stub (0.9.0 → 0.10.0)

**Status:** approved design, not yet implemented. Supersedes TODO.md's
original two-pair Phase 5 plan (`resources/*` alone as 0.9.0/0.10.0, then a
separate `prompts/*` pair). See PLAN.md §7 Phase 5 for the plan-level intent
this replaces.

## 1. Problem

TODO.md's Phase 5 originally scoped `resources/*` (wiki pages) and
`prompts/*` (a wiki-authored `Prompts:` namespace) as two separate
code-complete/verify pairs. Two things changed that:

1. A third capability was requested: a **skills list**, so a client knows
   how to use this server's tools well — not wiki content, but usage
   guidance for the MCP surface itself. Investigation found this maps to a
   real (if still **draft, unaccepted**) MCP extension SEP —
   `io.modelcontextprotocol/skills` — rather than anything in the base
   spec. It shares a dependency with `resources/*` (skill files are read via
   `resources/read`), so bundling them avoids building the read primitive
   twice.
2. `prompts/*` turned out to be real, used functionality — Claude Code
   surfaces server prompts directly as slash commands
   (`/mcp__<server>__<prompt>`), and Anthropic's own connector docs list
   "full MCP support" for Claude.ai, Claude Desktop, and Claude Mobile
   without carving prompts out — not merely an API/SDK-developer feature as
   first assumed. That doesn't change this phase's scope (a small stub is
   still the deliberate call, see §3.5), but it does mean the fuller
   wiki-authored `Prompts:` namespace from PLAN.md is worth revisiting later
   as a real enhancement, not dead-ended.

## 2. Decision

Collapse Phase 5 into a single **0.9.0** (code-complete) → **0.10.0**
(live-verified) pair covering all three:

- `resources/list` + `resources/read` for wiki pages, gated by a
  configurable filter list (namespace wildcards + a page-level tag).
- `skills/list` + `skills/get` per the draft skills-extension SEP, serving a
  small set of extension-authored, static best-practice guides — not wiki
  content.
- `prompts/list` + `prompts/get`, a deliberate stub: two hardcoded prompts,
  no wiki-authoring mechanism. The wiki-authored `Prompts:` namespace stays
  explicitly deferred, not built toward, in this phase.
- `initialize`'s `instructions` field (final in the base spec, unlike
  skills) gets populated for the first time, pointing at `skills/list` for
  detail.

## 3. Architecture

### 3.1 Protocol surface additions

New `Dispatcher::call()` cases: `resources/list`, `resources/read`,
`skills/list`, `skills/get`, `prompts/list`, `prompts/get` — each a new
`includes/Protocol/Methods/*Method.php` class, following the existing
`ToolsListMethod`/`ToolsCallMethod` shape (constructor takes the relevant
registry, `handle( array $params, Authority $authority ): array`).

`InitializeMethod` gains:

```php
'capabilities' => [
    'tools' => [ 'listChanged' => false ],
    'resources' => [ 'listChanged' => false, 'subscribe' => false ],
    'prompts' => [ 'listChanged' => false ],
    'extensions' => [
        'io.modelcontextprotocol/skills' => [ 'directoryRead' => false ],
    ],
],
'instructions' => 'This server exposes a MediaWiki wiki over MCP. Call '
    . 'skills/list for detailed best-practice guides on using these tools '
    . 'well (search before fetching, editing large pages efficiently, '
    . 'write-tool safety checks, ...).',
```

`listChanged: false` and `subscribe: false` follow the same reasoning
already established for `tools.listChanged` (TODO.md, Phase 4.5): this
server has no push channel (AGENTS.md hard constraint #1), so nothing here
can ever be true. `directoryRead: false` reflects skills being single-file
only in this phase (§3.4).

### 3.2 Wiki-page resources

**URI scheme:** `page://<PrefixedDBkey>`, e.g. `page://Main_Page`,
`page://Category:Foo_bar`. `resources/read` strips the `page://` prefix and
resolves the rest via `TitleFactory::newFromText()` (DB-key form parses the
same as prefixed text).

**Filter config**, `$wgMcpResourceFilters` (array of strings, default
`[ 'MCP Resource' ]`), each entry one of:

| Pattern | Meaning |
|---|---|
| `**` | Every readable page, any namespace. |
| `*` | Every page in a content namespace (`NamespaceInfo::getContentNamespaces()`). |
| `"NamespaceName:*"` | Every page in that specific namespace (resolved via `TitleFactory::newFromText( "NamespaceName:Probe" )->getNamespace()`, so canonical names, aliases, and localized names all work the same way `[[NamespaceName:X]]` wikitext does). |
| Anything else | A tag name (§3.3) — pages carrying that tag. |

A page qualifies if it matches **any** configured entry (OR, not AND).

**`resources/list`:** one SQL query expressing the OR of all parsed filter
conditions — namespace checks directly against `page.page_namespace`, tag
checks via a `page_props` join (§3.3) — ordered by `page_id`, keyset-paginated
(cursor = last `page_id`, unlike `get-category-members`'s
sortkey-plus-tie-breaker cursor, since `page_id` alone is already a total
order). Default limit 50, max 200, matching the existing tool convention.

**Permission filtering — deliberately not repeating the tracked
`get-category-members` cursor leak** (TODO.md, Phase 2's known issue): that
bug's root cause was a single bounded batch (`LIMIT $limit + 1`) whose
cursor advanced to the last *examined* row regardless of whether it passed
`definitelyCan( 'read', ... )`, letting a caller sending `limit=1`
binary-search a restricted set one row at a time. `resources/list` instead
scans in bounded extra batches — up to a fixed multiple of the requested
limit (e.g. `limit * 5`, itself capped) — pulling additional rows past
invisible ones until either `limit` visible rows are collected, the scan
cap is hit, or the table is exhausted, before returning a cursor. This
doesn't eliminate the theoretical leak (a scan-cap-sized restricted run
still exposes some information), but it closes the "one row at a time"
oracle that made the tracked issue practical, and is worth doing now that
the failure mode is already documented rather than repeating it blind.

**`resources/read`:** reuses `get-page`'s content-fetch logic (revision
lookup, `FOR_PUBLIC` content, same "page not found" message for
missing-or-unreadable to avoid leaking which). Returns:

```json
{ "contents": [ { "uri": "page://Main_Page", "mimeType": "text/x-wiki", "text": "..." } ] }
```

No `maxBytes` truncation parameter — unlike `get-page`, `resources/read`
has no arguments beyond `uri`, so it always returns the full page. A very
large page is a pre-existing risk this project already accepts for
`get-page` without `maxBytes` supplied (truncated to
`McpGetPageDefaultMaxBytes` there); `resources/read` applies the same
default cap for consistency and to protect the same 30s/60s timing
constraints (AGENTS.md hard constraint #4).

### 3.3 Tagging mechanism

New parser function `{{#mcpresource:TagName}}` (`TagName` optional,
defaults to `MCP Resource`), registered via a new `ParserFirstCallInit`
hook handler (`includes/Hooks/ParserFunctionHooks.php`, new `HookHandlers`
entry in `extension.json`). On the page containing it, sets a
`page_props` row: `pp_page = <page id>`, `pp_propname =
"mcp-resource:<sanitized tag>"`, `pp_value = 1`. Editable by any wiki editor
via ordinary wikitext, no special tooling — and supports multiple distinct
tags per page (unlike a single fixed magic word), matching the filter
array's design of naming specific tags.

`resources/list`'s tag-filter branch becomes an `EXISTS` / join against
`page_props` for the matching `pp_propname` value(s) — same query shape
`get-category-members` already uses against `categorylinks`.

### 3.4 Skills (`skills/list`, `skills/get`)

Implements the draft `io.modelcontextprotocol/skills` extension SEP (SEP
draft pinned 2026-08-22, **not yet accepted**, with a competing rival
proposal (SEP-2076, skills as a first-class primitive) still under
discussion). Isolated the same way this project already isolates
protocol-version-specific logic (AGENTS.md) — new
`includes/Skills/*` classes, touched nowhere else — so a shape change or
the rival proposal winning is a contained rewrite, not a scattered one.

**Storage:** a new top-level `skills/` directory in this repo (sibling to
`includes/`), bundled with the extension — **extension-authored**, not wiki
content, same trust model as tool descriptions (AGENTS.md's "tool
descriptions are part of the trust boundary"). v1 ships 3–4 skills as
single `SKILL.md` files (no subdirectories, no scripts):

- `skills/search-before-fetch/SKILL.md` — use `search-page`/
  `search-page-by-prefix` for disambiguation before `get-page`.
- `skills/efficient-editing/SKILL.md` — use `update-page`'s `section`/
  `mode` params instead of resending whole pages; respect `maxBytes`.
- `skills/write-tool-safety/SKILL.md` — call `whoami` before writes; expect
  `baseRevisionId` conflict checks; edit summaries carry the configured
  signature automatically.

Each `SKILL.md` starts with minimal YAML-like frontmatter (`name`,
`description` only — no nested structures), delimited by `---` lines.
**Hand-rolled frontmatter parsing**, not a real YAML library: MediaWiki
core's own vendor tree isn't guaranteed to expose one usable without adding
a runtime Composer dependency (AGENTS.md hard constraint #2), and this
project's frontmatter needs are two flat string fields — a small
line-by-line `key: value` parser is sufficient and avoids the dependency
question entirely.

**`SkillRegistry`** (`includes/Skills/SkillRegistry.php`) scans the `skills/`
directory at construction (built fresh per-request inside
`McpPostHandler`, same pattern as `buildToolRegistry()` — no
request-to-request state, matching this server's stateless architecture),
parses each `SKILL.md`'s frontmatter, and computes a SHA-256 digest + byte
size per file for the manifest the SEP requires.

**URI scheme:** `skill://<name>/SKILL.md` (final path segment must be
`SKILL.md`; `<name>` matches the directory name / frontmatter `name`
field).

**`skills/list`:**

```json
{
  "skills": [
    {
      "uri": "skill://search-before-fetch/SKILL.md",
      "frontmatter": { "name": "search-before-fetch", "description": "..." },
      "resources": [
        { "uri": "skill://search-before-fetch/SKILL.md", "digest": "sha256:...", "size": 1234 }
      ]
    }
  ]
}
```

No pagination (`nextCursor` omitted) — the skill set, like the tool set, is
small and fixed per request.

**`skills/get`:** `{ "uri": "skill://<name>/SKILL.md" }` → the single
matching entry above, or a `-32602` JSON-RPC error if the URI names no
skill this server serves.

**`resources/read` routing:** a new `ResourceRegistry`
(`includes/Resources/ResourceRegistry.php`) holds providers keyed by URI
scheme (`page://` → `WikiPageResourceProvider`, `skill://` →
`SkillResourceProvider`), dispatching `resources/read` by prefix match —
mirroring `ToolRegistry`'s "one lookup point, not a switch" style
(AGENTS.md). `SkillResourceProvider::read()` returns the raw `SKILL.md`
text with `mimeType: "text/markdown"`. Skill files are **not** included in
`resources/list` — they're discovered via `skills/list` instead, per the
SEP's own design (that's why `resources/directory/read` exists as a
separate, optional method in the SEP — this project doesn't implement it,
since v1 skills have no subdirectories to browse).

### 3.5 Prompts stub (`prompts/list`, `prompts/get`)

New `includes/Prompts/Prompt.php` interface (`getName()`,
`getDescription()`, `getArguments(): array`, `getMessages( array $arguments
): array`) and `PromptRegistry`, mirroring `Tool`/`ToolRegistry` exactly.
Two hardcoded implementations, no wiki-authoring:

- `summarize-page` (arg: `title`, required) — returns a single user-role
  message instructing the model to call `get-page` on the given title and
  produce a concise summary.
- `research-topic` (arg: `topic`, required) — returns a message instructing
  the model to call `search-page`, read the most relevant results via
  `get-page`, and synthesize an answer.

`PromptsListMethod`/`PromptsGetMethod` follow the `ToolsListMethod`/
`ToolsCallMethod` shape. No permission checks needed — prompts return
static instruction text, not wiki content; the tools they instruct the
model to call still enforce `Authority` normally when actually invoked.

The wiki-authored `Prompts:` namespace from PLAN.md §7 remains explicitly
deferred — not scoped, not built toward — pending real usage signal beyond
these two examples.

### 3.6 `extension.json` / config changes

- New config: `McpResourceFilters` (array, default `[ "MCP Resource" ]`).
- New `HookHandlers` entry for `ParserFunctionHooks` (`ParserFirstCallInit`).
- New i18n: the parser function's magic-word alias (`i18n/magic/en.json`,
  MediaWiki's standard mechanism for this — exact registration API to be
  confirmed against the local `mediawiki-core/` checkout during
  implementation, per this project's existing practice of verifying
  MediaWiki API usage against a real checkout before relying on it).
- No new `RestRoutes` — everything still flows through the single
  `/mcp/v0` POST handler and `Dispatcher`, same as every method to date.
- `McpPostHandler` gains `buildResourceRegistry()`, `buildSkillRegistry()`,
  and `buildPromptRegistry()`, built the same way `buildToolRegistry()` is
  today — fresh per request from already-injected services (`ConnectionProvider`
  for the page/page_props query, `NamespaceInfo` and `TitleFactory` for
  filter parsing, already both present in the route's injected services).
- `AGENTS.md`'s layout table gains rows for `includes/Resources/`,
  `includes/Skills/`, `includes/Prompts/`, and top-level `skills/`.

## 4. Error handling

| Scenario | Behavior |
|---|---|
| `resources/read` with an unrecognized URI scheme | `-32602` (invalid params) — no provider matches. |
| `resources/read` for a `page://` URI naming a missing or unreadable page | Same masked "Page not found" text `get-page` already uses — no new information disclosure surface. |
| `resources/read` for an unknown `skill://` URI | `-32602`. |
| `skills/get` with an unknown URI | `-32602`, per the SEP's own error contract. |
| Malformed `McpResourceFilters` entry (e.g. a namespace name that resolves to nothing) | Skipped at query-build time, not a request-time error — a config mistake shouldn't 500 every `resources/list` call; logged once at construction via the existing `Mcp` logger channel. |
| `prompts/get` with an unknown name, or missing a required argument | `-32602`, matching `tools/call`'s existing invalid-params handling for unknown tool names / bad arguments. |

## 5. Testing

- **Unit:** `ResourceFilterParser` (or equivalent) against each of the four
  pattern kinds; `SkillRegistry`'s frontmatter parser against well-formed
  and malformed `SKILL.md` fixtures; `PromptRegistry`/prompt classes'
  argument validation; `Dispatcher` gains cases for all six new methods
  (unknown method already covered generically).
- **Integration:** `resources/list`/`resources/read` against a real test
  wiki with pages in multiple namespaces and the `{{#mcpresource:}}` tag
  applied to at least one; the bounded-scan permission-filtering behavior
  specifically (a namespace with a mix of readable/restricted pages,
  confirming the cursor doesn't leak one-row-at-a-time the way the tracked
  `get-category-members` issue does); `skills/list`/`skills/get`/
  `resources/read` against the real bundled `skills/` directory contents
  (digest and size match actual files on disk); `prompts/list`/
  `prompts/get` for both stub prompts.
- **Live (manual, this wiki only):** add to TODO.md's Phase 5 section —
  `tools/list` tool count unaffected; `resources/list` reflects real
  content-namespace pages and at least one tagged page; a real MCP client
  (Claude Code) shows the two stub prompts as slash commands; `skills/list`
  is visible via a direct `curl`, and at least one client surface (even if
  just "the raw protocol response," since host-side skills/* support is
  itself new and unproven) is checked for how it presents skill content.

## 6. Out of scope for this phase

- `resources/subscribe`/`unsubscribe` — no push channel exists (AGENTS.md
  hard constraint #1); explicitly deferred, not attempted.
- Multi-file skills, `resources/directory/read`, and the `directoryRead`
  capability — v1 skills are single-file only.
- The wiki-authored `Prompts:` namespace from PLAN.md §7 — real usage
  signal (§1) doesn't change this phase's scope; revisit later.
- Adopting SEP-2076 (skills as a first-class primitive) instead of the
  resource-based SEP this spec builds against — revisit if that proposal
  is the one that ends up accepted.
- Retiring the Podman container — tracked in TODO.md's Phase 5 checklist,
  independent of this spec's protocol work.
