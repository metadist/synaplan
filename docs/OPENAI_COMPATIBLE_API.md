> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 4: Channels, Gateways & Integrations (3/11)**  
> **← Previous:** [4.2 Saved Tasks & n8n Webhooks](N8N.md) · **Next:** [4.4 Anthropic-Compatible Messages API (`/v1/messages`) →](ANTHROPIC_COMPATIBLE_API.md)

# OpenAI-Compatible API (`/v1`)

> **In this guide:** How to use Synaplan as a drop-in OpenAI server (`/v1/chat/completions`, `/v1/models`, `/v1/audio/transcriptions`) from Python, TypeScript, curl, Cursor, or Continue—including client function-call passthrough, opt-in MCP/web-search/code tools, and multi-session streaming speech-to-text.

Synaplan exposes an OpenAI-compatible API at `/v1/`. Any tool, SDK, or application that speaks the OpenAI protocol can use Synaplan as a drop-in replacement.

## Quick Start

### Python

```python
from openai import OpenAI

client = OpenAI(
    base_url="https://your-synaplan-instance.com/v1",
    api_key="sk-your-synaplan-api-key",
)

# Non-streaming
response = client.chat.completions.create(
    model="gpt-4o",
    messages=[{"role": "user", "content": "Hello!"}],
)
print(response.choices[0].message.content)

# Streaming
stream = client.chat.completions.create(
    model="gpt-4o",
    messages=[{"role": "user", "content": "Tell me a story"}],
    stream=True,
)
for chunk in stream:
    if chunk.choices[0].delta.content:
        print(chunk.choices[0].delta.content, end="")

# List available models
for model in client.models.list():
    print(f"{model.id} ({model.owned_by})")
```

### Node.js / TypeScript

```typescript
import OpenAI from 'openai'

const client = new OpenAI({
  baseURL: 'https://your-synaplan-instance.com/v1',
  apiKey: 'sk-your-synaplan-api-key',
})

const response = await client.chat.completions.create({
  model: 'gpt-4o',
  messages: [{ role: 'user', content: 'Hello!' }],
})

console.log(response.choices[0].message.content)
```

### curl

```bash
# Non-streaming
curl https://your-synaplan-instance.com/v1/chat/completions \
  -H "Authorization: Bearer sk-your-synaplan-api-key" \
  -H "Content-Type: application/json" \
  -d '{
    "model": "gpt-4o",
    "messages": [{"role": "user", "content": "Hello!"}]
  }'

# Streaming
curl https://your-synaplan-instance.com/v1/chat/completions \
  -H "Authorization: Bearer sk-your-synaplan-api-key" \
  -H "Content-Type: application/json" \
  -d '{
    "model": "gpt-4o",
    "messages": [{"role": "user", "content": "Hello!"}],
    "stream": true
  }'

# List models
curl https://your-synaplan-instance.com/v1/models \
  -H "Authorization: Bearer sk-your-synaplan-api-key"
```

## Endpoints

### `POST /v1/chat/completions`

Creates a chat completion. Supports both streaming and non-streaming modes.

