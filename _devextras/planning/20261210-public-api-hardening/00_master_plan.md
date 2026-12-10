# Public API hardening

Make Synaplan's public API (`/v1/*`, API keys) safe to hand to a third-party
integration, and make it behave like the APIs it claims to be compatible
with.

An outside integration (a local news portal moving its batch jobs from xAI
to `POST /v1/chat/completions`) surfaced the first defect: an unknown model
id never fails. A read of the whole public surface then found that the
bigger risks are elsewhere. A default API key is a full account credential.
A plain chat call quietly hands the model the user's MCP tools and web
search. The group model allow-list does not reach the API. Several spending
routes skip the cost budget.

Paths are relative to `backend/src/` unless they start with `frontend/`,
`docs/` or `_devextras/`. Line numbers are from `main` at `4a9a97725`
(2026-12-10) and will drift.

## 0. Decisions for the owner

None of these is decided. Each is marked where a step depends on it.

| # | Question | Proposal |
| - | -------- | -------- |
| D1 | What scopes does a new manual key get when nothing is ticked? | A new `api` scope that covers the gateway: `/v1/chat/completions`, `/v1/models`, `/v1/embeddings`, `/v1/images/generations`, `/v1/messages`, `/v1/messages/count_tokens`. "Full access" becomes an explicit, warned choice (`*`). |
| D2 | Existing keys with `[]` or `webhooks:*` (full access today) | Keep them working (grandfather rule, CORE-3). Mark them "full access (legacy)" in the UI with a one-click "Restrict to API" action. No silent narrowing. A later migration is a separate decision. |
| D3 | `?api_key=` query authentication | Deprecate now: still accepted, but answer with a `Deprecation` header and log the key id. Remove in the next minor release. No client in this repository uses it. |
| D4 | Store keys hashed | Yes. Two-phase: add `BKEYHASH` and look up by hash; drop `BKEY` in a later release. The WordPress issuer stops re-returning an existing key. Schema change, so ask first. |
| D5 | Server tools on `/v1/chat/completions` | Off by default. A client opts in per request (`synaplan_tools: ["web_search"]`), or an admin turns on `MESSAGES_GATEWAY.OPENAI_SERVER_TOOLS`. MCP is never injected into a call that did not ask for it. |
| D6 | API session summary (`SESSION_SUMMARY_ENABLED`) | Default off for new installs. Existing installs: a migration `UPDATE` only where the row still holds the seeded `1` and no admin ever saved it. Otherwise leave it and show it on the admin page. |
| D7 | Unknown request parameters | Accept and ignore unknown keys (same as today, documented). Reject known keys with an invalid value (400 `invalid_request_error`, `param` set), like OpenAI. |
| D8 | Key format | `syn_` prefix plus a CRC32 checksum so GitHub secret scanning can register it. Old `sk_` keys keep working. |
| D9 | `/v1/models` contents | All model kinds stay listed (OpenAI lists embeddings too), filtered by the allow-list and deduplicated by id. Each row gets a `synaplan:kind` (`chat`, `embedding`, `image`, `tts`, `stt`). |

## 1. Findings

Severity: **H** high, **M** medium, **L** low. "Same on `/v1/messages`"
means the Anthropic gateway has the defect too.

### 1.1 API keys and authentication

