# 02 — The model library

Part of [`00_master_plan.md`](./00_master_plan.md). Steps `ML1`–`ML7`.
Decisions 00 #11–#19 and #25–#26.

## 1. Words

| Word | Meaning |
| ---- | ------- |
| **Source** | A consolidator whose model list Synaplan reads: `openrouter`, `tensorx`, `huggingface`; `test` in the test environment only |
| **Listing** | One read of a source's list, normalized into `ListedModel` values |
| **Library** | The Library tab: every listed model this person may add |
| **Shelf** | The models a person added, shown as "Added by you". Stored as `MODELS.SHELF` |
| **Personal model** | A runtime `BMODELS` row with `meta.import.scope = personal`. Usable by people who have it on a shelf |
| **Workspace model** | Every other row: the catalog, administrator imports, and personal models an administrator offered to everyone |
| **Model key** | `service:providerId:tag`, lower case, a colon inside `providerId` written as a dash (`GroupPolicyService::catalogKey()`) |

## 2. Sources (ML1)

### 2.1 The port

`App\AI\Library\ModelSource`, one implementation per source:

| Method | Returns |
| ------ | ------- |
| `id()` | `openrouter`, `tensorx`, `huggingface`, `test` |
| `service()` | The provider name its rows use (`openrouter`, `tensorx`, `huggingface`, `test`) |
| `isUsable()` | The provider exists, its key works, and the administrator ticked the source |
| `listing()` | `SourceListing {ok, models: list<ListedModel>, fetchedAt, error}`. `ok = false` is never an empty list (rule C7) |
| `hosts(providerId)` | The hosts of one model with price, compression and uptime (OpenRouter `/endpoints`, Hugging Face `providers`), or null |

`ListedModel` is one immutable value object: `source`, `providerId`,
`name`, `lab`, `groupKey`, `tasks`, `features`, `contextWindow`,
`maxOutput`, `prices {in, out, cacheRead, cacheWriteMultiplier, tier}`,
`priceKnown`, `openWeights`, `zeroRetention`, `jurisdiction`,
`quantization`, `expiresOn`, `canonicalSlug`, `reasoningLevels`,
`reasoningDefault`, `knowledgeCutoff`, `description`.

### 2.2 Mapping each source

