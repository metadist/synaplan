# Model library: consolidators, personal models and backups

**Status:** 2026-12-09. Plan only, no code. §0 is open. See [`STATUS.md`](./STATUS.md).
**Owner:** product owner.
**Roadmap:** row 53. Steps `ML0`–`ML13`, `OR0`–`OR5`, `TX0`–`TX4`.
**Binding:** root [`AGENTS.md`](../../../AGENTS.md),
[`docs/PROVIDERS.md`](../../../docs/PROVIDERS.md),
[`docs/PRICING_MAINTENANCE.md`](../../../docs/PRICING_MAINTENANCE.md),
[`docs/MIGRATIONS.md`](../../../docs/MIGRATIONS.md),
[`docs/UX_CONTRACT.md`](../../../docs/UX_CONTRACT.md).
**Facts taken on:** 2026-12-09. Code read from a local checkout at
`4baa54aa1`; every file this plan cites is unchanged on `main` at
`b768e4421`. The three model lists were read live with
read-only `GET` requests that bill nothing; every number is in
[`STATUS.md`](./STATUS.md) W1–W5 next to the command that produced it. No
chat call was made. What a chat call would prove is listed in §9 and is not
stated as fact anywhere else.

**Keys on this machine:** `OPENROUTER_API_KEY` and `TENSORX_API_KEY` (set by
the owner on 2026-12-09) and the existing `HUGGINGFACE_API_KEY`, all in
`backend/.env`. That file is gitignored. No value is copied into this plan,
into `STATUS.md`, into a commit, or into a log.

New AI providers are on the "ask first" list; this plan is that ask. Product
code starts when §0 is ticked.

| File | What it holds |
| ---- | ------------- |
| `00_master_plan.md` | Goal, decisions, how the parts fit, steps, journeys, gates |
| [`01_providers.md`](./01_providers.md) | OpenRouter, TensorX and Hugging Face: what their APIs deliver, the provider classes, billing per source |
| [`02_model_library.md`](./02_model_library.md) | Sources, adding a model, who may use it, price refresh, the administrator's limits, API |
| [`03_fallbacks.md`](./03_fallbacks.md) | Backup models per purpose: storage, when a backup answers, cost guard, strategies |
| [`04_ux.md`](./04_ux.md) | Screens, wireframes, copy, journeys and their exit bullets |
| [`05_upgrade_and_compatibility.md`](./05_upgrade_and_compatibility.md) | Model identity by key, migrations, seeder rules, older apps and clients, rollback |
| [`STATUS.md`](./STATUS.md) | Step log and the measured listings |

## Goal

1. **Consolidators as backends.** OpenRouter (475 models behind one key),
   TensorX (14 models, hosted in the EU, zero data retention) and Hugging
   Face (already a provider; its router serves 101 models) become
   first-class providers. Synaplan keeps choosing the task and the model
   (`MessageClassifier`, `DEFAULTMODEL.*`). A consolidator chooses the host
   for that model.
2. **A model library.** A person the administrator allows opens AI → Models
   → Library, types "qwen", and sees each model once with its sources and
   their prices: Qwen4 35B A3B on OpenRouter, on TensorX in the EU, and on
   Hugging Face. They add one source and use the model for chat or any
   other purpose. Only that person sees it until an administrator offers it
   to everyone. The price comes from the source's own list, is refreshed
   every six hours, and is what that person's budget is charged.
3. **Backups.** For each purpose (chat, choosing a topic, reading images,
   summaries) a person, a group or the workspace sets up to two backup
   models. When the first model cannot answer, the next one does, and the
   reply says so.
4. **Every install upgrades on its own and keeps working with every older
   app.** No manual step, no lost setting, and no changed answer while the
   new switches are off (05).

## Start here (60 seconds)

| You want to change… | Go to… |
| ------------------- | ------ |
| Which model a person gets | `backend/src/Service/ModelConfigService.php::getDefaultModel()` — frozen at 1,327 lines in the size ledger, so new logic goes into new classes and this file only gains call sites |
| Who may use a model | `backend/src/Service/Iam/Policy/GroupPolicyService.php`: `isModelAllowed()` and `filterModelsByAllowList()` |
| The model pickers | `backend/src/Service/Model/ModelListingService.php::forUser()` |
| What an administrator's import writes | `backend/src/AI/Import/ModelImportApplier.php` (contract C6) and `ListedModelPrice.php` |
| Withdrawn imported models | `backend/src/AI/Health/ImportedModelListingCheck.php` (contract C7) |
| Catalog rows and their ids | `backend/src/Model/ModelCatalog.php`, `backend/src/Seed/ModelSeeder.php` |
| The cost of a call | `backend/src/Service/Usage/CostCalculationService.php`, `BUSELOG.BCOST`, `BUSELOG.BPRICE_SNAPSHOT` |
| Today's automatic retry with another model | `backend/src/Service/Multitask/Execution/Recovery/FallbackModels.php` and `ModelFallbackRecovery.php` (document steps only) |
| Failure categories | `backend/src/AI/Exception/ChatFailureReason.php`, `backend/src/AI/Health/FailureKind.php` |
| The AI Models page | `frontend/src/components/config/AIModelsConfiguration.vue` (1,926 lines, so new UI goes into new components) |