| # | Sev | Finding | Where |
| - | --- | ------- | ----- |
| F1 | H | A manual key without ticked scopes stores `['webhooks:*']`, which `ApiKeyScope::isRestricted()` treats as full access. The key reaches all of `/api/*`, `/api/v1/admin/*` for an admin owner, and `/api/v1/apikeys`. A leaked key can create new keys, re-enable deactivated keys and PATCH any of the owner's keys to `*`. Revoking the leaked key does not end the access. | `Controller/ApiKeyController.php:205`, `Security/ApiKeyScope.php:339-356`, `Security/ApiKeyScopeSubscriber.php:93`, `frontend/src/components/config/apiKeyScopes.ts:31` |
| F2 | H | Admin and partner provisioning mints a `*` key when the partner sends no scopes. | `Service/Admin/AdminUserProvisioningService.php:302` |
| F3 | M | Scopes are not validated. Any string is stored. A non-array `scopes` is a TypeError (500). `[]` means full access. | `ApiKeyController.php:205`, `:320-321` |
| F4 | M | Keys are stored in plaintext (`BKEY`) and looked up by SQL equality. A database dump or backup exposes every live key. The WordPress issuer returns an existing plaintext key on every call. | `Entity/ApiKey.php:27`, `Repository/ApiKeyRepository.php:28`, `Service/Widget/WordPressApiKeyIssuer.php:38-46` |
| F5 | M | `?api_key=` is accepted on `/v1`, `/api` and `/mcp`. Keys land in proxy logs, browser history and Referer headers. | `Security/ApiKeyAuthenticator.php:51`, `:82-83` |
| F6 | M | No limit on keys per user (manual, Desktop pairing, Outlook connect). Combined with F1, a leaked key can create keys without bound. | `ApiKeyController.php:176-219` |
| F7 | M | Key names are not validated: `"0"` is rejected by `empty()`, a non-string is a 500, more than 128 characters overflows `BNAME`. | `ApiKeyController.php:189`, `:203`, `:317` |
| F8 | M | Email verification is checked when a key is created, not when it is used or reactivated. | `Service/PremiumFeatureGate.php:66-92`, `ApiKeyAuthenticator.php:130-150`, `ApiKeyController.php:302` |
| F9 | M | An OIDC bearer token from a non-cloud client carries no scope attribute (unrestricted) and gets no plan check. | `Security/OidcBearerAuthenticator.php:113-115` |
| F10 | L | No audit log for key create, update, revoke or pairing; only PSR log lines. | `ApiKeyController.php`, `Service/Iam/AuditLogWriter` unused |
| F11 | L | `sk_` + hex has no checksum and no secret-scanning pattern. WordPress keys use `sk_live_`, which collides with Stripe's secret-key prefix. | `ApiKeyController.php:198`, `WordPressApiKeyIssuer.php:52` |
| F12 | L | No expiry for keys. | `Entity/ApiKey.php` |
| F13 | L | Suspicion: WordPress keys (`widgets`, `api`) are restricted, but neither scope maps to a path. Either the plugin is broken under enforcement or it uses a path not traced. Verify first. | `WordPressApiKeyIssuer.php:53` |

### 1.2 Model resolution and policy

| # | Sev | Finding | Where |
| - | --- | ------- | ----- |
| F20 | H | The group allow-list (`MODELS.ALLOWED`) is applied only to UI lists (`filterModelsByAllowList`). No API route checks it: chat completions, `/v1/models`, embeddings, images, `/v1/messages`, media, speech, STT. A user restricted to EU models calls any active model by name. Same on `/v1/messages`. | `Controller/OpenAICompatibleController.php:762-807`, `Service/Api/OpenAiGatewayModels.php:41-65`, `AI/Messages/MessagesModelResolver.php:172-195`, `Service/Stt/SttModelResolver.php:35-44` |
| F21 | M | An unknown chat model silently runs on the user's CHAT default. The documented 404 happens only when no default exists. Embeddings, images and `/v1/messages` already answer 404. No test pins the fallback. | `OpenAICompatibleController.php:793-799` |
| F22 | M | The chat resolver's last pass matches `providerId` or `name` on any tag, so an embedding, TTS or image model can be routed as a chat model. | `OpenAICompatibleController.php:785-790` |
| F23 | H | `/v1/media/generate` and `/v1/audio/speech` resolve the model by catalog key without checking `BACTIVE`, the tag or the allow-list. A model an admin disabled can still be called. | `Service/Desktop/DesktopGeneratedMediaService.php`, `Model/ModelCatalog.php:1169-1189`, `Service/Media/MediaGenerationService.php:489-511` |
| F24 | M | Speech usage is priced against the user's default TTS model, not the model that ran. | `AI/Service/AiFacade.php:876-913` |
| F25 | L | `/v1/models` lists every active row of every kind with duplicate ids and a fixed `created`. | `OpenAICompatibleController.php:238-255` |
| F26 | L | Ollama and Google drop a non-`data:` `image_url` without an error; the image is lost. | `AI/Provider/OllamaProvider.php:550-556`, `AI/Provider/Google/GoogleMessageFormat.php:207-218` |

### 1.3 Server tools and agent loop

