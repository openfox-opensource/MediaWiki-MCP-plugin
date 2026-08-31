---
name: search-before-fetch
description: Disambiguate a page title before fetching it, instead of guessing.
---

# Search before fetching

Don't guess a page title and call `get-page` directly when you're not sure
it's exact — MediaWiki titles are case-sensitive past the first letter and
often differ from how a topic is casually referred to.

Instead:

1. Call `search-page-by-prefix` (cheap, fast) if you have a rough idea of
   the start of the title, or `search-page` (full-text) if you only know
   the topic, not the title.
2. Confirm the exact title from the results.
3. Then call `get-page` with that exact title.

This avoids a wasted round trip on a "Page not found" error, and avoids
silently landing on the wrong page when two similarly-named pages exist.
