---
name: write-tool-safety
description: Checks worth making before and after calling a write tool.
---

# Write-tool safety

Before making any edit:

- Call `whoami` first if you're unsure which wiki user (if any) the current
  session is authenticated as. Anonymous callers get a clear
  "requires authentication" error from every write tool, but confirming
  identity up front avoids a wasted call when attribution matters.
- If editing a page you didn't just read in this conversation, call
  `get-page` first — `update-page` accepts a `baseRevisionId` argument and
  will refuse a stale edit (a conflicting edit made by someone else since
  you last read the page) rather than silently overwriting it.

After an edit:

- Edit summaries you supply are not used verbatim — a configured signature
  (e.g. "(via MCP)") is appended automatically, so MCP-originated edits stay
  distinguishable from the same user's manual edits in page history. You
  don't need to add your own "via MCP"-style note.
