# Model library — STATUS

Step log for [`00_master_plan.md`](./00_master_plan.md). A walk is an entry
here, not a chat message. Numbers come from commands, with the command
next to them.

Keys: `OPENROUTER_API_KEY` and `TENSORX_API_KEY` (owner, 2026-12-09) and
`HUGGINGFACE_API_KEY` are in `backend/.env`, which is gitignored. Every
command below read a key inside its own process and printed only counts,
field names and status codes. No key value, no account value (credit,
usage, limits) and no prompt text is recorded here.

The folder was `20261209-openrouter-and-tensorx` until the plan grew into
the model library on the same day.

## Steps

On 2026-12-09 the owner asked for the plan to be implemented, one pull
request per step, in the plan's order. ML0, ML1, OR0, OR1, TX0 and TX1 follow
§0's recommended options. The decisions of the later steps (§0 #11–#25,
#27) stay open until the owner ticks them. A pull request is ready when All
Checks Passed is green and Copilot has reviewed its head; the owner merges.

| Step | State | PR | Notes |
| ---- | ----- | -- | ----- |
| ML0 | merged 2026-12-10, key column 2026-12-15 | [#3630](https://github.com/metadist/synaplan/pull/3630), [#3640](https://github.com/metadist/synaplan/pull/3640), [#3740](https://github.com/metadist/synaplan/pull/3740), [#3745](https://github.com/metadist/synaplan/pull/3745) | Redone on the owner's review: no id ranges. A catalog model is found by its key; `ModelSeeder` adds it under a free id when another model holds the catalog's id. #3640 marked such rows (`__catalog_id`). #3745 puts the key in the unique column `BMODELS.BCATALOGKEY`, keys older rows on the first seed, and makes `ModelRepository::findIdByStoredReference()` the one reader of a stored model setting. The mark is still written for one release (rolling updates); the release after stops it |
| ML1 | merged 2026-12-10 | [#3633](https://github.com/metadist/synaplan/pull/3633) | `App\AI\Library`: the port, three readers and the test source, the listing cache; parser tests on trimmed W1–W3 reads. Live read below |
| ML2 | not started | — | Waits for §0 #11–#13 |
| ML3 | not started | — | Waits for ML2 and §0 #14–#16 |
| ML4 | not started | — | Waits for ML3 and §0 #17–#18 |
| ML5 | not started | — | Copy of 04 §7 reviewed first (U1). J-ML-1 … J-ML-3 |
| ML6 | not started | — | Shares the "Answered by" line with OR3 |
| ML7 | not started | — | J-ML-6, J-ML-7 |
| ML8 | not started | — | Can start after ML2; waits for §0 #20 |
| ML9 | not started | — | Waits for ML8 and §0 #21–#23 |
| ML10 | not started | — | J-ML-4, J-ML-5 |
| ML11 | not started | — | J-ML-8; waits for §0 #24 |
| ML12 | not started | — | Docs; site page in `synaplan-docs` |
| ML13 | later | — | §0 #27, security review |
| OR0 | done | — | The six calls are below |
| OR1 | merged 2026-12-10 | [#3632](https://github.com/metadist/synaplan/pull/3632) | Key check `GET /api/v1/key`; routing policy on every request. Copilot's two findings fixed: the zero-retention copy now names the account's "ZDR only" setting, and no vision before the rows |
| OR2 | merged 2026-12-10 | [#3643](https://github.com/metadist/synaplan/pull/3643) | Rows 464–466: GLM 5.4 (chat), DeepSeek V4.1 Flash (chat), GLM 5.4 (Vision). Rank 16, vision on, a saved key serves chat. Walked in the browser with the real key on 2026-12-10: chat and a picture answered by `z-ai/glm-5.4` |
| OR3 | merged 2026-12-10 | [#3648](https://github.com/metadist/synaplan/pull/3648) | Billing half: `usage.cost` is the raw cost of the usage row for chat, streamed chat and image reading; the catalog price is the fallback, marked `cost_source: catalog`. Walked with the real key on 2026-12-10: an image call was billed $0.003345 where the row's price gave $0.006410. The "Answered by" line stays with ML6 |
| OR4 | not started | — | Schema spike; bindings only on a pass |
| OR5 | not started | — | Docs |
| TX0 | done | — | The four calls are below |
| TX1 | merged 2026-12-10 | [#3631](https://github.com/metadist/synaplan/pull/3631) | Key check `GET /v1/models`; `streamedReasoning()` reads `delta.reasoning`. No vision before the rows, as in #3632 |
| TX2 | merged 2026-12-10 | [#3641](https://github.com/metadist/synaplan/pull/3641) | Three rows on the owner's ask of 2026-12-10 (two chat, one vision): `z-ai/glm-5.3` chat, `z-ai/glm-5.3-flash` chat and pic2text. Prices re-read from `GET /v1/models` on 2026-12-10. Bindings CHAT, SUMMARIZE, PIC2TEXT; rank 15; vision on with the rows |
| TX3 | not started | — | Schema spike on `z-ai/glm-5.3` |
| TX4 | not started | — | Docs, may share OR5's pull request |

## W1 — OpenRouter lists, 2026-12-09

Command: a Python script with `urllib`, `GET` only, run from the repository
root; the key was read from `backend/.env` inside the script and only sent
to `/api/v1/key`.

| Request | Status | Result |
| ------- | ------ | ------ |
| `GET https://openrouter.ai/api/v1/models`, no key | 200 | 475 models |
| Same, `?region=eu` | 200 | 67 models |
| `GET /api/v1/endpoints/zdr` | 200 | 1,028 endpoints across 370 models; fields include `pricing`, `quantization`, `safety_retention` |
| `GET /api/v1/models/qwen/qwen4-35b-a3b/endpoints` | 200 | 12 endpoints (W4) |
| `GET /api/v1/key`, made-up key | 401 | — |
| `GET /api/v1/key`, our key | 200 | Field names only: `limit`, `limit_remaining`, `usage`, `usage_daily`, `usage_weekly`, `usage_monthly`, `rate_limit`, `is_free_tier`, `allowed_data_regions`, `budgets`, `byok_usage*`, `label`, `expires_at`, and others |

Fields of a model row: `architecture`, `canonical_slug`, `context_length`,
`created`, `default_parameters`, `description`, `endpoints` (the API paths
it supports), `expiration_date`, `hugging_face_id`, `id`, `is_open_weight`,
`knowledge_cutoff`, `links`, `name`, `per_request_limits`, `pricing`,
`reasoning`, `supported_parameters`, `supported_voices`, `top_provider`.

`pricing` keys seen: `prompt`, `completion`, `input_cache_read`,
`input_cache_write`, `input_cache_write_1h`, `internal_reasoning`, `image`,
`image_output`, `audio`, `audio_output`, `input_audio_cache`, `web_search`,
`overrides`. Values are USD-per-token strings. `overrides` (84 models) is a
list of long-context tiers, e.g. `openai/gpt-6.2-astra-pro` from 272,000
prompt tokens: prompt `0.000016`, completion `0.00006`, cache read
`0.0000008`, cache write `0.00002`.

| Count | Value |
| ----- | ----- |
| `supported_parameters` | `max_tokens` 459, `response_format` 422, `tools` 418, `tool_choice` 413, `structured_outputs` 412, `reasoning` 376, `include_reasoning` 376, `reasoning_effort` 264, `parallel_tool_calls` 22, `strict_tool_schemas` 13 |
| Input types | text 475, image 349, file 199, video 118, audio 54 |
| Output types | text 475, image 15, audio 4, video 2 |
| Open weights | 185 |
| With `expiration_date` | 19 (e.g. `openai/gpt-5-pro` and `openai/gpt-5-image` on 2026-12-11, `inclusionai/ling-3.0-flash-vl` on 2026-12-15) |
| Price 0 for prompt and completion | 15 (the three sampled end in `:free`) |
| A price of `-1` | at least 5 (the first five: `~unbiased/pareto-latest`, `openrouter/auto`, `openrouter/auto-code`, `typesafe/jev-router`, `nvidia/switchyard`) |
| Ids starting `qwen/` | 47 |

`reasoning` on a row, e.g. `google/gemini-nano-banana-3`:
`{"mandatory": false, "default_enabled": true, "supported_efforts": ["high", "minimal", "none"], "default_effort": "minimal"}`.

Sample row `qwen/qwen4-35b-a3b`: `canonical_slug`
`qwen/qwen4-35b-a3b-20261203`, `hugging_face_id` `Qwen/Qwen4-35B-A3B`,
context 1,048,576, `top_provider.max_completion_tokens` 65,536, input
text, image and video, prompt `0.000000024`, completion `0.000000144`,
cache read `0.0000000012` (USD per token), `supported_parameters` with
`tools`, `structured_outputs`, `reasoning`, `reasoning_effort`.

## W2 — TensorX lists, 2026-12-09

Same script shape; our key went only to the two requests marked "our key".

| Request | Status | Result |
| ------- | ------ | ------ |
| `GET https://api.tensorx.ai/v1/models`, no key | 401 | — |
| Same, made-up key | 401 | — |
| Same, our key | 200 | 14 models, `owned_by: tensorix` |
| `GET /v1/model/info`, our key | 200 | 14 rows, LiteLLM shape |

Fields of a `/v1/models` row: `id`, `object`, `created`, `owned_by`, `mode`,
`context_window`, `max_input_tokens`, `max_output_tokens`,
`default_max_output_tokens`, `quantization`, `pricing`,
`supports_function_calling`, `supports_tool_choice`, `supports_vision`,
`supports_video_input`, `supports_reasoning`, `supports_prompt_caching`.

`pricing`, e.g. `z-ai/glm-5.3`: `{"input_usd_per_million": 1.75,
"output_usd_per_million": 4.5, "cached_input_usd_per_million": 0.4375,
"reasoning_usd_per_million": 0, "reasoning_pricing": {"mode":
"included_in_output"}}`. The two speech models have `pricing: null`.

`/v1/model/info` keys: `input_cost_per_token`, `output_cost_per_token`,
`cache_read_input_token_cost`, `reasoning_pricing`, `max_input_tokens`,
`max_output_tokens`, `max_tokens`, `context_window`, `mode`,
`quantization`, and the `supports_*` flags. Every price agrees with
`/v1/models`.

The 14 models, their flags and prices are the table in
[`01_providers.md`](./01_providers.md) §3.2.

## W3 — Hugging Face router list, 2026-12-09

| Request | Status | Result |
| ------- | ------ | ------ |
| `GET https://router.huggingface.co/v1/models`, no key | 200 | 101 models; every one has at least one priced host |

`HUGGINGFACE_API_KEY` is present in `backend/.env`; it was not needed.

Fields of a model row: `id`, `object`, `created`, `owned_by`,
`architecture`, `reasoning`, `providers`. Fields of a host in `providers`:
`provider`, `provider_name`, `status`, `context_length`,
`max_completion_tokens`, `pricing` (`input`, `output`, `input_cache_read`,
`input_cache_write`, USD per million as numbers), `supports_tools`,
`supports_structured_output`, `supported_parameters`, `quantization`,
`first_token_latency_ms`, `throughput`, `uptime_last_day_percent`,
`is_free`, `is_model_author`. 24 of the 101 ids are Qwen models.

Sample `Qwen/Qwen4-35B-A3B`, first two hosts: Featherless (`live`, bf16,
context 1,048,576, tools yes, structured output no, $0.06 / $0.36 / cache
$0.003, first token 1,493 ms, 68 tokens per second, 93.5% uptime over a day);
Io Net (`live`, fp8, context 262,144, output 65,536, tools yes, structured
output yes, first token 1,120 ms, 99.1% uptime).

## W4 — One model across the three sources, 2026-12-09

Qwen4 35B A3B. OpenRouter from `GET /api/v1/models/qwen/qwen4-35b-a3b/endpoints`,
sorted by price; TensorX from W2; Hugging Face from W3.

| Source | Host | Compression | USD per 1M in / out |
| ------ | ---- | ----------- | ------------------- |
| OpenRouter | Darkbloom | int4 | 0.024 / 0.144 |
| OpenRouter | PrimeIntellect | fp8 | 0.030 / 0.180 |
| OpenRouter | Chutes | fp4 | 0.039 / 0.290 |
| OpenRouter | Venice | fp8 | 0.040 / 0.300 |
| OpenRouter | Makora | fp4 | 0.060 / 0.350 |
| OpenRouter | AkashML, Io Net, Morph, PrimeIntellect | fp8 | 0.060 / 0.360 |
| OpenRouter | Featherless | bf16 | 0.060 / 0.360 |
| OpenRouter | Alibaba | unknown | 0.060 / 0.360 |
| OpenRouter | PrimeIntellect | fp8 | 0.120 / 0.720 |
| TensorX | TensorX, EU | fp8 | 0.060 / 0.360 |
| Hugging Face | Featherless | bf16 | 0.060 / 0.360 |

All twelve OpenRouter hosts reported 100% uptime over 30 minutes. Whether
each one is on the zero-retention list was not cross-checked.

## W5 — This machine and this code, 2026-12-09

| Check | Command | Result |
| ----- | ------- | ------ |
| Catalog ids | `docker compose exec -T backend php -r '… App\Model\ModelCatalog::all() …'` | 221 rows, ids 13–459 |
| `BMODELS` on the dev database | `docker compose exec -T db mariadb … "SELECT … FROM BMODELS"` and `information_schema.TABLES` | 251 rows, highest id 459, no row with `meta.import.source`, `AUTO_INCREMENT` 460 |
| Listing call sites | `rg -n -e '(modelRepository\|modelRepo\|models\|repository)->(findByTag\|findAllActive\|findAllForDiscovery\|findActiveByTag\|findActiveByTagAndIdentity\|findSelectableChatServices\|getProviderCapabilities\|findAllByFeature\|findByFeature\|findByServiceIndexedByProviderId\|findAllServices\|getAllTags\|findBy)\(' src`, without `src/Repository/`, lines naming a model | 34 call sites in 28 files (below) |
| Generated schemas | `rg -c` on `frontend/src/generated/api-schemas.ts`, the file `make -C frontend generate-schemas` writes from the backend's OpenAPI spec (gitignored, so these are the local checkout's numbers) | `.passthrough()` 1,226, `.strict()` 0, `z.enum(` 301; `ModelRow.unavailableReason` and `DesktopCatalogEntry.unavailableReason` are `z.enum(['provider_unavailable', 'not_pulled'])`; `ModelRow.service` and `.tag` are `z.string()` |
| Size ledger | `sizeRatchetBaseline.json`, `wc -l` | `ModelConfigService.php` frozen at 1,327; `AIModelsConfiguration.vue` 1,926 lines |

The 34 call sites, for `ModelListingLedgerTest` (ML2):

| File | Calls |
| ---- | ----- |
| `Service/Stt/SttModelResolver.php` | 3 |
| `Service/ModelConfigService.php` | 2 |
| `Service/Config/FeatureStatusReporter.php` | 2 |
| `Controller/OpenAICompatibleController.php` | 2 |
| `AI/Health/ModelHealthEvaluator.php` | 2 |
| `Service/Voice/VoiceLiveSessionService.php` | 1 |
| `Service/Vision/VisionModelResolver.php` | 1 |
| `Service/Telegram/TelegramCallbackService.php` | 1 |
| `Service/SmartSearch/SearchModelConfigService.php` | 1 |
| `Service/ModelDiscovery/ModelDiscoveryService.php` | 1 |
| `Service/Model/ModelListingService.php` | 1 |
| `Service/Model/CapabilityCatalog.php` | 1 |
| `Service/Iam/Policy/GroupPolicyService.php` | 1 |
| `Service/FreeApi/FreeApiModelBinder.php` | 1 |
| `Service/Api/OpenAiGatewayModels.php` | 1 |
| `Service/AgentTemplate/AgentTemplateRequirementChecker.php` | 1 |
| `Service/Admin/DefaultModelMover.php` | 1 |
| `Service/Admin/AdminModelsService.php` | 1 |
| `Plug/Rerank/RerankAdminService.php` | 1 |
| `Plug/Rerank/Adapter/HttpRerankAdapter.php` | 1 |
| `Module/Sidecar/LiveVoiceModule.php` | 1 |
| `AI/Service/ProviderRegistry.php` | 1 |
| `AI/Service/ModelAvailabilityChecker.php` | 1 |
| `AI/Service/AiProviderDisclosure.php` | 1 |
| `AI/Import/ModelDiscoveryService.php` | 1 |
| `AI/Health/ModelHealthOverview.php` | 1 |
| `AI/Health/ModelAlternatives.php` | 1 |
| `AI/Health/ImportedModelListingCheck.php` | 1 |

The pattern is a first pass; ML2 makes the ledger exact by scanning every
`ModelRepository` call.

## OR0 — six calls, 2026-12-09

A PHP script in the backend container, the key read inside the process,
one-line prompts. Pinned model `qwen/qwen4-35b-a3b`.

| # | Call | Result |
| - | ---- | ------ |
| 1 | Pinned, non-streaming | 200, host Makora. `usage.cost` 1.504e-5 with `cost_details` (`upstream_inference_cost`, `…_prompt_cost`, `…_completions_cost`). Reasoning in `message.reasoning` and `reasoning_details` |
| 1b | Same through the OpenAI PHP SDK | `toArray()` drops `usage.cost`. The SDK sends the `provider` object: a `max_price` far below every host is refused with "No endpoints found that satisfy the max price for this request" |
| 2 | `GET /api/v1/generation?id=` | 404 three times, 200 on the fourth try, about 8 s after the call. `total_cost` 1.504e-5 equals `usage.cost`, in US dollars. `model` is the dated slug `qwen/qwen4-35b-a3b-20261203`, `provider_name` Makora |
| 3 | Pinned, streamed | 200. Deltas carry `reasoning` and `reasoning_details`. Two chunks repeat `finish_reason: stop`; the second has an empty content delta and the usage with `cost`. Through the SDK and `OpenAiChatCompletionsDecoder`: finish `stop`, usage without `cost` |
| 4 | Pinned, one tool | 200, `finish_reason: tool_calls`, `get_weather({"city": "Berlin"})` in `message.tool_calls`, host Io Net |
| 5 | Pinned, sort schema, streamed | The Messages translator sent no schema for an unknown provider, and the answer came back as fenced JSON. With `response_format` `json_schema`, strict, built from `SortClassificationSchema`: 3 of 3 parsed, all 11 keys. The classification itself was weak with a one-line prompt; OR4 decides on bindings |
| 6 | `openrouter/auto` with the policy, `max_price`, plugin `auto-router` with `cost_tier: medium`, header `x-session-id` | 200 on both turns, turn 1 `google/gemini-4-neon`, turn 2 `google/gemini-4-hydrogen`: the header did not keep the model. `provider.quantizations` with `"unknown"`: 200, host PrimeIntellect |

## TX0 — four calls, 2026-12-09

Same script shape, key read inside the process.

| # | Call | Result |
| - | ---- | ------ |
| 1 | Streamed chat, `z-ai/glm-5.3` | 200. Reasoning in `delta.reasoning_content`; the OpenAI PHP SDK hands it on as `delta.reasoning`. No `usage.cost`; the usage chunk has `choices: []` |
| 2 | One tool call, `z-ai/glm-5.3` | 200, `finish_reason: tool_calls`, `get_weather({"city":"Berlin"})` |
| 3 | Sort schema, `json_schema` without strict, streamed | 200, parsed, all 11 keys |
| 4 | One image, `z-ai/glm-5.3-flash` | 200, "Red" for a red test PNG; 39 of the 41 output tokens were reasoning |

## ML1 — the readers against the live lists, 2026-12-09

A throwaway PHPUnit file in the backend container built the three readers
with the real HTTP client; the TensorX key was read inside the process.
Counts only.

| Source | Listed | Groups | Reads images | Tools | Zero retention | Free | Long-context tier | Expiry date |
| ------ | ------ | ------ | ------------ | ----- | -------------- | ---- | ----------------- | ----------- |
| OpenRouter | 423 | 315 | 306 | 382 | 214 | 12 | 76 | 18 |
| TensorX | 12 (one of them `vectorize`) | 12 | 6 | 11 | 12 | 0 | 0 | 0 |
| Hugging Face | 425 pinned hosts | 102 | 249 | 387 | not stated | 0 | 0 | 0 |

OpenRouter leaves out routers, `~` aliases and models whose output is not
text only (475 → 423). TensorX leaves out the two speech models (no price).
Zero retention counts only endpoints without `safety_retention`: 239
models have an endpoint on the zero-retention list, 25 of them only
endpoints that keep prompts for abuse checks. `hosts('qwen/qwen4-35b-a3b')`
on OpenRouter: 12 hosts, 8 of them on the zero-retention list (read before
the Safety Retention rule).

**Correction to W1 and 00 #15.** The zero-retention list names 370 model
ids, but 125 of them are image, embedding, speech or rerank models that
`/api/v1/models` does not list, and 40 ids have only endpoints with Safety
Retention. With zero retention required, OpenRouter offers 214 of the 423
listed models, not 370 of 475.

## Deviations from the plan

| Step | Plan | Done | Why |
| ---- | ---- | ---- | --- |
| ML0 | Id ranges and an auto-increment floor (05 §2, first version) | A model is its key, not its id; no migration | The owner rejected ranges on #3630: an id must not matter when a model is added. 05 §2 and 00 #26 are rewritten |
| ML0 | Status-page line for a collision | Not needed | A collision no longer loses a model; `app:model:seed` and `app:seed` print a note when a model was added under another id |
| TX1, OR1 | Ranks 30 and 31 | 15 and 16, set in TX2 and OR2 | `ProviderCatalogParityTest` requires preference ranks 1..n without gaps |
| TX1, OR1 | Provider class only | `servesChat: false`, `defaults: null`, no vision | Without catalog rows, saving a key would end the Synaplan Demo and offer "Use as default", and `AiVisionExecutor`'s fallback to every keyed vision provider would send pictures to a model with no price. TX2 and OR2 turn them on with the rows |
| TX1, OR1 | Help strings in TX2 and OR2 | In TX1 and OR1 | The key card shows from the first step |
| OR1 | `zdr: true` keeps out hosts that store prompts (00 #2) | The copy names the account setting | `zdr` follows the account's Safety Retention choice: a self-serve account allows hosts that keep prompts for abuse checks until its privacy settings say "ZDR only" (openrouter.ai/settings/privacy). No request field excludes them. The owner's OpenRouter account should be set to "ZDR only" |
| OR1 | Auto Router with a session id | No plugin, no session header | `x-session-id` did not keep the model between turns (OR0 #6). Whether OR2 ships the Auto row needs the owner's word |
| OR2 | The Auto row (01 §2.4) | Left out | Owner's word on 2026-12-10: no Auto row while the model does not stay the same between turns (OR0 #6) |
| OR2 | Strong model binds `SUMMARIZE` | The fast model binds it | As for TensorX: `SUMMARIZE` is the routing summary model, a small task |
| OR2 | List price on the row | The highest price of any zero-retention host for the model (`GET /api/v1/endpoints/zdr`, 2026-12-10); the cache-read price is the input price | A row is billed at its own price until OR3 reads `usage.cost`; a cheaper host may answer, a dearer one must not. GLM 5.4: $1.40 / $4.40 on 7 hosts; DeepSeek V4.1 Flash: up to $0.58 / $2.40 on 31 hosts |
| OR2 | Rows only | Also: the shared stream loop skips an empty text delta | OpenRouter sends `content: ""` beside every reasoning delta; each one closed the reasoning block, so an answer showed one "Thinking" box per token |
| OR3 | `BMETADATA.cost_source = catalog` (00 #5) | `BPRICE_SNAPSHOT.cost_source`, `provider` or `catalog`, with `catalog_cost` beside a reported amount | The snapshot is where a row records how it was priced; the metadata holds the caller's fields |
| OR3 | `parseUsage()` keeps `cost` (01 §2) | `ChargedCostTap` reads `usage.cost` from the response bytes | The OpenAI PHP client drops `cost` before `toArray()`, in plain and streamed answers. The tap keeps the client and the shared stream loop as they are |
| OR3 | One step with the "Answered by" line | Billing only | The reply already names the model and the provider; the line is ML6's |
| ML1 | `ListedModel.priceKnown` | Not a field | A model without a price is never listed, so every listed price is known |
| ML1 | `isUsable()` includes the administrator's tick | Provider and key only | `MODELLIBRARY.SOURCES` arrives with ML3, which checks the tick |
| ML1 | One flat value object | `ListedModel` with `ListedCapabilities`, `ListedPrices`, `ListedFacts` and `hosts` | Constructors stay at ten parameters at most (size ratchet). `hosts` carries OpenRouter's zero-retention endpoints, so the price range of the allowed hosts needs no call per model |