**Request Body:**

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `messages` | array | Yes | Up to 2048 message objects. `role` is `system`, `developer`, `user`, `assistant`, or `tool`; `content` is a string or an array of typed parts (an assistant turn may leave it `null`). Assistant `tool_calls` and `role: tool` turns are kept intact. |
| `model` | string | No | Model ID (e.g., `gpt-4o`, `llama3.1:8b`). Falls back to user default. |
| `temperature` | number | No | Sampling temperature, 0–2. Default varies by model. |
| `top_p` | number | No | Nucleus sampling, 0–1. |
| `max_completion_tokens` | integer | No | Maximum tokens to generate, at least 1. Wins over `max_tokens` when both are sent. Lowered to the model's own output ceiling. |
| `max_tokens` | integer | No | Older name of `max_completion_tokens`. |
| `stream` | boolean | No | `true` returns an SSE stream. Default `false`. Must be a JSON boolean: the string `"false"` is refused. |
| `tools` | array | No | OpenAI function declarations. Requires a model that advertises `synaplan:tool_use`. |
| `tool_choice` | string or object | No | `auto`, `none`, `required`, or `{type:"function",function:{name}}`. |
| `synaplan_tools` | array | No | Synaplan tools this call may use: `web_search`, `mcp`, `code_execution`. Absent means none. See [Server tools](#server-tools-opt-in). |
| `parallel_tool_calls` | boolean | No | Forwarded to the upstream provider when supported. |
| `stream_options.include_usage` | boolean | No | When streaming, emit a trailing usage chunk before `[DONE]`. |
| `response_format` | object | No | `{type:"text"}` (default), `{type:"json_object"}`, or `{type:"json_schema", json_schema:{name, schema, strict}}`. See [Structured output](#structured-output). |
| `stop` | string or array | No | Up to 4 sequences that end the answer. See [Sampling fields](#sampling-fields). |
| `seed` | integer | No | Best-effort repeatable sampling. |
| `presence_penalty`, `frequency_penalty` | number | No | −2 to 2. |
| `user` | string | No | Your id for the end user, up to 256 characters. Sent to the provider only as a keyed hash. |

**Request checks:** a field from the table above, or one of `n`, `stop`,
`seed`, `presence_penalty`, `frequency_penalty`, `response_format`, `user`,
`logprobs`, `top_logprobs`, `logit_bias`, with a value of the wrong type or
out of range answers `400` `invalid_request_error`, with `param` naming the
field (`invalid_messages` for a message, `invalid_value` otherwise). Numbers
are never cast: `"0.7"` is not a temperature. `n` must be 1. `logprobs`,
`top_logprobs` and `logit_bias` are checked but not used. A key this
API does not know is ignored, so clients that send another vendor's
extensions keep working. A body over 50 MB answers `413` `request_too_large`.

**Image links:** Gemini, Ollama and Cerebras models take images only as
base64 data URLs. An `image_url` with an `http(s)` link to one of them answers
`400` `invalid_image_url`, with `param` naming the part
(`messages[0].content[1].image_url`); send the image inline instead.

#### Structured output

`response_format` with `json_object` or `json_schema` asks the model for JSON.
Synaplan translates it to the provider's own mode (OpenAI `json_schema`,
Gemini `responseJsonSchema`, Ollama `format`, Anthropic a forced tool call).
`json_object` asks for any JSON object; `json_schema.schema` defaults to any
object when left out, and `strict` defaults to `false`.

The request answers `400` `unsupported_parameter` with
`param: "response_format"` instead of returning free text when:

- the model has no schema mode (for example Perplexity);
- the model has a schema mode but not while streaming (Groq): send
  `stream: false`;
- `tools` or `synaplan_tools` come along and the provider cannot take tools
  and a schema in one request (Anthropic, Groq, Cerebras): send one of them.

#### Sampling fields

`stop`, `seed`, the two penalties and `user` go to each provider under its
own names, and only where its API documents the field. Elsewhere they are
left out, the way an OpenAI-compatible proxy drops what its upstream lacks:

| Provider | `stop` | `seed` | penalties | `user` |
|----------|--------|--------|-----------|--------|
| OpenAI (Responses API) | — | — | — | as `safety_identifier` |
| Anthropic | as `stop_sequences` | — | — | as `metadata.user_id` |
| Google Gemini | as `stopSequences` | yes, not on Gemini 4 | — | — |
| Mistral | yes | as `random_seed` | yes | — |
| Groq | yes | yes | — | — |
| xAI | — | yes | — | — |
| Perplexity | — | — | yes | — |
| Ollama | yes | yes | yes | — |
| Other OpenAI-compatible providers | yes | yes | yes | — |

Gemini takes a 32-bit seed and Mistral a non-negative one. A seed outside
that range is folded into it (its lowest 31 bits), so the same seed still
repeats. Empty `stop` strings are left out.

`user` never leaves Synaplan as sent: the provider gets
`syn-` plus 32 hex characters, an HMAC of your account and the value, so one
id is stable for your account and cannot be read back or linked across
accounts.

**Model Resolution:**

The `model` field is matched against Synaplan's active chat models in this
order:
1. Exact match on `providerId` (e.g., `gpt-4o`, `llama3.1:8b`)
2. Exact match on model `name`

Leave `model` out to use the caller's default chat model. A name that matches
no active chat model answers `404` `model_not_found` with `param: "model"`;
it never falls back to the default, so a typo does not run (and bill) a
different model. A model your group's allowed-models list leaves out answers
`403` `model_not_allowed`. The same two rules hold on `/v1/embeddings`,
`/v1/images/generations`, `/v1/audio/transcriptions`, `/v1/messages`
(`403` `permission_error` there), and the desktop media and speech routes.
Your configured default model is never refused, even when an admin locked
it outside the allowed-models list: naming it runs the same model as leaving
`model` out.

On an installation that limits its seats to the models of their plan
(`BILLING/SEAT_MODEL_RULES`, see
[Configuration](CONFIGURATION.md#seats-and-billing-billing)), a chat or
vision model your plan does not include answers `403` `model_not_in_plan`
before the allowed-models list is asked. The message reads
"The model `<id>` is not included in your plan. It is available on
<plan>." and always holds the words "not included in your plan".
`/v1/messages` answers `403` `permission_error` with the same sentence. The
plan decides this whichever key pays the provider, your own key included. A
default an admin locked does not get around the plan, and `GET /v1/models`
lists only what your plan includes. A `model` that names a published
assistant (`assistant:<slug>`) runs the chat model of that assistant, so it
answers the same `403` when your plan does not include that model, and
`GET /v1/models` does not list that assistant for you.

Use `GET /v1/models` to see available model IDs. Models that pass the dual
tool-calling gate (provider implements tool calling **and** the catalog row
has `tool_use`) include `capabilities: ["synaplan:tool_use"]`.

When several providers serve the same id, the highest-quality row answers;
on equal quality, the oldest row does. That is the row `GET /v1/models`
lists for the id.

**Model IDs in the web app:** the API keys page (`/apps/api`) lists the same
ids under **Model IDs**, with a copy button, the provider that answers, the
context window, and tags for reasoning, image input and tool calls. Use it
for clients that ask you to type a model id instead of loading
`/v1/models`, such as a custom-provider form. The page reads them from
`GET /api/v1/apikeys/models`, which takes a signed-in session, not a key.

#### Function calling / tools (client-owned)

Client tools are **relayed**, not executed. Synaplan never runs a function the
client declared (Collabora editor tools, Cursor/Continue tools, your own SDK
tools). When the model wants one of those functions it answers with
`finish_reason: "tool_calls"` and `message.tool_calls`; you run the function
and send a second request that includes the assistant `tool_calls` turn plus
`role: tool` results.

A `tools` / `tool_choice` (other than `none`) on a model that does not
advertise `synaplan:tool_use` returns `400` `tools_not_supported` — never a
silent text answer.

```bash
# Round 1 — the model asks the client to run get_weather
curl https://your-synaplan-instance.com/v1/chat/completions \
  -H "Authorization: Bearer sk-your-synaplan-api-key" \
  -H "Content-Type: application/json" \
  -d '{
    "model": "gpt-4o",
    "messages": [{"role": "user", "content": "What is the weather in Berlin?"}],
    "tools": [{
      "type": "function",
      "function": {
        "name": "get_weather",
        "description": "Look up current weather for a city",
        "parameters": {
          "type": "object",
          "properties": {"city": {"type": "string"}},
          "required": ["city"]
        }
      }
    }]
  }'

# Round 2 — send the tool result back
curl https://your-synaplan-instance.com/v1/chat/completions \
  -H "Authorization: Bearer sk-your-synaplan-api-key" \
  -H "Content-Type: application/json" \
  -d '{
    "model": "gpt-4o",
    "messages": [
      {"role": "user", "content": "What is the weather in Berlin?"},
      {
        "role": "assistant",
        "tool_calls": [{
          "id": "call_abc",
          "type": "function",
          "function": {"name": "get_weather", "arguments": "{\"city\":\"Berlin\"}"}
        }]
      },
      {"role": "tool", "tool_call_id": "call_abc", "content": "{\"temp\":18,\"unit\":\"C\"}"}
    ],
    "tools": [{
      "type": "function",
      "function": {"name": "get_weather", "parameters": {"type": "object"}}
    }]
  }'
```

Streaming uses the same OpenAI shape: first chunk `delta.role`, text as
`delta.content`, tool calls as `delta.tool_calls` (first chunk per index
carries `id` / `type` / `function.name`, later chunks only `arguments`),
then `finish_reason: "tool_calls"` and `[DONE]`.

#### Server tools (opt-in)

A call does what an OpenAI call does: Synaplan adds none of its own tools
unless the request names them in `synaplan_tools`. The model must advertise
`synaplan:tool_use`, otherwise the call fails with `tools_not_supported`. An
unknown name fails with 400 `invalid_synaplan_tools`.

| Name | Declared when | Executed by |
|------|---------------|-------------|
| `mcp` | `MCP_CLIENT_ENABLED` is on **and** the user has at least one connected MCP server. Read-only tools only. | Synaplan (`McpClient`) |
| `web_search` | A search provider is configured **and** `MESSAGES_GATEWAY.WEB_SEARCH_MODE` is not `off` | Synaplan (`WebSearchTool`) |
| `code_execution` | Compute is on **and** the key holds `compute:run`. It counts as a write: with tool approvals on, each run waits for approval. | Synaplan sandbox ([COMPUTE.md](./COMPUTE.md)) |

A tool that is named but not available (no MCP server, no search provider,
no grant) is left out without an error. `POST /v1/chat/completions` does not
run `web_fetch`, `knowledge_search` or `read_document`; those live on
[`POST /v1/messages`](./ANTHROPIC_COMPATIBLE_API.md#web-fetch).

Synaplan's tools sit **alongside** client tools. If the client already
declared the same function name, Synaplan skips its own declaration (the
client owns that name). `tool_choice: "none"` turns them all off.

A forced `tool_choice` (`required`, or a named function) holds for the first
round only; later rounds use `auto`. So a forced `web_search` runs once and
the model then answers: the response is the final text with
`finish_reason: "stop"`, not a `tool_calls` stop.

Intermediate MCP / search rounds are **not** streamed. The client sees either
the final text (`finish_reason: "stop"`) or the **client-owned** `tool_calls`.

```bash
# Ask for a search-backed answer
curl https://your-synaplan-instance.com/v1/chat/completions \
  -H "Authorization: Bearer sk-your-synaplan-api-key" \
  -H "Content-Type: application/json" \
  -d '{
    "model": "gpt-4o",
    "synaplan_tools": ["web_search"],
    "messages": [{"role": "user", "content": "What is the latest Synaplan release?"}]
  }'
```

### `POST /v1/images/generations`

Generates images with any active image model. `model`, `n` (1 to 4),
`quality` and `response_format` (`url` or `b64_json`) work as in the OpenAI
API. Without `response_format` the answer is a `url`, and for Collabora, which
reads nothing else, `b64_json`.

`size` sets the shape of the picture:

| `size` | Result |
| --- | --- |
| left out | `1024x1024` on models that take pixel sizes. A model that takes an aspect ratio instead renders its own default shape. |
| `WIDTHxHEIGHT` | That size where the model takes it. Each side 256 to 4096, shape between 1:8 and 8:1. |
| `auto` | The model picks the shape from the prompt, where it can. Other models render their default. |

Image models do not all take the same sizes, so a requested size is never
passed on unchecked. It goes to the nearest one the model supports:

- GPT Image 2 and later render a free size inside OpenAI's rules (sides a
  multiple of 16 and at most 3840, shape between 1:3 and 3:1, 655,360 to
  8,294,400 pixels). A size outside them is fitted in, keeping the shape as
  closely as the rules allow.
- Models with a fixed list of sizes (older GPT Image models, TheHive) render
  the size of that list closest in shape.
- Models that take an aspect ratio instead of pixels (Nano Banana, Grok
  Imagine, Higgsfield) render the closest ratio they support, at their own
  resolution.

A malformed `size` answers `400` `invalid_size`. The picture you get back
may therefore differ from the requested size; measure the file when the
exact pixels matter.

```bash
curl https://your-synaplan-instance.com/v1/images/generations \
  -H "Authorization: Bearer sk-your-synaplan-api-key" \
  -H "Content-Type: application/json" \
  -d '{"model": "gpt-image-2.5-flare", "prompt": "a fox, line art", "size": "1024x1536"}'
```

The native endpoint `POST /api/v1/media/generate` takes the same `size`
for `type: "image"`, or an `aspect_ratio` such as `"3:4"` (whole numbers
from 1 to 99, between 1:8 and 8:1) instead. Sending both, or either one
with `type: "video"`, answers `400`. Its answer carries `size`: the
`WIDTHxHEIGHT` of the stored file.

### `POST /v1/audio/transcriptions`

One-shot speech-to-text. Same shape as OpenAI Whisper so local tools and the
OpenAI SDK work against Synaplan. The `model` field is resolved against the
user's **SOUND2TEXT** catalogue (local whisper.cpp, Groq Whisper, OpenAI
`gpt-transcribe`, Mistral Voxtral, …). Omit it to use the user's default.

**Request:** `multipart/form-data` (`file` or `audio`) or a raw `audio/*` /
`application/octet-stream` body.

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `file` | file | Yes* | Audio to transcribe (`wav`, `webm`, `ogg`, `mp3`, `m4a`, `flac`, or raw PCM). |
| `model` | string | No | STT model id (see `GET /v1/audio/models`). |
| `language` | string | No | Language code hint (`en`, `de`, `pt-BR`) or `auto`. The engine gets the base language (`pt-BR` → `pt`); `auto` detects. Anything else is a 400. |
| `prompt` | string | No | Optional spelling / vocabulary hint, at most 4000 characters. |
| `client_id` | string | No | Caller-chosen client tag (see sessions below). |
| `response_format` | string | No | `json` (default), `text`, or `verbose_json`. Anything else, such as `srt` or `vtt`, answers `400` before the audio is transcribed. |
| `stream` | boolean | No | If `true`, returns SSE (`transcript` then `done`). |

\* An upload is at most 25 MB, as at OpenAI. A larger one is refused with
413 `file_too_large` before it is stored or transcribed (a base64 body may be
a third larger for the encoding); send a longer
recording through a session instead. `language` and `prompt` follow the same
rules on `POST /v1/audio/transcriptions/sessions`.

Omit `model` to use the same SOUND2TEXT default as the chat recorder. On an
install with no cloud speech key that default is local whisper.cpp
(`WHISPER_DEFAULT_MODEL`, recommend `base`). This curl is the contract a
meeting-notes client calls.

```bash
curl https://your-synaplan-instance.com/v1/audio/transcriptions \
  -H "Authorization: Bearer sk-your-synaplan-api-key" \
  -F file=@clip.wav
```

Pass `model` only to pin a catalogue id (local whisper, or a cloud row the
account can actually use):

```bash
curl https://your-synaplan-instance.com/v1/audio/transcriptions \
  -H "Authorization: Bearer sk-your-synaplan-api-key" \
  -F file=@clip.wav \
  -F model=whisper \
  -F client_id=123
```

```json
{
  "text": "hello from the microphone",
  "id": "transcribe_…",
  "model": "whisper",
  "language": "en",
  "duration": 1.4,
  "client_id": "123",
  "api_key_id": 1
}
```

### Streaming sessions (`client_id` on one API key)

One API key can transcribe many independent live streams at once. Each session
has its own id and a caller-chosen `client_id`, so "client 123 on API key 1"
never mixes with "client 321 on API key 1".

```
POST   /v1/audio/transcriptions/sessions
GET    /v1/audio/transcriptions/sessions?client_id=123
GET    /v1/audio/transcriptions/sessions/{id}
POST   /v1/audio/transcriptions/sessions/{id}/audio
POST   /v1/audio/transcriptions/sessions/{id}/commit
GET    /v1/audio/transcriptions/sessions/{id}/stream
DELETE /v1/audio/transcriptions/sessions/{id}
GET    /v1/audio/models
```

**Create a session**

```bash
curl -X POST https://your-synaplan-instance.com/v1/audio/transcriptions/sessions \
  -H "Authorization: Bearer sk-your-synaplan-api-key" \
  -H "Content-Type: application/json" \
  -d '{
    "client_id": "123",
    "model": "whisper",
    "language": "en",
    "encoding": "pcm_s16le",
    "sample_rate": 16000,
    "channels": 1
  }'
```

```json
{
  "id": "stt_sess_…",
  "object": "transcription.session",
  "client_id": "123",
  "api_key_id": 1,
  "user_id": 42,
  "model": "whisper",
  "status": "open"
}
```

| Field | Description |
|-------|-------------|
| `client_id` | Your local client tag (`[A-Za-z0-9._:-]{1,64}`). Defaults to `default`. |
| `reuse` | If `true`, return the existing open session for this `client_id` instead of opening another. |
| `encoding` | `auto` (default), `pcm_s16le`, `wav`, `webm`, `ogg`, `mp3`, `m4a`, `flac`. Bare PCM is wrapped as 16-bit WAV. |
| `commit_after_bytes` | Auto-transcribe when the pending buffer reaches this size (default 96000 ≈ 3s of 16 kHz mono PCM). |

**Send audio** — raw body, multipart `file`/`audio`, or JSON `audio_base64`.
Add `commit=true` to transcribe immediately.

```bash
# raw PCM / WAV / WebM chunk
curl -X POST https://your-synaplan-instance.com/v1/audio/transcriptions/sessions/stt_sess_…/audio \
  -H "Authorization: Bearer sk-your-synaplan-api-key" \
  -H "Content-Type: application/octet-stream" \
  --data-binary @chunk.pcm

# one recorded window as 16 kHz mono PCM (add commit=true to transcribe now)
ffmpeg -i input.wav -ac 1 -ar 16000 -f s16le pipe:1 \
  | curl -X POST \
      -H "Authorization: Bearer sk-your-synaplan-api-key" \
      -H "Content-Type: application/octet-stream" \
      --data-binary @- \
      "https://your-synaplan-instance.com/v1/audio/transcriptions/sessions/stt_sess_…/audio?commit=true"
```

**Read transcripts**

- Poll `GET /v1/audio/transcriptions/sessions/{id}?cursor=0` — `text`, `segments`, and new `events`.
- Or SSE `GET /v1/audio/transcriptions/sessions/{id}/stream?cursor=0` (`Authorization: Bearer` or `?api_key=`).
  One API key holds at most 2 open streams; a third gets 429
  `too_many_streams` with `Retry-After: 5`. Close a stream (or let its
  `timeout` run out) before opening another, or poll instead.

Events: `session.created`, `transcript` (final window), `heartbeat`, `done`, `error`.

```python
import json, time, requests

BASE = "https://your-synaplan-instance.com"
KEY = "sk-your-synaplan-api-key"
headers = {"Authorization": f"Bearer {KEY}"}

a = requests.post(f"{BASE}/v1/audio/transcriptions/sessions",
                  headers=headers, json={"client_id": "123", "model": "whisper"}).json()
b = requests.post(f"{BASE}/v1/audio/transcriptions/sessions",
                  headers=headers, json={"client_id": "321", "model": "whisper"}).json()
# a["id"] and b["id"] are distinct; both carry api_key_id of this key.

with open("chunk.wav", "rb") as fh:
    requests.post(f"{BASE}/v1/audio/transcriptions/sessions/{a['id']}/audio",
                  headers={**headers, "Content-Type": "application/octet-stream"},
                  data=fh, params={"commit": "true"})

print(requests.get(f"{BASE}/v1/audio/transcriptions/sessions/{a['id']}",
                   headers=headers).json()["text"])
```

Sessions expire after two hours of inactivity (TTL refreshes on every write).
A key may have at most 32 open sessions. Pending audio is transcribed through
the same `AiFacade::transcribe()` path as chat uploads, so usage and SOUND2TEXT
model choice stay consistent.

### `GET /v1/models/catalog`

Capability-grouped selectable models for machine clients (Synaplan Desktop).
`id` is the catalog key `service:providerId:tag`. See
[DESKTOP.md — Desktop project companion](DESKTOP.md#desktop-project-companion-machine-api).
Paired keys (`desktop:messages`) may call this; `GET /api/v1/config/models`
still requires `messages:*`.

### `GET /v1/models`

Returns every active model the caller may name, in OpenAI format: chat,
embedding, image, video, speech, and transcription models, filtered by the
group's allowed-models list. Each id appears once. `synaplan:kind` says which
route takes the model (`chat`, `embedding`, `image`, `video`, `speech`,
`transcription`). An additive `capabilities` array is present only on chat
models that pass **both** tool-calling gates (the chat provider implements
tool calling and the catalog row has `tool_use`). `name` is the name shown in
Synaplan. A chat model whose limits are known also has `context_window` and
`max_completion_tokens`, in tokens.

> This lists the models Synaplan **serves**. To go the other way and pull the
> models an upstream OpenAI-compatible endpoint or Ollama offers **into** the
> catalog, an admin uses model import — see
> [ADMIN.md — AI plugs](ADMIN.md#ai-plugs-s1s5).

**Response:**

```json
{
  "object": "list",
  "data": [
    {"id": "gpt-4o", "object": "model", "created": 1700000000, "owned_by": "openai", "name": "GPT-4o", "synaplan:kind": "chat", "context_window": 128000, "max_completion_tokens": 16384, "capabilities": ["synaplan:tool_use"]},
    {"id": "llama3.1:8b", "object": "model", "created": 1700000000, "owned_by": "ollama", "name": "Llama 3.1 8B", "synaplan:kind": "chat"},
    {"id": "bge-m3", "object": "model", "created": 1700000000, "owned_by": "ollama", "name": "bge-m3", "synaplan:kind": "embedding"}
  ]
}
```

## Authentication

Two methods are supported:

| Method | Header | Example |
|--------|--------|---------|
| Bearer token (OpenAI-standard) | `Authorization: Bearer sk-xxx` | Works on `/v1/` routes |
| API Key header (Synaplan-native) | `X-API-Key: sk-xxx` | Works everywhere |

Both use the same Synaplan API keys. Create keys at **Settings > API Keys** in the Synaplan UI.

### Key scopes

Every key carries **scopes**, and a key reaches only the routes its scopes
name. On **Apps → API & developers** the form starts with **API access**
(`api`) ticked; a key sent to `POST /api/v1/apikeys` without `scopes` gets
the same:

| Scope | Reaches |
| ----- | ------- |
| `api` | `POST /v1/chat/completions`, `GET /v1/models`, `POST /v1/embeddings`, `POST /v1/images/generations`, `POST /v1/messages`, `POST /v1/messages/count_tokens` |
| `models` | `POST /v1/chat/completions` and `GET /v1/models`, for chat models only: a request that names an assistant or asks for `synaplan_tools` gets `403 insufficient_scope`. A Claude model runs with it only where an administrator allows coding clients on the installation's own Claude key (`ALLOW_OPERATOR_KEY`, [settings](./CONFIGURATION.md#messages-gateway-messages_gateway)), else the answer is `403 model_not_allowed`. The list of models also names those of other kinds, which this key cannot run. The key of a [Kilo Code](./KILO_CODE.md) login has this scope |
| `office:assistant` | `POST /v1/chat/completions`, `POST /v1/images/generations` and `GET /v1/models`, without assistants and `synaplan_tools` as above. Synaplan makes such a key for the [AI sidebar of the office editor](./CONFIGURATION.md#ai-in-the-editor). Where the administrator allows it, a request with tools also gets `knowledge_search` over the library of the account, which Synaplan runs itself |
| `webhooks:*` | every `/api/v1/webhooks/*` route (`webhooks:email` and `webhooks:whatsapp` reach only their own) |
| `*` | the whole account, except key management (below) |
| `legacy` | a key from before scopes: the whole account, except key management, the hub and `code_execution` (below) |

Each area you tick on the key form adds its scopes. **Full access** mints
`*` and shows a warning first. A key needs at least one scope. Pairing a
[Synaplan Desktop](./DESKTOP.md) computer mints a small `desktop:*` set
(chat, MCP, files, jobs), so a lost laptop can be revoked without exposing
the whole account. Apart from `*`, the [hub](./HUB.md) needs `hub:read` or
`hub:write`.
`POST /api/v1/apikeys` answers `400` for an unknown scope or an empty list,
and `409` when the account already holds 50 active keys.

**No key manages keys.** `/api/v1/apikeys` answers `403` to every API key,
including `*`; create, change and delete keys while signed in. A key may
still revoke itself with `DELETE /api/v1/apikeys/{its own id}`.

**Keys from before.** Until this release a key with no scopes, or with only
webhook scopes, had full access to the account. The upgrade marks such a key
`legacy`: it keeps that access, so the integrations using it keep working,
and the key list shows it as **Legacy**. Like every key it can no longer
manage keys, and it does not include the [hub](./HUB.md) or `code_execution`.
Nobody can create a new legacy key. Replace one with a key that has only the
scopes its app needs, then delete the old one.

To find those scopes, a legacy key writes one `notice` line to the log for
each method, route and status it uses: `Legacy API key used` with the key
id, owner id, method, route name and status (`LegacyApiKeyUsageSubscriber`).
The same line is written at most once a day, so a busy integration does not
flood the log. The route name, not the address, so no ids from the path
reach the log. The lines use their own channel, `legacy_api_key`, which is
written whatever `LOG_LEVEL` says. Read them on every backend node, for
example with `docker compose logs backend | grep "Legacy API key used"`.

## Error Format

Errors follow the OpenAI error format:

```json
{
  "error": {
    "message": "Invalid API key",
    "type": "invalid_request_error",
    "param": null,
    "code": "invalid_api_key"
  }
}
```

| HTTP Status | Meaning |
|-------------|---------|
| 400 | Bad request: invalid JSON, missing messages or audio, or a field with a value it does not accept (`param` names it) |
| 401 | Authentication required or invalid API key |
| 403 | The key's scopes do not reach the route or a part of the request (`insufficient_scope`), the plan of the account does not include the model (`model_not_in_plan`), the model is not in the group's allowed-models list (`model_not_allowed`), or the key has the scope `models` and Claude is not switched on for coding clients (`model_not_allowed`) |
| 404 | Model or session not found (`model_not_found` for an unknown model or one of another kind) |
| 409 | Transcription session is closed |
| 413 | The request body or audio upload is too large (`request_too_large` on chat completions) |
| 429 | Rate limit reached (`rate_limit_exceeded`), too many requests of the account running at once (`too_many_concurrent_requests`), or the account's monthly budget is used up (`insufficient_quota`) |
| 500 | Synaplan itself failed (`internal_error`). The message carries a request id and nothing else |
| 502 | The model provider failed (`upstream_error`, with only the status class such as `HTTP 5xx`), or refused the provider key the instance configured for the model (`upstream_authentication_error`). Your Synaplan key is fine in both cases |

Every response carries an `X-Request-Id` header. A `5xx` message ends with
the same id (`Request id: …`); quote it when you report a failure, and the
operator finds the full cause in the logs under that id. The body never
holds an exception text, a database message, or a provider key.

A provider that refuses the request itself keeps its status: an unreadable
image or an input that is too long stays `400`/`413`/`422` with
`upstream_error` and the provider's reason, with key-like tokens removed and
cut at 300 characters. A provider rate limit stays `429`
`rate_limit_exceeded`. A provider answering `401` or `403` is always `502`
`upstream_authentication_error`, never `401`: clients drop a stored key on
`401`, and the key at fault is the instance's, not yours.

API key failures on `/v1/*` use this envelope too: a missing or wrong key
is `401` `authentication_error` `invalid_api_key`; a plan without API access
(`API_PLAN_REQUIRED`) and a paused platform link (`platform_disconnected`)
are `403` `permission_error`.
`/api/*` keeps the Synaplan shape `{"error": …, "code": …, "message": …}`.
Research errors on `/v1/research` keep `code`, `field` and `message` and add
`type` and `param`, so OpenAI clients read them as well.

Every route that spends money checks both before it calls a provider:
chat, embeddings, images, `/v1/messages`, transcription (one-shot and
session commits), `/v1/audio/speech`, `/v1/media/generate`, and starting a
research run or a follow-up. A research run that is already going is not
stopped by this check.

A `rate_limit_exceeded` answer carries `x-ratelimit-limit-requests` and
`x-ratelimit-remaining-requests`, and `Retry-After` (seconds) when the
limit frees a slot again. A lifetime limit never frees one, so it has no
`Retry-After`. Wait that long before you retry. An `insufficient_quota`
answer does not clear by waiting a few seconds: the budget renews with the
next billing period or a top-up.

At most 4 paid requests of one account run at the same time: chat,
`/v1/messages`, embeddings, images, transcription (one-shot and session
commits), `/v1/audio/speech`, and `/v1/media/generate`. The fifth gets 429
`too_many_concurrent_requests` with `Retry-After: 1` (on `/v1/messages`
as an Anthropic `rate_limit_error`). A slot frees as soon as a request
ends, so retry after a second. The model list, token counting, and
session audio uploads take no slot.

A tool loop checks the budget again before every further round. When the
budget runs out between rounds, the loop stops: you get the answer so far
with a closing note that the budget is used up, `finish_reason: "stop"`
(`stop_reason: "end_turn"` on `/v1/messages`), and no tool call of
Synaplan's own. The check counts the rounds this run already took, even
before they reach the usage log, and the round already taken is still
charged. A `/v1/messages` run on your own provider key is not billed to the
Synaplan budget and does not stop for it. When the client closes the
connection of a stream, no further round starts.

## Compatibility Notes

- **Synaplan routes to the correct AI provider automatically.** When you request `model: "gpt-4o"`, Synaplan uses the OpenAI provider. When you request `model: "llama3.1:8b"`, it uses Ollama. This is transparent to the caller.
- **Token usage** is not always reported (depends on the provider). The `usage` field may contain zeros. Input tokens the provider read from its cache are in `usage.prompt_tokens_details.cached_tokens`; they are part of `prompt_tokens`, and the field is left out when there are none.
- **Keep-alive.** A streamed answer carries an SSE comment (`: keep-alive`) every 10 seconds, also while the model is still thinking. SSE clients skip comments. Models on a Triton server are the exception: their stream has none.
- **Tool steps and the hourly message limit.** A request whose last message has `role: tool` continues a turn. When the account has a cost budget and the installation enforces it, that budget holds such a request and the hourly number of messages does not. For that, send `X-Session-Id`, and every result at the end has to answer a call of the `assistant` message before it, one this account received in an answer within the last 24 hours, in the same session and with the same `system`, `developer` and `user` messages. Collabora sends no session and needs none. The same result may be sent up to six times. It counts as a message like every other request when one of this is missing, when the account has no enforced budget, when the model costs nothing, and when the request asks for `synaplan_tools`.
- **Session chats.** Send `X-Session-Id` to keep one conversation in one session chat. Without it, the first user message identifies the conversation. For Kilo Code, OpenCode and every key with the scope `models`, the model of the request writes the summary of that chat; for other clients it is the analysis model of the account. Requests of the assistant in Collabora are in no chat.
- **Function calling / tools** are supported as a client-tool pass-through on models that advertise `synaplan:tool_use` on `GET /v1/models`. Synaplan does not execute those tools. A request with `tools` on an unsupported model returns `400` `tools_not_supported`.
- **Image inputs** are `image_url` parts, on models that can see images. See the note on image links under [`POST /v1/chat/completions`](#post-v1chatcompletions).
- **Speech-to-text** is supported at `/v1/audio/transcriptions` (one-shot) and `/v1/audio/transcriptions/sessions` (streaming, with `client_id` + `api_key_id`).
- The existing Synaplan API at `/api/v1/` is unchanged and fully functional.

## Tools & Integrations

Any tool that supports custom OpenAI endpoints works with Synaplan:

- **Kilo Code and OpenCode**: `kilo auth login https://your-synaplan-host`, nothing else to set up. [The guide](KILO_CODE.md)
- **Cursor IDE**: Settings > Models > OpenAI API Key + Base URL
- **Continue.dev**: Set `apiBase` in config
- **LangChain**: Use `ChatOpenAI(base_url="...")`
- **LlamaIndex**: Use `OpenAI(api_base="...")`

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 4: Channels, Gateways & Integrations (3/11)**  
> **← Previous:** [4.2 Saved Tasks & n8n Webhooks](N8N.md) · **Next:** [4.4 Anthropic-Compatible Messages API (`/v1/messages`) →](ANTHROPIC_COMPATIBLE_API.md)
