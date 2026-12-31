# Epic 1 — Synaplan as the provider of Collabora's built-in AI Assistant

Status: 1.1 done (#1685). 1.2 and 1.3 planned, after Epic 0.2.
Depends on: Epic 0.2 (for the WOPI-provisioned path and as test bed); the
`coolwsd.xml` path can be tested without Epic 0.2 against any document.
Shared work: tool calling in the chat providers landed as office-docs Phase T.

Collabora 26.04's AI sidebar talks to an OpenAI-compatible endpoint and lets
the model call the editor's own tools (read, draft, insert, formulas, slides,
images, summarise). Pointing it at Synaplan makes Synaplan the AI of every
Writer, Calc and Impress session — with our memories, knowledge (RAG), file
context, rate limits and metering — without installing anything in Collabora.

As of CODE 26.04.7.1 the assistant reads the document and inserts new
content. It does not rewrite existing body text in place, and it does not
change page layout. Image generation uses `/v1/images/generations`. A
document larger than about 60 KiB is worked on by section or cell range.

## Step 1.1 — Tool-calling-transparent `/v1/chat/completions`

**Done** as office-docs Phase T (#1685). The authoritative step list is
`../2026-archive/20260902-office-docs/`. Collabora's **editor** tools stay
client-owned: the gateway relays them and never executes them. Synaplan MCP
+ web search may also be visible to the model; those run server-side and
must not collide with editor tool names.

The sidebar sends `tools` (function declarations), `tool_choice`, assistant
messages with `tool_calls`, and `role: tool` results, and expects
`tool_calls` back (streamed as `delta.tool_calls[*].function.arguments`
chunks, `finish_reason: "tool_calls"`). The gateway on `main` accepts that
shape.

The contract Phase T already meets, kept here so Epic 1.2 can test against it:

- **Collabora's tools stay client-owned** — the gateway never executes them;
  the editor does. On dual-gated (`tool_use`) models Synaplan **also
  injects** the user's MCP catalog and `web_search`. Those are executed
  server-side; intermediate rounds are not streamed. Skip a Synaplan
  declaration if Collabora already used the same function name.
- Dual gate: `ToolCallingChatProviderInterface` **and** catalog `tool_use`.
  Either side failing → 400 `tools_not_supported` (Collabora then shows
  chat-only mode), never a silent text answer to a tool request.
- `/v1/models`: Collabora queries it after the key is entered. Only
  chat-capable models appear, and the `id` is what the gateway accepts as
  `model`.
- Tests still owed with Epic 1.2: request/response fixtures recorded from a
  real CODE 26.04.7 session (strip keys) in `tests/Fixtures/collabora/`.

## Step 1.2 — Provisioning the sidebar

Branch: `feat/collabora-ai-provisioning`

Three ways to hand Collabora the endpoint, key and model; support all three,
most specific wins (Collabora's own precedence: user settings > WOPI >
`coolwsd.xml`):

1. **Per document via WOPI (`UserPrivateInfo`)** — Epic 0's `CheckFileInfo`
   adds `AIProviderURL`, `AIProviderAPIKey`, `AIProviderModel`, and when
   image generation is offered `AIImageProviderURL`, `AIImageProviderAPIKey`,
   `AIImageModel`, `AIImageSize`. The key is a **Synaplan API key minted
   per user for this purpose** (`ApiKeyScope` limited to the gateway,
   revocable, labelled "Collabora editor"), created lazily on first
   `CheckFileInfo`; the model is the user's default chat model with the
   `tools` feature. `ai.enabled` in `coolwsd.xml` must still be true.
   The provider host must be on Collabora's `net.lok_allow` list.
2. **Instance-wide via `coolwsd.xml`** for our own sidecar: `ai.enabled`,
   `ai.api_url`, `ai.api_key` (a service API key of a technical Synaplan
   user), `ai.model`, `ai.allow_user_settings`. Rendered from env in the
   compose `extra_params`; documented for operators. Users are then
   attributed to the technical account unless (1) overrides — prefer (1)
   wherever we are the WOPI host.
3. **Per user** — nothing to build; document how a user pastes their
   Synaplan API key into File > Options > AI Assistant (works for any
   Collabora, including partner platforms before Epic 4).

Admin UI: a "Collabora" card in the existing system-config groups showing
the endpoint to paste, whether tool calling is available for the default
model, and a test button that performs one gateway call with a dummy tool.

## Step 1.3 — Make Synaplan's strengths reach the sidebar

The sidebar's system prompt is Collabora's; what we control is the gateway.
Small, flag-gated improvements, each its own PR:

- **Knowledge**: when the API key carries a Synaplan "knowledge" scope,
  inject RAG context for the user's message the same way the Anthropic
  gateway does (`MessagesContextInjector`). Default off.
- **Memories**: same, for user memories.
- **Metering and limits**: already applied by the gateway; add a
  `source=collabora` tag (from the `User-Agent` or a header we set via
  `UserPrivateInfo` model alias) so admins can see editor usage separately.

## Acceptance

- Own sidecar with Epic 0.2: open a document → AI sidebar is enabled without
  user setup → "Draft a more formal version of this paragraph" offers text
  to insert at the cursor; "Sanity check this data" in Calc answers with
  cell references; "Turn these notes into 5 slides" adds slides. Usage
  appears in the user's Synaplan metering. Do not require an in-place
  rewrite of existing body text: Collabora's assistant does not do that.
- Any Collabora 26.04 with a pasted Synaplan key: chat works; document tools
  work with a tool-capable model; a non-tool model degrades to chat-only
  with Collabora's own notice.
- Upstream risk to watch: the permission/tool loop reported for some
  OpenAI-compatible proxies (CollaboraOnline/online #15997). Our fixtures
  must reproduce the exact multi-round shape; if Collabora needs a specific
  quirk (e.g. `tool_calls` ids echoed verbatim), it belongs in the gateway,
  not in the providers.
