# webtrees AI chat

A [webtrees](https://webtrees.net) 2.2 module that lets users ask questions
about a family tree in natural language. Answers come from a **local language
model** through an OpenAI-compatible API, for example
[Strata](https://github.com/tomasuz/Strata), llama.cpp server, vLLM or Ollama.

The model does not get a copy of the tree. It looks up the data it needs with
*tools* (function calling) that use the normal webtrees record classes and
search services. **webtrees privacy rules are always applied for the current
user**, so the model sees only what that user could see in the web pages.

## Features

- "AI assistant" menu item; on an individual's page the chat opens with that
  individual as context ("When was this person born?").
- Tools available to the model:
  - `search_individuals` — search by name
  - `search_text` — full-text search (occupations, places, notes …)
  - `get_individual` — names, facts, parents, siblings, spouses, children
  - `get_family` — spouses, events, children
  - `get_relationship` — name of the close relationship between two individuals
  - `search_places`, `individuals_in_place`
  - `tree_summary` — counts of records
- Answers are rendered with webtrees' own Markdown renderer: HTML is escaped
  and `@I123@` / `@F45@` become links to the records (names follow privacy).
- The conversation is kept in the browser tab (`sessionStorage`); nothing is
  stored on the server.
- Administrators see which tools the model called (and their results) under
  each answer, to check where the answer came from.
- Settings in the control panel: API address, model, API key, reasoning
  (thinking) mode, answer length, temperature, tool rounds, timeout, extra
  instructions. The settings page shows whether the server can be reached.
- Access level per tree (Control panel → Modules → Menus). Default: members
  (signed-in users), because every question uses GPU time.
- English and Lithuanian user interface.

## Reasoning (thinking) mode

Keep it **on** (the default) for models that support it, such as Qwen. In tests
with Qwen4-35B-A3B, without reasoning the model often answered follow-up
questions from the earlier answers instead of calling the tools, and invented
dates (3 wrong answers out of 3). With reasoning it called the tools every
time and all answers were correct; answers take about 15–20 s instead of 5 s.

## Requirements

- webtrees 2.2 (tested with 2.2.6), PHP 8.3+
- An OpenAI-compatible `/v1/chat/completions` endpoint whose model supports
  tool calling (tested with Qwen4-35B-A3B on Strata).

## Installation

1. Copy this repository to `modules_v4/ai-chat` in your webtrees folder
   (the folder name must not contain dots), for example:

   ```sh
   git clone https://github.com/tomasuz/webtrees-ai-chat.git /path/to/webtrees/modules_v4/ai-chat
   ```

2. Control panel → Modules → All modules: enable **AI assistant**.
3. Open the module settings and check the API address
   (default `http://127.0.0.1:8181/v1`) and model.
4. Control panel → Modules → Menus: choose who may use it for each tree.

## Privacy notes

- Only the data visible to the current user is passed to the model, but that
  data *is* sent to the configured API. Use a model server that you control.
- The module does not log questions or answers. Errors from the model server
  are written to the webtrees error log.

## License

GPL-3.0-or-later, see [LICENSE.md](LICENSE.md).
