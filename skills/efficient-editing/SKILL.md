---
name: efficient-editing
description: Edit large pages by section instead of resending the whole page.
---

# Efficient editing

`update-page` accepts a `section` parameter (an integer index, or the
string `"new"` to append a new section) and a `mode` parameter
(`"replace"` or `"append"`). For a large page, editing one section is a
much smaller call than resending the entire page body:

1. Call `get-page` with the same `section` index first, to see the current
   content of just that section.
2. Call `update-page` with `section` and `mode` set, sending only the new
   content for that section.

Also respect `get-page`'s `maxBytes` cap: a very large page is truncated by
default. Prefer reading one section at a time over raising `maxBytes` — the
byte ceiling is a tool safety limit, not a MediaWiki restriction, and a
single oversized section is the rare case it exists for.