| # | Sev | Finding | Where |
| - | --- | ------- | ----- |
| F30 | H | On every model with `tool_use`, unless the client sends `tool_choice: "none"`, the chat-completions route injects the user's read-only MCP tools, `web_search` and, when granted, code execution. Untrusted input in the prompt (scraped pages, mail) can make the model read private data through MCP and send it out in a search query. Cost and latency rise without the client asking. | `OpenAICompatibleController.php:323-325`, `AI/OpenAI/OpenAiGatewayToolCatalog.php:26`, `:133` |
| F31 | M | Tool output (web search, `web_fetch`, MCP) reaches the model with no untrusted-content marking or screening. Same on `/v1/messages`. | `AI/OpenAI/OpenAiGatewayToolLoop.php:575-592`, `GatewayOwnedCall::present()` |
| F32 | M | Code execution never needs approval on the gateways: the native-tool descriptor is hard-coded `SideEffect::Read`; `readOnlyHint: false` is never read. | `OpenAiGatewayToolLoop.php:513`, `:430-458`, `GatewayOwnedCall.php:228` |
| F33 | M | `tool_choice: "required"` or a named server tool stays on every round. The loop runs until the iteration cap (8, max 32). `required` is not kept when the forced call goes to a server tool. | `OpenAiGatewayToolLoop.php:109`, `:127`, `:170`, `:193` |
| F34 | M | No per-loop cost cap; charges are only summed for reporting. The budget is checked once before the loop. Same on `/v1/messages`. | `OpenAiToolLoopAdapter.php:142`, `:158-159`, `MessagesGateway.php:283` |
| F35 | M | After the client disconnects, `ignore_user_abort(true)` keeps the whole loop running; no `connection_aborted()` check inside `AgentToolLoop`. One turn may take up to the 600 s upstream timeout. | `OpenAICompatibleController.php:484`, `MessagesApiController.php:330`, `Service/Tool/Loop/AgentToolLoop.php:24-52` |
| F36 | L | `/v1/messages` ignores `tool_choice: none` when merging server tools. | `GatewayToolLoop::injectTools` `:91-105` |
| F37 | L | The MCP catalog is cached 2 h per session; an admin change to approvals is not seen for up to 2 h. | `GatewayToolCatalog.php:177-207` |

### 1.4 Admission, limits and metering

| # | Sev | Finding | Where |
| - | --- | ------- | ----- |
| F40 | H | `/v1/research` (start and follow-ups) checks neither rate limit nor cost budget; only the number of active runs. | `Service/Research/Run/ResearchRunService.php:282-290` |
| F41 | H | `/v1/media/generate` and `/v1/audio/speech` check the rate limit but not the cost budget. Video generation runs with the budget used up. | `MediaGenerationService.php:461-469`, `DesktopGeneratedMediaService.php:128` |
| F42 | M | STT checks the rate limit but not the budget. One-shot upload size, audio length and prompt length have no app limit; the body is read whole into memory. | `Service/Stt/SttSessionService.php:399-405`, `Controller/AudioTranscriptionController.php` |
| F43 | M | Check-then-record: the limit is counted from usage rows written after the answer. N parallel requests all pass. Limits are per user, not per key. | `Service/Api/OpenAiGatewayAdmission.php`, `OpenAICompatibleController.php:687` |
| F44 | M | 429 answers carry no `Retry-After` and no `x-ratelimit-*` headers. | `Service/Api/OpenAiGatewayException.php:41-66` |
| F45 | M | `/v1/messages/count_tokens` runs the full `prepare()` (cold MCP catalog fetch, RAG and memory injection) and is not metered. The count leaves out injected server tools. | `MessagesApiController.php:242` |
| F46 | M | The STT SSE stream holds a PHP worker for up to 600 s; streams per key are not limited. | `AudioTranscriptionController.php` (`emitSessionStream`) |
| F47 | L | Embeddings and images count as one rate-limit unit whatever the number of inputs or `n`. | `OpenAiGatewayAdmission.php` |

### 1.5 Request validation

| # | Sev | Finding | Where |
| - | --- | ------- | ----- |
| F50 | M | `temperature`, `max_tokens`, `top_p` and `top_k` are cast, not validated: `"abc"` becomes 0, `-5` and `99` pass. Same on `/v1/messages`, whose passthrough also forwards `thinking.budget_tokens` unclamped. | `Service/Api/OpenAiChatCompletionRequest.php:97-108`, `MessagesGateway.php:179` |
| F51 | M | `(bool)` on `stream`: the string `"false"` becomes `true`. Same on `/v1/messages`. | `OpenAiChatCompletionRequest.php:99`, `MessagesGateway.php:310` |
| F52 | M | Silently ignored: `max_completion_tokens` (what current OpenAI SDKs send), `response_format`, `stop`, `n`, `seed`, `presence_penalty`, `frequency_penalty`, `logit_bias`, `user`, `logprobs`. `top_p`/`top_k` are dropped by most providers. | `OpenAiChatCompletionRequest::fromBody` |
| F53 | M | Message roles, content shapes, message count and body size are not checked. | `OpenAiChatCompletionRequest.php:39-50` |
| F54 | M | The header `x-synaplan-context: on` turns on memory injection even when the admin switched `CONTEXT_INJECTION_ENABLED` off. | `AI/Messages/MessagesGateway.php:359-363`, `:382` |
| F55 | L | A client `anthropic-beta` header reaches the operator key (for example 1M context); pricing of betas is not verified. | `MessagesApiController.php:276-279` |
| F56 | L | `/v1/media/generate` has no prompt length limit; `size` accepts `9999x9999`; STT ignores unknown `response_format` and returns JSON. | `MediaGenerationService.php`, `OpenAiImageGenerationService.php`, `AudioTranscriptionController.php` |
| F57 | L | `x-fixture` is forwarded upstream on every request with no dev-only gate. | `MessagesGateway.php:398`, `AnthropicPassthroughTranslator.php:128-130` |

