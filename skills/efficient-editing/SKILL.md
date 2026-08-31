---
name: efficient-editing
description: Edit large pages by section instead of resending the whole page.
---

# Efficient editing

`update-page` accepts a `section` parameter (an integer index — `0` is the
lead, `1..N` are heading sections, the same numbering `get-page` uses;
unlike `get-page`, `update-page` also accepts a numeric string like `"1"`)
to target one section instead of resending the whole page. `"new"` is
**not** supported for appending a brand-new section — see below. Editing
one section is a much smaller call than resending the entire page body:

1. Call `get-page` with the same `section` index first, to see the current
   content of just that section.
2. Call `update-page` with `section` set. With no `mode`, the `content` you
   send **replaces** that section outright — including its own heading
   line, so include the heading when replacing anything past section 0.

To add to a section instead of replacing it, set `mode` to `"append"` or
`"prepend"` — there is no `"replace"` value; omitting `mode` is how you
replace. Combined with `section`, `mode` treats the whole section (its
heading plus every subsection nested under it) as the existing text:
`"append"` lands after the last of those subsections, not right after the
section's own prose, and `"prepend"` lands before the section's heading
line, not just inside its body. No separator is inserted between old and
new text — include your own newlines.

There's no dedicated "append a new section" mode. To add one, use
`mode: "append"` without `section` (appending to the whole page) and start
`content` with the heading line yourself, e.g.
`"\n\n== History ==\n\nBody."`.

Replacing a section (`mode` omitted) that has nested subsections requires
the new `content` to keep at least as many of them as it already had, or
MediaWiki silently drops the missing ones; pass `removeSubsections: true`
to confirm dropping them is intended.

Also respect `get-page`'s `maxBytes` cap: a very large page is truncated by
default. Prefer reading one section at a time over raising `maxBytes` — the
byte ceiling is a tool safety limit, not a MediaWiki restriction, and a
single oversized section is the rare case it exists for.
