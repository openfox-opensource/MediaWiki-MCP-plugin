# Phase 0 — Host reality check

Throwaway files for the checks in `PLAN.md` §7 "Phase 0". **Nothing in this
directory is part of Extension:Mcp** — it's plain PHP/static JSON deployed
directly to the wiki's docroot to answer questions before any extension
code is written. Delete everything here from the live host once Phase 0 is
done; this directory can stay in git as a record of what was checked, or be
removed once TODO.md's Phase 0 box is ticked.

## 1–2. WAF pass-through + PHP limits — `probe.php`

Copy `probe.php` alone to the docroot (next to `index.php` / `rest.php`):

```bash
scp phase0/probe.php user@host:/path/to/docroot/probe.php
```

Then:

```bash
curl -i -X POST https://wiki.example/probe.php \
  -H 'Content-Type: application/json' \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{}}'
```

- **JSON body echoed back** → ModSecurity lets JSON-RPC POSTs through. Note
  the `php` block (`max_execution_time`, `memory_limit`, `post_max_size`) in
  `PLAN.md`'s constraints table and `TODO.md`.
- **403/406, or an HTML error page instead of JSON** → the WAF is blocking
  the request before PHP runs. Everything downstream is moot until 20i
  support whitelists the path. This is the go/no-go gate for Phase 1.

## 3. `/.well-known/` reachability — `.well-known/test.json`

Copy the whole `.well-known/` directory to the docroot:

```bash
scp -r phase0/.well-known user@host:/path/to/docroot/
```

Then:

```bash
curl -i https://wiki.example/.well-known/test.json
```

- **The JSON comes back** → 20i serves `/.well-known/` normally; Route C's
  OAuth discovery documents (Phase 3) can live there.
- **404, or intercepted (e.g. redirected for ACME validation)** → OAuth
  metadata will need a REST route + rewrite instead of a static file.

## 4–5. `maintenance/update.php` and Composer availability

No probe file needed — check directly over SSH (or the host's scheduled-task
runner, if SSH isn't available):

```bash
php maintenance/update.php --help   # confirms PHP CLI + MW install work
composer --version                  # confirms Composer is on the host
```

If Composer isn't available, dev tooling (`composer test`/`fix`) only ever
runs locally — this doesn't block anything, since the extension ships with
no runtime Composer dependencies (see `AGENTS.md`).

## Cleanup

Delete `probe.php` and `.well-known/test.json` from the live docroot as
soon as you've recorded the results — `probe.php` has no authentication and
echoes back whatever is POSTed to it.