**Rules for whoever builds this, person or assistant:**

- One step is one pull request, in the order of §4. A spike writes its
  numbers into `STATUS.md` and starts no product code.
- Read a key from `backend/.env` inside the process that uses it. Never
  print, log, paste or commit one, not even in a test.
- Every price in a row, a test fixture or a pull request names its source
  and the day it was read.
- Never hard-code a model id in a code path. Model ids come from
  `ModelRepository`, the catalog, or a person's settings.
- A switch that is off changes nothing. With every new switch off and every
  new list empty, `RoutingCharacterizationTest` and the seeder tests must
  not move by a byte.

## §0 Decisions

Rows 1–10 are the provider decisions of the first version of this plan.
Their numbers stay because `STATUS.md` cites them. Rows 11–28 are new.

| # | Decision | State |
| - | -------- | ----- |
| 1 | **Split of jobs.** Synaplan's cascade (`MessageClassifier`) keeps choosing the topic and the catalog model. OpenRouter's provider routing then chooses the host for that pinned slug. The Auto Router (`openrouter/auto`) is one extra chat row. It is never the sort, plan, tools, analyze or summarize binding. | ☐ open |
| 2 | **What an OpenRouter request sends.** Every call sends `provider.zdr: true` and `provider.data_collection: "deny"`, plus `provider.max_price` set to the workspace's price limit (#15), so no host above it is ever used, and `provider.quantizations` when the workspace excludes 4-bit hosts. No `:floor`, no `:nitro`, no `provider.sort`, no OpenRouter plugin (web search and web fetch included). No `HTTP-Referer`, no `X-OpenRouter-Title`, no `user` field. A chat id goes out as the session id only in the shape OR0 confirms. | ☐ open |
| 3 | **Auto row.** Selectable chat model, cost tier `medium`, with a `provider.max_price` cap stored on the row. The person sees the slug OpenRouter actually ran. Default cap, proposed: $5 per million input and $15 per million output, so a turn stays inside models we would already offer. | ☐ open |
| 4 | **EU OpenRouter.** `eu.openrouter.ai` waits until the account is on Business or Enterprise. Until then every OpenRouter row leaves `meta.jurisdiction` empty and the description says the host varies. A row is labeled `EU` only when the request is pinned to the EU base URL and the model is on OpenRouter's EU list (67 models, W1). | ☐ open |
| 5 | **Billing.** `usage.cost` is the raw provider cost when OR0 shows it is US dollars and matches `GET /api/v1/generation`. The 10% markup still applies on top. Catalog `priceIn` / `priceOut` stay the pre-call budget estimate. A missing `usage.cost` falls back to that estimate, marks `BMETADATA.cost_source = catalog`, and never stores 0 for a call that spent tokens. The Auto row's estimate is the max-price cap. The LiteLLM price sync skips both providers (`ProviderPricing::none()`), with a paragraph in `docs/PRICING_MAINTENANCE.md`. | ☐ open |
| 6 | **Catalog size** *(revised)*. The catalog keeps, per consolidator, only the rows that "Use as default" binds (01 §2.4, §3.4). Every other model reaches people through the library (rows 11–19). There is still no "import everything" control. | ☐ open |
| 7 | **Defaults.** `preferenceRank` 30 for TensorX and 31 for OpenRouter (Groq is 1; lower wins). "Use as default" and the first-run repair therefore keep a direct provider when that key exists. Bindings are `CHAT`, `SUMMARIZE` and, where the model accepts images, `PIC2TEXT`. `SORT`, `PLAN`, `TOOLS` and `ANALYZE` are added for a provider only after that provider's schema spike passes, and only on a pinned model. | ☐ open |
| 8 | **TensorX wire.** OpenAI-compatible `https://api.tensorx.ai/v1` only. The Anthropic-compatible endpoint stays unused. Embeddings stay out (the 4096-dimension default is a new index). The two speech models list no price (W2) and stay out until TensorX publishes one. | ☐ open |
| 9 | **TensorX models** *(revised)*. The key is in `backend/.env`. The 14 ids, flags and prices are in W2 (`GET /v1/models`, `GET /v1/model/info`, 2026-12-09); the public names were right, with an author prefix (`z-ai/glm-5.3`). Catalog rows for the defaults: `z-ai/glm-5.3` (CHAT) and `z-ai/glm-5.3-flash` (SUMMARIZE, PIC2TEXT). The other priced models are offered through the library. Every TensorX row gets `meta.jurisdiction: EU`. | ☐ open |
| 10 | **No schema change for the providers.** Resolved slug and `cost_source` go in `BUSELOG.BMETADATA`. `BCOST` keeps the raw cost at `decimal(10,6)`. Amounts smaller than that scale already round the same way for every provider. | ☐ open |
| 11 | **One row per upstream model; a shelf per person.** A model added from the library is an ordinary `BMODELS` row, one per `service + providerId + tag`, so billing, usage, price history, health checks, retirement and successors work unchanged. Who may use it is a separate list: the person's **shelf**, `MODELS.SHELF` in `BCONFIG`, a JSON list of model keys (`service:providerId:tag`, the format `MODELS.ALLOWED` already uses). Two people who add the same model share one row and one price. | ☐ open |
| 12 | **Where "personal" is written.** (a) `BJSON.meta.import.scope`, `personal` or `workspace`, next to the provenance today's import already writes there (`source`, `importedAt`, `lastSeenAt`, `priceKnown`, `withdrawn`). No schema change. (b) A new column `BMODELS.BSCOPE`, which is a schema change for the owner to approve. Recommended: (a). A row without the field is a workspace row, so every existing row keeps its meaning. | ☐ open |
| 13 | **One visibility rule at two choke points, pinned by a ledger.** A person may use a personal row only when it is on their shelf or on a shelf of one of their groups. The rule sits in `GroupPolicyService::isModelAllowed()` (defaults, successors, alternatives, the last-resort pick, a model named in a request) and `filterModelsByAllowList()` (every picker). It applies to administrators in their own pickers too; only admin views list every row. The 34 places that list `BMODELS` rows (W5) are each classified in a new `ModelListingLedgerTest`: applies the rule, admin view, or background job. A new call site fails CI until it is classified. `GET /v1/models` and the Messages gateway apply the rule from ML2 on. | ☐ open |
| 14 | **Off until an administrator turns it on.** `ModelLibraryModule` (a `FeatureModule`), `MODELLIBRARY.ENABLED`, default 0. Off: every library route answers 404; no tab, no link, no badge. Who may add models: administrators only (default), chosen groups (`MODELS.LIBRARY` in `PolicyAllowList`, merge OR), or everyone. Turning the library off stops adding; models already added keep working until the administrator also switches personal models off (one button, 02 §8). Recommended rollout: administrators for one release, then everyone. | ☐ open |
| 15 | **The workspace's limits, checked on every add and every refresh.** Sources: the consolidators with a working key that the administrator ticks. Price limit per million tokens: $5 input and $15 output by default (the Auto cap of #3). Zero retention required: on, so OpenRouter offers only the 214 of its 423 listable models that have a zero-retention endpoint without Safety Retention (STATUS, ML1 live read; the 370 ids of W1 include 125 image, embedding, speech and rerank models). EU only: off; on keeps TensorX, plus OpenRouter's EU list once #4 allows it. Free models (15 on OpenRouter list a price of 0, mostly `:free` variants): off, because they carry their own rate limits and data terms. Hosts that compress a model to 4 bits (int4, fp4): off, sent as OpenRouter's `quantizations` filter. At most 20 models per person. | ☐ open |
| 16 | **No known price, no personal model.** The price comes from the source's own list (01 §5): OpenRouter's per-token strings, TensorX's and Hugging Face's per-million numbers, cache prices included, and long-context tiers kept (84 OpenRouter models have one). A model without a usable price cannot be added by a person: TensorX's two speech models, OpenRouter's routers (`openrouter/auto` lists `-1`), and moving aliases (`~…-latest`). An administrator can still add any of them with a typed price, as today. | ☐ open |
| 17 | **Prices stay current.** `app:models:refresh-listings` runs every six hours in the scheduler and reads each enabled source once (one request each). For rows whose price came from a list (`meta.import.priceSource = listing`) it writes the new price and a `BMODEL_PRICE_HISTORY` row (`BSOURCE = listing:<source>`). A price an administrator typed is never overwritten. Withdrawn models follow today's rule C7: only a successful list that leaves a model out counts as evidence. Past calls keep the price in their `BPRICE_SNAPSHOT`. The LiteLLM price sync skips list-priced rows. | ☐ open |
| 18 | **Above the limit, a model pauses.** A refresh that lifts a personal model's price above the workspace limit pauses it for everyone who added it. It stays on their shelf as "Above the workspace limit", the resolver skips it, and the backup answers. It resumes on its own when the price falls back. A rise of 10% or more shows "Price went up" on the model and a dot on AI → Models. | ☐ open |
| 19 | **Personal, workspace, catalog.** An administrator can offer a personal model to the whole workspace (`scope = workspace`; group allow-lists still apply) and take it back (people who use it keep it on their shelf; nobody new sees it). When a release adds a catalog row for a model that already exists as a runtime row, the runtime row is switched off with `BSUCCESSORID` pointing at the catalog row, and bindings and shelves follow through the existing successor walk. Both administrator actions go to the audit log (`AuditLogWriter`). | ☐ open |
| 20 | **Backups per purpose.** Each purpose keeps the model it has today (`DEFAULTMODEL.*`) and gets up to two backups: `MODELFALLBACK.<PURPOSE>`, a JSON list of model keys, set by a person (`BCONFIG`), a group (`BGROUPCONFIG`, merge FIRST like `DEFAULTMODEL`) or the workspace (owner 0). v1 purposes: CHAT, SORT, PIC2TEXT, SUMMARIZE. Media and speech later. Empty everywhere means today's behaviour, unchanged. | ☐ open |
| 21 | **When a backup answers.** *Before the call:* the first model cannot serve (no key, offline, retired without a successor, paused by #18, off the shelf, not allowed), so the chain is tried before today's last-resort pick. *During the call, only while nothing has reached the person:* `RateLimited`, `Timeout`, `UpstreamUnavailable`, `ModelUnavailable` or an open circuit moves to the next model. `ContextLengthExceeded` and `RequestTooLarge` move only to a model with a larger context window. `AuthFailed` or `QuotaExceeded` at a provider skips every model of that provider. `ContentFiltered`, a stop by the person, or an exhausted Synaplan budget never moves. *After the first chunk:* no switch; "Try again with another model" offers the next backup in one click. At most two extra calls and 30 extra seconds per turn. | ☐ open |
| 22 | **A backup does not quietly cost more.** A backup whose output price is more than twice the first model's is skipped, unless the person ticked "Allow a backup that costs more" for that purpose. Same reasoning as `FallbackModels` today. | ☐ open |
| 23 | **Every backup answer says so.** The processing line reads "Answered by {backup}. {first} {reason}." The message keeps `model_fallback {from, to, reason}`, and the usage row records the model that ran plus `BMETADATA.fallback_from`. The admin Model status page counts backup answers per model per day. | ☐ open |
| 24 | **Strategies fill the chains, then step aside.** "Lowest cost", "EU only", "Best quality" and "Fastest" compute chains from the models the person may use, show the change per purpose, and write ordinary settings after "Apply". No runtime concept, nothing hidden. | ☐ open |
| 25 | **One card per model, a choice of source.** The library groups the same model from several sources (OpenRouter's `hugging_face_id`, otherwise the lower-case `author/name`) and shows each source's price, region, data rule and compression (quantization). Adding means choosing one source. | ☐ open |
| 26 | **A model is its key, not its id** *(revised 2026-12-10)*. The first version gave runtime rows ids from 1,000,000 and new catalog rows ids from 10,000. The owner rejected id ranges on #3630: an id must not matter when a model is added. Now the seeder and every key lookup find a catalog model by provider, model id and task; when another model holds the id the catalog names, the catalog model gets the next free id. No migration. Details: 05 §2. | ☑ no ranges: owner, 2026-12-10. The design is reviewed in #3630 |
| 27 | **A person's own consolidator key: later, separate decision.** A person's own OpenRouter or Hugging Face key on the app chat, metered at zero cost like the Messages gateway's own-key rule. Needs `TurnCredentialResolver::forAppChat()` to accept a person's key, which is a security review. Not in v1 (ML13). | ☐ open |
| 28 | **Nothing new to install.** No new table, no new dependency, no compose or CI change. The E2E suite uses an in-app test source registered only in the `test` environment, and test models that fail on purpose (`ModelSeeder::TEST_MODELS`). | ☐ open |

## 1. How the parts fit

```mermaid
flowchart LR
  M[Message] --> C[MessageClassifier<br/>chooses the task]
  C --> R[Model resolution<br/>default, shelf, allow-list,<br/>backups before the call]
  R --> F[Call with failover<br/>backups before the first chunk]
  F --> D[Direct provider<br/>Groq, OpenAI, Mistral, …]
  F --> O[OpenRouter<br/>picks a healthy host]
  F --> T[TensorX<br/>one EU host]
  F --> H[Hugging Face<br/>pinned host]
  F --> U[Usage row<br/>settled cost, model that ran]
  U --> A[Reply<br/>Answered by …]
```

| Question | Who answers it | Where |
| -------- | -------------- | ----- |
| Is this a picture, a search, a document, tools, research, or ordinary chat? | Synaplan | `MessageClassifier::classify()` |
| Which model does that task? | Synaplan, from the person's, group's or workspace's choice | `ModelConfigService::getDefaultModel()` over `LayeredConfigResolver` |
| May this person use that model? | Synaplan | Group allow-list plus the shelf rule (#13) |
| Which host serves the model right now? | OpenRouter for its rows; the pinned host for Hugging Face; TensorX's own servers | 01 |
| The model or host failed: who answers instead? | Synaplan, from the backups (#20–#22) | 03 |
| What did the call cost? | OpenRouter's `usage.cost`; tokens times the listed price elsewhere | 01 §5 |

Putting `openrouter/auto` under the sorter would hand the same decision to
both sides, and the model would change per request. Sort, plan and tools
need a model that accepts the schema every time, and the Auto Router runs
only in OpenRouter's global region. So the Auto Router stays one chat row
(#1, #3), and the useful combination is the other way round: Synaplan picks
the model, OpenRouter picks the host.

## 2. What already exists, and is reused

| Piece | Where | What it already does |
| ----- | ----- | -------------------- |
| Import from an endpoint | `AI/Import/ModelDiscoveryService`, `ModelImportService`, `ModelImportApplier`, `CapabilityProbe`; admin dialog `ModelImportDialog.vue` | Lists an OpenAI-compatible endpoint or Ollama, guesses tags, optionally sends two tiny probe requests, and creates a row only when no `(service, tag, providerId)` row exists (C6). Never re-prices or re-toggles an existing row. |
| Listed prices | `AI/Import/ListedModelPrice` | Already reads OpenRouter's shape: `pricing.prompt` and `pricing.completion` as USD-per-token strings, stored per million. Missing or negative means unknown, not free. |
| Withdrawn imports | `AI/Health/ImportedModelListingCheck` | Re-lists each import source in `app:model:health-check` and marks a missing model offline. An unreachable source marks nothing (C7). |
| Price history | `BMODEL_PRICE_HISTORY` (`ModelPriceHistory`) | One row per price with `BSOURCE`, `BVALID_FROM`, `BVALID_TO`; written today when an administrator edits a price. |
| Resolution | `ModelConfigService::getDefaultModel()`, `resolveUsableModelId()` | Person, then groups, then workspace; locks; allow-lists; a retired model's successor; routing away from a model the monitor saw fail; a last-resort usable model. |
| Group policy | `GroupPolicyService`, `PolicyAllowList` | `MODELS.ALLOWED` (union of keys `service:providerId:tag`, `service:providerId`, `id:<BID>`), `DEFAULTMODEL.*` (first group wins), feature switches (any group turns on). Changes are audited. |
| Automatic retry | `FallbackModels`, `ModelFallbackRecovery` | Document steps only: up to two more models, another provider first, cheaper first, 180 seconds at most. |
| Manual retry | `ChatFailureReason::suggestsOtherModel()`, `canRetryModel` | A failed chat reply offers "Try again with another model", except after an auth or quota failure. |
| Alternatives | `ModelAlternatives::usableLike()`, `DefaultModelChangeOffer.vue` | Usable models of the same task that the person may use; a banner that offers one when a default stops working. |
| Own keys | `UserProviderKeyResolver`, `UserCredential::Gateway` | A person's key for the Messages gateway, metered at zero cost. The app chat always uses the operator key. |
| Failure health | `FailureKind`, `CircuitBreakerHook` | Transient, permanent, credential, user error, cancelled; a provider circuit that opens after repeated failures. |
| Erasure | `ConfigEraser` | Deletes every `BCONFIG` row of an erased account, so shelves and personal backups go with it. |
| UI pieces | `/ai/models` (tabs Model choice, All models, Embedding runs, Edit models); `ModelCostBadge` + `useModelCostTier` (free, unknown, low, mid, high against peers); the ordered list editor in `ExtractionPlugTab.vue` (Up, Down, Remove, Add) | Reused as they are (U12). |

## 3. What the consolidators deliver (live, 2026-12-09)

The owner asked whether consolidators deliver the list and the price. All
three do. Details per source in 01; raw counts in STATUS W1–W3.

| | OpenRouter | TensorX | Hugging Face router |
| - | ---------- | ------- | ------------------- |
| List | `GET /api/v1/models`, public | `GET /v1/models`, needs the key | `GET /v1/models`, public |
| Models | 475; 67 on the EU list; 370 with a zero-retention endpoint; 185 open weights | 14: 11 chat, 1 embedding, 1 speech-to-text, 1 text-to-speech | 101, each with one or more hosts |
| Price in the list | USD per token: input, output, cache read and write, long-context tiers (84 models) | USD per million: input, output, cached input; reasoning billed as output | USD per million per host: input, output, cache read and write |
| What a model can do | `supported_parameters` (tools 418, structured outputs 412, reasoning 376), input types (images 349) | `supports_function_calling`, `supports_vision`, `supports_reasoning`, `supports_prompt_caching`, input and output limits | Per host: `supports_tools`, `supports_structured_output`, context, output limit |
| Also | `expiration_date` (19 models), `canonical_slug` (dated version), per-host prices, compression and uptime under `/api/v1/models/{id}/endpoints` | Compression per model | Latency, throughput and uptime per host |
| Key check | `GET /api/v1/key` (401 on a wrong key). `/models` answers without a key, so it proves nothing | `GET /v1/models` (401 on a wrong key) | `whoami` (today) |
| No usable price | Routers (`-1`), `~` aliases | The two speech models | none |

One example across all three, for the owner's Qwen case (W4): Qwen4 35B
A3B has 12 hosts on OpenRouter, from $0.024 / $0.144 per million (int4) to
$0.12 / $0.72 (fp8); TensorX serves it at $0.06 / $0.36 (fp8, EU, zero
retention); Hugging Face through Featherless at $0.06 / $0.36 (bf16).
Within one OpenRouter slug the price spreads five-fold, which is why every
OpenRouter request carries the workspace's price cap (#2), the library
shows a range and the compression next to it (#25), and the bill is the
amount OpenRouter charged (#5).

## 4. Steps

One step is one pull request. Classes follow
`.github/mobile-impact-policy.json`. Every step runs `make ci-local` before
the commit and `make test-e2e-scope` before the push.

### 4.1 Foundation

| Step | What it ships | Class | Gate |
| ---- | ------------- | ----- | ---- |
| ML0 | A model is its key, not its id (05 §2, revised 2026-12-10): `ModelSeeder` matches catalog models by key and adds one under a free id when another model holds the catalog's id; every key lookup goes through `ModelRepository::findIdByCatalogKey()`. No migration, no id ranges. | `backend-only` | Seeder tests; the collision on the real database |
| ML1 | Model sources (02 §2): the `ModelSource` port, readers for OpenRouter, TensorX and the Hugging Face router, a `test` reader in the test environment, one `ListedModel` value object, the listing cached for an hour. Trimmed fixtures from W1–W3 (no account data) drive the parser tests. No route, no UI. | `backend-only` | Parser tests on the fixtures |

### 4.2 Providers

| Step | What it ships | Class | Gate |
| ---- | ------------- | ----- | ---- |
| OR0 | Spike, no product code: the six calls of STATUS "OR0 — what to record". The list part is done (W1). | `no-app-impact` | STATUS has the six results |
| OR1 | `OpenRouterProvider` (01 §2.3): key check `GET /api/v1/key`, `ModelListing::CredentialsOnly`, request policy of #2, rank 31, no bindings yet. | `backend-only` | Descriptor test, `make ci-local` |
| OR2 | Catalog rows for the defaults and the Auto row (01 §2.4), five help strings. | `ota-candidate` | J-OR-1 |
| OR3 | `usage.cost` settles `BCOST`; "Answered by {model}" on the processing line, shared with ML6. | `ota-candidate` | J-OR-2, J-OR-3 |
| OR4 | Schema spike on the fast pinned model; `SORT`/`PLAN`/`TOOLS`/`ANALYZE` bindings only on a pass. | `backend-only` | Recorded fixture |
| OR5 | `docs/PROVIDERS.md`: a consolidator is a chat-completions provider with a provider object and settled cost. | `no-app-impact` | `make ci-local` |
| TX0 | Spike: one streamed call, one tool call, one schema call, one image call. The list part is done (W2). | `no-app-impact` | STATUS table |
| TX1 | `TensorXProvider` (01 §3.3): key check `GET /v1/models`, `ModelListing::Lists`, rank 30, `streamedReasoning()` reads `reasoning_content`. | `backend-only` | Descriptor test |
| TX2 | Catalog rows for the defaults (01 §3.4), five help strings. | `ota-candidate` | J-TX-1 … J-TX-3 |
| TX3 | Sort-schema fixture on `z-ai/glm-5.3`; bindings only on a pass. | `backend-only` | Recorded fixture |
| TX4 | Pricing-doc paragraph for list-priced rows (shared with OR5 if that one is open). | `no-app-impact` | `make ci-local` |

### 4.3 Library

| Step | What it ships | Class | Gate |
| ---- | ------------- | ----- | ---- |
| ML2 | Visibility and shelves (02 §4): the shelf rule inside `isModelAllowed()` and `filterModelsByAllowList()`, administrators' pickers included; `GET /v1/models` and the Messages gateway filtered; `ModelListingLedgerTest` over the 34 call sites. No way to create a personal row yet, so nothing visible changes. | `backend-only` | Ledger test; routing snapshots unchanged |
| ML3 | Adding and removing (02 §3, §5, §9): `ModelLibraryModule`, the limits of #14–#16 (all off by default), `ModelKeyResolver` for keys of runtime rows (agents, shelves, backups), the library and shelf API with OpenAPI annotations and regenerated Zod schemas, route access probes, admin switch probes, `MODELS.LIBRARY` in `FeatureFlagChainTest`. | `backend-only` | Probes, ledgers, `make ci-local` |
| ML4 | Price refresh (02 §6): `app:models:refresh-listings` in the scheduler, price history, pausing above the limit, states on the shelf API, LiteLLM sync skips list-priced rows, OpenRouter `expiration_date` stored. | `backend-only` | Refresh tests on changed fixtures |
| ML5 | The Library tab (04 §3): search, filters, one card per model with its sources, the detail drawer, "Add", "Use for chat", "Add as backup", "Add and try", the "Added by you" list with states, the dot on AI → Models. Five locales. | `ota-candidate` | J-ML-1, J-ML-2, J-ML-3 and the UX exit bullets |
| ML6 | Pickers and the processing line (04 §5): "Your models" first in every picker and in the composer, "Find more models" when the library is on, "Answered by {model} (via {source})". | `ota-candidate` | J-ML-1 again from the composer |
| ML7 | The administrator's side (04 §6): the library card under AI infrastructure → Models & keys, the personal models list (people, 30-day spend), "Offer to everyone", "Take back", "Set a fixed price", "Switch off personal models"; the group switch under People → Policies; audit entries. | `ota-candidate` | J-ML-6, J-ML-7 |

### 4.4 Backups

| Step | What it ships | Class | Gate |
| ---- | ------------- | ----- | ---- |
| ML8 | Chains and the before-call rule (03 §2–§3): `MODELFALLBACK.*` at three layers, `PolicyAllowList` keys, `FallbackChainResolver` asked before the last-resort pick, `FallbackModels` reads the chain first, `GET`/`PUT` API. | `backend-only` | Routing snapshots unchanged with empty chains |
| ML9 | Failover during the call (03 §4): the `ModelFailover` runner on the chat turn (streamed and buffered), then SORT and SUMMARIZE; rules #21–#22; message meta and usage metadata; failing test models. The chat loop of row 46 calls the same runner. | `backend-only` | Unit tests per failure reason; one E2E with a failing test model |
| ML10 | Backups UI (04 §4): purpose cards with the chain editor, the source label (yours, group, workspace, locked), the cost guard, the reason copy, group backups in People → Policies, workspace backups in AI infrastructure. | `ota-candidate` | J-ML-4, J-ML-5 |
| ML11 | Strategies (03 §7): four presets with a preview and "Apply". | `ota-candidate` | J-ML-8 |

### 4.5 Documentation and later

| Step | What it ships | Class | Gate |
| ---- | ------------- | ----- | ---- |
| ML12 | `docs/MODEL_LIBRARY.md` (administrator and member guide), the list-priced paragraph in `docs/PRICING_MAINTENANCE.md`, upgrade notes (05 §8). The docs site page lives in `synaplan-docs`. | `no-app-impact` | `make ci-local` |
| ML13 | Later, after §0 #27: a person's own OpenRouter or Hugging Face key on the app chat. | `backend-only` + `ota-candidate` | Security review |

**Order.** ML0 and ML1 first; neither depends on a decision about the
library. OR1 and TX1 can follow at once. ML2 → ML3 → ML4 → ML5 → ML6 → ML7
is the library line. ML8 → ML9 → ML10 → ML11 is the backup line and can
start after ML2. OR2, OR3 and TX2 wait for their spikes. The first thing
people see is ML5, with Hugging Face as a source on day one because that
provider and its key already exist.

**Later, not in this plan:** adding by request through the Approvals inbox
instead of self-service; Ollama and administrator endpoints as library
sources; comparing two models side by side; backups for pictures, video and
speech; `eu.openrouter.ai`; TensorX embeddings with the reindex.

## 5. Journeys

Walked in the browser on a seeded account (`docs/DEVELOPMENT.md`). Steps,
copy and exit bullets in 04 §8.

| Id | Journey |
| -- | ------- |
| J-ML-1 | Add a Qwen model from OpenRouter, use it for chat, see "Answered by" and a non-zero cost |
| J-ML-2 | The same model from TensorX instead: the EU chip in the picker and on the card |
| J-ML-3 | The price rises: "Price went up" and the new price; above the limit the model pauses and the backup answers |
| J-ML-4 | Two backups for chat; the first model fails; the backup answers and the line says why |
| J-ML-5 | Remove a model in use; chat moves to the first backup; add it again |
| J-ML-6 | The administrator turns the library on for one group; a member of another group sees no Library tab |
| J-ML-7 | The administrator offers a personal model to everyone; another person finds it in ten seconds; the administrator takes it back |
| J-ML-8 | Strategy "EU only": preview, apply, check the chains |
| J-ML-9 | Upgrade: an install with a hand-added model at id 460 upgrades; nothing changes for the hand-added model; the catalog model with id 460 appears under a free id and its key resolves to it; an older app build still lists and picks models |
| J-ML-10 | Library off: no tab, no link, 404 on its routes, models already added still answer |
| J-OR-1 … J-OR-4, J-TX-1 … J-TX-3 | Provider journeys, 01 §6 |

## 6. Gates beyond `make ci-local`

- **Ledgers only shrink** (AGENTS.md "Do not silence a red check"). New code
  goes into new classes; `ModelConfigService` and `AIModelsConfiguration.vue`
  only gain call sites.
- **Route access.** Every new route with a path variable gets a
  `RouteAccessProbe` as another account, or a reason in
  `RouteIsolationLedgerTest::EXEMPT`.
- **Admin switches.** `MODELLIBRARY.ENABLED` and the other new booleans get a
  member probe in `AdminSwitchReachesMembersTest`. `MODELS.LIBRARY` and
  `MODELFALLBACK.*` go into `FeatureFlagChainTest`.
- **Routing snapshots.** With every new switch off and every chain empty,
  `RoutingCharacterizationTest` does not move.
- **Locales.** Every new key in `en`, `de`, `es`, `fr`, `tr`, in the
  namespace that owns its siblings, with the same placeholders.
- **OpenAPI.** `make -C frontend generate-schemas`, then `vue-tsc`, after any
  annotation change.
- **E2E.** `make test-e2e-scope E2E_SPECS=model-library.spec.ts` (new spec,
  tag `@model-library`) on every library or backup step;
  `make -C frontend test-e2e-layout` for the new tab and drawer.

## 7. Release classes in one line

Backend steps are `backend-only`. The Library tab, the pickers, the
backups and the strategies are web code inside the app bundle, so
`ota-candidate`. Nothing is `store-required`: no native code, no
permission, no purchase. The library never links to a purchase or a
top-up, in any shell (04 §9).

## 8. Risks and how the plan answers them

| Risk | Answer |
| ---- | ------ |
| A person's model shows up for someone else | One rule at two choke points, a ledger over every listing call site (#13), probes per route |
| A price is wrong and the margin goes negative | No price, no personal model (#16); OpenRouter settles by the charged amount (#5); refresh every six hours with history (#17); pause above the limit (#18) |
| A cheap host is a compressed model | Compression shown next to price on every source (#25) |
| A backup costs much more | Cost guard (#22) |
| A model vanishes upstream | C7 rule, expiry dates, backups answer (#17, #21) |
| An upgrade breaks a running install | Models found by key (#26), everything additive and off (05), routing snapshots pinned |
| An older app breaks on a new field | Every generated schema is `.passthrough()`; no new value in an existing enum field (05 §4) |

## 9. Not verified

- No chat call was made to OpenRouter, TensorX or Hugging Face's router.
  The unit of `usage.cost`, the session header on chat completions,
  reasoning field names, schema behaviour and the shape of a streamed usage
  chunk are OR0 and TX0.
- Whether OpenRouter's zero-retention list (W1) matches what
  `provider.zdr: true` allows at call time.
- Whether the OpenAI PHP client keeps a `provider` object in the request and
  `cost` in `toArray()`. OR1 sends a raw request if it does not.
- Whether the terms of OpenRouter, TensorX and Hugging Face allow serving
  this workspace's own users from one operator account. To be read before
  ML3 ships on a public install.
- TensorX's legal entity, country and DPA.
- Whether Hugging Face returns a cost in its usage object; until it is
  known, its rows bill tokens times the pinned host's price.
- Whether any running install already has a hand-added model on a catalog
  id. The seeder's note answers that per install, and heals it.
- Model quality. None of the three lists carries a benchmark. The library
  shows facts (context, abilities, price, compression, region), not scores.

## 10. Sources

Read 2026-12-09. Live reads are W1–W5 in [`STATUS.md`](./STATUS.md).

| Id | Page |
| -- | ---- |
| S1 | [OpenRouter quickstart](https://openrouter.ai/docs/quickstart) |
| S2 | [OpenAI compatibility](https://openrouter.ai/docs/guides/features/compatibility) |
| S3 | [Auto Router](https://openrouter.ai/docs/guides/routing/routers/auto-router) |
| S4 | [Provider routing](https://openrouter.ai/docs/guides/routing/provider-selection) |
| S5 | [Zero data retention](https://openrouter.ai/docs/guides/features/zdr) |
| S6 | [In-region routing](https://openrouter.ai/docs/guides/features/in-region-routing) |
| S7 | [Usage accounting](https://openrouter.ai/docs/cookbook/administration/usage-accounting) |
| S8 | [Streaming](https://openrouter.ai/docs/api_reference/streaming) |
| S9 | [OpenRouter, "Track and Cap LLM Cost per Customer", 2026-12-04](https://openrouter.ai/blog/tutorials/llm-cost-per-customer/) |
| S10 | [TensorX docs](https://docs.tensorx.ai/) |
| S11 | [TensorX models](https://docs.tensorx.ai/api-reference/models) |
| S12 | [TensorX chat completions](https://docs.tensorx.ai/api-reference/chat-completions) and [overview](https://docs.tensorx.ai/api-reference/overview) |
| S13 | [TensorX structured outputs](https://docs.tensorx.ai/api-reference/structured-outputs) |
| S14 | [TensorX model library](https://tensorx.ai/models) |
| S15 | [TensorX embeddings](https://docs.tensorx.ai/api-reference/embeddings) |
| S16 | `GET https://openrouter.ai/api/v1/models`, `?region=eu`, `/api/v1/models/{id}/endpoints`, `/api/v1/endpoints/zdr`, `/api/v1/key` (W1) |
| S17 | `GET https://api.tensorx.ai/v1/models`, `/v1/model/info` (W2) |
| S18 | `GET https://router.huggingface.co/v1/models` (W3) |
