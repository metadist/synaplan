# 01 — Providers: OpenRouter, TensorX, Hugging Face

Part of [`00_master_plan.md`](./00_master_plan.md). Steps `OR0`–`OR5`,
`TX0`–`TX4`, and the source readers of `ML1`. Live numbers are
[`STATUS.md`](./STATUS.md) W1–W3.

## 1. What this file decides

How each consolidator becomes a provider class, which few rows the catalog
keeps for "Use as default", and how a call to each one is billed. What a
person adds from the library is in 02; this file only says what each source
delivers for it.

## 2. OpenRouter

### 2.1 From the docs

| Topic | Fact | Source |
| ----- | ---- | ------ |
| API | OpenAI-compatible chat completions at `https://openrouter.ai/api/v1/chat/completions`. Bearer key. Model ids are `author/slug`, for example `openai/gpt-4o`. | S1, S2 |
| Provider routing | Request field `provider`: `order`, `only`, `ignore`, `sort` (`price`, `throughput`, `latency`), `max_price`, `zdr`, `data_collection` (`allow` or `deny`). Default routing balances effective price, throughput, latency, rate limits and reliability, and keeps a follow-up on the host whose prompt cache is warm. `sort`, `:floor`, `:nitro`, `order` or a bring-your-own key bypasses that default. Tools are steered to hosts that support tools; `max_tokens` to hosts that can emit that many. | S4 |
| Zero retention | `provider.zdr: true` limits a request to endpoints OpenRouter classifies as zero data retention, following the account's choice about "Safety Retention" endpoints. Self-serve accounts allow Safety Retention until the account says otherwise. Plugins such as web search are outside that control. The ZDR page still describes a CSAM-screening change dated 27 October 2026 and does not say whether it has shipped. | S5 |
| Region | `https://eu.openrouter.ai/api/v1` on Business and Enterprise. A request that cannot be served in the region fails rather than leaving it. Account, billing, authentication, security logs and abuse metadata may still be processed in the US. | S6 |
| Auto Router | Slug `openrouter/auto`. No extra fee. `cost_tier` `low`, `medium` or `high`, sent as plugin `auto-router`. Only in the global region. The response `model` is the slug that ran. Sessions: `session_id` on the Responses API or the `x-session-id` header. | S3 |
| Usage | Chat-completions `usage.cost` is the amount charged to the key; `cost_details` breaks it down and is not a second charge. `stream_options.include_usage` is ignored; every stream ends with a usage chunk that still contains one choice with an empty delta and repeats `finish_reason`. `GET /api/v1/generation?id=` returns `total_cost`, `model` and `provider_name`. | S7, S8, S9 |
| Headers | `HTTP-Referer` and `X-OpenRouter-Title` feed OpenRouter's public rankings. Left off. | S1 |

### 2.2 From the live list (W1)

`GET https://openrouter.ai/api/v1/models` answers **without a key**: 475
models. Each row carries what the library needs:

