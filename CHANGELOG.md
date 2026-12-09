# Changelog

## 0.2.0 — 2026-12-09

- Conversation log: every question and answer (or error) is saved in the
  table `<prefix>ai_chat_log`, with tree, user, IP address, conversation ID,
  context individual, tool calls, model, duration and token counts.
  The table is created automatically with the webtrees database layer
  (tested with PostgreSQL).
- Control panel page "Conversation log": filter by tree, user, text or
  conversation; view answers and tool calls; delete one entry or all entries
  matching a filter.
- Settings: switch saving on/off (on by default) and keep entries for a given
  number of days (0 = forever).
- The chat window tells users that their questions are saved.
- webtrees shows when a new version of the module is available.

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
