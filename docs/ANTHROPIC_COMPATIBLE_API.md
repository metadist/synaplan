> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 4: Channels, Gateways & Integrations (4/11)**  
> **← Previous:** [4.3 OpenAI-Compatible API (`/v1`)](OPENAI_COMPATIBLE_API.md) · **Next:** [4.5 Synaplan Desktop Protocol →](DESKTOP.md)

# Anthropic-Compatible Messages API (`/v1/messages`)

> **In this guide:** How to connect Claude Code, Synaplan Desktop, and other Anthropic-protocol clients to `POST /v1/messages`—covering the client-tool vs. server-tool funnel, `web_search`, `web_fetch`, `x-synaplan-effort` auto-research, pinned knowledge tools, vision routing, and multi-provider model aliases.

Synaplan exposes an Anthropic Messages API-compatible gateway so Claude Code and other Anthropic-protocol clients can use your instance as their backend.

> This is **not** Synaplan’s native chat SSE at `/api/v1/messages/stream`.  
> The gateway lives at **`POST /v1/messages`** (Claude Code calls `/v1/messages?beta=true`).

## Quick start (Claude Code)

1. Create an API key in Synaplan (**Manage → Developer & devices → API Keys**).
2. Enable the gateway under **Manage → Developer & devices → Coding clients** (admin: turn on “Enable the gateway”). An operator can switch it on for the whole installation with `FEATURE_MESSAGES_GATEWAY_ENABLED=true` instead: [self-hosted steps](CONFIGURATION_SELFHOST.md#switch-coding-clients-on), [all 19 variables](CONFIGURATION.md#messages-gateway-messages_gateway).
3. Save your own Anthropic key under **Manage → Your AI accounts** (or ask an admin to allow the server key).
4. Configure Claude Code:

```bash
export ANTHROPIC_BASE_URL="https://your-synaplan-host"
export ANTHROPIC_API_KEY="sk_your_synaplan_api_key"
# or: export ANTHROPIC_AUTH_TOKEN="sk_your_synaplan_api_key"
# Set exactly one credential variable.
claude
```

`ANTHROPIC_API_KEY` is sent as `x-api-key`; `ANTHROPIC_AUTH_TOKEN` as `Authorization: Bearer`. Setting both is a common foot-gun — use exactly one.

## Endpoints

| Method | Path | Notes |
| ------ | ---- | ----- |
| `POST` | `/v1/messages` | Inference (streaming SSE when `stream: true`) |
| `POST` | `/v1/messages/count_tokens` | Optional; proxied for Anthropic models, 404 otherwise (Claude Code estimates locally). It counts the request as sent: tools and context Synaplan adds to a real turn are not in the count. Free of budget, limited to 120 counts a minute per person (429 `rate_limit_error` with `Retry-After`). The model allow-list applies (403). |
| `GET`  | `/v1/models` | Existing OpenAI-shaped list; Claude Code model discovery can use it |

## Auth

Same Synaplan API keys as the OpenAI-compatible API:

- `x-api-key: sk_…`
- `Authorization: Bearer sk_…`

The key needs the `api` scope (the default for a new key), `desktop:messages`
or `*`. See [key scopes](./OPENAI_COMPATIBLE_API.md#key-scopes).

`model` must name an active chat model. An unknown name, or an embedding or
image model, answers `404` `not_found_error`. A model your group's
allowed-models list leaves out answers `403` `permission_error`. The `404`
message suggests only Anthropic chat models your list allows. On an
installation that limits its seats to the models of their plan, a model your plan does
not include answers `403` `permission_error` too, with the message
"The model `<id>` is not included in your plan. It is available on
<plan>." (see [Model Resolution](./OPENAI_COMPATIBLE_API.md)). This
holds when the call runs on your own provider key too: the plan decides
which models an account reaches, whichever key pays the provider.

## Feature flags (`BCONFIG` group `MESSAGES_GATEWAY`)

Defaults are **off** except budget notices, session summaries (both only take
effect once the gateway itself is enabled), and `WEB_SEARCH_MODE` /
`VISION_MODE` which default to `auto` so Claude Code never silently loses web
search or vision:

| Setting | Default | Meaning |
| ------- | ------- | ------- |
| `ENABLED` | `0` | Master switch |
| `ALLOW_OPERATOR_KEY` | `0` | Fall back to the install-wide Anthropic key |
| `UPSTREAM_URL` | `https://api.anthropic.com` | Admin-set global upstream (HTTPS; http only for loopback/private) |
| `MODEL_ALIASES` | `{}` | Map Claude Code model IDs → catalog IDs |
| `BUDGET_NOTICE_ENABLED` | `1` | One-time ≥90% budget notice in the response |
| `SESSION_SUMMARY_ENABLED` | `1` | Debounced AI summary chat per API session, shared with the OpenAI-compatible API. The analysis model of the account writes the summary. For Kilo Code and OpenCode it is the model of the request, and no model when the request ran on your own provider key, or when it asked for Claude and `UPSTREAM_URL` is not Anthropic’s own address: the chat then shows how the session began and what you asked last |
| `MCP_TOOLS_ENABLED` | `0` | Inject the user’s MCP catalog and run a server-side tool loop |
| `MCP_TOOLS_WITH_CLIENT_TOOLS` | `0` | Also inject when the client already sent `tools` (off — Claude Code brings its own) |
| `MCP_MAX_ITERATIONS` | `8` | Max LLM↔tool rounds per request (applies to every server-side tool) |
| `WEB_SEARCH_MODE` | `auto` | How to answer Anthropic’s `web_search_*` server tool — `auto`, `synaplan`, `passthrough` or `off` (see [Web search](#web-search)) |
| `WEB_SEARCH_MAX_ROUNDS` | `4` | How many Synaplan web searches one message may run before the AI answers from what it found, as fully as the question needs, and cites the https URLs. Range 1–6. Installs that still held the old seed of `2` were raised to `4` by migration; a value an administrator chose stays. |
| `WEB_FETCH_MODE` | `auto` | Who reads a page. `auto`: Anthropic on Anthropic routes, Synaplan on every other route. `passthrough`: only Anthropic. `off`: drop the tool (see [Web fetch](#web-fetch)) |
| `WEB_FETCH_MAX_PER_TURN` | `3` | How many pages Synaplan may open in one message on a non-Anthropic route. Range 0–10. `0` opens none. Anthropic routes keep Anthropic’s own limit |
| `KNOWLEDGE_TOOLS` | `desktop` | Who can search a pinned knowledge folder. `desktop`: paired desktop keys. `all`: every coding client. `off`: neither tool. A folder still has to be pinned on the message (see [Knowledge tools](#knowledge-tools)) |
| `VISION_MODE` | `auto` | Which model reads an image turn: `auto` (Synaplan PIC2TEXT when the resolved model lacks vision, otherwise passthrough), `synaplan`, `passthrough`, or `off` (see [Vision](#vision)) |
| `VISION_IMAGE_DETAIL` | `auto` | Resolution hint for upstreams that expose one — `auto`, `low` or `high` |
| `VISION_MAX_IMAGES` | `0` | Max image blocks forwarded per request, newest kept; `0` means unlimited |
| `CONTEXT_INJECTION_ENABLED` | `0` | Append session-stable RAG/memory system block |

Every one of these is editable in the UI under **Manage → Developer & devices → Coding clients** (admins
only), grouped by what it controls: access, tool calling, images, context and
session, connection. Because several of them read `auto`, the tool calling
section also lists what the gateway actually runs server-side right now
(`server_tools` in the status response) — a mode is policy, that list is the
outcome.

Env fallback for local smoke tests: `MESSAGES_GATEWAY_UPSTREAM_URL` (DB value wins in production).

A deployment can set every one of these from the environment instead:
`FEATURE_MESSAGES_GATEWAY_<SETTING>` for a switch,
`CONFIG_MESSAGES_GATEWAY_<SETTING>` for every other setting. The variable
wins over the stored value, and the page shows the setting as locked. The
table of variables is in
[CONFIGURATION.md](./CONFIGURATION.md#messages-gateway-messages_gateway).

Per-request overrides:

- `X-Synaplan-Context: off` — skip context injection for one request. `on` is accepted but changes nothing: a client can narrow what the operator switched on, never widen it.
- `X-Synaplan-Memories: off` — keep the account's memories out of this request, also where context injection is on. The knowledge search stays, which `X-Synaplan-Context: off` would drop. Only `off` means something: a client can decline memories, never ask for ones the operator did not switch on. Meant for clients that work on local files, such as Synaplan Desktop.
- `X-Synaplan-Debug: 1` — response header `x-synaplan-context-hash` (SHA-256 of the injected block)

For Claude Code, prefer native MCP over server-side injection:

```bash
claude mcp add --transport http synaplan https://your-synaplan-host/mcp \
  --header "Authorization: Bearer sk_your_synaplan_api_key"
```

Give the key a hub scope (`hub:read` or `hub:write`) too, and the same MCP
connection also lists the tools of the services you shared under **Apps →
Hub**. Claude Code then calls your wiki or ticket system through Synaplan, as
you, with your tool permissions. A key with a hub scope but without
`desktop:mcp` lists only those. See [Hub](HUB.md#mcp).

## Tools

Anthropic has two kinds of tool entry and the gateway treats them differently:

- **Client tools** (they carry an `input_schema`) are relayed verbatim — Claude Code’s `Bash`, `Read`, `Edit` and friends. The client keeps driving its own loop, and a turn containing even one client tool call is never executed server-side. For aliased models the translators map them to OpenAI `tool_calls` / Gemini `functionDeclarations` and back.
- **Server tools** (a versioned `type`, no `input_schema`) are capability requests aimed at the API side. Only `api.anthropic.com` can honour them, so they are never mapped to a function declaration for another provider.

Other Anthropic server tools (`code_execution_*` and friends) stay on the wire for the Anthropic passthrough and are never mapped to an OpenAI/Gemini function.

```
Client Request (tools: [ {type: web_search_20250305}, {name: Bash, input_schema}, … ])
  │
  ▼
GatewayToolCatalog          Builds one session-pinned tool snapshot:
  ├─ MCP tools              (mcp__<server>__<tool>, when MCP_TOOLS_ENABLED)
  └─ Native server tools    (web_search, web_fetch, analyze_image, knowledge_search, read_document)
  │
  ▼
GatewayToolLoop             Injects snapshot tools first (stable prompt-cache prefix),
  │                         client tools after; replaced server-tool declarations are removed
  ▼
Translator                  Anthropic passthrough | OpenAI Chat Completions / Responses | Gemini
  │
  ▼
stop_reason: tool_use ────► Partition by tool name:
                              ├─ Synaplan-owned → execute server-side via ToolInvoker, append tool_result, re-prompt
                              └─ Client-owned   → relay verbatim to the client (mixed turns always stay with client)
```

`tool_choice: {"type": "none"}` keeps every Synaplan tool out of the call;
only the client's own declarations reach the model.

### Web search

`WEB_SEARCH_MODE` decides what happens to a `web_search_*` declaration. It needs no configuration to do something sensible:

| Mode | Behaviour |
| ---- | --------- |
| `auto` (default) | Synaplan answers the declaration with its own search when a search provider is configured, and otherwise forwards it untouched so `api.anthropic.com` can still honour it. |
| `synaplan` | Always offer Synaplan’s search, even to clients that never declared it. |
| `passthrough` | Never intervene — the declaration goes to the AI provider as sent, in exchange for Anthropic’s citations. |
| `off` | Drop the declaration instead of forwarding it. |

When Synaplan runs the search it uses `BraveSearchService` in the same server-side loop as MCP tools. The client sees one continuous message; intermediate tool rounds are suppressed from the SSE stream, with keep-alive pings while a tool runs.

After `WEB_SEARCH_MAX_ROUNDS` searches (default 4), Synaplan stops offering the search tool and asks the model to answer the question completely from those results, citing every https URL it uses. Raising the limit lets a message search again with different words.

Every search Synaplan runs also reads the pages of its hits, all at the same time, and adds to each hit the passages that match the query, in the page's own words. The whole result keeps the size of any other tool result. A page that cannot be read, or is not done within the search's deadline of a few seconds, is left out and its hit keeps the search excerpt. These reads do not count against `WEB_FETCH_MAX_PER_TURN`, which is for the pages the model asks for.

The ceiling is the budget, not the plan. Whenever Synaplan runs the search itself, the system prompt gets one paragraph that tells the model how to spend it: one fact — one search, then answer; a comparison or a procedure with several parts — one search per part, read the pages that matter, answer with every part and cite the pages; never search for greetings, code, writing, translation or questions the conversation already answers (`GatewayEffortRules`). A client system prompt stays first; the paragraph is appended once per turn.

Synaplan stays out of the way when the client ships its own runnable tool named `web_search`.

Every response to a request that declared web search carries `x-synaplan-web-search: synaplan|passthrough|off`, so a model answering without search can be told apart from a misconfigured gateway.

### Effort (`x-synaplan-effort`)

A client that wants the chat's judgement sends `x-synaplan-effort: auto`. The gateway then rates the last thing the person typed with the same `tools:sort` call the web chat uses (`BEFFORT`: `answer`, `lookup`, `research` — see `docs/RESEARCH.md`, "Automatic research") before it talks to the model:

| Rating | What happens |
| ------ | ------------ |
| `answer`, `lookup`, no vote | The turn runs as it always did, within the search ceiling above. |
| `research`, a run started | No model call. The reply is one assistant message with the notice sentence in the person's language ("I am looking through several sources for this — about N minutes. …"), shaped like any upstream reply: JSON when `stream` is false, the Anthropic SSE sequence (`message_start` … `message_stop`) when it is true. The report stays on the research run; read it with `GET /v1/research/{id}` (API key) and follow `GET /v1/research/{id}/events`. The pinned folder (`x-synaplan-rag-group-key`) and the pinned agent (`x-synaplan-agent-id`) go into the run. |
| `research`, held back | The turn runs as usual and the response names why no run started. |

Response headers, only when the request carried the header:

| Header | Value |
| ------ | ----- |
| `x-synaplan-effort` | The rating: `research`, `lookup` or `answer` (`answer` when the sorter gave no vote or failed). |
| `x-synaplan-research-run` | The run id, when a research started. |
| `x-synaplan-research-limit` | Why a `research` rating started nothing: `no_sources` (web search off and no folder pinned), `too_many`, `budget`, `plan_limit`, `unavailable`. |

The rating adds one sorter call (about two seconds on a fast model) to the turn, which is why it is opt-in. The same question retried from the same account reuses the run it already started. Without the header, or with `x-synaplan-effort: answer`, the gateway never rates and nothing but the ceiling and the paragraph above differ from before. The administrator's **Automatic research** switch (`RESEARCH.AUTO_ENABLED`) governs the gateway as well: off, every rating is `answer`-like for the gate and no run starts.

### Web fetch

`WEB_FETCH_MODE` decides who reads a page the client asked for with `web_fetch`.

| Mode | Behaviour |
| ---- | --------- |
| `auto` (default) | On Anthropic routes, keep the client’s declaration or inject `web_fetch_20250910` when it was omitted, and ensure the `anthropic-beta` header includes `web-fetch-2025-09-10`. Anthropic still reads the page. On every other route Synaplan replaces that server tool with an executable `web_fetch` of the same name, opens the page itself, and condenses a long page before it reaches the model. |
| `passthrough` | Same as `auto` on Anthropic. On every other route the server tool is dropped, because there is no Anthropic upstream to leave it with. |
| `off` | Drop `web_fetch_*` and do not inject. |

`WEB_FETCH_MAX_PER_TURN` (default 3, range 0–10) is how many pages Synaplan may open in one message. `0` opens none. A missing row uses 3, so existing installs keep that cap until an admin changes it. Anthropic routes keep Anthropic’s own `max_uses`.

When a client already ships an executable tool named `web_fetch` (with `input_schema`), Synaplan leaves that client tool alone.

Responses carry `x-synaplan-web-fetch: passthrough|synaplan|off` when the policy chose a handler. `synaplan` means this route reads the page itself; with a page limit of `0` a non-Anthropic route reports `off`.

Synaplan reads pages through the same SSRF guard as every other user-initiated fetch: every redirect hop is checked, the hostname is pinned to the public address the check accepted, and private, loopback and link-local targets come back as an error tool result. Logs and the usage ledger keep the URL without its query string.

### Knowledge tools

When a message pins a knowledge folder (`x-synaplan-rag-group-key`) or an agent that already has knowledge folders, and `KNOWLEDGE_TOOLS` allows the key, Synaplan offers two tools it runs itself:

| Tool | What it does |
| ---- | ------------ |
| `knowledge_search` | Searches that folder again. Returns the file name, file id, chunk id, score and text. At most 10 passages. |
| `read_document` | Reads one file from that folder. `around` is a chunk id from the search; omitting it reads the start of the file. A short file comes back whole. |

The first-turn passages stay. The tool descriptions say to use them when those passages are not enough. A folder shared as “Can view”, or a folder the caller does not have, comes back as an error and is not searched. `desktop` (the default) limits this to paired desktop keys. `all` includes every other coding client. `off` offers neither tool. `POST /v1/chat/completions` does not run them.

The client never has to answer these calls. A turn that also asks for a client tool such as `write_file` still returns only that client tool.

### Activity events (`x-synaplan-activity`)

The gateway hides the tool rounds it runs itself. A client sees pings while they run, and the names of those tools on the last delta (`synaplan_server_tools`). A client written for Synaplan can ask to be told while it happens: it sends `x-synaplan-activity: on` with a streamed request, and the stream then carries one event when a call starts and one when it ended.

```
event: synaplan_activity
data: {"type":"synaplan_activity","tool":"web_search","phase":"start","detail":"current Node LTS"}

event: ping
data: {"type":"ping"}

event: synaplan_activity
data: {"type":"synaplan_activity","tool":"web_search","phase":"end","ok":true}
```

| Field | Value |
| ----- | ----- |
| `tool` | `web_search`, `web_fetch`, `knowledge_search` or `read_document` for Synaplan's own tool of that name. `tool` for every other call the gateway runs: a custom tool, a tool of a connected MCP server, any other built-in. A custom or MCP tool that happens to be called `web_search` is `tool`. |
| `phase` | `start` or `end`. The `end` of a call comes before the `start` of the next one. |
| `detail` | Only on `start`, and only when there is one: the search words of `web_search` and `knowledge_search`, or the host of the page `web_fetch` reads (no path, no query string, no sign-in part). One line, at most 160 characters, without control characters and without Unicode marks that set the reading direction. Never sent for `read_document` or `tool`. |
| `ok` | Only on `end`. `true` when the tool ran and gave the model its result. `false` in every other case: the call failed, was refused, was not run, or was stopped because it needs an approval first (the model is then told that a request was created, and the tool has not run). A call past the limit of calls in one turn is not run; its `start` and `end` follow the calls that ran. |

The events stand between two content blocks. They carry no `index` and are no part of the message; every other event, the block numbers, `message_delta` and the usage are the same with and without them. A client tool is not announced, because the client runs it itself.

The header is the opt-in, and it is read per request. It is meant for a client that is no web page: like `X-Synaplan-Context` and `X-Synaplan-Memories`, it is not among the request headers the server allows from a page of another origin (`backend/config/packages/nelmio_cors.yaml`). Without it, or with any other value, the stream is event for event the one an Anthropic client expects. That also holds for a paired desktop key, so a client that does not know the event never receives it. A response that is not streamed is never changed, and `POST /v1/chat/completions` has no such events. On the Anthropic passthrough, a search or page read that `api.anthropic.com` runs itself arrives as Anthropic's own `server_tool_use` blocks and has no activity event.

## Vision

Image blocks are forwarded on every route: unchanged on the Anthropic passthrough, as `image_url` (data URI or URL) for OpenAI, and as `inlineData` / `fileData` for Gemini.

Two independent layers decide what an image turn costs and who reads it.

**`VISION_MODE` — which model reads the images.** Default `auto` mixes in Synaplan's own vision models:

- If the resolved chat model already has `vision`, images stay on the wire (Anthropic keeps its eyes).
- If it does not, Synaplan rewrites the turn onto the user’s PIC2TEXT / catalog vision model when that model’s provider is Anthropic, OpenAI, or Google — same fallback order as before this gateway grew Chat Completions hosts. Groq / Ollama PIC2TEXT is not used to rewrite a Claude Code image turn.
- If Synaplan has no usable vision model, images are still forwarded upstream (`x-synaplan-vision: passthrough`).
- When Synaplan vision is available, the gateway also offers an `analyze_image` tool (OCR/describe via PIC2TEXT) in the same server-side tool loop as `web_search`. Explicit `off` skips both the rewrite and the tool.

**`VisionPolicy` — how many images travel and at which resolution.** It runs before the mode is applied, so the routing decision sees the images that actually reach the upstream. Agent clients resend every image of a session on every turn, so this is the cost side:

| Setting | Effect |
| ------- | ------ |
| `VISION_MAX_IMAGES=n` | Only the newest `n` images are forwarded; older ones are replaced with a short text placeholder. A turn whose only block was an image keeps non-empty content, so the request still succeeds. `0` means unlimited. |
| `VISION_IMAGE_DETAIL` | Forwarded as `image_url.detail` on OpenAI-compatible routes. `auto` omits the field and leaves the choice to the provider; Anthropic and Gemini have no equivalent and ignore the setting. |

Images inside `tool_result` blocks (screenshot tools) count and are rewritten the same way.

Applied handling is reported in the `x-synaplan-vision` response header: `synaplan` or `passthrough`, with an `; omitted=<n>` suffix when the cap dropped images. A text-only answer to a screenshot can therefore be traced to policy rather than to the model.

## Errors

Synaplan checks a request before it reaches a provider, with Anthropic's own
rules: `max_tokens` is a whole number of at least 1, `temperature` and
`top_p` lie between 0 and 1, `top_k` is 0 or more, `stream` is a JSON
boolean, and `thinking.budget_tokens` is at least 1024 and below
`max_tokens` (with an `interleaved-thinking-…` beta it may exceed
`max_tokens`, as on Anthropic). A value outside these rules answers `400`
`invalid_request_error` naming the field. Keys Synaplan does not know pass
through unchanged. A body over 50 MB answers `413` `request_too_large`.

`anthropic-beta` is passed on, except for betas billed above list price
(`context-1m-…`, `extended-cache-ttl-…`) when the request runs on the key
the instance configured: the operator pays for those requests and the budget
counts list prices. On your own provider key every beta passes. The
`x-fixture` header only selects a recorded transcript on the dev
smoke-test upstream; outside the dev and test environments it is dropped.

Provider rejections keep their status instead of collapsing into `500`: an unreadable image stays `400` and a provider rate limit `429`, so clients can tell a retryable failure from a request that can never succeed. These relay the provider's error body.

A provider refusing the provider key the instance configured (`401` or `403`) is the exception: it answers `502` `api_error` with a fixed message that your Synaplan key is valid and the administrator should check the provider key. The same replacement applies to an `authentication_error` or `permission_error` event in a stream. A `401` would make Claude Code and the desktop app throw away a key that works.

A request that fails before any provider answers (Synaplan itself, or the provider unreachable) gets `500` or `502` `api_error` with a short message and a request id; the full cause is in the logs under the same id, which every response also carries as `X-Request-Id`.

A wrong or missing Synaplan key is `401` `authentication_error`. A plan without API access or a paused platform link is `403` `permission_error`: the key itself is fine, so Claude Code does not ask you to log in again.

## Metering

Usage is recorded as `API_CHAT` with `source: MESSAGES_API`, including Anthropic cache token fields. Outbound MCP tool calls record `source: MCP_TOOL`, Synaplan’s own search records `source: WEB_SEARCH`, and Synaplan vision tool calls record `source: VISION`. Rate limits use the `MESSAGES` action. Metering never fails a completed request.

Cost depends on whose key serves the request:

- **Operator key** — the install pays the provider, so the user's Synaplan cost budget is enforced before the request (429 once exhausted; concurrent streams may slightly overshoot — documented limitation).
- **BYO key** — the user pays the provider directly, so tokens are metered at **zero cost** (statistics only, no budget consumption). BYO keys require at least the **Pro plan**; saving a key and using it through the gateway are both refused below that level.

### Usage in a stream

A stream on a model Synaplan translates (OpenAI, xAI, Groq, Gemini and the like) sends `message_start` before the upstream has counted the prompt, so that event says `input_tokens: 0`. The closing `message_delta` names the counts: `input_tokens`, `cache_creation_input_tokens` and `cache_read_input_tokens` next to `output_tokens`, with the same split the answer has without streaming (the input without its cached part). A client that adds up the usage of a stream reads the input there. An upstream that told no prompt count leaves the closing event with `output_tokens` alone. A stream that passes through to Anthropic is not changed. In a tool loop Synaplan runs, the client sees the closing event of the last round, with the counts of that round.

## Multi-provider aliases

`MODEL_ALIASES` can point Claude Code model IDs at any catalog chat model. The gateway translates the Anthropic wire format:

- **Anthropic** — passthrough to the Messages API
- **OpenAI-compatible Chat Completions** — OpenAI, Groq, Mistral, xAI, HuggingFace, TrustedTokens, A2Agent, Perplexity, Ollama (`{OLLAMA_BASE_URL}/v1/chat/completions`), and admin-registered OpenAI-compatible endpoints. Not the Responses API.
- **Google/Gemini** — `generateContent` / `streamGenerateContent` with `parametersJsonSchema` for tools

Desktop sends the project's catalog chat key (`service:providerId:tag`) on `/v1/messages`. That path uses the same translators, so any chat-capable catalog model on those protocols works — a Groq, A2Agent, or Ollama pick does **not** need a `MODEL_ALIASES` entry.

Anthropic-only fields such as `thinking: {"type":"adaptive"}` are stripped before a non-Anthropic upstream call. OpenAI reasoning models (o-series, GPT-5, GPT-6) on `/v1/responses` first get the client's request mapped onto `reasoning.effort` and clamped to the model family's tiers:

| Client request | `reasoning.effort` |
| -------------- | ------------------ |
| no `thinking`, or `thinking.type: "disabled"` | the family's cheapest tier (`none` on GPT-6 Sol / Luna, `low` on GPT-6 Astra, GPT-6.1 Sol, GPT-6.2 Astra, GPT-6.2 Sol and GPT-6.3 Astra) |
| `output_config.effort` | that tier |
| `thinking.budget_tokens` below 4096 / 16384 / 32768 / above | `low` / `medium` / `high` / `xhigh` |
| `thinking` without effort or budget | `medium` |

This routing works technically; Anthropic does not officially support Claude Code against non-Claude models through a gateway.

## Related

- Historical tool/web-search/vision design notes: [`_devextras/planning/2026-archive/202607-claude-code-compatibility-plan.md`](../_devextras/planning/2026-archive/202607-claude-code-compatibility-plan.md)
- User docs: [docs.synaplan.com — Claude Code](https://docs.synaplan.com/) (page `claude-code`)
- OpenAI-compatible sibling: [OPENAI_COMPATIBLE_API.md](./OPENAI_COMPATIBLE_API.md)
- Kilo Code and OpenCode, which use that sibling: [KILO_CODE.md](./KILO_CODE.md)
- UI: **Manage → Developer & devices → Coding clients**
- Smoke scripts: `_devextras/testing/messages-gateway/`
- Synaplan Desktop (agent client, server side): [DESKTOP.md](./DESKTOP.md)
- File work (`code_execution` / `compute:run`): [COMPUTE.md](./COMPUTE.md)

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 4: Channels, Gateways & Integrations (4/11)**  
> **← Previous:** [4.3 OpenAI-Compatible API (`/v1`)](OPENAI_COMPATIBLE_API.md) · **Next:** [4.5 Synaplan Desktop Protocol →](DESKTOP.md)
