# Changelog

## 0.1.0 — 2026-12-09

First version.

- "AI assistant" menu item and chat page; on an individual's page the chat
  opens with that individual as context.
- Tools for the model: search individuals by name (with birth-year filter and
  paging), full-text search, individual, family, relationship (both
  directions), places, individuals in a place, tree summary.
- All data access goes through webtrees record classes, so privacy rules for
  the current user are applied. Tested: a visitor cannot learn the name, dates
  or occupation of a living individual.
- Answers rendered with webtrees Markdown: HTML escaped, `@I123@` → links.
- Settings page with connection check; reasoning (thinking) mode on by
  default, because without it the model often answered follow-up questions
  without looking up the data.
- Administrators see the tool calls under each answer.
- English and Lithuanian translations.