### 1.6 Errors

| # | Sev | Finding | Where |
| - | --- | ------- | ----- |
| F60 | M | Raw `$e->getMessage()` goes to the client: provider error text, internal base URLs, file paths, Doctrine messages. | `OpenAICompatibleController.php:391`, `:594`, `MessagesGateway.php:479`, `MessagesApiController.php:300`, `:477`, `Controller/DesktopMediaController.php:79-98`, `:152-170` |
| F61 | M | An upstream 401/403 (the operator's provider key failing) becomes `authentication_error` / `invalid_api_key`. Clients think their Synaplan key is bad. Same on `/v1/messages` passthrough and translators. | `OpenAICompatibleController.php:429`, `AnthropicPassthroughTranslator.php:44-59`, `OpenAiMessagesTranslator.php:1012` |
| F62 | M | A wrong key on an OpenAI route gets `{success:false,error:"Authentication failed"}`, not the OpenAI envelope; SDKs cannot parse it. Plan-denied and paused have their own shapes. | `Security/ApiKeyAuthenticator.php:203-220` |
| F63 | L | Error shapes differ per route: research `{error:{code,field,message}}`, research off `{error:"feature_not_configured"}`, media `{error:string}`, assistants `{error:"Not found"}`. | `ResearchController`, `DesktopMediaController`, `DesktopAssistantController.php:116` |
| F64 | L | Mid-stream errors arrive on HTTP 200 without `param`. Acceptable for SSE, but undocumented. | `OpenAICompatibleController.php:589-602` |
| F65 | L | `DesktopAssistantLister::oneRunnable` turns any `\Throwable` (database error) into 404, and returns an unpublished shared assistant that the list skips. | `Service/Desktop/DesktopAssistantLister.php:66-79` |

### 1.7 Privacy defaults

| # | Sev | Finding | Where |
| - | --- | ------- | ----- |
| F70 | M | `SESSION_SUMMARY_ENABLED` defaults on: API prompts are excerpted, stored and summarized by another model call unless the client sends `incognito: true`. Interrupted streams too. | `Service/MessagesGateway/MessagesGatewayConfig.php:144`, `Seed/MessagesGatewayConfigSeeder.php:54` |
| F71 | L | The session key is the SHA-256 of user id and first user message. Batch jobs with one template merge into one "session". | `OpenAICompatibleController.php:661` |

### 1.8 Documentation and OpenAPI

| # | Sev | Finding | Where |
| - | --- | ------- | ----- |
| F80 | M | Examples use `gpt-4o` (no catalog row), `gpt-5.4` (retired), `llama3.1:8b` (not shipped). Because of F21 they run on the default model without an error. | `docs/OPENAI_COMPATIBLE_API.md`, docs.synaplan.com |
| F81 | M | Wrong or missing: key prefix `sk-` (keys are `sk_`); "vision not supported" (it works); embeddings and images endpoints missing; the FAQ says use `X-API-Key`, not Bearer; `incognito`, `reasoning_effort`, `top_p`, `top_k` missing; the resolution order; status codes 403, 429 `insufficient_quota`, upstream relays; the server-tools paragraph contradicts "Synaplan does not execute those tools". | `docs/OPENAI_COMPATIBLE_API.md`, docs.synaplan.com |
| F82 | L | OpenAPI: `reasoning_effort`, `top_p`, `top_k`, 403 and 500 missing on chat; `ApiKeyController::update` and `revoke` unannotated; `/v1/research*` aliases undocumented; STT and media responses without schemas; create example advertises `webhooks:email` (full access). | controllers named |
| F83 | L | The scope vocabulary is not documented as a whole (`chat`, `files`, `rag`, `memories`, `audio:transcribe`, `freeapi`, the path map). | `Security/ApiKeyScope.php`, `docs/` |

### 1.9 Key management UI (`frontend/src/components/config/APIKeysConfiguration.vue`)

| # | Sev | Finding |
| - | --- | ------- |
| F90 | M | "Leave unchecked for full access" does not say that full access includes key management and admin APIs. There is no "API only" choice. Scopes are not shown in the table. |
| F91 | M | "Revoke" is a PATCH to `inactive` that can be undone, while the confirm text says access ends. The backend's DELETE is also called revoke. |
| F92 | L | AGENTS.md: 729 lines (limit 300); raw `<button>` (`:34`, `:41`, `:270`, `:278`, `:286`, `:401`); `rounded-xl` and off-standard padding on `.btn-primary` (`:81`, `:132`, `:389`); input classes (`:75`); checkbox without focus ring (`ApiKeyScopeChoices.vue:73`); raw palette colours; six `console.error`; hand-written payload interfaces in `services/api/apiKeysApi.ts:10-60`. |

### 1.10 What is already right (keep it)

- Key generation: 232 bits from `random_bytes`, shown once with copy and warning, last use tracked with a 60 s debounce.
- Suspended, deleted or unpaid owners are refused at authentication.
- Restricted keys cannot escalate: `/api/v1/apikeys` is deny-by-default for them, except self-revoke.
- No IDOR on `{id}` routes (research, assistants, STT sessions).
- Request logs hold metadata, not prompt text; keys are logged by 8-character prefix.
- Embeddings and images: admission before spend, input caps, masked upstream errors, 404 for unknown models. This is the pattern for chat.
- `/v1/messages` returns 404 with resolvable alternatives for an unknown model, keeps MCP off by default and answers a missing provider credential with 403 `permission_error` on purpose (`MessagesGateway.php:249-270`).
- `AnalyzeImageTool::downloadUrl` and `web_fetch` are SSRF-guarded (https only, DNS pinned, no redirects, size cap).

## 2. Steps

One step is one branch and one pull request (root `AGENTS.md`). Order is by
risk; a step names the decision it waits for. Release classes follow
`.github/mobile-impact-policy.json`; confirm each class when the step starts.

| Step | Title | Findings | Needs | Class |
| ---- | ----- | -------- | ----- | ----- |
| PA1 | Least-privilege keys | F1, F2, F3, F6, F7 | D1, D2 | backend-only |
| PA2 | One model resolver with policy | F20, F21, F22, F23, F25 | D9 | backend-only |
| PA3 | Server tools only on request | F30, F32, F33, F36 | D5 | backend-only |
| PA4 | Spend admission everywhere | F34, F35, F40, F41, F42, F43, F44, F45, F46, F47 | — | backend-only |
| PA5 | Honest errors | F60, F61, F62, F63, F64, F65 | — | backend-only |
| PA6 | Strict request parsing | F50, F51, F52, F53, F54, F55, F56, F57 | D7 | backend-only |
| PA7 | Query-string keys deprecated | F5 | D3 | backend-only |
| PA8 | Hashed keys and a scannable format | F4, F11, F13 | D4, D8 | backend-only, schema |
| PA9 | Privacy defaults for API traffic | F70, F71, F8, F9 | D6 | backend-only, migration |
| PA10 | Key management page | F90, F91, F92, F10, F12 | PA1 | ota-candidate |
| PA11 | Untrusted tool output | F31, F37 | PA3 | backend-only |
| PA12 | Docs, OpenAPI and docs.synaplan.com | F80–F83, F24, F26 | PA1–PA6 | no-app-impact (docs.synaplan.com is another repository) |

### PA1 Least-privilege keys

Goal: a key made for an integration can call the API and nothing else.

- Add `ApiKeyScope::API` (`api`) to the path map for the gateway routes in
  D1. `requiredScopesForPath()` already does deny-by-default for restricted
  keys, so nothing else opens.
- `ApiKeyController::create`: default to `['api']`, never `webhooks:*`.
  `frontend/src/components/config/apiKeyScopes.ts`: same default; full
  access only through an explicit choice (PA10 shows the warning).
- Validate scopes against a closed vocabulary (`ApiKeyScope::KNOWN`); 400
  with the unknown value. A non-array is 400, not 500. `[]` is refused on
  create and update.
- `/api/v1/apikeys*` becomes session-only for every key, including
  full-access keys, except `isSelfRevoke`. Add the prefix to
  `SESSION_ONLY_PREFIXES`.
- `AdminUserProvisioningService`: no `*` default; the partner must send
  scopes (400 otherwise). Check the Nextcloud and ownCloud apps' requests
  first; if they send none, they get `api` plus what they need, agreed in
  the PR.
- Name: trimmed string, 1–128 characters, 400 otherwise.
- Key count: at most 50 active keys per user (named constant); 409 with a
  clear message.
- Tests: `ApiKeyScopeTest` (new vocabulary, `api` paths), a
  `RouteAccessProbe`-style test that a default key gets 403 on
  `/api/v1/apikeys` and `/api/v1/admin/*`, controller tests for 400 cases.
- Journey (backend part): create a key without ticking anything; call
  `/v1/chat/completions` (200) and `/api/v1/apikeys` (403).

### PA2 One model resolver with policy

Goal: every API route resolves a model the same way, refuses what it cannot
serve, and honours the group allow-list.

- Move chat resolution out of the controller into
  `Service/Api/OpenAiGatewayModels::resolve('chat', 'CHAT', ...)`, which
  already does active, tag, retired and 404. Keep the "configured CHAT or
  SORT default wins on identity" rule and the alias path. This shrinks
  `OpenAICompatibleController` (851 lines, frozen in
  `sizeRatchetBaseline.json`; `dispatchChatCompletion` is 90 lines in
  `thinControllerBaseline.json`). Lower both baselines in the same PR.
- Unknown id → 404 `model_not_found` with `param: "model"`. Omitted model →
  default (documented). No fallback for a named model.
- Add `GroupPolicyService::isModelAllowed()` to `OpenAiGatewayModels`,
  `MessagesModelResolver::findActiveModel()` (and the vision rewrite at
  `MessagesGateway.php:686`), `SttModelResolver`, `MediaGenerationService`
  and `DesktopGeneratedMediaService`. Refused → 403 `model_not_allowed`
  (`permission_error` on `/v1/messages`), not 404, so the admin's choice is
  visible.
- Media and speech: require `BACTIVE = 1` and the right tag.
- `/v1/models`: filter with `filterModelsByAllowList`, deduplicate ids, add
  `synaplan:kind` (D9). `created` from the catalog date when known.
- Tests: unknown id 404 (chat), disallowed model 403 on each route, an
  embedding id on chat → 404, `/v1/models` filtered. Re-record routing
  snapshots only if `MessageClassifier` is touched (it should not be).

### PA3 Server tools only on request

Goal: a chat-completions call does what an OpenAI call does unless the
client asks for more.

- `OpenAiGatewayToolCatalog::build()` returns no Synaplan tools unless the
  request carries `synaplan_tools` (list of `web_search`, `mcp`,
  `code_execution`) or the admin switch `OPENAI_SERVER_TOOLS` is on (D5).
  The switch is a boolean setting: add its member probe to
  `AdminSwitchReachesMembersTest` and a `BCONFIG` default of off.
- MCP only when `mcp` is named, never merged into a call that only sent
  client tools.
- `tool_choice: "required"` or a named server tool applies to the first
  round only; later rounds use `auto`. Mirror `WebSearchWrapUp.php:92`.
  When `required` was set and only server tools ran, return the final text
  with `finish_reason: "stop"` and document it.
- Code execution: descriptor `SideEffect::Write`; with approvals on it
  needs approval, with approvals off it needs the `compute:run` scope (as
  today) and the explicit opt-in.
- `/v1/messages`: honour `tool_choice: none` in `GatewayToolLoop::injectTools`.
- Tests: `OpenAiGatewayToolLoopTest` cases for no opt-in (no tools sent
  upstream), opt-in per tool, `required` stops after the first round.

### PA4 Spend admission everywhere

Goal: every route that spends money checks the budget first, bursts cannot
overshoot, and clients learn when to retry.

- Call `OpenAiGatewayAdmission::check()` (rate limit and budget) in
  `ResearchRunService::open()` and follow-ups, `MediaGenerationService`,
  `DesktopGeneratedMediaService::speak`, `SttSessionService` and the
  one-shot transcription.
- In-flight reservation: a per-user counter (Symfony Lock or cache with
  TTL) incremented at admission and released in `finally`; refuse above a
  named ceiling (`API.MAX_CONCURRENT`, default 4). This bounds the
  check-then-record gap without moving metering.
- Per-loop cost cap: `ToolLoopLimits` gets a cost ceiling; the adapters
  stop the loop when the summed charge passes it or `checkCostBudget()`
  fails between rounds.
- Abort on disconnect: `AgentToolLoop::run` checks a `shouldStop`
  callback; the controllers pass `connection_aborted()`. Usage of the
  finished rounds is still recorded (#2226 stays true).
- 429: `Retry-After` (seconds to the next window from `RateLimitService`)
  and `x-ratelimit-limit-requests`, `x-ratelimit-remaining-requests`.
- `count_tokens`: skip MCP catalog fetch and RAG injection (count the body
  plus the cached tool list), and rate-limit it as its own action.
- STT: app limits for upload size (25 MB, OpenAI's), prompt (4 000
  characters) and language; at most 2 open SSE streams per key.
- Embeddings and images: count `ceil(inputs / 100)` and `n` units.
- Tests per route: budget exhausted → 429 `insufficient_quota` before any
  provider call (pattern: `testChatCompletionsWithAnExhaustedBudgetNeverReachesTheProvider`).

### PA5 Honest errors

Goal: the client learns what went wrong and whose fault it is; nothing
internal leaks.

- One `GatewayErrorMapper` (Service layer) used by the chat, messages,
  media, research and STT routes: known exception types map to a fixed
  message; anything else is "The model provider returned an error." with
  the upstream status class and a request id. The full message stays in
  the log with that request id.
- Upstream 401/403 → 502 `upstream_authentication_error` (`api_error` on
  `/v1/messages`), never `invalid_api_key`. Copy the reasoning at
  `MessagesGateway.php:249-270`.
- `ApiKeyAuthenticator::onAuthenticationFailure`: OpenAI envelope on every
  `/v1` path that is not `/v1/messages` (already Anthropic). Keep the
  Synaplan shape on `/api`.
- Research, media and assistants: OpenAI envelope on their `/v1` aliases.
- `DesktopAssistantLister::oneRunnable`: catch only the not-found case;
  skip unpublished shared assistants like the list does.
- Tests: an upstream 401 gives 502; a Doctrine exception message never
  appears in a response body.

### PA6 Strict request parsing

Goal: invalid input gets a 400 that names the parameter; supported
parameters work.

- `OpenAiChatCompletionRequest`: `temperature` 0–2, `top_p` 0–1, `top_k`
  ≥ 1, `max_tokens`/`max_completion_tokens` 1–model ceiling (the newer name
  wins when both are sent), `stream` strict boolean, `n` must be 1 (400
  otherwise), roles in {system, developer, user, assistant, tool},
  at most 1 000 messages, body at most 10 MB.
- Forward `stop`, `seed`, `presence_penalty`, `frequency_penalty`,
  `response_format` and `user` (as a hashed end-user id) to providers that
  support them; `response_format: json_schema` on a provider without
  structured output → 400 `unsupported_parameter`, not silence.
- Ollama and Google: an http `image_url` → 400 instead of dropping it (F26
  lives here because it is a request shape).
- `/v1/messages`: the same numeric checks, strict `stream`, clamp
  `thinking.budget_tokens` below `max_tokens`; `x-synaplan-context: on`
  may not override the admin switch (only `off` may narrow); strip
  `x-fixture` outside the test environment; forward only allow-listed
  `anthropic-beta` values.
- Media and images: prompt ≤ 32 000 characters; `size` from a list.
- Tests: table-driven parser tests, one per rule.

### PA7 Query-string keys deprecated

- Keep `?api_key=` working for one minor release; add `Deprecation: true`
  and `Link: <docs>; rel="deprecation"`; log the key id once per hour.
- Next minor release: remove it from `supports()` and `authenticate()`.
- Tests: header present; removal PR flips the test.

### PA8 Hashed keys and a scannable format

Ask first (schema). Two releases.

- Release 1: migration adds `BKEYHASH CHAR(64)` (raw idempotent SQL) and
  backfills `SHA2(BKEY, 256)`. `ApiKeyRepository::findActiveByKey()`
  hashes the presented key and looks it up by hash. New keys write both
  columns. `WordPressApiKeyIssuer` issues a new key instead of returning
  the stored one (check the WordPress plugin's handling first, F13).
- New format `syn_` + 40 base62 + 6-character CRC32 (D8). Register the
  pattern with GitHub secret scanning (operations task, named in STATUS).
  Stop issuing `sk_live_`.
- Release 2: stop writing `BKEY`, then drop it.
- Tests: lookup by hash, old `sk_` keys still authenticate, `syn_`
  checksum validation.

### PA9 Privacy defaults for API traffic

- `SESSION_SUMMARY_ENABLED` default off (D6): seeder and a migration
  `UPDATE` for rows that still hold the seeded value. Admin page text says
  what the switch stores.
- Session key: include the system prompt hash and the API key id, so batch
  jobs from different keys or prompts do not merge.
- Check email verification and the plan at key use
  (`ApiKeyAuthenticator`), not only at creation; reactivation through PATCH
  runs the same check.
- OIDC bearer from a non-cloud client: `platformLinkScopes()` and the plan
  check, like OAuth tokens.
- Tests: no summary dispatched by default; unverified owner → 403.

### PA10 Key management page

User-visible; the first deliverable is the journey walkthrough and copy,
not the Vue file (`docs/UX_CONTRACT.md` §6).

- Journey J-PA-1: a person creates a key for an integration, sees "API
  access" preselected, copies it once, finds it again in the list with its
  scopes and last use, and deletes it.
- Journey J-PA-2: a person with a legacy full-access key sees the label
  and restricts it in one click; undo restores the previous scopes.
- Changes: "API access" choice (default), "Full access" with a warning
  that it includes key management and admin APIs; scopes column; optional
  expiry if PA8 adds the column; "Deactivate" and "Delete" named for what
  they do; audit-log entries for create, update, delete (F10) through
  `AuditLogWriter`.
- AGENTS.md: split the component under 300 lines, house button and input
  classes, tokens instead of palette colours, no `console.error`,
  generated Zod types (annotate `update` and `revoke` first, then
  `make -C frontend generate-schemas`).
- New strings in all five locales.
- Exit: J-PA-1 and J-PA-2 walked in the browser (U10); key findable in ten
  seconds (U2); consequence copy for deactivate and delete in five
  locales (U3); empty, error and feature-off states (U5, U8, U11); dark,
  V2 and 320 px (U9).

### PA11 Untrusted tool output

- Wrap web search, `web_fetch`, MCP and custom tool results in a marked
  block (`<untrusted_tool_output source="…">`) with one system line that
  content inside it is data. Reuse the prompt-injection screening that
  anonymous mail and WhatsApp already use (6.1.0) for web results.
- Drop the MCP catalog cache when an admin changes approvals or the
  registry (event, not TTL).
- Tests: the wrapper is present on every owned tool result on both
  gateways.

### PA12 Docs, OpenAPI and docs.synaplan.com

- Rewrite `docs/OPENAI_COMPATIBLE_API.md`: real model ids from
  `GET /v1/models`, `sk_`/`syn_` prefix, auth methods, every endpoint
  (chat, models, embeddings, images, audio), parameters table (supported,
  validated, ignored), resolution order, error table with every status
  and code, streaming notes, server-tools opt-in, `incognito`, the
  session-summary switch, the scope vocabulary.
- `docs/ANTHROPIC_COMPATIBLE_API.md`: the same error and policy changes.
- OpenAPI: every parameter and status on chat; annotate key update and
  revoke; research `/v1` aliases; STT and media response schemas; create
  example without `webhooks:email`. Regenerate Zod.
- Fix F24 (speech priced on the model that ran) here only if PA2 did not.
- docs.synaplan.com lives in another repository: list the pages to change
  in STATUS and open that PR separately.

## 3. Gates

- Every step: `make format`, the touched PHPUnit filters, `make -C backend
  phpstan`, deptrac; `All Checks Passed` green; Copilot review answered.
- Size and thin-controller baselines only shrink; PA2 and PA5 lower the
  `OpenAICompatibleController` rows.
- New `{id}` routes: none planned. If one appears, a `RouteAccessProbe`
  test.
- New boolean admin settings (PA3, PA4): member probe in
  `AdminSwitchReachesMembersTest`.
- Migrations (PA8, PA9): raw idempotent SQL, `docs/MIGRATIONS.md`.
- No step turns on a feature for existing installs without a migration
  `UPDATE` and a line in the release notes.

## 4. Not in scope

- Per-key rate limits as a product feature (budgets per key). PA4 keeps
  limits per user and adds the concurrency ceiling.
- Expiring keys by default. PA10 offers an optional expiry only if PA8's
  migration adds the column.
- The research-quality track's tool parity on chat completions (row 21,
  RS2/RS3) stays there; PA3 changes only when Synaplan tools are offered.