| Field | OpenRouter (W1) | TensorX (W2) | Hugging Face router (W3) |
| ----- | --------------- | ------------ | ------------------------ |
| `providerId` | `id` | `id` | `<id>:<provider>` of the chosen host |
| `groupKey` | `hugging_face_id` lower-cased, else `id` without a `:variant` | `id` lower-cased | `id` lower-cased |
| `tasks` | `chat` when output is text; `pic2text` too when input has `image` | `chat` for mode `chat`; `vectorize` for `embedding` (not offered to people in v1) | `chat` |
| `features` | `tools` → `tool_use`; `structured_outputs` or `response_format` → `structured_output`; `reasoning` → `reasoning`; image input → `vision` | the four `supports_*` flags; `null` is no | per host: `supports_tools`, `supports_structured_output`; `reasoning` from the model row |
| Prices | per-token strings × 1,000,000, over the hosts the workspace allows (zero-retention list, compression, cap): the card shows the range, the row stores the most expensive allowed host as its estimate | `*_usd_per_million` | per-host `pricing.*`, already per million |
| Long context | `pricing.overrides[0]` → `tier {threshold_tokens, price_in_above, price_out_above, cache_price_in_above}` | none | none |
| `zeroRetention` | the model has an endpoint in `/api/v1/endpoints/zdr` | always (S10) | unknown, so `null` |
| `jurisdiction` | `null` (host varies, 00 #4) | `EU` | `null` |
| `expiresOn` | `expiration_date` | — | — |

Never listed for people: routers (any price `-1`), `~` aliases, output other
than text, models without a price, a Hugging Face host whose `status` is not
`live`, and `:free` variants unless the administrator allows them.

`lab` and `meta.family` come from the author prefix through one table
(`qwen` → `alibaba`, `z-ai` → `zhipu`, `moonshotai` → `moonshot`,
`deepseek` → `deepseek`, `minimax` → `minimax`, `meta-llama` and `meta` →
`meta`, `mistralai` → `mistral`, …). An unknown prefix is used as written.

### 2.3 Cache and load

A listing is cached for one hour per source in the shared cache pool and
warmed by the refresh job (§6). A cold cache is filled by one request under
a lock, so ten people opening the Library at once cost the source one call.
When a source cannot be read, the tab shows the last listing younger than 24
hours with its age, and the sentence of 04 §7. Older than that, the source
is shown as unavailable; models already added keep working.

## 3. Adding a model (ML3)

`POST /api/v1/models/shelf` with `{source, providerId}`. Checks, in this
order, each with its own error code (§9):

1. The library is on and this person may add models (00 #14).
2. The source is ticked and its key works.
3. The model is in the current listing.
4. Its price is known (00 #16).
5. Input and output prices are within the workspace limit (00 #15). For
   OpenRouter: at least one allowed host is within it; the request's
   `max_price` keeps the others out.
6. A zero-retention endpoint exists, when the workspace requires one.
7. It is in the EU, when the workspace requires that.
8. It is not a `:free` variant, unless allowed.
9. The shelf has room (20 by default).
10. A Hugging Face host was chosen and is `live`.

Then:

- If a workspace or catalog row already has the same key, nothing is
  created and nothing is added. The answer is `already_available`, and the
  card says "Already available to you".
- Otherwise the row is found or created, one per task (`chat`, plus
  `pic2text` when the model reads images, as the catalog does for Gemma 4),
  through `ModelImportApplier`. C6 still holds: an existing row is never
  re-priced by an add.
- The key is appended to the person's `MODELS.SHELF`. A second add is a
  no-op.

The row:

| Column | Value |
| ------ | ----- |
| `BID` | The next free id; nothing depends on its value (00 #26) |
| `BSERVICE`, `BPROVID`, `BTAG` | `openrouter`, `qwen/qwen4-35b-a3b`, `chat` |
| `BNAME` | The listed name without the "Lab: " prefix, at most 48 characters |
| `BPRICEIN`, `BPRICEOUT` | Per million, `per1M` units |
| `BSELECTABLE`, `BACTIVE`, `BSHOWWHENFREE` | 1, 1, 1 |
| `BQUALITY`, `BRATING` | 7.0 and 0.5, the values an administrator's add uses today. No source publishes a benchmark |

```json
{
  "description": "From the listing, plain text, at most 300 characters",
  "params": {"model": "qwen/qwen4-35b-a3b"},
  "max_tokens": 16384,
  "features": ["tool_use", "vision", "reasoning", "structured_output"],
  "cache_read_price_per_1M": 0.0012,
  "context_tier": null,
  "meta": {
    "family": "alibaba",
    "jurisdiction": null,
    "context_window": "1048576",
    "max_output": "65536",
    "open_weights": true,
    "reasoning_effort_default": "medium",
    "reasoning_levels": ["none", "low", "medium", "high"],
    "import": {
      "source": "library:openrouter",
      "scope": "personal",
      "priceSource": "listing",
      "importedAt": 1796900000,
      "lastSeenAt": 1796900000,
      "priceKnown": true,
      "withdrawn": false,
      "groupKey": "qwen/qwen4-35b-a3b",
      "canonicalSlug": "qwen/qwen4-35b-a3b-20261203",
      "zeroRetention": true,
      "expiresOn": null,
      "paused": null
    }
  }
}
```

`max_tokens` is the smaller of the listed output limit and 16,384. The
row carries no user id (§10). `ReasoningLevelCatalog::levels()` reads a
row's `meta.reasoning_levels` when present; today it only knows the
descriptors' ladders.

### 3.1 Keys of runtime rows

`ModelCatalog::findBidByKey()` resolves a key against the static catalog
only. Agents (`AgentRuntimeResolver::resolveModels()`), seeded defaults and
group defaults go through it, so an agent pinned to any imported model falls
back to the person's default today (`model_fallback:chat`). ML3 adds
`ModelKeyResolver`: the catalog first, then the active `BMODELS` row with
that key, the match `GroupPolicyService::liveModelMatches()` already does for
allow-lists. Agents, shelves and backups resolve keys through it; whether the
person may use the row is still decided by §4.

## 4. Who may use a model (ML2)

### 4.1 The rule

| Row | A person may use it when |
| --- | ------------------------ |
| No `meta.import.scope`, or `workspace` | Today's rules: group allow-lists, locks |
| `personal` | Its key is on the person's shelf or on a shelf of one of their groups, it is not paused, and personal models are not switched off (`MODELLIBRARY.PERSONAL_OFF`). Group allow-lists still apply on top |

A group that limits a purpose (`MODELS.ALLOWED`) limits personal models for
that purpose too. The Library then says so on the card ("Your group limits
the models for chat") instead of offering "Use for chat".

Group shelves are `MODELS.SHELF` in `BGROUPCONFIG`, merged as a union like
`MODELS.ALLOWED`. They let an administrator offer a model to one group
without offering it to everyone.

### 4.2 Where it is enforced

- `GroupPolicyService::isModelAllowed()`: every resolution path already
  calls it (`getDefaultModel()`, `resolveUsableModelId()`, successors,
  `ModelAlternatives::usableLike()`, the last-resort pick).
- `GroupPolicyService::filterModelsByAllowList()`: the pickers.
  `ModelListingService::forUser()` today skips group policy for
  administrators; the shelf rule runs for them too, so an administrator's
  own picker shows their own personal models only.
- `OpenAICompatibleController::listModels()` and `resolveModel()`, and the
  Messages gateway's model resolution. `GET /v1/models` lists every active
  row today.

`ModelVisibility` is a new class with one public method,
`canUse(?int $userId, Model $model): bool`. `GroupPolicyService` calls it;
nothing else implements the rule.

### 4.3 The ledger

`ModelListingLedgerTest` lists every call site in `backend/src/` that reads
`BMODELS` rows through a listing method (`findBy`, `findByTag`,
`findAllActive`, …; 34 call sites in 28 files on 2026-12-09, W5). Each entry
has one class and a reason:

| Class | Meaning |
| ----- | ------- |
| `visibility` | The call reaches `ModelVisibility` before a row reaches a person |
| `admin` | An administrator view that shows every row, flagged personal |
| `background` | A scheduled or internal job that never hands a row to a person |

A new call site, or one that moves, fails the test until it is classified.
The ledger only shrinks by deleting call sites, like the other ledgers.

## 5. Removing a model

`DELETE /api/v1/models/shelf/{modelId}` removes the key from the person's
shelf. The row stays: other people may have it, and past usage points at
it.

A personal default or backup that names the removed model keeps its
setting, and resolution skips it, so the next backup or the default answers.
The confirmation says which one before anything happens (04 §3.5).

A personal row that is on no shelf and has not been used for 90 days is set
`BACTIVE = 0` by the refresh job. Adding it again sets it back to 1. Rows
are never deleted, because `BUSELOG` and `BMODEL_PRICE_HISTORY` point at
them.

## 6. Price refresh (ML4)

`app:models:refresh-listings [--source=…] [--dry-run]`, in the scheduler
every six hours.

1. Read each ticked source once. OpenRouter needs three public requests
   (models, zero-retention endpoints, EU list), the others one. A failed
   read changes nothing (C7).
2. For each runtime row whose `meta.import.source` starts with `library:`:
   - **Listed.** Update `lastSeenAt`, `canonicalSlug`, `expiresOn`,
     `zeroRetention`. If `priceSource = listing` and a price differs, write
     the new price, close the open `BMODEL_PRICE_HISTORY` row and open a new
     one with `BSOURCE = listing:<source>`. For OpenRouter the price is the
     most expensive host the workspace allows, recomputed from the
     zero-retention list. Then check the limit: above it (for OpenRouter: no
     allowed host left within it), set `paused = {reason: above_limit,
     since}`; back under it, clear `paused`. When zero retention is required
     and the model lost its last zero-retention endpoint, pause with
     `reason: no_zero_retention`.
   - **Not listed.** Today's `ImportedModelListingCheck` rule: the model is
     offline, `withdrawn = true`, and it is switched off only when
     `MODELHEALTH.AUTO_DISABLE_ENABLED` is on.
3. Warm the listing cache.

A price an administrator typed sets `priceSource = admin`
(`AdminModelsService::updateModel()` already marks `priceKnown` there), and
a refresh never touches it. The LiteLLM price sync skips every row whose
`meta.import.source` starts with `library:`.

A rise of 10% or more since the previous price sets
`priceChange = {percent, at}` on the row. The shelf API turns that, a pause,
a withdrawal, a changed `canonicalSlug` and an expiry within seven days into
states per person (§9), and the dot on AI → Models comes from those states.
There is no notification table.

Past calls keep the price stored in their `BPRICE_SNAPSHOT`. A refresh
changes only the next call.

## 7. The administrator's limits

Absent means the default, so existing installs need no migration. Every key
can be pinned from the environment like any other setting.

| Key | Type | Default | Where it is set | Test |
| --- | ---- | ------- | --------------- | ---- |
| `MODELLIBRARY.ENABLED` | bool | 0 | AI infrastructure | `AdminSwitchReachesMembersTest`: off, a member's library routes answer 404 |
| `MODELLIBRARY.WHO` | `admins`, `groups`, `everyone` | `admins` | AI infrastructure | Probe per value |
| `MODELS.LIBRARY` | bool, groups, merge OR | — | People → Policies | `FeatureFlagChainTest` |
| `MODELS.SHELF` | JSON list, groups, merge union | `[]` | People → Policies | `FeatureFlagChainTest` |
| `MODELLIBRARY.SOURCES` | JSON list | `[]` | AI infrastructure | An unticked source lists nothing |
| `MODELLIBRARY.MAX_PRICE_IN`, `MAX_PRICE_OUT` | USD per 1M | 5, 15 | AI infrastructure | Add and refresh both check it |
| `MODELLIBRARY.REQUIRE_ZDR` | bool | 1 | AI infrastructure | |
| `MODELLIBRARY.EU_ONLY` | bool | 0 | AI infrastructure | |
| `MODELLIBRARY.ALLOW_FREE` | bool | 0 | AI infrastructure | |
| `MODELLIBRARY.ALLOW_4BIT` | bool | 0 | AI infrastructure | Off: OpenRouter requests carry `provider.quantizations` without int4 and fp4, and those hosts leave the price range |
| `MODELLIBRARY.MAX_PER_PERSON` | int | 20 | AI infrastructure | |
| `MODELLIBRARY.PERSONAL_OFF` | bool | 0 | AI infrastructure ("Switch off personal models") | Probe: on, a member's personal default resolves to the backup |

`MODELS.LIBRARY` and `MODELS.SHELF` join `PolicyAllowList::keys()`.

## 8. Personal, group, workspace, catalog

| Action | Who | What changes | Audit |
| ------ | --- | ------------ | ----- |
| Offer to everyone | Administrator | `scope = workspace` | `model.scope_changed` |
| Offer to a group | Administrator | The key joins that group's `MODELS.SHELF` | Group policy change, as today |
| Take back | Administrator | `scope = personal`; everyone whose default or backup names the model gets the key on their shelf, so nobody loses a working setting | `model.scope_changed` |
| Fixed price | Administrator | Today's price edit; `priceSource = admin` | Price history, as today |
| Switch off personal models | Administrator | `MODELLIBRARY.PERSONAL_OFF = 1` | Setting change, as today |
| Catalog adoption | A release | When `ModelSeeder` inserts a catalog row whose key matches a runtime row, that row gets `BACTIVE = 0`, `BSUCCESSORID` = the catalog id and `meta.import.adoptedBy`; shelves keep the key, which now resolves to the catalog row | Seeder output |

Adoption leaves `BRETIREDON` empty: that column stays owned by
`ModelRetirementSeeder`. `getDefaultModel()` already walks the successor of
an inactive row.

## 9. API

Every route is behind `ModelLibraryModule`, carries complete OpenAPI
annotations, and is read through generated Zod schemas. Errors are a code
plus one sentence (U8).

| Method and path | Who | Body or query | Answer |
| --------------- | --- | ------------- | ------ |
| `GET /api/v1/models/library` | Member | `q`, `task`, `source`, `maxPriceIn`, `maxPriceOut`, `eu`, `openWeights`, `zdr`, `minContext`, `sort` (`price`, `newest`, `context`), `cursor` | `{cards: [{groupKey, name, lab, tasks, features, contextWindow, openWeights, sources: [{source, providerId, priceIn, priceOut, cacheRead, quantization, jurisdiction, zeroRetention, expiresOn, hostCount, blockedReason}], onShelf, alreadyAvailable, purposeLimitedByGroup}], estimate: {promptTokens, completionTokens, basis}, sources: [{source, ok, fetchedAt}], nextCursor}` |
| `GET /api/v1/models/library/detail` | Member | `source`, `providerId` (query, because ids contain slashes) | The card plus `hosts`, `description`, `knowledgeCutoff`, `canonicalSlug`, `priceHistory` when a row exists |
| `GET /api/v1/models/shelf` | Member | — | `[{modelId, key, name, source, priceIn, priceOut, states: [price_up, above_limit, no_zero_retention, withdrawn, version_changed, expires_soon], usedFor: [{purpose, position}]}]` |
| `POST /api/v1/models/shelf` | Member | `{source, providerId}` | `{added, reason, models: [{modelId, tag, name}]}` |
| `DELETE /api/v1/models/shelf/{modelId}` | Member | — | `{removed, nextAnswering: [{purpose, modelId, name}]}`; a `RouteAccessProbe` proves another account cannot change this shelf |
| `GET`, `PUT /api/v1/admin/models/library/policy` | Admin | §7 keys | The effective values and where each came from (database or environment) |
| `GET /api/v1/admin/models/library/personal` | Admin | — | `[{modelId, name, source, people, spend30d, states}]` |
| `POST /api/v1/admin/models/{id}/scope` | Admin | `{scope: workspace or personal}` | The row |

`estimate.basis` is `personal` when the person sent 20 or more chat messages
in the last 30 days (their average prompt and completion tokens from
`BUSELOG`), else `default` (2,000 in, 500 out).

Error codes: `not_allowed_to_add`, `source_off`, `not_listed`, `no_price`,
`above_limit`, `no_zero_retention`, `not_eu`, `free_variant`, `shelf_full`,
`host_not_live`. A library that is off answers 404 through the module gate.

Rate limits: 30 adds or removals per person per hour; listing reads come
from the cache.

## 10. Security and privacy

- The link between a person and a model is only in that person's `BCONFIG`.
  `ConfigEraser` deletes it with the account. ML3 checks that the account
  export includes `MODELS.SHELF` and `MODELFALLBACK.*`.
- Shared rows carry no user id. The administrator's list shows how many
  people added a model and its 30-day spend; per-person spend stays where it
  is today, in the usage views.
- Listing text (names, descriptions) comes from a third party. It is shown
  as plain text, trimmed, never rendered as HTML or Markdown, and never sent
  to a model as an instruction.
- The listing hosts are the providers' own hosts, which the descriptors
  already add to the egress allowlist.
- No listing body is logged in full, and no key appears in any log line.

## 11. The module

`App\Module\Library\ModelLibraryModule`, `id = model_library`, the shape of
`ProjectsModule`: `configuredBy(envKeys: ['MODEL_LIBRARY_ENABLED'],
bconfigKeys: [the §7 keys])`, `routeNames()` = the routes of §9,
`mobileClass()` = `BackendOnly` (the UI steps are `ota-candidate` on their
own).
