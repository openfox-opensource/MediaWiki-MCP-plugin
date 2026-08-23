# Extension:Mcp

A MediaWiki extension that serves a [Model Context Protocol](https://modelcontextprotocol.io/)
(MCP) Streamable HTTP endpoint in-process — no Node.js, no container, no
always-on process. Built so `rest.php/mcp/v0` can be added directly as a
Claude custom connector, including from the mobile apps.

**Status:** planning — see [`PLAN.md`](PLAN.md) for the full design and
phased delivery plan. Nothing has shipped yet.

## Requirements

- MediaWiki 1.43.1 LTS
- PHP 8.4
- No runtime Composer dependencies (see [`AGENTS.md`](AGENTS.md#hard-constraints--violating-these-breaks-production))

## Layout

```
extension.json            Manifest. Routes declared here.
includes/Rest/             MediaWiki REST handlers
includes/Protocol/         JSON-RPC 2.0 + MCP envelope, error codes, version logic
includes/Tools/             One class per tool
includes/Auth/              Bearer/OAuth verification (Phase 3)
i18n/                       en.json / qqq.json
tests/phpunit/unit/         Pure logic tests
tests/phpunit/integration/  Tests touching MediaWikiServices
```

## Development

```bash
composer install
composer test    # phpcs + lint
composer fix      # auto-fix phpcs violations
```

See [`AGENTS.md`](AGENTS.md) for coding-agent guidance, hard constraints, and
MediaWiki 1.43 API notes, and [`PLAN.md`](PLAN.md) for the architecture,
protocol decisions, and phased delivery plan.

## Configuration

No `LocalSettings.php` fragments, tokens, or OAuth client secrets belong in
this repository. Configuration examples with obvious placeholders will be
documented here as authentication (Phase 3) lands.

## License

BSD-3-Clause — see [`LICENSE`](LICENSE).