| Field | Used for |
| ----- | -------- |
| `id`, `name`, `canonical_slug` | `providerId`, display name; the dated version behind the id. A change of `canonical_slug` is shown as "The model behind this name changed on {date}". |
| `hugging_face_id` | Grouping the same model across sources (00 #25) |
| `pricing.prompt`, `.completion`, `.input_cache_read`, `.input_cache_write` | Prices; USD per token as strings, stored per million (the existing `ListedModelPrice` already does prompt and completion) |
| `pricing.overrides` | Long-context tiers: `[{min_prompt_tokens, prompt, completion, input_cache_read, input_cache_write}]`; 84 models |
| `pricing.internal_reasoning`, `.image`, `.web_search` | Not stored. They are settled by `usage.cost` (#5) |
| `context_length`, `top_provider.max_completion_tokens` | Context window and output limit |
| `architecture.input_modalities` | `image` (349 models) adds the `vision` feature and the `pic2text` tag |
| `architecture.output_modalities` | Only `text` output is importable in v1 |
| `supported_parameters` | `tools` → `tool_use`; `structured_outputs` or `response_format` → structured output; `reasoning` → `reasoning` |
| `reasoning.supported_efforts`, `.default_effort` | The reasoning menu of the row |
| `is_open_weight`, `knowledge_cutoff`, `expiration_date` | Filters and chips; an expiry date (19 models) warns people seven days ahead |

Other live facts:

- `GET /api/v1/models?region=eu` lists 67 models.
- `GET /api/v1/endpoints/zdr` lists 1,028 zero-retention endpoints across 370
  models, each with a `safety_retention` flag. 125 of those ids are image,
  embedding, speech or rerank models that `/api/v1/models` does not list,
  and an endpoint with `safety_retention` keeps prompts for abuse checks.
  With zero retention required (00 #15), 214 of the 423 listable models are
  offered (STATUS, ML1 live read).
- `GET /api/v1/models/{id}/endpoints` lists every host of a model: provider
  name, compression (`quantization`), price, context, uptime over 5 minutes,
  30 minutes and one day, latency and throughput. Qwen4 35B A3B has 12
  hosts, from $0.024 / $0.144 per million (Darkbloom, int4) to $0.12 / $0.72
  (fp8); compression runs from int4 and fp4 to fp8 and bf16 (W4). For this
  model the list price is the cheapest host's.
- The zero-retention list carries price and compression per endpoint too,
  so the price range of the hosts a workspace allows comes from one list,
  without one `/endpoints` call per model.
- The request field `provider.max_price` (`{prompt, completion}` in USD per
  million) keeps every host above it out, and fails the request when none is
  left; `provider.quantizations` keeps out hosts with other compression
  (S4).
- Prices of `-1` mark routers; the five seen include `openrouter/auto` and
  `openrouter/auto-code`. Ids that start with `~` are moving "latest"
  aliases. 15 models list a price of 0; the three sampled end in `:free`.
- `GET /api/v1/key` answers 401 for a made-up key and 200 for ours. The body
  holds the key's limit, remaining credit, usage and rate limit. None of
  those values was recorded.

### 2.3 The provider class (OR1)

`backend/src/AI/Provider/OpenRouterProvider.php`, on
`AbstractChatCompletionsCloudProvider`:

| Descriptor field | Value | Why |
| ---------------- | ----- | --- |
| `name`, `displayName` | `openrouter`, `OpenRouter` | |
| `capabilities` | Chat, Vision | Text output only in v1 |
| `endpoints` | `chatCompletions('https://openrouter.ai/api/v1/chat/completions')` | Egress allowlist follows from it |
| `key` | `ProviderKeySpec::platform`, env `OPENROUTER_API_KEY`, validation `bearer('https://openrouter.ai/api/v1/key')`, `modelListing: ModelListing::CredentialsOnly`, the console URL copied from the account's key page in OR1 | **Correction to the first version of this plan:** `/api/v1/models` answers without a key, so it cannot prove one. `ProviderModelInventory` reads the validation URL as the model list, so `Lists` would treat `/key` as a list; the model list is the library's source (ML1). The Hugging Face descriptor already uses the same pattern (`whoami` + `CredentialsOnly`). |
| `dialects` | `OPENAI_JSON_SCHEMA`; `catalogToolUse: false` | Tool use is the row's `tool_use` feature, because models differ |
| `defaults` | none in OR1; OR2 adds them | |
| `pricing` | `ProviderPricing::none()` | The LiteLLM entry for an OpenRouter slug prices the upstream lab, not the host that answered |
| `branding` | icon from the icon map, `helpKey: 'openrouter'` | |

The request adds the `provider` object of 00 #2 to every body.
`parseUsage()` is overridden to keep `cost` (OR3); the base drops it today.
`streamedReasoning()` reads the field OR0 confirms. If the OpenAI PHP
client strips `provider` from the request or `cost` from `toArray()`, OR1
sends the request with the shared HTTP client instead (§9 of 00).

### 2.4 Catalog rows (OR2)

Only what "Use as default" binds, picked from the live list on the day of
OR2, never a `~` alias or a `:free` variant:

| Role | Shape | Binding |
| ---- | ----- | ------- |
| Strong chat | One pinned slug with tools and image input | `CHAT`, `SUMMARIZE`, `PIC2TEXT` |
| Fast pinned model | One cheap slug with `structured_outputs` | Candidate for `SORT`/`PLAN`/`TOOLS`/`ANALYZE`, only after OR4 passes |
| Auto | `openrouter/auto`, tag `chat`, selectable, no list price; estimate = the cap of #3; the description says model, price and host can change between messages and that it runs in OpenRouter's global region | none |

Every other OpenRouter model reaches people through the library.

## 3. TensorX

### 3.1 From the docs

| Topic | Fact | Source |
| ----- | ---- | ------ |
| What it is | EU-hosted inference; the docs say zero data retention; the model page says EU-sovereign infrastructure. Legal entity, country and DPA were not in the pages read. | S10, S14 |
| API | `POST https://api.tensorx.ai/v1/chat/completions`, Bearer key from `app.tensorx.ai`. An Anthropic-compatible base at `https://api.tensorx.ai` exists and stays unused. | S10, S12 |
| Structured output | `json_object` works. `json_schema` is best-effort; `strict: true` is accepted and not enforced. `multipleOf` and `uniqueItems` are rejected with `strict`, ignored without it. Identical requests can share a 600-second response cache, so a retry must change the conversation. | S13 |
| Reasoning | `reasoning_content` on the message | S12 |
| Limits | 60 requests per minute and 2,000,000 tokens per minute per key. A 429 with `retry-after` means the key is exhausted; without it, the model is briefly full. HTTP 400 can also mean "no credit left". | S12 |
| Embeddings | `qwen/qwen3-embedding-8b`, 4096 dimensions by default. Out of this plan. | S15 |

### 3.2 From the live list (W2)

`GET https://api.tensorx.ai/v1/models` answers 401 without a key and with a
made-up one, and lists 14 models with ours. Prices are in the row
(`pricing.input_usd_per_million`, `output_usd_per_million`,
`cached_input_usd_per_million`; reasoning is billed as output).
`GET /v1/model/info` returns the same models in LiteLLM's shape
(`input_cost_per_token`, `output_cost_per_token`,
`cache_read_input_token_cost`). Both agree.

| Id | Kind | Context in / out | Tools | Images | Reasoning | Compression | USD per 1M in / out / cache read |
| -- | ---- | ---------------- | ----- | ------ | --------- | ----------- | -------------------------------- |
| `z-ai/glm-5.3` | chat | 1,048,576 / 64,000 | yes | no | yes | fp8 | 1.75 / 4.50 / 0.4375 |
| `z-ai/glm-5.3-flash` | chat | 1,048,576 / 64,000 | yes | yes | yes | fp8 | 0.20 / 0.50 / 0.05 |
| `z-ai/glm-5.2` | chat | 1,048,576 / 64,000 | yes | no | yes | fp8 | 1.50 / 4.50 / 0.375 |
| `moonshotai/kimi-k3.1-pro` | chat | 1,048,576 / 64,000 | yes | yes | yes | mxfp4 | 3.00 / 15.00 / 0.75 |
| `deepseek/deepseek-v4-pro-0813` | chat | 1,048,576 / 64,000 | yes | no | yes | mxfp4 | 2.00 / 4.00 / 0.50 |
| `deepseek/deepseek-v4.1-flash-1017` | chat | 1,048,576 / 64,000 | yes | yes | yes | fp8 | 0.50 / 1.50 / 0.125 |
| `deepseek/deepseek-v4-flash-0731` | chat | 1,048,576 / 64,000 | yes | no | yes | fp4 | 0.25 / 0.30 / 0.0625 |
| `minimax/minimax-m3.1-flash` | chat | 1,048,576 / 64,000 | yes | yes | yes | fp8 | 0.30 / 1.20 / 0.075 |
| `qwen/qwen3.8-2.4t-a95b` | chat | 262,144 / 64,000 | yes | no | yes | nvfp4 | 2.50 / 6.00 / 0.625 |
| `qwen/qwen3.8-27b` | chat | 262,144 / 32,768 | yes | yes | yes | fp8 | 0.40 / 2.40 / 0.10 |
| `qwen/qwen4-35b-a3b` | chat | 1,048,576 / 64,000 | yes | yes | yes | fp8 | 0.06 / 0.36 / 0.003 |
| `qwen/qwen3-embedding-8b` | embedding | 40,960 in | — | — | — | bf16 | 0.02 in |
| `Systran/faster-whisper-large-v3` | speech to text | — | — | — | — | fp16 | no price |
| `chatterbox-turbo` | text to speech | — | — | — | — | fp32 | no price |

The public page rounds (it shows $0.44 cache read for `glm-5.3`); rows use
the API numbers. "Images: no" is a `null` flag in the API.

### 3.3 The provider class (TX1)

`backend/src/AI/Provider/TensorXProvider.php`, on
`AbstractChatCompletionsCloudProvider`, the shape of `LlmtrProvider`:

| Descriptor field | Value |
| ---------------- | ----- |
| `name`, `displayName` | `tensorx`, `TensorX` |
| `capabilities` | Chat, Vision |
| `endpoints` | `chatCompletions('https://api.tensorx.ai/v1/chat/completions')` |
| `key` | env `TENSORX_API_KEY`, console `https://app.tensorx.ai`, validation `bearer('https://api.tensorx.ai/v1/models')`, `ModelListing::Lists` (the list needs the key and has the `data[].id` shape `ProviderModelInventory` reads) |
| `dialects` | `OPENAI_JSON_SCHEMA` with no strict models (strict is not enforced, S13); `catalogToolUse: false` |
| `defaults` | per TX2; `preferenceRank: 30` |
| `pricing` | `ProviderPricing::none()`; the list is the price source (02 §6) |
| `branding` | `flag: 'circle-flags:eu'`, `helpKey: 'tensorx'` |

`streamedReasoning()` reads `reasoning_content`. The help text names the
60-requests-per-minute limit, which matters before an install points its
sort model here.

### 3.4 Catalog rows (TX2)

| Row | Id | Binding |
| --- | -- | ------- |
| Chat | `z-ai/glm-5.3` | `CHAT` |
| Fast, reads images | `z-ai/glm-5.3-flash` | `SUMMARIZE`, `PIC2TEXT` |

`z-ai/glm-5.3` ranks third on TensorX's own agentic list and reads no
images, hence the second row. TX3 decides whether either takes `SORT`. The
other 9 priced chat models are offered through the library.

## 4. Hugging Face

### 4.1 Already a provider

`HuggingFaceProvider` with `HuggingFaceDescriptor`: router base
`https://router.huggingface.co`, chat at `/v1/chat/completions`, key check
`whoami`, `ModelListing::CredentialsOnly`, default bindings on Kimi K2.6
pinned to one host (`moonshotai/Kimi-K2.6:deepinfra`; the catalog key turns
the colon into a dash). `HUGGINGFACE_API_KEY` is set on this machine.

### 4.2 From the live list (W3)

`GET https://router.huggingface.co/v1/models` answers without a key: 101
models, each with a `providers` list. Every model has at least one priced
host. Per host: `provider`, `provider_name`, `status`, `context_length`,
`max_completion_tokens`, `pricing` (`input`, `output`, `input_cache_read`,
`input_cache_write`, USD per million as numbers), `supports_tools`,
`supports_structured_output`, `quantization`, `first_token_latency_ms`,
`throughput`, `uptime_last_day_percent`. 24 of the 101 are Qwen models.

The Hub holds far more models than that, but only the ones an inference
provider serves can be called through the router. The router list is the
importable set.

### 4.3 What the library adds

A person picks a model and one host. The row's `providerId` is
`<model id>:<host>`, the pin the provider already uses for Kimi, so the
price is that host's price and does not move between calls. The router's
`:cheapest` and `:fastest` suffixes are not used: they move the price the
same way OpenRouter's `:floor` does.

## 5. Billing per source

| Source | Estimate before the call | Settled cost | Cache | Long context | Price comes from |
| ------ | ------------------------ | ------------ | ----- | ------------ | ---------------- |
| OpenRouter, pinned slug | The most expensive host the workspace's rules allow (zero retention, compression, the cap), from the last refresh | `usage.cost` (#5); without it the estimate, marked `cost_source = catalog`. The request's `max_price` is the workspace limit, so no host above it is used | `input_cache_read` → `cache_read_price_per_1M`; `input_cache_write` → `cache_write_multiplier` (write ÷ input) | `pricing.overrides` → the row's own tier | The lists, refreshed (02 §6) |
| OpenRouter Auto | The cap of #3 | `usage.cost` | — | — | The cap |
| TensorX | The row's price | Tokens × the row's price | `cached_input_usd_per_million` | none listed | The list, refreshed |
| Hugging Face, pinned host | The host's price | Tokens × the row's price, until a cost field is known (00 §9) | `input_cache_read` | none listed | The list, refreshed |
| Every direct provider | Unchanged | Unchanged | Unchanged | Unchanged | Catalog and LiteLLM sync |

`CostCalculationService` reads long-context tiers from
`ModelCatalog::contextPricing($providerId)`, a static map. ML4 makes a
row's own tier win over that map and checks that an OpenRouter slug such as
`openai/gpt-6.2-astra-pro` cannot pick up an OpenAI entry by accident. The
10% markup applies to every source.

## 6. Provider journeys

| Id | Walk |
| -- | ---- |
| J-OR-1 | Paste an OpenRouter key; a made-up key is refused; the real one is saved; the default rows appear; another provider's chat still answers |
| J-OR-2 | Chat on the pinned OpenRouter row; the reply streams; the turn's usage shows a non-zero cost; the processing line names the catalog model |
| J-OR-3 | Chat on OpenRouter Auto; the processing line names the slug OpenRouter returned |
| J-OR-4 | Remove the key; OpenRouter models leave every picker; a Groq chat still answers |
| J-TX-1 | Paste a TensorX key; the probe succeeds; the default rows appear under TensorX, each marked EU |
| J-TX-2 | A chat on `z-ai/glm-5.3`, then a picture on `z-ai/glm-5.3-flash`; both answer |
| J-TX-3 | With both keys saved and no "Use as default" click, the sort model is still the one the install had |
