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

| Step | State | PR | Notes |
| ---- | ----- | -- | ----- |
| ML0 | not started | — | Independent of §0 #11–#25; fixes a live id collision (W5) |
| ML1 | not started | — | Fixtures come from W1–W3, trimmed |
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
| OR0 | list part done (W1) | — | The six chat calls below are open |
| OR1 | not started | — | Key check `GET /api/v1/key` (W1), not `/models` |
| OR2 | not started | — | Waits for OR0 |
| OR3 | not started | — | Waits for OR0 and §0 #3, #5. J-OR-1 … J-OR-4 |
| OR4 | not started | — | Schema spike; bindings only on a pass |
| OR5 | not started | — | Docs |
| TX0 | list part done (W2) | — | The four chat calls below are open |
| TX1 | not started | — | Waits for §0 #7 and #8 |
| TX2 | not started | — | Rows from W2. J-TX-1 … J-TX-3 |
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

## OR0 — what is still to record

Six calls, each with the model id, the HTTP status, and the field that
answered the question. Paste redacted JSON: no key, no prompt text beyond a
one-line fixture.

| # | Call | Write down |
| - | ---- | ---------- |
| 1 | Pinned chat completion, non-streaming | `usage.cost`, `usage.cost_details`, response `model`, `id` |
| 2 | Same id, `GET /api/v1/generation?id=` | `total_cost`, `model`, `provider_name`. Whether `total_cost` equals `usage.cost`, and whether the unit is US dollars |
| 3 | Pinned, streamed, through `OpenAiChatCompletionsDecoder` | Whether the usage chunk emits a second finish or an empty content delta. Whether `cost` survives `toArray()` |
| 4 | Pinned, with one tool | Tool call parsed, and which field carried it |
| 5 | Pinned, with the sort schema, streamed | Parsed JSON, or the healing-loop failure |
| 6 | `openrouter/auto`, with `provider.zdr: true`, `provider.data_collection: "deny"`, `provider.max_price`, `cost_tier: medium` and a session id | Resolved `model`. The header or field the session honoured. Whether the second turn stayed on that model. Whether `quantizations` with `unknown` is accepted |

## TX0 — what is still to record

| # | Call | Write down |
| - | ---- | ---------- |
| 1 | One streamed chat on `z-ai/glm-5.3` | Status, the reasoning field name, any `usage.cost` |
| 2 | One tool call on `z-ai/glm-5.3` | Whether the call parsed |
| 3 | One sort-schema call on `z-ai/glm-5.3` | Parsed, or the healing-loop result |
| 4 | One image on `z-ai/glm-5.3-flash` | Whether the description came back |
