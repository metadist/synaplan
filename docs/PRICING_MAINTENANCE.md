> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 2: Administration, Security & Billing (7/9)**  
> **← Previous:** [2.6 Payment Channels & Store IAP](PAYMENTS_CHANNELS.md) · **Next:** [2.8 Resolving Model Price Drift →](PRICE_DRIFT_PROCEDURE.md)

# AI Model Pricing — Maintenance Notes

> **In this guide:** How Synaplan calculates and meters model costs (`CostCalculationService`), the 7-step playbook for verifying provider rates and billing mechanics, how `app:sync-model-prices` compares against LiteLLM, and how to discover and retire upstream models (`ModelCatalog::RETIREMENTS`).

**On this page:**
- [Why This Matters (Billing Model)](#why-this-matters-billing-model) · [Where Prices Live & Units](#where-prices-live) · [7-Step Verification Playbook](#verification-playbook-do-this-for-every-model)
- [Discontinuation Detection (`app:models:check-availability`)](#discontinuation-detection--appmodelscheck-availability) · [New Model Detection (`app:models:discover`)](#new-model-detection--appmodelsdiscover) · [Retiring a Model](#retiring-a-model)
- [Provider Price Notes & Maintenance Links](#maintenance-links) · [LiteLLM Sync & Deviations (`app:sync-model-prices`)](#appsync-model-prices--mode-aware-guard-1318-fixed)
- [Transcription, Image Quality & Long-Context Tiers](#transcription-stt-metering--1314) · [Prompt-Cache Mechanics](#prompt-cache-mechanics--read-before-touching-a-cache-rate) · [Production Rollout Migrations](#production-rollout-to-existing-installs)

---

Living playbook for keeping Synaplan's model prices correct **and** billed the way each provider actually charges. Written to be (a) uploadable/shareable so anyone can maintain prices, and (b) a guide an AI agent can follow to do this job well with minimal context.

> **Golden rule:** a price is only "verified" when BOTH are true — the **number** matches the official page AND the **billing mechanics** match (unit, tiers, discounts, what our provider code actually sends, refund-on-cancel). A right number with the wrong unit still bills wrong. See the playbook below.

## Why this matters (billing model)

- `BUSELOG.BCOST` stores the **raw provider cost** (from `CostCalculationService`).
- User is charged `rawCost × (1 + markup)`. **Default markup = 2.5%** (`RateLimitService::DEFAULT_MARKUP_PERCENT`; set it with `CONFIG_BILLING_MARKUP_PERCENT`, or store it as `BCONFIG` `BILLING/MARKUP_PERCENT`).
- Monthly cost budget per tier + top-ups gates further requests (`checkCostBudget()`).
- **Costs are resold to customers.** The margin is thin: at the default markup of 2.5% a call is sold at 1.025× the catalog price, so a catalog price that is more than about 2.4% under the real provider price loses money on every call. At the earlier 10% that line was about 9%. The buffer against a wrong or drifted price is a quarter of what it was, and a gap that only made the margin smaller then is a loss now. So the markup is no safety net for the catalog: keep each price exact with this playbook and the daily drift check, and treat an undercharge finding as a loss that runs since the provider's price moved. An installation that resells a provider whose bill it cannot hold that close (a router that picks the host, a tier the provider chooses) sets a higher `CONFIG_BILLING_MARKUP_PERCENT`.

## Where prices live

| What | File |
| ---- | ---- |
| Authored baseline (structure, units, `pricing_mode`, `resolution_prices`, and the price a release ships) | `backend/src/Model/ModelCatalog.php` |
| Live per-token price after `app:sync-model-prices` | `BMODELS`, owned by LiteLLM until the catalog price changes or the row is `pricePinned` — see §"Who owns a per-token price" |
| Cost calc (per_token / per_character / per_image / per_second, cache discount, GPT Image tokens, Gemini TTS tokens) | `backend/src/Service/Usage/CostCalculationService.php` |
| Charge = raw × (1+markup) | `backend/src/Service/RateLimitService.php` |
| Auto price pull from LiteLLM | `backend/src/Command/SyncModelPricesCommand.php` (`app:sync-model-prices`, `--dry-run`) |
| Prices the sync compares with: LiteLLM, and in a dry run the public lists of HuggingFace and TrustedTokens | `backend/src/AI/Service/ModelPriceReferences.php` — see §"The providers' own price lists" |
| Verified LiteLLM errors (silenced in the drift check) | `ModelCatalog::LITELLM_DEVIATIONS` — see §"Known LiteLLM deviations" |
| A price the provider announced for a fixed date | `backend/src/Model/ScheduledPriceSteps.php` — see §"Dated price steps" |
| A cache-write charge the provider announced for a fixed date | `ScheduledPriceSteps::CACHE_WRITE_STEPS` — see §"Dated cache-write steps" |
| Step-by-step drift resolution (for a human or an agent) | `docs/PRICE_DRIFT_PROCEDURE.md` |
| Embedding pre-flight estimate | `backend/src/Service/Embedding/EmbeddingCostEstimator.php` |
| DB sync from catalog | `app:model:seed` |
| Model lab and where it runs (`meta.family`, `meta.jurisdiction`) | `backend/src/Model/ModelCatalog.php`, on the chat rows a research preset may use. `family` is the lab (`anthropic`, `openai`, `google`, `xai`, `meta`, `mistral`, `alibaba`, `zhipu`, …), not the host. `jurisdiction` is `US`, `EU`, `DE`, `CN` or `local`. Fill a missing one in the same edit as a new preset candidate. The price sync does not write these fields |

Units (`inUnit`/`outUnit` in the catalog): the tokens `CostCalculationService::normaliseToPerUnit()` understands are — `per1m`/`per1mchars`/`per1mtokens` (÷1e6), `per1k`/`per1000`/`per1000chars` (÷1e3), `permin` (÷60), `perhour` (÷3600), `per1`/`perchar`/`perpic`/`perimage`/`persec`/`persecond` (as-is), and `-`/``/`free` (→ 0). Time-based media bills on **seconds**, so `permin`/`perhour` are converted down to per-second (fixed in #1314). Anything else falls through unchanged (per-1), so never author a unit that isn't in this list. A new unit also needs a line in `ComparablePrice`, which names the unit the cost label compares prices in. `pricing_mode` is one of `per_token` (default), `per_image`, `per_character`, `per_second`, `per_audio_token`. `per_audio_token` is live voice only: text uses `priceIn`/`priceOut`, audio uses `audio_price_in_per_1M` / `audio_price_out_per_1M` / `audio_cache_in_per_1M` in the row JSON. A `per_second` live-voice row may also set `text_item_price` (Grok Voice) and `standby_price_in` (GPT-Live). The price sync does not write either mode.

Tokens are billed only at a unit that counts tokens: `per1m`/`per1mtokens` (÷1e6), `per1k`/`per1000` (÷1e3) and `per1` (`TokenRates`, used by `CostCalculationService::calculateCost()`). When a usage row with tokens reaches the token path on a side priced in any other unit (per character, image, second, request, `-`, `free`, or a unit nobody knows), those tokens are not billed. The row's price snapshot gets `price_known: false` and `unit_refused` (`in`, `out` or both), so the chat shows the cost as unknown instead of free, and a warning `CostCalculation: tokens not billed, the price unit counts no tokens` names the model and its units. The other side is billed as usual. A side without a price or without tokens is not refused. A warning of this kind means the row needs a `pricing_mode` and media usage, or a token unit.

The cache-read price is always per million tokens, whatever the input unit of the row is: `cache_read_price_per_1M` on the model, `BCACHEPRICEIN` in the price history and `cache_price_in_above` of a long-context tier are all written that way. A row priced `per1k` with a cache-read price of `0.30` bills cached tokens at $0.30 per million. Cached tokens with such a price are billed at it on every row; cached tokens without one pay a share of the input price and are refused together with it.

The rates of a long-context tier (`ModelCatalog::CONTEXT_PRICING`) are per million tokens as well. Above the limit a row takes them together with their unit (`LongContextTier::ratesOf()`): a row priced `per1k` or `per1` is billed at the tier's rates per million, and its price snapshot says `per1M` for that request. A side whose unit counts no tokens keeps its unit, so it is refused as described above and not billed at the tier's rate. The budget estimate of a chat run (`ChatRunRates`) reads the tier's rates in the same unit (`LongContextTier::unitOf()`), so it is an estimate of that bill.

## Verification playbook (do this for EVERY model)

For each provider block in `ModelCatalog.php`, work through all seven steps. Steps 4–6 are the ones people skip — and they are where silent overcharging/undercharging hides.

**Scope — which blocks to touch:**

- **LiteLLM-synced (do NOT hand-edit numbers):** Anthropic, OpenAI, Google, Groq, Perplexity, Jina, Cohere, Voyage, plus the xAI **chat/vision** rows. Their prices come from `app:sync-model-prices`. To verify, run `docker compose exec -T backend php bin/console app:sync-model-prices --dry-run` and eyeball the diff against the official pages; only touch the catalog for something LiteLLM gets wrong (record why).
- **Manual (the full 7-step playbook applies):** every provider in the status table (§"NOT covered by LiteLLM sync") that is not marked n/a there, including the xAI **Grok Imagine + voice** rows. A new provider gets a row in that table with its first catalog entry when the sync reports it as "Unmatched", or never reports it because its class declares `ProviderPricing::none()`.
- **Skip:** Whisper / Piper / Triton (free/local, `pricing_mode` effectively free), and Ollama and the endpoints an operator runs or rents (OpenAICompatible, Compatible), which have no provider price page.

**When to re-verify (don't just trust a ✅):** treat any status row whose "verified" date is **older than 30 days** as unverified and redo the 7 steps. A price you didn't check this run is *not* verified, regardless of the table.

**If a price is not publicly verifiable** (credit-only dashboards, key-auth tiers, no public table — see Higgsfield): do NOT guess or leave it silently. (a) keep the current value, (b) label it `approximate` in a source comment with the reason + date, (c) write down the exact steps the account owner must take to confirm it, and (d) if the billing *unit* is structurally wrong (not just the number), open/link an issue. Then move on — a documented "cannot verify" is a completed step, a skipped one is not.

1. **Identify the exact upstream model.** Read `providerId` and `json.params.model` — the price must match *that* SKU/version (e.g. `mistral-large-2512` is Mistral Large 3; the alias `mistral-large-latest` is a different, moving target), not just the display name.
2. **Find the OFFICIAL price page** (see per-provider links below). Prefer the provider's own `/pricing` or docs over third-party trackers; use trackers only to cross-check.
3. **Verify the number** — input and output separately, in the provider's stated unit.
4. **Verify the BILLING UNIT & MECHANICS** — how do they actually charge?
   - Unit: per-token / per-character / per-image / per-second / per-minute / per-hour / per-request / per-credit.
   - Tiered? price varies by resolution, quality tier, image steps, reasoning effort, clip length.
   - Discounts: cached-input discount? batch discount? (record them even if we don't use them yet).
   - Does the catalog `pricing_mode` + unit match how `CostCalculationService` normalizes it? A correct number under the wrong `inUnit`/`outUnit` bills wrong. The ONLY accepted `inUnit`/`outUnit` tokens are the ones in `normaliseToPerUnit()` (listed under "Units" above) — any other string is silently billed per-1.
5. **Check what OUR provider code sends** — open the provider class in `backend/src/AI/Provider/`. If it sends parameters that change the price (inference steps, resolution, `n`/num_images, duration) they must match what the catalog price assumes. Example: TheHive scales price with inference steps, but our provider sends none → default steps → base rate is exact.
6. **Check cancellation/refund correctness** — does the provider refund failed/NSFW/cancelled generations? Does our provider send a cancel on Stop? This affects whether a charged cost is ever real. (Async media providers especially.)
7. **Apply & record** — update `ModelCatalog.php` (both `priceOut`/`priceIn` AND any `json.mode_prices` / `resolution_prices`), add a source comment with the URL + date, update this doc's status table + provider block, then run the gate and re-seed **in this exact order** (a filtered/`--filter` run does NOT count — see AGENTS.md):

   ```bash
   make -C backend lint
   make -C backend phpstan            # analyses src/ AND tests/ — never scope to one path
   make -C backend test               # full suite; covers CostCalculationService, ModelCatalog, SyncModelPrices tests
   make -C backend seed               # push catalog → DB
   ```

   (Pricing-relevant tests live in `tests/Service/CostCalculationServiceTest.php`, `tests/Unit/Service/CostCalculationServiceTest.php`, `tests/Unit/Model/ModelCatalogTest.php`, `tests/Command/SyncModelPricesCommandTest.php` — but run the unfiltered `make -C backend test`, not just these.)

Provider billing-mechanics cheat-sheet (verified 2026-07-13):

| Provider | Bills by | Tiered by | Refund on cancel? | Our code sends price-changing params? |
| -------- | -------- | --------- | ----------------- | ------------------------------------- |
| Anthropic / OpenAI / Google / Groq | per-token (in/out) | some per-image tiers (gpt-image, see #1315) | n/a (sync) | no |
| DeepInfra (Kimi via HF) | per-token, cache-read discount | — | n/a (sync) | pinned `:deepinfra` (else HF `:fastest`) |
| TheHive | per-image ($/1000) | inference steps (linear) | — | no (default steps → base rate) |
| Mistral | per-token; Voxtral per-min (STT) / per-char (TTS) | — | n/a | no |
| Cloudflare WAI | neurons → per-token equiv | — | n/a | no |
| Higgsfield | **per-clip credits** (not per-second!) | resolution, clip length | **yes** (failed/NSFW/cancelled auto-refunded) | resolution + duration (see #1317) |
| loopling | video: **per-second**, billed at the charged amount | resolution | **yes**, while queued (failed videos are not charged) | resolution + duration |
| xAI (chat/vision) | per-token, cache-read discount | **prompt length** (2× above 200k) | n/a | `reasoning_effort` (changes output token volume, not the rate) |
| xAI (Grok Imagine) | image: per-image · video: **per-second** | video: resolution | **no** (no cancel endpoint) | resolution + duration |
| xAI (voice) | TTS: **per character** · STT: **per second** (authored $/hour) | — | n/a | text length · audio duration |

## HuggingFace routing — DECIDED: pin DeepInfra

`HuggingFaceProvider` called `router.huggingface.co` **without a suffix** → HF default = `:fastest` (NOT cheapest). Price varied per request, matched no catalog price → broke resale billing.

**Decision (2026-07-13): pin DeepInfra** on all Kimi models via `:deepinfra` suffix in `providerId` + `params.model`. Rationale: cheapest reliable HF partner; deterministic price → catalog is exact, and it has to be, because the markup is the whole margin (10% when this was decided, 2.5% by default now, so a host that bills more than about 2.4% over the catalog price is resold at a loss); native FP4 (no quality loss); cache-read $0.15.

- Mechanism: `getProviderId()` (BPROVID) is the model string sent to HF; `buildModelString()` passes any string containing `:` through verbatim. `modelKey()` replaces `:`→`-` so catalog keys stay valid. No Kimi models are seeded defaults → `findBidByKey` unaffected. BIDs are explicit/stable → user selections unaffected.
- **Tradeoff:** pinning removes HF auto-failover. Follow-up: add app-level provider fallback (not auto-routing). *(TODO — no issue yet.)*

### Kimi provider prices (per 1M In/Out, HF partners only) — snapshot 2026-07-04

| Provider | K2.5 | K2.6 | K2.7 Code | Vision | Notes |
| -------- | ---- | ---- | --------- | ------ | ----- |
| **DeepInfra (PINNED)** | $0.45 / $2.25 | $0.75 / $3.50 | $0.74 / $3.50 | yes | cache-read $0.15 (authored on both K2.6 rows since 2026-12-22), native FP4 |
| Together | $0.50 / $2.80 | $0.83 / — | $0.95 / $4.00 | yes | was "Down" on 07-04 |
| Novita | $0.60 / $3.00 | $0.61 / — | $0.95 / $4.00 | yes | |
| Fireworks | $0.60 / $3.00 | $0.70 / — | $0.95 / $4.00 | yes | fastest/most reliable |

Catalog now set to DeepInfra rates. Note K2.7 was previously $0.95/$4.00 (ABOVE DeepInfra) → we had been overcharging customers; K2.5/K2.6 were below → we had been losing money.

K2.5 and K2.7 Code are retired since 2026-12-10; see [Kimi K2.5 and K2.7 Code retired](#kimi-k25-and-k27-code-retired-2026-12-10).

### Kimi K3 (BIDs 328/329) — snapshot 2026-08-20

Same DeepInfra pin. HF partners serving K3 on 08-20: DeepInfra, Together, Fireworks, Featherless, Baseten.

| Provider | K3 | Notes |
| -------- | -- | ----- |
| **DeepInfra (PINNED)** | $2.85 / $14.25 | cache-read $0.285 (authored on both rows since 2026-12-22), native MXFP4 |
| Together / Fireworks / Novita | $3.00 / $15.00 | Moonshot first-party list price |

### Kimi K3.1 Pro (BIDs 402/403) — snapshot 2026-11-05

Same HF router, different pin. `inferenceProviderMapping` on `moonshotai/Kimi-K3.1-Pro` listed only **Together** as `live`. DeepInfra hosts the weights on its own API, but it was not an HF inference partner for this model, so `:deepinfra` would not route. Catalog is pinned to `:together`.

| Provider | K3.1 Pro | Notes |
| -------- | -------- | ----- |
| **Together (PINNED)** | $1.00 / $5.00 through the router since 2027-01-01 | cache-read $0.10; $2.00 / $10.00 and $0.20 until then. Together's own page still prints $2.00 / $10.00 for its direct customers |
| Moonshot first-party | $2.00 / $10.00 | `kimi-k3.1-pro`; highspeed is $4.00 / $20.00 and is not offered |
| DeepInfra (own API, not on HF router) | $1.90 / $9.50 shown beside $2.00 / $10.00 | do not pin until the HF mapping lists it |

**Price since 2027-01-01 (#4439).** The [router's list](https://router.huggingface.co/v1/models) names 23 live partners for this model on 2027-01-02, and the `together` entry reads $1.00 / $5.00 with $0.10 cached input. [Together's own page](https://www.together.ai/pricing) still says $2.00 / $10.00 / $0.20. Two official figures that disagree by half are settled by the bill, not by either page: four one-sentence requests to the pin on 2027-01-02 were charged $1.00 and $5.00 per 1M, and the cached part of a repeated prompt $0.10 (`usage.cost_details` of the router's answer, served by `Together`). A call through the router is billed at the router's figure. Read the charge of a real request again before you follow the other page.

### Kimi K2.5 and K2.7 Code retired (2026-12-10)

The `:deepinfra` pin of both models answers every request with HTTP 400 `model_not_supported` ("The requested model … is not supported by provider 'deepinfra'"), checked with a one-token request per model on 2026-12-10; the same key got HTTP 200 from the K2.6 pin in the same run, so the key is not the cause. DeepInfra's model API (`https://api.deepinfra.com/models/moonshotai/<model>`, read 2026-12-10) marks Kimi-K2.5 `deprecated` since 2026-09-07 with `replaced_by` Kimi-K2.6, and Kimi-K2.7-Code `deprecated` since 2026-09-29 with `replaced_by` Kimi-K3. Retired via the registry, no migration:

| BIDs | `providerId` | Successor |
| ---- | ------------ | --------- |
| 200 / 201 | `moonshotai/Kimi-K2.5:deepinfra` | Kimi K2.6 (202 / 203) |
| 242 / 243 | `moonshotai/Kimi-K2.7-Code:deepinfra` | Kimi K2.6 (202 / 203) |

Kimi K2.6 takes over both: same router, key and pin, vision, reasoning, tools and the 262K context. It is not an equal swap. K2.6 costs $0.75 / $3.50, the price of K2.7 Code ($0.74 / $3.50), so a K2.5 binding ($0.45 / $2.25) pays 67% more for input and 56% more for output. Its output limit on DeepInfra is 16,384 tokens against 32,768 for K2.7 Code, and it does not force thinking. It is still the cheapest live Kimi row: DeepInfra names Kimi K3 for K2.7 Code, but K3 costs $2.85 / $14.25, and a stored binding moves to its successor without the user choosing it. BID 128 (`Qwen/Qwen2.5-Coder-32B-Instruct`) retired to K2.7 Code in July and now points at K2.6 as well. `HuggingFaceProvider`'s fallback vision model was the unpinned `moonshotai/Kimi-K2.7-Code`; it is now the catalog's K2.6 vision row.

Other HF partners still served both models that day (`https://router.huggingface.co/v1/models`, per 1M in / out):

| Model | Partner | Price | Notes |
| ----- | ------- | ----- | ----- |
| K2.5 | Amazon Bedrock | $0.60 / $3.00 | only partner left, no cache-read rate |
| K2.7 Code | CoreWeave | $0.60 / $3.00 | cache-read $0.12, int4 |
| K2.7 Code | Inceptron | $0.63 / $3.50 | cache-read $0.15, int4 |

The rows were not re-pinned: a new pin is a price change with its own migration, for a model its partners are dropping. Kimi K2.6 `:deepinfra` was missing from the router's partner list on 2026-12-09 and back on 2026-12-10 at $0.75 / $3.50, cache-read $0.15.

**A dead partner pin is flagged by the router's own list (#4032).** HuggingFace publishes no per-key model list, but its router names every chat model and the partners that serve it, for free and without a key. `app:model:health-check` and `app:models:check-availability` read `https://router.huggingface.co/v1/models` and compare each `<model>:<partner>` row with it; a pin the list does not name is then asked about at `https://router.huggingface.co/v1/models/<model>` (`HuggingFaceRouterPins`, through `ProviderModelInventory`). A row is **offline / permanent** when the router names the model's partners and this one is not `live` among them, or when the router does not know the model of the pin at all. Live routing then avoids the row, and it comes back by itself in the first run in which the list names the pin again. A live partner without a price counts as served: the model library leaves it out because nobody can pick it, and a pin that points at it still answers. A list that cannot be read, is empty, or names no live partner says nothing and neither retires nor clears a row, and an id without a partner that the chat router does not know (an embedding or image model) stays undecided. The token is still checked through `whoami-v2`, in both commands and before the router is read, so a rejected token stays a credential problem and is not read as a retired model: the health check reports the credential failure, and the availability check leaves HuggingFace unchecked instead of reporting it as checked from the public list. The health check asks about the token once per run (#4147): its probe hands the yes on to the inventory, which then reads the public list without a second check, so a rate limit on the second question no longer leaves a run without a list. The same holds for OpenRouter's `/key`. The router's single-model address is case-sensitive, so the check asks about the id as the row stores it. Before this check the monitor was left with the traffic, and the router's `model_not_supported` answer is not a wording `FailureClassifier` reads as a retired model, so a dead pin kept receiving calls until its row was retired by hand. The HuggingFace chat and vision defaults and six retirement entries (BIDs 125, 128, 200, 201, 242, 243) rest on the one `moonshotai/Kimi-K2.6:deepinfra` pin; the check tells you when that pin dies, and the retirement entry and the successor are still a reviewed catalog change.

### Billing tier: every chat request asks for the standard tier (2026-12-10)

The partner pin fixes the host, not the tier. The router answers through OpenRouter (response header `x-inference-provider: openrouter`), and OpenRouter lets the priority endpoints of open-weight models take part in default routing, so a request that names no tier can be served at priority ([service tiers](https://openrouter.ai/docs/guides/features/service-tiers), read 2026-12-10). DeepInfra bills priority at 1.5× the standard price ([priority tier](https://deepinfra.com/blog/priority-service-tier); `rate_per_service_tier_priority: 1.5` at `https://api.deepinfra.com/models/moonshotai/Kimi-K2.6`, read 2026-12-10). For Kimi K2.6 `:deepinfra` that is $1.125 / $5.25 per 1M against the catalog's $0.75 / $3.50: a call that costs 1.5× the catalog price and is resold at 1.025× at the default markup of 2.5%, so it loses about a third of its cost. No markup covers a tier, and it was 1.10× at the 10% in force when this was measured. The request has to ask for the standard tier.

Measured on 2026-12-10 with one-token requests to `moonshotai/Kimi-K2.6:deepinfra`, 11:09–12:18 UTC, read from `usage.cost_details`: without `service_tier`, 45 of 122 successful answers came back as `priority` (37%; 32 of 92 buffered, 13 of 30 streamed) and were billed $1.125 / $5.25. With `service_tier: "default"`, 0 of 88 were, all billed $0.75 / $3.50, at the same latency (median 0.85–0.89 s). Averaged over the successful calls without the field, a request cost about 1.18× the catalog price, which we resold at 1.10× (the markup was 10 % then; at the default of 2.5% the same mix is resold at 1.025×).

The standard tier is not free of cost. DeepInfra keeps accepting priority requests while it sheds standard ones with HTTP 429. Both arms got 429 "temporarily rate-limited upstream" (18 of 140 without the field, 17 of 105 with `default`), and during one burst (12:10–12:18) the only requests that got through were 3 of 16 without the field, all at priority; 0 of 12 with `default` did. `HuggingFaceProvider` does not retry a 429, so such a request fails for the user. The 429 rate itself (13–16% of the calls that hour) is a separate availability problem of the pin, with or without the field.

`HuggingFaceProvider` sends `service_tier: "default"` in every chat-completions body: buffered, streamed and vision. A caller option does not change it. Partners without tiers accept the field and bill their list price: Together, CoreWeave, Cerebras, Google Vertex, Baseten, SambaNova, Amazon Bedrock, Azure and Fireworks answered HTTP 200, and Groq echoes `flex` with or without the field at the same price. Kimi K3 `:deepinfra` has no priority rate and answers `default` either way; Kimi K3.1 Pro `:together` echoes no tier. No price changed, so there is no migration. DeepInfra's `flex` tier (0.8×) is not used: DeepInfra documents slower answers and occasional unavailability for it ([flex tier](https://deepinfra.com/blog/flex-service-tier)).

## Discontinuation detection — `app:models:check-availability`

Providers retire models without telling us, and until now we found out when a user hit a provider error. This command finds it first.

```bash
docker compose exec -T backend php bin/console app:models:check-availability --fail-on-drift; echo $?
```

It runs in **two stages, and the second one is the point**: the provider's model list is only a cheap pre-filter, then every model missing from that list is confirmed individually via `GET {listUrl}/{modelId}`. Only a model the provider itself answers `404`/`400` for is reported. HuggingFace is checked against its router instead of a per-key list: the pre-filter is the router's public list of models and live partners, and a `<model>:<partner>` pin it does not name is confirmed at the router's address of that model (see [HuggingFace routing](#huggingface-routing--decided-pin-deepinfra)). OpenRouter is checked the same way (#4145): its key endpoint (`/key`) proves the key and names no model, so the pre-filter is its public model list (`GET https://openrouter.ai/api/v1/models`, one page, read without the key), and an id the list does not name is confirmed at `GET /api/v1/models/<lab>/<model>/endpoints`. Only that address answering `404` retires a row; hosts in the answer mean the model is served, which is also what a routing suffix the list never names (`:nitro`) answers; a known model with no host at that moment (`openrouter/auto`) and every other status leave the row as it was. `app:model:health-check` reads the same two addresses, so an OpenRouter row whose model was taken away goes offline as permanent without a call to the model, and comes back when OpenRouter lists it again. Judging by list membership alone is wrong in both directions, verified against the live APIs on 2026-08-19:

- **False alarm (the mechanism, not the current status)** — the point is that list membership is not evidence either way; the confirm step is. On 2026-08-19 Gemini still served `imagen-4.0-generate-001` through `:predict` and left it out of `models.list` while answering `200` on a direct GET, so a list-only check wrongly reported all three Imagen rows as dead. **That example has since flipped:** Google hard-shut the Imagen 4 endpoints on 2026-08-17, direct GET now answers `404`, and the three rows are genuinely retired (see [Google Imagen 4 shutdown](#google-imagen-4-shutdown-2026-08-17) below). The lesson stands — only the per-model probe decides.
- **Blind spot of the confirm step itself (#4078)** — the per-model probe is only as good as the address it asks. xAI's `grok-tts` and `grok-stt` are documentation names of `POST /v1/tts` and `POST /v1/stt` and no ids the API knows. Both are absent from `/v1/models`, and `GET /v1/models/grok-tts` answers `404` while the endpoint serves. On 2026-08-19 that `404` was read as "gone", and both rows were retired for four months. A name that is no id of the provider's model list needs a check of its own in `ProviderModelInventory::probe()` before a `404` on it counts. xAI has four: the voice roster (`GET /v1/tts/voices`) answers for `grok-tts` and `grok-voice-*`, the image roster for `grok-imagine-image-quality`, and `grok-stt` asks its own path (`GET /v1/stt` is the WebSocket handshake of streaming transcription and refuses a plain request for the missing upgrade, which shows the path is served). That last check never answers "gone": it asks the neighbour of the upload, not the upload.

What it deliberately does **not** do: change anything. No `BACTIVE=0`, no default repointing. A model also disappears from a listing through a rename, a region gate or an account tier, and an unattended deactivation on a false positive takes a working model away from every user of the install. Retirement stays a reviewed, human decision — now a reviewed registry entry rather than a reviewed migration (see [Retiring a model](#retiring-a-model)).

Reporting rules that keep it trustworthy:

- Providers with no key, no listing endpoint (Ollama et al. are per-install) or an unreachable API are **unchecked** — never read as "serves nothing". The same holds for HuggingFace when the router's list cannot be read or names no live partner, and for OpenRouter when its key is refused or its public list cannot be read or is empty.
- A probe that answers `401`/`429`/`5xx` leaves the model **unconfirmed**: shown in the console, excluded from the alert and the exit code.
- Findings carry both scopes independently: `database` (this install's active `BMODELS` rows) and `catalog` (what new installs still get). An operator who cleaned up locally must still learn that fresh installs keep receiving the dead model.
- A finding on a `ProviderDefaultsService` recommendation is marked and sorted first — `app:provider:apply-defaults --auto` assigns those unattended at container start.

Exit codes match `app:sync-model-prices`: `0` clean, `1` the command broke, `2` confirmed findings (only with `--fail-on-drift`). The scheduler role runs it daily with `--notify`, which posts to Discord when `DISCORD_WEBHOOK_URL` is set. Installs without cloud keys make no outbound request at all.

## New model detection — `app:models:discover`

Finds newly listed upstream models early, with a human in the loop. Uses each provider's **own** model list (same `ProviderModelInventory` as the availability check) and the API keys this install already has — no third-party list, no keys in GitHub. The HuggingFace router's pins are not part of it: they are one id per model and partner, change by the day, and are added through the model library.

```bash
docker compose exec -T -e MODEL_DISCOVERY_ENABLED=1 backend php bin/console app:models:discover
```

**Opt-in.** `MODEL_DISCOVERY_ENABLED` defaults to `false`. Self-hosted installs must leave it off; when disabled the command prints one note and exits 0 with no outbound request. Not a FeatureModule — ops check only. The production scheduler calls it every hour, in the same slot as the ephemeral-file reaper; the command itself enforces the flag.

**Baseline.** The first successful listing of a provider (including a key added months later) records every current id in `BCONFIG` (`MODEL_DISCOVERY`) and reports none of them as pending — so enable it only after every model you already mean to add is in `BMODELS`, or that model is baselined and never reported. Exception: an id the provider dates within the last 14 days (`ModelDiscoveryService::BASELINE_FRESH_DAYS`) stays out of the baseline and is reported in that same run, so a model released just before the first run is not swallowed. The date comes from the listing itself — `created` (OpenAI, xAI, Groq) or `created_at` (Anthropic). Google lists no date, and Mistral (request time on every row) and Meta (`0`) list placeholders; `ProviderModelListing::releasedSince()` rejects a listing whose dates span less than a day, so those providers baseline everything. New ids after that baseline are **pending** until this install has a matching `BMODELS` row (including inactive/retired), an exact `ModelDiscoveryIgnoreList` entry, or a matching class rule. If the provider stops listing a pending id, it is dropped silently (and cleared from the announced map). Matching lowercases and strips Google's `models/` prefix; date snapshots are asymmetric — an undated catalog id covers later dated listings (e.g. `gpt-4o` covers `gpt-4o-2024-11-20`), and an undated upstream id covers a date-pinned catalog row, but a new dated snapshot of a date-pinned catalog row stays pending.

**Cadence.** The check runs hourly, so a new id reaches Discord within about an hour of the provider listing it. New pending ids are Discord-posted **once** (`announced` map in `BCONFIG`). Open ids stay in the console every run and appear on Discord as one "Still open" summary line next to the next new id; on the first run of each **Monday** the digest lists them in full (grouped variants) as a weekly reminder (`REMINDER_SENT` holds the day it went out). Provider listing failures (`failingSince`) are posted once, then only in the Monday reminder until the next OK listing clears them. At most one discovery post per hour across all nodes (atomic `NOTIFY_CLAIM`, value `Y-m-d H`); a crash of the command itself is posted at most once a day (`FAILURE_CLAIM`). A failed post releases the claim and marks nothing, so the next hourly run retries; `--notify` with Discord disabled still marks announced so console-only installs do not repeat forever.

**Family labels.** `ModelFamilyClassifier` tags each pending id (`New family` / `New generation` / `New line` / `New version`) from tokenised comparison against known BMODELS ids — **label only**, never a filter. Discord groups variants under a shorter root id (`gpt-6-sol` + dated/mini snapshots → one line).

**Class rules.** `ModelDiscoveryIgnoreList::CLASS_RULES` silence classes we never sell (e.g. OpenAI `ft:` fine-tunes and moderation). They are not pending and never announced; the console shows the per-provider count. A guard test asserts no `ModelCatalog` row matches a class rule — remove the rule before we start selling that class. Live speech-to-speech (`gpt-live-1`, `gemini-3.8-live`) is a catalog row, so the old OpenAI `realtime` class rule is gone and other realtime ids can show up as pending.

**Resolve a pending id:** add it to `ModelCatalog` via the normal playbook above (then seed), **or** add an exact `provider:id` entry to `ModelDiscoveryIgnoreList` with `reason` + `decidedOn`. Obsolete exact ignore entries (gone upstream, or now in `BMODELS`) are printed to the console only. Class rules are not obsolete-scanned.

**Discord** (`--notify` + `DISCORD_WEBHOOK_URL`): posts on new pending, new failures, unannounced baselines, or the Monday reminder. A "could not check" line means the key is present but the listing request failed — not the same as no key / no listing endpoint (those stay silent).

### First run against live APIs (2026-08-19)

Six retirements were recorded, and four of them hold: Groq dropped `llama-3.3-70b-versatile` (BID 9), `llama-3.1-8b-instant` (236), `qwen/qwen3-32b` (53) and `meta-llama/llama-4-scout-17b-16e-instruct` (17 — the Groq `PIC2TEXT` default). The two xAI ones, `grok-stt` (321 — the xAI `SOUND2TEXT` default) and `grok-tts` (320), were wrong and were taken back on 2026-12-24 (below). Groq's list was 13 models then; `whisper-large-v3` and `openai/gpt-oss-*` are unaffected.

The four Groq rows were retired in `Version20260819080000` (#1513), which also added Groq Qwen 3.6 27B (324/325) as their successor (itself retired to Qwen 3.8 27B on 2026-12-24). Re-running the check after that migration reports Groq at `7/7 matched`: the retired rows are out of the active set and the freshly added successor BIDs produce no false positive.

The two xAI rows were retired in `Version20260820120000` (#1514). Because the catalog has no xAI replacement for either capability, this is the **no-successor** variant of the policy: the rows are deactivated and their `DEFAULTMODEL` bindings are **deleted** instead of repointed, which hands the capability back to the normal resolution chain rather than binding the install to a provider whose key the operator may not hold. The xAI `SOUND2TEXT` recommendation was dropped from `ProviderDefaultsService` in the same change — without that, `app:provider:apply-defaults --auto` writes the dead binding back on the next container start.

**Taken back on 2026-12-24 (#4078).** The `404` came from `GET /v1/models/grok-stt` and `GET /v1/models/grok-tts`. Those names are no model ids: they are xAI's documentation names of `POST /v1/tts` and `POST /v1/stt`, which are called without one and served the whole time (called 2026-12-23 and 2026-12-24 with a valid key: voice roster `200` with 28 voices, speech `200` as `audio/mpeg`, transcription `200` with the spoken sentence; one sentence read aloud and transcribed through `AiFacade` wrote two usage rows, $0.000960 for 64 characters and $0.000108 for 3.888 s). What changed:

- The two entries left `ModelCatalog::RETIREMENTS`, and rows 320 / 321 are active and selectable in the catalog again.
- `Version20261224110000` clears the retirement on existing installs. It writes a row only while it still holds the provider id and the retirement date 2026-08-20, wherever the row sits, and deletes the health record of such a row. See [Taking a retirement back](#taking-a-retirement-back).
- The availability check and the health monitor ask the two names at their own address (see "Blind spot of the confirm step itself" above), so the `404` of the model endpoint does not retire them again.
- The `DEFAULTMODEL` bindings the August migration deleted are not restored, and xAI has no speech recommendation in `XaiDescriptor`: an install chooses its speech model again.

### Google Imagen 4 shutdown (2026-08-17)

Google deprecated all three Imagen 4 IDs on 2026-06-15 and **hard-shut them down on 2026-08-17** (both the Gemini Developer API and Vertex). This is the same trio that was a *false alarm* on 2026-08-19 in the availability check's initial run — back then a direct GET still answered `200`. After the shutdown the direct GET answers `404`, so the two-stage check now **confirms** them Gone and the daily Discord digest lists them until they are retired.

| BID | Model | `providerId` | Successor |
| --- | ----- | ------------ | --------- |
| 115 | Imagen 4.0 | `imagen-4.0-generate-001` | `google:gemini-3.1-flash-image:text2pic` (Nano Banana 2, BID 371) |
| 230 | Imagen 4.0 Fast | `imagen-4.0-fast-generate-001` | same |
| 231 | Imagen 4.0 Ultra | `imagen-4.0-ultra-generate-001` | same |
| 190 | Nano Banana 2 preview | `gemini-3.1-flash-image-preview` | `google:gemini-3.1-flash-image:text2pic` (BID 371) |
| 228 | Nano Banana Pro preview | `nano-banana-pro-preview` | `google:gemini-3-pro-image:text2pic` (BID 372) |

Imagen 4 was retired via the registry. The preview image ids were shut down on 2026-06-25; `Version20260923190000` inserts the stable rows as active, deactivates BIDs 190 and 228, and repoints image bindings. Stable prices (1K): Nano Banana 2 $0.067/image, Nano Banana Pro $0.134/image. Google's [deprecations page](https://ai.google.dev/gemini-api/docs/deprecations) is the authority for the shutdown date.

### TrustedTokens DeepSeek V4 Flash shutdown (2026-09-08)

TrustedTokens dropped the undated `deepseek-ai/DeepSeek-V4-Flash` id. The hourly health check confirmed the model is gone against `https://trustedtokens.eu/api/billing/models` on 2026-09-08. The dated Flash-0731 snapshot was recorded as the same-family successor; that id was itself dropped on 2026-09-17 (see below), so BID 335 now points at GLM-5.3-Flash.

| BID | Model | `providerId` | Successor |
| --- | ----- | ------------ | --------- |
| 335 | DeepSeek V4 Flash | `deepseek-ai/DeepSeek-V4-Flash` | `trustedtokens:zai-org/GLM-5.3-Flash:chat` (BID 332) |

Retired via the registry (`ModelCatalog::RETIREMENTS`, no migration): the catalog row carries `active = selectable = 0` and a `RETIREMENTS` entry, and `ModelRetirementSeeder` stamps `BRETIREDON`/`BSUCCESSORID` on every install. No `DEFAULTMODEL` binding points at BID 335, so nothing is orphaned. BID 335 is not a `ProviderDefaultsService` recommendation.

### TrustedTokens DeepSeek V4 Flash 0731 and V4 Pro shutdown (2026-09-17)

TrustedTokens dropped the remaining DeepSeek V4 ids (`deepseek-ai/DeepSeek-V4-Flash-0731` and `deepseek-ai/DeepSeek-V4-Pro-0813`). The hourly health check confirmed both Gone (provider catalog 404/400) at 2026-09-17 12:16 UTC. No same-family DeepSeek V4 replacement remains on TrustedTokens; GLM-5.3-Flash matched the Flash list price at the time (0.15 / 0.30), GLM-5.3 is the remaining TrustedTokens flagship.

| BID | Model | `providerId` | Successor |
| --- | ----- | ------------ | --------- |
| 336 | DeepSeek V4 Flash 0731 | `deepseek-ai/DeepSeek-V4-Flash-0731` | `trustedtokens:zai-org/GLM-5.3-Flash:chat` (BID 332) |
| 337 | DeepSeek V4 Pro | `deepseek-ai/DeepSeek-V4-Pro-0813` | `trustedtokens:zai-org/GLM-5.3:chat` (BID 331) |

Retired via the registry (`ModelCatalog::RETIREMENTS`, no migration): the catalog rows carry `active = selectable = 0` and a `RETIREMENTS` entry, and `ModelRetirementSeeder` stamps `BRETIREDON`/`BSUCCESSORID` on every install. No `DEFAULTMODEL` binding points at BID 336 or 337, so nothing is orphaned. Neither BID is a `ProviderDefaultsService` recommendation. The health monitor skips rows that carry `BRETIREDON`, so this also stops the incident mail for these ids.

### TrustedTokens GLM-5.2 shutdown (2026-11-26)

TrustedTokens no longer serves `zai-org/GLM-5.2`. GLM-5.3 is the same family on the same provider and key, at the same list price (€1.50 / €4.50, cache €0.30), with reasoning and tools and the same 230k context window.

| BID | Model | `providerId` | Successor |
| --- | ----- | ------------ | --------- |
| 309 | GLM 5.2 | `zai-org/GLM-5.2` | `trustedtokens:zai-org/GLM-5.3:chat` (BID 331) |

Retired via the registry, no migration. `ModelRetirementSeeder` stamps `BRETIREDON`/`BSUCCESSORID` and switches the row off on deploy. A stored binding (a user's or the platform's `DEFAULTMODEL`, a task prompt's pinned model, an "Again" pick) follows `BSUCCESSORID` to GLM-5.3, so existing chats keep working without a settings change. The TrustedTokens provider defaults (`CHAT`, `TOOLS`, `ANALYZE`) and the provider's fallback chat model moved to GLM-5.3.

### Claude Haiku 4.5 replaced by Claude Haiku 5.5 (2026-11-27)

Claude Haiku 5.5 is the current small Anthropic model: $0.10 / $0.50 per 1M (Haiku 4.5 was $1 / $5), 1M context, 128K output, adaptive thinking and tools. Prompts over 100K input tokens (cache reads and writes included) bill at $0.50 / $2.50, cache reads $0.05, through `CONTEXT_PRICING`.

| BID | Model | `providerId` | Successor |
| --- | ----- | ------------ | --------- |
| 162 | Claude Haiku 4.5 | `claude-haiku-4-5-20251001` | `anthropic:claude-haiku-5-5:chat` (BID 448) |
| 235 | Claude Haiku 4.5 (Vision) | `claude-haiku-4-5-20251001` | `anthropic:claude-haiku-5-5:pic2text` (BID 449) |

Retired via the registry, no migration. Claude 3 Haiku (BID 92) now points straight at Haiku 5.5. The Anthropic provider defaults (`SORT`, `PLAN`, `SUMMARIZE`) moved to Haiku 5.5. Omitting `thinking` runs adaptive thinking on this model, so reasoning off sends `thinking.type: disabled`; a classifier or vision call with a small `max_tokens` would otherwise spend it on thinking. Effort is low, medium, high, xhigh or max; `disabled` is a 400 next to xhigh or max, so a chosen xhigh or max keeps adaptive thinking. Anthropic still serves Haiku 4.5 (retirement not before 2026-10-15); the catalog retires it because Haiku 5.5 is the same tier at a tenth of the price.

### OpenAI deprecation notice (2026-10-02, shutdown 2027-04-01)

OpenAI announced by email on 2026-10-02 that `gpt-5.4-nano`, `gpt-5.1` and `gpt-5.3-codex` stop being served on **2027-04-01**. Only `gpt-5.4-nano` was ever in the catalog; `gpt-5.1` and `gpt-5.3-codex` have no `BMODELS` row (the retired BIDs 193/194 are `gpt-5.3`, a different id).

| BID | Model | `providerId` | Successor |
| --- | ----- | ------------ | --------- |
| 234 | GPT-5.4 nano | `gpt-5.4-nano` | `openai:gpt-6-luna:chat` (GPT-6 Luna, BID 377; was GPT-5.6 Luna until 2026-11-27) |

**Retired ahead of the shutdown, on purpose.** Neither detector sees an announced deprecation: `app:models:check-availability` reports a model only once the provider stops serving it, and OpenAI's `/v1/models` carries no deprecation date. Waiting for the check means users hit the failure first on 2027-04-01. The provider's notice (mail or [deprecations page](https://developers.openai.com/api/docs/deprecations)) is the only early signal, so a notice is retired by hand on the day it arrives.

GPT-5.6 Luna is the suggested successor `app:models:check-availability` would print for BID 234 and the same price tier ($0.20 in both, $1.20 vs $1.25 out) on the same Responses API, with vision on top. Retired via the registry, no migration. No shipped `DEFAULTMODEL` binding or `ProviderDefaultsService` recommendation names BID 234; any binding an operator or user stored (`DEFAULTMODEL`, a widget's `aiModelId`, a prompt's `aiModel`) follows `BSUCCESSORID` to Luna at resolution time.

### OpenAI image model shutdowns (2026-10-23 / 2026-12-01)

The OpenAI image guide ([image prompting](https://developers.openai.com/api/docs/guides/image-prompting), model reference) states that `gpt-image-1` is scheduled to shut down on **2026-10-23** and `gpt-image-1.5` on **2026-12-01**. Both were active and selectable catalog rows, so every binding to them would have failed with a provider error after those dates (#2413).

| BID | Model | `providerId` | Successor |
| --- | ----- | ------------ | --------- |
| 29 | gpt-image-1 | `gpt-image-1` | `openai:gpt-image-2.5-flare:text2pic` (GPT Image 2.5 Flare, BID 348) |
| 151 | gpt-image-1.5 | `gpt-image-1.5` | `openai:gpt-image-2.5-flare:text2pic` (GPT Image 2.5 Flare, BID 348) |

**Retired ahead of the shutdown**, for the same reason as BID 234: the availability check only reports a model once OpenAI stops serving it. Flare is the same provider and key on the same Responses API edit path, ranks above both on the public image-edit boards (LMArena image edit 2026-10-06: Flare 1481, `gpt-image-1.5` 1370, `gpt-image-1` 1139) and is cheaper per image (`quality_prices.high` 1024²: $0.05268 vs $0.133 / $0.167). Retired via the registry, no migration: `ModelRetirementSeeder` stamps `BRETIREDON`/`BSUCCESSORID` and switches both rows off on deploy, and any stored binding (`DEFAULTMODEL`, a task prompt's pinned `aiModel`, an "Again" pick in chat, an explicit `modelId` on the media API) follows `BSUCCESSORID` to Flare at resolution time (`ModelConfigService::replacementForRetiredModel()`). When neither the successor nor any capability default can serve, the request is refused instead of reaching the shut-down id. No shipped `DEFAULTMODEL` binding or `ProviderDefaultsService` recommendation names either BID. The edit path's fallback model id in `OpenAIProvider` moved to `gpt-image-2.5-flare`.

### OpenAI deprecations page (read 2026-11-27)

OpenAI's [deprecations page](https://developers.openai.com/api/docs/deprecations) lists four catalog models as deprecated: `gpt-4o-mini` (shutdown **2027-01-14**), `tts-1` and `tts-1-hd` (**2027-01-06**) and `whisper-1` (**2027-02-26**).

| BID | Model | `providerId` | Successor |
| --- | ----- | ------------ | --------- |
| 73 | gpt-4o-mini | `gpt-4o-mini` | `openai:gpt-6-luna:chat` (GPT-6 Luna, BID 377) |
| 82 | whisper-1 | `whisper-1` | `openai:gpt-transcribe:sound2text` (GPT Transcribe, BID 454) |
| 41 | tts-1 with Nova | `tts-1` | `google:gemini-3.8-flash-tts:text2sound` (BID 451) |

### OpenAI chat models below GPT-6 (2026-11-27)

The GPT-6 family covers every tier the GPT-5.4, 5.5 and 5.6 rows served, at a lower price, on the same provider, key and Responses API. OpenAI still serves the older ids, so they were retired by decision, not by a notice. Chat and vision rows retire together.

| BID | Model | `providerId` | Successor |
| --- | ----- | ------------ | --------- |
| 180 / 181 | GPT-5.4 | `gpt-5.4` | `openai:gpt-6.2-sol` (GPT-6.2 Sol) |
| 204 / 205 | GPT-5.5 | `gpt-5.5` | `openai:gpt-6.2-sol` (GPT-6.2 Sol) |
| 206 / 207 | GPT-5.5 Pro | `gpt-5.5-pro` | `openai:gpt-6.2-astra` (GPT-6.2 Astra) |
| 251 / 252 | GPT-5.6 Sol | `gpt-5.6-sol` | `openai:gpt-6.2-sol` (GPT-6.2 Sol) |
| 253 / 254 | GPT-5.6 Terra | `gpt-5.6-terra` | `openai:gpt-6.1-terra` (GPT-6.1 Terra) |
| 255 / 256 | GPT-5.6 Luna | `gpt-5.6-luna` | `openai:gpt-6-luna` (GPT-6 Luna) |
| 232 / 233 | GPT-5.4 mini | `gpt-5.4-mini` | `openai:gpt-6.1-terra` (GPT-6.1 Terra) |

Retired via the registry, no migration. Older registry entries whose successor was one of these rows (`gpt-5.3`, `gpt-4.1`, `gpt-5`, `gpt-5.2`, `gpt-5-mini`, `gpt-5.4-nano`) now point at the GPT-6 successor directly. The OpenAI provider defaults moved to GPT-6.2 Sol (`CHAT`, `TOOLS`, `ANALYZE`, `PIC2TEXT`) and GPT-6.1 Terra (`SORT`, `PLAN`, `SUMMARIZE`), the image tool's mainline wrapper to GPT-6.1 Terra, and the OpenAI model mix to GPT-6.2 Astra, GPT-6 Astra, GPT-6.2 Sol, GPT-6.1 Sol. Their long-context tiers left `CONTEXT_PRICING`.
| 83 | tts-1-hd | `tts-1-hd` | `google:gemini-3.8-flash-tts:text2sound` (BID 451) |

Retired ahead of each shutdown, for the same reason as BID 234, via the registry, no migration. GPT-6 Luna and GPT Transcribe are the replacements OpenAI names. OpenAI has no `/v1/audio/speech` model left: its suggested `tts-1` replacement, `gpt-realtime-2.1-mini`, speaks only over the Realtime API. The two TTS rows therefore follow the shipped `TEXT2SOUND` default, which needs a Google key. The OpenAI provider default `SOUND2TEXT` moved to GPT Transcribe, the OpenAI speed-config mix no longer sets a sound model, and `OpenAISpeech` no longer falls back to `whisper-1` or `tts-1`.

GPT Transcribe answers in `json` only (no `verbose_json`, so no segments) and reports the audio length as a `usage` object of type `duration`. `OpenAISpeech::transcribe()` therefore posts the multipart request itself instead of through the SDK, which drops `usage` and `languages`, and bills from `usage.seconds`. If OpenAI ever reports token usage instead, the duration is 0, and `TranscriptionUsageRecorder` logs the unbilled call instead of hiding it.

The retired OpenAI rows (BIDs 29, 41, 73, 82, 83, 151 and 234) left the catalog. Their `RETIREMENTS` entries stay, and existing installs keep the switched-off database rows.

### Gemini 2.5 Pro and 2.5 Flash (redirect 2026-12-01)

Google's [deprecations page](https://ai.google.dev/gemini-api/docs/deprecations) (read 2026-11-03) deprecates `gemini-2.5-pro` and `gemini-2.5-flash`. They are no longer selectable in AI Studio. On **2026-12-01** API requests to `gemini-2.5-pro` route to `gemini-3.8-flash`, and requests to `gemini-2.5-flash` route to `gemini-3.5-flash-lite`, billed at the replacement's rates. `gemini-2.5-flash-lite`, the image models and the TTS preview are not this notice.

| BID | Model | `providerId` | Successor |
| --- | ----- | ------------ | --------- |
| 61 | Gemini 2.5 Pro | `gemini-2.5-pro` | `google:gemini-3.8-flash:chat` (BID 350) |
| 65 | Gemini 2.5 Pro (Vision) | `gemini-2.5-pro` | `google:gemini-3.8-flash:pic2text` (BID 351) |
| 170 | Gemini 2.5 Flash | `gemini-2.5-flash` | `google:gemini-3.5-flash-lite:chat` (BID 356) |
| 171 | Gemini 2.5 Flash (Vision) | `gemini-2.5-flash` | `google:gemini-3.5-flash-lite:pic2text` (BID 357) |

Retired ahead of the redirect, via the registry, no migration. A stored binding follows `BSUCCESSORID`. The long-context tier for `gemini-2.5-pro` left `CONTEXT_PRICING` with the last live row. A request that already ran keeps the cost stored on its usage row; new requests follow the successor. The image-comparison fallback in `GoogleVision` moved to `gemini-3.8-flash`.

### Gemini 4 Argon (redirect 2026-12-15)

Google deprecated `gemini-4-argon` by mail on 2026-12-02 and on its [deprecations page](https://aistudio.google.com/docs/deprecations#gemini-4-models). From **2026-12-15** it is no longer selectable in AI Studio, and every API request to `gemini-4-argon` routes to `gemini-4-carbon`, billed at Carbon's rates. Both share the request schema, the 1M context, 65,536 output tokens, thinking levels low / medium / high, the tools and the $4 / $20 price (cache $0.20). Carbon can spend more thinking tokens per turn; Google names Gemini 4 Neon for faster, cheaper turns.

| BID | Model | `providerId` | Successor |
| --- | ----- | ------------ | --------- |
| 400 | Gemini 4 Argon | `gemini-4-argon` | `google:gemini-4-carbon:chat` (BID 433) |
| 401 | Gemini 4 Argon (Vision) | `gemini-4-argon` | `google:gemini-4-carbon:pic2text` (BID 434) |

Retired ahead of the redirect, via the registry, no migration. A stored binding follows `BSUCCESSORID`, so a chat that ran on Argon keeps working on Carbon without a settings change, and nobody sees Carbon answers under the Argon name. The Argon price step left `ScheduledPriceSteps`, because a step needs a live row. The retired rows carry the standard price in force since 2026-12-01 ($4 / $20, cache $0.20), so the seeder writes that price, and a request that still reaches Argon is billed at the price Google charges.

### LLMTR Trendyol Asure 12B shutdown (2026-11-30)

LLMTR retired `llmtr/trendyol-asure-12b` on 2026-11-30. The retirement rests on three things LLMTR publishes, all read on 2026-12-10:

- Its [model page](https://llmtr.com/docs/en/gateway/llmtr-trendyol/) states the date, that requests answer `410 model_retired` and are not routed to another model, and that the model "has no direct successor".
- `GET https://llmtr.com/v1/models` lists 429 ids, 10 of them under `llmtr/`, and this one is not among them.
- `GET https://llmtr.com/v1/models/llmtr/trendyol-asure-12b` answers `404`; the same call for `llmtr/gemma-4` and `llmtr/qwen3-8-27b` answers `200`.

The `410` on the chat endpoint is LLMTR's statement. It was not measured.

| BID | Model | `providerId` | Successor |
| --- | ----- | ------------ | --------- |
| 444 | Trendyol Asure 12B | `llmtr/trendyol-asure-12b` | `llmtr:llmtr/gemma-4:chat` (BID 441) |

Retired via the registry, no migration. `ModelRetirementSeeder` stamps `BRETIREDON`/`BSUCCESSORID` and switches the row off on deploy. LLMTR names no direct successor and points to its active catalog. Gemma 4 is the closest catalog row on the same key: hosted in Turkey, reads images, 128K context against 40K, and at $2 / $5 the lowest LLMTR chat price in the catalog. Muse Glimmer 30B costs the same, but its reasoning stays on. A stored binding follows `BSUCCESSORID`, so a chat that ran on Asure keeps working and stays in Turkey, at 20 times the input and 10 times the output price (Asure was $0.10 / $0.50). Without a successor the binding would fall to the capability default, which can cost more still or run outside Turkey. LLMTR also lists smaller text-only models under `llmtr/` at $1 / $3 (`llmtr/qwen3-5-4b`, `llmtr/nanbeige4-2-3b`); they are not in the catalog. No `LlmtrProvider` default named the retired model. The key help text (provider descriptor and the five `admin.json` locales), `backend/.env.example` and `docs/CONFIGURATION.md` no longer list it.

### Provider deprecation notices: Groq, Mistral, OpenAI, Perplexity (2026-12-24)

Four providers list models as deprecated that they still serve, so `app:models:check-availability` reports nothing. Each notice was read on its provider page on 2026-12-24 and is retired by hand (#4030).

| BID | Model | `providerId` | Provider statement | Source | Successor |
| --- | ----- | ------------ | ------------------ | ------ | --------- |
| 324 | Groq Qwen 3.6 27B | `qwen/qwen3.6-27b` | deprecated in favor of `qwen/qwen3.8-27b`, shutdown date 2026-09-14 for the free and developer tier | [deprecations](https://console.groq.com/docs/deprecations) | `groq:qwen/qwen3.8-27b:chat` (BID 483, new) |
| 325 | Groq Qwen 3.6 27B Vision | `qwen/qwen3.6-27b` | same | same | `groq:qwen/qwen3.8-27b:pic2text` (BID 484, new) |
| 244 | Mistral Medium 3.5 | `mistral-medium-latest` | deprecation 2026-10-31, retirement 2027-04-30, alternative Mistral Large 4 | [models, "Deprecated & retired models"](https://docs.mistral.ai/models) | `mistral:mistral-large-4:chat` (BID 387) |
| 248 | Medium 3.5 (Vision) | `mistral-medium-latest` | same | same | `mistral:mistral-large-4:pic2text` (BID 388) |
| 245 | Mistral Large 3 | `mistral-large-2512` | same dates, alternative Mistral Large 4 | same | `mistral:mistral-large-4:chat` (BID 387) |
| 246 | Voxtral Mini Transcribe (2) | `voxtral-mini-latest` | same dates, alternative Voxtral Mini Transcribe 3 | same | `mistral:voxtral-mini-transcribe-3-0:sound2text` (BID 485, new) |
| 247 | Voxtral TTS | `voxtral-mini-tts-2603` | same dates, alternative Voxtral Mini TTS 3 | same | `mistral:voxtral-mini-tts-3-0:text2sound` (BID 486, new) |
| 389 | GPT-Live | `gpt-live-1` | deprecated, notice 2026-12-01, shutdown 2027-06-01, replacement `gpt-live-1.1` | [deprecations](https://developers.openai.com/api/docs/deprecations) | `openai:gpt-live-1.1:voice2voice` (BID 459) |
| 342 | Perplexity Sonar | `sonar` | support for Sonar Chat Completions ended on 2026-09-27 | [migrate from Sonar](https://docs.perplexity.ai/docs/agent-api/migrate-from-sonar/overview) | none |
| 343 | Perplexity Sonar Pro | `sonar-pro` | same | same | none |

Retired via the registry, no migration. `ModelRetirementSeeder` stamps `BRETIREDON`/`BSUCCESSORID` and switches the rows off on deploy, and a stored binding follows `BSUCCESSORID`. `retiredOn` is the provider's date where that date has passed (Groq, Perplexity) and the day of this change where the shutdown is still ahead (Mistral, OpenAI).

**Groq.** `GET /openai/v1/models` still lists both ids on 2026-12-24, and a request to `qwen/qwen3.6-27b` was still answered. Qwen 3.8 27B is Preview like its predecessor, with the same 131,072 context, 16,384 output tokens, image input (3 images, 20 MB) and tool use, at **$0.80 / $4.00** per 1M tokens against $0.60 / $3.00 ([model page](https://console.groq.com/docs/model/qwen/qwen3.8-27b)). A chat request with `reasoning_format: hidden` and an image request were answered on the same day. The vision row is the shipped `PIC2TEXT` default (`DefaultModelConfigSeeder`), the Groq provider's `PIC2TEXT` recommendation and `GroqProvider::DEFAULT_VISION_MODEL`, and retirement entry 17 (Llama 4 Scout) now ends on it.

**Mistral.** Mistral names Large 4 as the alternative for both Medium 3.5 and Large 3. It is not an equal swap: Large 4 always reasons, and at $0.70 / $2.10 it costs less than Medium 3.5 ($1.50 / $7.50) and more than Large 3 ($0.50 / $1.50). After the retirement a request to a retired id either fails or is answered by the alternative and billed at its price ([model lifecycle](https://docs.mistral.ai/inference/model-lifecycle)). `GET /v1/models` carries a `deprecation` of 2027-02-28 for `voxtral-mini-latest` and `voxtral-mini-tts-2603` and none for the two chat models; the dates in the table are the documentation's. The Mistral provider's recommendations (`MistralDescriptor`) moved to Large 4 and Voxtral Mini Transcribe 3, and so did the provider's own fallback ids and the Europe preset in `modelMixes.ts`.

The Voxtral 3 rows use the pinned ids `voxtral-mini-transcribe-3-0` and `voxtral-mini-tts-3-0` ([Transcribe 3](https://docs.mistral.ai/models/voxtral-mini-transcribe-3-0), [TTS 3](https://docs.mistral.ai/models/voxtral-mini-tts-3-0); `voxtral-mini-transcribe-3` and `voxtral-mini-tts-3` are aliases). Both ids are in `GET /v1/models`, and both answered a request in the shape `MistralProvider` sends. Transcription costs **$0.0035 per minute** against $0.003, speech **$13 per 1M characters** against $16. Voxtral 3.1 (`-3-1` ids, Public Preview since 2026-12-21) has no row.

**OpenAI.** GPT-Live 1.1 runs on the same Live sessions endpoint at the same per-minute price, and it already is the shipped `VOICE_LIVE` default.

**Perplexity.** Synchronous and streaming Sonar requests are still answered, reformulated as Agent API requests, but the [pricing page](https://docs.perplexity.ai/docs/getting-started/pricing) names no price for them any more, so the rows (1.00 / 1.00 and 3.00 / 15.00 per 1M) cannot be checked against a published rate. They retire without a successor: the catalog has no other Perplexity chat row, and an Agent API row needs its own issue. The consequences in code:

- `PerplexityProvider` recommends no model (`defaults: null`) and its key no longer counts as a chat key (`servesChat: false`): saving it does not leave the demo and offers no "apply defaults". The key card stays, because the same key serves the Perplexity web search.
- `PerplexityAdapter` returns search results only. It reads no model binding and calls no chat model.
- A stored binding to a Sonar row falls to the capability default.

**Not retired, price unverified.** TheHive image rows (130–134), the Higgsfield rows and Cohere `rerank-v3.5` (346) stay as they are: no deprecation notice was found, and the price is not on a public page. A price the provider shows only after sign-in (an invoice, Higgsfield's estimate endpoint) counts as evidence; record it here with the read date and the source "account".

### TrustedTokens Qwen3.6 35B shutdown (2026-12-28)

TrustedTokens no longer serves `Qwen/Qwen3.6-35B-A3B-FP8`. A dry run of the price sync, which reads the provider's own list, named both rows as missing from it, and a check with a valid key confirmed it on 2026-12-28: `GET /v1/models` lists 17 models without it, and a chat request to it gets HTTP 400 ("could not auto resolve a provider for the request"), the same answer as a request to a made-up id. GLM-5.3-Flash answered HTTP 200 with the same key in the same run.

| BID | Model | `providerId` | Successor |
| --- | ----- | ------------ | --------- |
| 310 | Qwen3.6 35B | `Qwen/Qwen3.6-35B-A3B-FP8` | `trustedtokens:zai-org/GLM-5.3-Flash:chat` (BID 332) |
| 311 | Qwen3.6 35B (Vision) | `Qwen/Qwen3.6-35B-A3B-FP8` | `trustedtokens:zai-org/GLM-5.3-Flash:pic2text` (BID 333) |

GLM-5.3-Flash takes images, reasons and calls tools like its predecessor, and the public list marks it `stable`. It costs €0.30 / €0.60 (cache €0.06) per 1M tokens against €0.25 / €1.50 (cache €0.05): input is a fifth dearer, output costs less than half. The two Qwen models on the list have no row: `Qwen/Qwen4-35B-A3B-FP8` has the price of the old model but is marked `experimental` ("may change or be retired without prior notice", [home page](https://trustedtokens.eu/)), and `Qwen/Qwen3.8-27B` is `stable` but costs €0.40 / €2.70. `app:models:check-availability` suggests GPT OSS 120B for BID 310; that model takes no images.

GLM-5.3-Flash thinks by default, and thinking counts against the output cap of an image call. Measured on 2026-12-28 at the default level it spent 0 to 31 tokens on it: a page of 58 text lines came back whole within the 2,048-token cap (1,402 tokens), and a short subject line within 150. `TrustedTokensProvider` therefore sends no reasoning level for images.

Retired via the registry, no migration: a stored binding follows `BSUCCESSORID`. The TrustedTokens `PIC2TEXT` recommendation and `TrustedTokensProvider::DEFAULT_VISION_MODEL` moved to GLM-5.3-Flash.

## Maintenance links

**Official provider price pages** (use these first — step 2 of the playbook):

- Anthropic: https://www.anthropic.com/pricing#api
- OpenAI: https://openai.com/api/pricing/ · gpt-image: https://platform.openai.com/docs/pricing
- Google (Gemini/Veo): https://ai.google.dev/gemini-api/docs/pricing
- Groq: https://groq.com/pricing
- Mistral (**API tab**, not consumer): https://mistral.ai/pricing/api/
- Cloudflare Workers AI: https://developers.cloudflare.com/workers-ai/platform/pricing/
- TheHive: no public price page since 2026-12-24 (https://thehive.ai/pricing redirects to https://deploy.com/pricing, which lists no image generation model); the account's dashboard is the source
- Higgsfield (dashboard only — no public table): https://cloud.higgsfield.ai/ · docs https://docs.higgsfield.ai/
- loopling (JSON catalog, `pricing.usd_payg_per_second`): https://loopling.ai/v1/models
- DeepInfra (Kimi partner we pin): https://deepinfra.com/pricing
- Kimi direct: https://platform.kimi.ai/docs/pricing/chat
- Jina (JSON catalog, `pricing.prompt` is USD per token — multiply by 1e6): https://api.jina.ai/v1/models · marketing page https://jina.ai/reranker/
- TrustedTokens (JSON catalog, EUR per token; the rendered list is https://trustedtokens.eu/models): https://trustedtokens.eu/api/public/models · docs https://trustedtokens.eu/docs/
- A2Agent (models page; `GET /v1/models` is key-gated and answers `401`; not in LiteLLM): https://a2agent.me/models · https://a2agent.me/pricing
- Scaleway (EUR before tax): https://www.scaleway.com/en/pricing/model-as-a-service/
- LLMTR (JSON catalog, `pricing.*` is USD per token — multiply by 1e6): https://llmtr.com/v1/models
- TensorX (the JSON catalog `/v1/models` is key-gated and answers `401`): https://tensorx.ai/pricing
- Hetzner (EUR excl. VAT): https://www.hetzner.com/ai/inference-api
- xAI: https://docs.grok.com/developers/pricing · models https://docs.grok.com/developers/models · release notes https://docs.grok.com/developers/release-notes (`docs.x.ai` redirects to these)
- Cerebras: https://inference-docs.cerebras.ai/models/overview · caching https://inference-docs.cerebras.ai/capabilities/prompt-caching

**Tooling / cross-checks:**

- LiteLLM price DB (used by `app:sync-model-prices`): https://github.com/BerriAI/litellm/blob/main/model_prices_and_context_window.json
- HF inference partners: https://huggingface.co/inference/get-started
- HF provider routing policy (`auto`=`:fastest`, `:cheapest`, `:preferred`): https://huggingface.co/docs/inference-providers/en/index
- Per-model HF providers + price: `https://huggingface.co/<org>/<model>` → right sidebar
- Cross-provider price compare (trackers, cross-check only): https://inferencehub.org/ · https://artificialanalysis.ai/models · https://tokencost.app/

## NOT covered by LiteLLM sync — check manually against provider pages

Per-provider blocks in `ModelCatalog.php`. Status:

| Provider | Status | Source |
| -------- | ------ | ------ |
| Kimi/HuggingFace | ✅ done — pinned DeepInfra (see above); K2.5 and K2.7 Code retired 2026-12-10; standard billing tier requested since 2026-12-10; K2.6 and K3 prices verified 2026-12-22 (cached-input rates added); K3.1 Pro `:together` lowered to the charged $1.00 / $5.00 on 2027-01-02 | https://router.huggingface.co/v1/models · deepinfra.com · https://api.deepinfra.com/models/moonshotai/Kimi-K2.6 · https://api.deepinfra.com/models/moonshotai/Kimi-K3 |
| **TheHive** | ⚠️ NOT publicly verifiable since 2026-12-24 — the values of 2026-07-13 are kept as approximate, see below | dashboard only (https://thehive.ai/pricing redirects to https://deploy.com/pricing, which lists no image generation model) |
| Higgsfield | ⚠️ NOT publicly verifiable — see below | dashboard only |
| **loopling** | ✅ verified 2026-12-23; a finished clip is billed at the charged amount (`usd_payg_charged`), the row is the estimate | https://loopling.ai/v1/models |
| **Mistral** | ✅ verified 2026-12-24 (every active row; cached-input rates added 2026-09-24) | https://docs.mistral.ai/inference/pricing (https://mistral.ai/pricing/api/ redirects to it) |
| **Cloudflare** | ✅ verified 2026-12-24 — all correct | https://developers.cloudflare.com/workers-ai/platform/pricing/ |
| **TrustedTokens** | ✅ prices verified 2026-12-09 (EUR list converted to USD at 1.1165; GLM-5.3-Flash raised to the published rate) | https://trustedtokens.eu/api/public/models |
| **A2Agent** | ✅ verified 2026-12-24 (public group rate: the page's "what your key pays" figure; all six rows lowered from the vendor's own price) | https://a2agent.me/models · the key's `GET /v1/usage` |
| **Meta** | ✅ verified 2026-12-24 (Spark, Wonder, Image, Voice Transcribe) | https://dev.meta.ai/docs/pricing-rate-limits · https://dev.meta.ai/docs/models |
| **Cerebras** | ✅ verified 2026-12-24 (pay-as-you-go; matches LiteLLM) | https://inference-docs.cerebras.ai/models/overview |
| **xAI Grok Imagine + voice** | ✅ verified 2026-12-24 in the rendered page (chat rows are synced and were compared too); Grok Imagine Image Pro (318) lowered 2026-12-24; Grok TTS (320) and Grok STT (321) back 2026-12-24 | https://docs.grok.com/developers/pricing ("Last updated December 17, 2026"; `docs.x.ai` redirects to it) · https://docs.grok.com/developers/migration/imagine-image-quality-nov-2 |
| **Scaleway** | ✅ verified 2026-12-22 (EUR list converted to USD at 1.1165), except BIDs 428 / 429: the page no longer lists `deepseek-v4.1-flash-1017`, only `deepseek-v4.1-flash-1214` at the same price | https://www.scaleway.com/en/pricing/model-as-a-service/ |
| **LLMTR** | ✅ verified 2026-12-22 (BIDs 441, 442, 443, 445; BID 444 is retired) | https://llmtr.com/v1/models |
| **TensorX** | ✅ verified 2026-12-22 (the page rounds the cached rate of GLM 5.3 to $0.44; the row keeps $0.4375 from the JSON catalog) | https://tensorx.ai/pricing |
| **Hetzner** | ✅ verified 2026-12-22 (EUR list converted to USD at 1.1165) | https://www.hetzner.com/ai/inference-api |
| OpenRouter | n/a — billed at the charged amount, see below | — |
| OpenAICompatible / Compatible | n/a — the operator's own endpoint, no price authored | — |
| Ollama | n/a — runs on the operator's own hardware; BIDs 79, 172 and 221 author a flat price that no provider page backs | — |
| Whisper / Piper / Triton | n/a — free/local | — |

### OpenRouter (billed at the charged amount since 2026-12-10)

OpenRouter picks the host per request, and hosts differ in price, so no list
price is the price of a call. Each answer names what OpenRouter charged in US
dollars (`usage.cost`). `OpenRouter\ChargedCostTap` reads it off the wire,
because the OpenAI PHP client keeps only the token counts, and the provider
returns it as `provider_cost` in the call's usage. `ProviderReportedCost::settle()`
makes it the raw cost of the usage row (`BUSELOG.BCOST`), in
`RateLimitService::recordUsage()` and in the meter's preview; the markup
applies on top as for every provider.

- `BPRICE_SNAPSHOT.cost_source` is `provider` for such a row, and
  `catalog_cost` keeps what the row's price would have been.
- An answer that names no amount, or zero for a call that spent tokens, is
  billed at the row's price and marked `cost_source: catalog`. A call is never
  stored as free by mistake.
- A call made with the user's own key stays at zero, as for every provider.
- The fee the installation pays when it buys OpenRouter credit by card
  (5.5 %, at least $0.80, in OpenRouter's FAQ on 2026-12-16) is in neither the
  price nor `usage.cost`. `BILLING.PROVIDER_FEE_PERCENT` (`{"openrouter":5.5}`)
  adds it to the cost of every OpenRouter call, the reported amount included;
  the snapshot then names it (`provider_fee_percent`) and keeps the amount as
  reported (`reported_cost`). `catalog_cost` then holds the fee as well, so
  compare it with the cost, not with `reported_cost`. A call without a model
  row has no service to look the fee up by and is billed without it. Without
  the setting, the default markup of 2.5 % does not cover the fee.
- The catalog price (`priceIn` / `priceOut`) is the estimate before the call
  and the fallback. Keep it at the highest price any zero-retention host lists
  (`GET https://openrouter.ai/api/v1/endpoints/zdr`), so the fallback never
  bills below what the call cost. The LiteLLM sync skips these rows
  (`ProviderPricing::none()`): LiteLLM prices the upstream lab, not the host.
- The Anthropic-compatible Messages gateway reports tokens only, so a call
  through it is billed at the row's price.

To check a row: `SELECT BCOST, BPRICE_SNAPSHOT FROM BUSELOG WHERE BPROVIDER = 'openrouter' ORDER BY BID DESC LIMIT 5;`
and compare `BCOST` with the generation's cost on the OpenRouter activity page.

### xAI / Grok (verified 2026-12-24; Grok 4.6 rows added 2026-08-20; Grok 4.7 rows added 2026-09-23; Grok TTS and Grok STT back 2026-12-24)

OpenAI-compatible chat/vision at `https://api.x.ai/v1`, plus the Grok Imagine media endpoints and the voice endpoints (`/v1/tts`, `/v1/stt` — note: NOT OpenAI's `/v1/audio/*`). Catalog stores **USD per 1M tokens** for the token rows; cache-read rates live in `json.cache_read_price_per_1M`.

| BID | Model | Catalog in/out | Official (cache) | Long context (> 200k) | Context |
| --- | ----- | -------------- | ---------------- | --------------------- | ------- |
| 367 / 368 | `grok-4.7` (chat + vision) | $2.00 / $6.00 | $2.00 / $6.00 (cache $0.50) | $4.00 / $12.00 (cache $1.00) | 500k |
| 326 / 327 | `grok-4.6` (chat + vision) | $2.00 / $6.00 | $2.00 / $6.00 (cache $0.50) | $4.00 / $12.00 (cache $1.00) | 500k |
| 313 / 315 | `grok-4.5` (chat + vision) | $2.00 / $6.00 | $2.00 / $6.00 (cache $0.30) | $4.00 / $12.00 (cache $0.60) | 500k |
| 316 | `grok-imagine-image` | — / $0.02 per image | $0.02 (1k and 2k identical) | n/a | n/a |
| 317 | `grok-imagine-video` | — / $0.07 per second | 480p $0.05 · 720p $0.07 | n/a | 1–15 s |
| 318 | `grok-imagine-image-quality` | — / $0.04 per image | 1k $0.04 · 2k $0.06 (served by `grok-imagine-image-2.0`, quality `low`) | n/a | n/a |
| 319 | `grok-imagine-video-1.5` | — / $0.14 per second | 480p $0.08 · 720p $0.14 · 1080p $0.25 | n/a | 1–15 s |
| 320 | `grok-tts` | $0.000015 per character | $15.00 / 1M characters | n/a | max 15,000 chars |
| 321 | `grok-stt` | $0.10 per hour | $0.10/hr (REST) · $0.20/hr (streaming) | n/a | max 500 MB |

Every row of this table was read on 2026-12-24 in the **rendered** [pricing page](https://docs.grok.com/developers/pricing) ("Last updated December 17, 2026") and matches the catalog, the cached rates of both tiers and the resolution prices of the two video rows included. `app:sync-model-prices --dry-run` reported no drift the same day (0 updated, 0 cache or tier drift).

The **> 200k long-context tier doubles the whole request**, so it lives in `ModelCatalog::CONTEXT_PRICING` (keyed by `providerId`, which covers the chat and the vision row at once) rather than in the model rows. xAI's table names the tier `>= 200k`, and `CostCalculationService` compares `>`: a prompt of exactly 200,000 tokens is billed at the base rate. One token count, left as it is.

**On the page without a catalog row (2026-12-24):** `grok-imagine-video-1.5-lite` (480p $0.02, 720p $0.03, 1080p $0.14 per second) and `grok-imagine-image-2.0` under its own id (Low: 1K $0.04, 1.5K $0.05, 2K $0.06; Medium: 1K $0.06, 1.5K $0.07, 2K $0.08; $0.01 per input image). `grok-imagine-image` bills $0.002 per input image, which no request of ours sends. Streaming transcription is $0.20 per hour and redaction adds $0.05 per hour; neither is sent.

`priceIn` is deliberately **0** on both Imagine rows. `RateLimitService` sets `inputQuantity` to the clip length in the `per_second` path and to 0 in the `per_image` path, so any non-zero input price would be billed a second time per second of video.

**Known deviations and limits — read before "fixing" a number:**

- **The cache-read price differs per model:** $0.30/1M on `grok-4.5`, $0.50/1M on `grok-4.6`. LiteLLM reports the same two values (read 2026-12-22; it used to say $0.50 for `grok-4.5`).
- **Cached tokens ARE doubled in the long-context tier** (fixed 2026-09-04). `CONTEXT_PRICING` used to override only `price_in`/`price_out`, so above 200k prompt tokens cache reads stayed at the base rate ($0.30 on `grok-4.5` instead of xAI's $0.60) — a small undercharge. The `cache_price_in_above` key now carries the tiered rate.
- **`grok-imagine-image-quality` (BID 318) is a retired id that still answers.** xAI retired it on 2026-11-02 (notice 2026-09-02). Requests keep resolving and are served by `grok-imagine-image-2.0` with `quality: "low"`, billed at **$0.04 per 1K image and $0.06 per 2K image** ([migration guide](https://docs.grok.com/developers/migration/imagine-image-quality-nov-2), read 2026-12-24; two images of 2026-12-09 reported `usage.cost_in_usd_ticks` 400000000 and 600000000, and 1e10 ticks are 1 USD). The row stays on the redirecting id and was lowered from $0.05 / $0.07 on 2026-12-24 (#4029): `priceOut`, `mode_prices.output_cost_per_image` and `resolution_prices` in the catalog, and `Version20261224100000` for existing installs. The id is no longer on the [pricing page](https://docs.grok.com/developers/pricing), which lists `grok-imagine-image-2.0` at $0.04 per image; the 2K rate is on the migration guide. There is no row for `grok-imagine-image-2.0` itself with its other quality tiers.
- **No pic2pic / image editing and no video editing or extension.** xAI bills input media separately ($0.002 per input image, $0.01 per input video second) and the `per_image` cost path pins `inputQuantity` to 0, so those inputs could not be attributed. `XaiProvider::generateImage()` therefore never forwards input images to xAI, and `createVariations()` throws. As long as only `text2pic` and `text2vid` are offered, billing is exact.
- **Read the Imagine table in the rendered page, never the "View as Markdown" export.** The markdown/plain-text view flattens the multi-row Imagine table and keeps only the FIRST resolution row, so `grok-imagine-video` looks like a flat `$0.050 / sec` and the 720p rate silently disappears. The `.../models/grok-imagine-video` page shows the same collapsed number. Trusting that export once already produced a 40% undercharge on the default 720p render. The rendered [pricing page](https://docs.x.ai/developers/pricing) is the only reliable source for media rows. LiteLLM, for the record, carries the tiers correctly (`output_cost_per_second_480p` / `_720p` / `_1080p` match our `resolution_prices` exactly); the 2026-09-10 drift alarm on both video rows was the check comparing our headline (the 720p default) with LiteLLM's base rate (the cheapest tier) — see the drift log.
- **1080p is not a `grok-imagine-video` resolution.** Only `grok-imagine-video-1.5` (BID 319) offers it, which is why BID 317 caps `allowed_resolutions` at 480p/720p. `XaiProvider::resolutionFromOptions()` additionally intersects the request with the keys of `resolution_prices`, so a row that prices only 480p/720p can never render an unpriced tier even if its `allowed_resolutions` are missing. A row without `resolution_prices` bills every tier at `priceOut`, so there the requested resolution is honoured as-is.
- **Images are billed from `default_resolution`, not from the request.** The image path never passes a resolution into `calculateMediaCost()`, so `resolveResolution()` falls back to the catalog's `default_resolution` — and `XaiProvider::generateImage()` sends that same value to xAI. Changing `default_resolution` on BID 318 therefore moves the request AND the price together; changing only `priceOut` would desync them.
- **`grok-imagine-video-1.5` is image-to-video only.** It carries `features: ['image2video']` + `requires_reference_image`, so `MediaGenerationHandler` explains the missing reference image instead of leaking a provider 400. It is reachable through the IMG2VID default-model slot, which shares the `text2vid` BTAG. Because `XaiProvider` implements `SupportsInlineReferenceImage`, the handler passes the local upload path and the provider inlines it as a data URI — so image-to-video works on xAI without an internet-reachable `APP_URL`, unlike Higgsfield and Veo.
- **No refund on cancel.** xAI has no cancel endpoint for deferred video renders, so `cancelVideoOperation()` only stops our polling; the render completes upstream and stays billable.
- **`reasoning_effort` is accepted by grok-4.3 and grok-4.7.** grok-4.3 is not a catalog row (`none` / `low` / `medium` / `high`). grok-4.7 (BIDs 367–368) documents `low` / `medium` / `high` (default) / `xhigh` and rejects `none`, so Thinking off sends `low`. The Text API pricing table (verified 2026-09-24 at https://docs.x.ai/docs/models) lists cached input at $0.50 (<200k) / $1.00 (>=200k) and the same >200k 2× tier as 4.5 / 4.6 — authored as `cache_read_price_per_1M: 0.50` plus a `CONTEXT_PRICING` entry. grok-4.5 and grok-4.6 still reason at a fixed depth.
- **Grok TTS and Grok STT (BIDs 320 / 321) were retired from 2026-08-20 to 2026-12-24 and are back.** The reason was a `404` on `GET /v1/models/grok-tts` and `GET /v1/models/grok-stt`; the names are documentation names and no model ids, and the endpoints served. See [First run against live APIs](#first-run-against-live-apis-2026-08-19) for what changed and [Taking a retirement back](#taking-a-retirement-back) for the procedure. The price page lists text to speech at $15.00 per 1M characters and speech to text at $0.10 per hour over REST (read 2026-12-24); both rows held these prices the whole time.
- **`grok-stt` is an identifier, not what xAI calls the model.** Since 2026-09-17 `POST /v1/stt` takes an optional `model`; its default is `grok-voice-transcribe-2.0` (`grok-voice-transcribe-1.0` reached end of life on 2026-10-02 and is served by 2.0), at the same price ([release notes](https://docs.grok.com/developers/release-notes), [Speech to Text docs](https://docs.grok.com/developers/model-capabilities/audio/speech-to-text), read 2026-12-24). `XaiProvider::transcribe()` sends no `model`, so it runs the default. If xAI prices a later transcription model differently, the row needs the `model` it is priced for. `POST /v1/tts` has no `model` field.
- **The voice rows MUST keep their `pricing_mode`.** BID 320 needs `pricing_mode: per_character` and BID 321 needs `per_second`; without it the cost path falls through to per-token and records $0.00 for every call (issue #886b). BID 321 is authored in `$/hour`, which `CostCalculationService` normalises to per-second, so the clip length must never be pre-divided.
- **Only the REST transcription rate is reachable.** xAI charges $0.20/hour for the streaming STT WebSocket, but `XaiProvider` implements the `POST /v1/stt` REST path only, so no request can be billed at the higher rate. If streaming STT is ever added it needs its own catalog row.
- **TTS has no per-request cap beyond the character limit.** `/v1/tts` rejects text over 15,000 characters, and the provider checks that locally so the user gets a readable message instead of a 400. Longer texts must be split by the caller — each chunk is billed separately.
- **Live speech-to-speech is a catalog capability, not a chat model.** `gpt-live-1` (BID 389, retired to 459 on OpenAI's deprecation notice of 2026-12-01) and `gpt-live-1.1` (BID 459) are `pricing_mode: per_second` at $0.05/min active and $0.02/min on standby (`standby_price_in`, same unit as `priceIn`). The sidecar opens GPT-Live WebRTC sessions with `wake_policy: speech` and `idle_timeout_s: 30`: the session pauses after 30 s without a transcript and wakes when the person speaks. OpenAI's `usage.seconds` covers active time only (measured 2026-11-27: 119 s wall clock, 36 s paused, 88 s reported). The sidecar times the stretches between the sideband's `session.paused` and `session.resumed` and posts them as `standbySeconds`; `calculateVoiceLiveCost()` bills `seconds` at the active rate and `standbySeconds` on top at the standby rate. A session does not start paused. A transcript during a pause ends the stretch, and a second pause without a resume restarts it. Relay (WebSocket) sessions never pause. `gpt-realtime-2.1` (BID 391) and `gpt-realtime-2.1-mini` (BID 392) are `per_audio_token` (audio $32/$64 and $10/$20 per 1M, cached audio $0.40 and $0.30). `gemini-3.8-live` (BID 390) and `gemini-3.8-live-extended-thinking` (BID 393) are `per_audio_token` (audio $3 / $12 per 1M, text $0.75 / $4.50 per 1M). `grok-voice-3.0` (BID 394, display name Grok Voice 3) is `per_second` at $0.08/min plus `text_item_price` $0.004. xAI prices Grok Voice 3.0 the same as Grok Voice 2.0 ($0.08/min, $4.80/hr, plus $0.004 per text input; verified 2026-10-15 at https://docs.x.ai/developers/pricing). The row pins `grok-voice-3.0`; `grok-voice-latest` is an alias that moves. `CostCalculationService::calculateVoiceLiveCost()` prices the voice part. The chat model's answers are added onto the same `VOICE_LIVE` usage row and share the monthly cost budget. There is no minutes quota. The price sync does not auto-write `per_audio_token`.
- **Embeddings and the server-side tools** (web search, X search, code execution) are intentionally not wired up: xAI publishes no price for `/v1/embeddings`, and without a price there can be no correct usage accounting.

### TrustedTokens (prices verified 2026-12-09)

German sovereign OpenAI-compatible inference (`https://api.trustedtokens.eu/v1`). Per-token rates come from the public model catalog (`/api/public/models`, EUR per token with no currency field; the rendered list at `/models` prints the same figures as `€ /1M`); subscription plans (€50 / €200 / €2,000) are prepaid usage credits that draw down against these rates. TrustedTokens publishes and bills **EUR**. The catalog stores **USD per 1M tokens** like every other cloud provider, so each row holds the euro figure times the ECB rate of 2026-11-06 (1 EUR = 1.1165 USD, the rate the Scaleway rows use), rounded to four decimals. A new or changed row is converted the same way; copying the euro figure undercharges by about 10%. Cache-read rates are authored in `json.cache_read_price_per_1M`.

| BID | Model | Catalog in/out (USD) | Official (EUR per 1M) | Context |
| --- | ----- | -------------------- | --------------------- | ------- |
| 309 | `zai-org/GLM-5.2` | retired 2026-11-26 — see [TrustedTokens GLM-5.2 shutdown](#trustedtokens-glm-52-shutdown-2026-11-26) | — | — |
| 331 | `zai-org/GLM-5.3` | $1.6748 / $5.0243 (cache $0.3350) | €1.50 / €4.50 (cache €0.30) | 230k |
| 332 / 333 | `zai-org/GLM-5.3-Flash` (chat + vision) | $0.3350 / $0.6699 (cache $0.0670) | €0.30 / €0.60 (cache €0.06) | 1M |
| 334 | `tngtech/DeepSeek-TNG-R1T2-Chimera` | $1.1165 / $3.3495 (cache $0.2233) | €1.00 / €3.00 (cache €0.20) | 65k |
| 335 | `deepseek-ai/DeepSeek-V4-Flash` | retired 2026-09-08 — see [TrustedTokens DeepSeek V4 Flash shutdown](#trustedtokens-deepseek-v4-flash-shutdown-2026-09-08) | — | — |
| 336 | `deepseek-ai/DeepSeek-V4-Flash-0731` | retired 2026-09-17 — see [TrustedTokens DeepSeek V4 Flash 0731 and V4 Pro shutdown](#trustedtokens-deepseek-v4-flash-0731-and-v4-pro-shutdown-2026-09-17) | — | — |
| 337 | `deepseek-ai/DeepSeek-V4-Pro-0813` | retired 2026-09-17 — see [TrustedTokens DeepSeek V4 Flash 0731 and V4 Pro shutdown](#trustedtokens-deepseek-v4-flash-0731-and-v4-pro-shutdown-2026-09-17) | — | — |
| 310 / 311 | `Qwen/Qwen3.6-35B-A3B-FP8` (chat + vision) | retired 2026-12-28 — see [TrustedTokens Qwen3.6 35B shutdown](#trustedtokens-qwen36-35b-shutdown-2026-12-28) | — | — |
| 312 | `openai/gpt-oss-120b` | $0.1675 / $0.6699 (cache $0.0558) | €0.15 / €0.60 (cache €0.05) | 131k |

Not in LiteLLM; the daily check compares every row the list names with `https://trustedtokens.eu/api/public/models` itself (`providers[].pricing`, EUR per token), see [The providers' own price lists](#the-providers-own-price-lists). New BIDs land on existing installs through `ModelSeeder` (`app:seed` on container start) — no data migration is required for additive catalog rows.

The Context column is `providers[].max_total_tokens` of the same JSON, input and output together (read 2026-12-10), and the catalog holds it as `meta.context_window`. That value sizes what the app sends: the share of an attachment that goes out verbatim, the point where a chat run folds its transcript into notes and the batches of its checker. A research run reads it only to tell the user that its reader has a short context. A value above the provider's lets a request grow past what the provider accepts, so re-read it together with the prices. Until 2026-12-10 the catalog held 1M for GLM-5.3 (BID 331) and 164k for R1T2 Chimera (BID 334), from the day the rows were added (2026-08-29); TrustedTokens publishes 230,000 and 65,536. A corrected window is not a price, so it needs no migration: `ModelSeeder` applies it on the next container start to every row nobody edited. A row an operator edited keeps the window it has, like every other field of that row.

### A2Agent (verified 2026-12-24; all six rows lowered to the public group rate)

OpenAI-compatible gateway at `https://a2agent.me/v1`. Catalog stores the **public group** USD per 1M rate from https://a2agent.me/models. Final billing follows the API key's group — compare the first invoices against `GET /v1/usage`. Model ids are case-sensitive; MiniMax is the mixed-case exception (`MiniMax-M3`). Not in LiteLLM → `unmatched` bucket; re-verify via the `/models` page (`GET /v1/models` needs an API key and answers `401` without one).

**The page prints two figures per model, and the catalog holds the second.** "Struck-through is the vendor's official price; bold is what your key pays" (read in the rendered page on 2026-12-24). The bold figure is the public group rate, 10 to 50 percent below the struck-through one. Until 2026-12-24 the six rows held the struck-through one. Seen from what the key pays, that is 11 percent more for the two Qwen models (2.00 against 1.80), 67 percent more for `deepseek-v4-pro` (0.435 against 0.261) and 100 percent more for `deepseek-v4-flash` and `MiniMax-M3` (0.14 against 0.07, 0.30 against 0.15), so every request was billed that much above the provider's price before the margin. The stack's own key confirms the page: `GET /v1/usage` reports `actual_cost / cost` of 0.9 for `qwen3.8-max` and `qwen3.8-flash`, 0.6 for `deepseek-v4-pro` and 0.5 for `MiniMax-M3` (read 2026-12-24; `deepseek-v4-flash` had no traffic, its figure is the page's).

The gateway resells each model under **its upstream vendor's own id**, so `deepseek-v4-pro` / `deepseek-v4-flash` collide with LiteLLM's top-level DeepSeek keys — a different product at a different price. The sync only accepts a bare id when LiteLLM attributes it to our own vendor (`SyncModelPricesCommand::BARE_MATCH_PROVIDERS`), which is what keeps these rows in `unmatched`. Adding A2Agent to that map, or giving a row LiteLLM's number, would price the gateway at its upstream's rate.

| BID | Model | Catalog in/out | Official (public group) | Vendor's own price (struck through) | Context |
| --- | ----- | -------------- | ----------------------- | ----------------------------------- | ------- |
| 361 | `qwen3.8-max` | $1.80 / $5.40 | $1.80 / $5.40 | $2.00 / $6.00 (−10%) | 1M |
| 362 | `deepseek-v4-pro` | $0.261 / $0.522 | $0.261 / $0.522 | $0.435 / $0.87 (−40%) | 1M |
| 363 | `deepseek-v4-flash` | $0.07 / $0.14 | $0.07 / $0.14 | $0.14 / $0.28 (−50%) | 1M |
| 364 | `MiniMax-M3` | $0.15 / $0.60 | $0.15 / $0.60 | $0.30 / $1.20 (−50%) | 1M |
| 365 / 366 | `qwen3.8-flash` (chat + vision) | $0.135 / $0.423 | $0.135 / $0.423 | $0.15 / $0.47 (−10%) | 1M |

- **The multiplier is the gateway's, per model, and can move without the vendor's price moving.** Read both figures at every re-verification, not only whether the vendor's price changed.
- **How the change reaches an install.** No migration: the rows were added after catalog fingerprints existed and the price sync never writes them (`unmatched`), so no row is frozen and no interval of the sync holds the old price: `ModelSeeder` writes the new price on the next `app:seed` to every row nobody edited. A row an administrator edited keeps its price, like every other field of that row.
- **Cache reads: no published rate, and the default overcharges them.** A2Agent publishes no cache-read rate, so `cache_read_price_per_1M` is omitted and cached input is billed at the 0.5× default. The key's `GET /v1/usage` shows that cache reads are billed, at roughly a tenth to a fifth of the input rate (derived from the totals of 2026-12-24, before the multiplier: about $0.016 per 1M for `qwen3.8-flash`, $0.25 for `qwen3.8-max`, $0.06 for `MiniMax-M3`; the `deepseek-v4-pro` totals did not resolve to one rate). A derived figure is not a price: the rows stay without a cache rate until A2Agent publishes one or an invoice names it. **For the account owner:** send the same long prompt twice to one model, so the second request reads the cache, and read cached tokens and cost of that request in the account's request log (or `GET /v1/usage` before and after). The cost of the second request minus its uncached input and its output at the list rate, divided by the cached tokens, is the rate. Record it here per model with the date and the source "account", then author `cache_read_price_per_1M`.
- **Newer ids on the gateway without a catalog row (2026-12-24):** among others `MiniMax-M3.1-Flash`, `MiniMax-M4`, `deepseek-v4.1-flash-1214`, `qwen3.8-max-0902`, `kimi-k3.1-pro`.

### Meta (verified 2026-12-24)

OpenAI-compatible Chat Completions at `https://api.meta.ai/v1`. Catalog stores **standard** rates (prompts are not used to train Meta's models). Sources: https://dev.meta.ai/docs/pricing-rate-limits and https://dev.meta.ai/docs/models. The Spark contributor id `muse-spark-1.3-contributor` ($0.10 / $0.20, prompts used to improve Meta's products) was intentionally absent; Meta removed the contributor variants on 2026-12-16, so only the standard ids remain. Muse Wonder has no Contributor mode on pay-as-you-go, and Muse Wonder Full is Muse Code only, so neither id is seeded. `reasoning_effort` values are `minimal` / `low` / `medium` / `high` / `xhigh` / `max`; `none` returns HTTP 400, so Thinking off sends `minimal`. Muse Image is a flat $0.01 per image the API returns (`pricing_mode: per_image`, `priceIn` 0 so the prompt is not billed again); failed or filtered images are not billed, and built-in search is included. Muse Voice Transcribe is $0.18 per hour on whole seconds, rounded down (`pricing_mode: per_second`, `inUnit: perhour`). The file endpoint is what we call; the live WebSocket is not. Not in LiteLLM → `unmatched` bucket. Keys are created at https://dev.meta.ai/ (API keys). Synaplan's env var is `META_API_KEY` (Meta's SDK calls the same secret `MODEL_API_KEY`).

| BID | Model | Catalog in/out | Official (cache) | Context |
| --- | ----- | -------------- | ---------------- | ------- |
| 369 / 370 | `muse-spark-1.3` (chat + vision) | $1.25 / $4.25 | $1.25 / $4.25 (cache $0.15) | 1M |
| 396 / 397 | `muse-wonder-1.0` (chat + vision) | $4.00 / $20.00 | $4.00 / $20.00 (cache $0.20) | 1,048,576 |
| 398 | `muse-image-1.0` (generate + edit) | — / $0.01 per image | $0.01 per returned image (search included) | n/a |
| 399 | `muse-voice-transcribe-1.0` | $0.18 per hour | $0.18 per hour, whole seconds | max 10 min |

Read 2026-12-24: all four prices, the cached rates and the billing notes above are unchanged (Spark $1.25 / $0.15 / $4.25, Wonder $4.00 / $0.20 / $20.00 and still marked preview, Muse Image $0.01 per returned image, Voice Transcribe $0.18 per hour rounded down to whole seconds). The page lists `muse-image-2.0` at the same $0.01 per image; it has no catalog row.

### Cerebras (verified 2026-12-24)

OpenAI-compatible Chat Completions at `https://api.cerebras.ai/v1` (Shared Inference). Catalog stores the pay-as-you-go USD per 1M rate from https://inference-docs.cerebras.ai/models/overview. Prompt caching has **no discount** — cached input is billed at the full input rate (https://inference-docs.cerebras.ai/capabilities/prompt-caching), so every row authors `cache_read_price_per_1M` equal to its input price; leaving it out would bill cache hits at the 0.5x default. LiteLLM lists both ids under the `cerebras/` prefix at the same rates, so the daily sync matches them. Context and output limits are the paid-tier values; the free trial allows 65K context and 32K output.

| BID | Model | Catalog in/out | Official (cache) | Context |
| --- | ----- | -------------- | ---------------- | ------- |
| 383 / 384 | `qwen-3.8-27b` (chat + vision) | $0.99 / $1.49 | $0.99 / $1.49 (cache $0.99) | 131K |
| 385 / 386 | `gpt-oss-120b` (chat + memory extraction) | $0.35 / $0.75 | $0.35 / $0.75 (cache $0.35) | 131K |

Read 2026-12-24 on the models overview, both model pages and the prompt-caching page: prices, the 131K paid context, the 40K output limit and "cached input is billed at the full input rate" are unchanged, and `app:sync-model-prices --dry-run` reported no drift. `inkling-2-small` is listed as Preview without a price; it has no catalog row.

### TheHive (not publicly verifiable since 2026-12-24 — values of 2026-07-13 kept as approximate)

TheHive published its prices **per 1,000 images** at default inference steps (SDXL/SDXL-Enh 20, Flux variants 4). The catalog holds **USD per image** (`perpic`): $3.00 per 1,000 images is $0.003. Cost scales linearly with steps: `price × max(1, steps/default)`. We send default steps → base rate applies. On 2026-07-13 the catalog was 2.5–12.5× too high (overcharging) and was corrected to the published table:

| BID | Model | Before 2026-07-13 (USD/image) | Catalog (USD/image) |
| --- | ----- | ----------------------------- | ------------------- |
| 130 | Flux Schnell | $0.01 | $0.003 |
| 131 | Flux Schnell Enhanced | $0.02 | $0.004 |
| 132 | SDXL | $0.02 | $0.003 |
| 133 | SDXL Enhanced | $0.05 | $0.004 |
| 134 | Custom Emoji | $0.01 | $0.004 |

**These five prices cannot be checked against a public page any more (read 2026-12-24):**

- https://thehive.ai/pricing redirects to https://deploy.com/pricing, which lists no image generation model. The model explorer there (27 models) lists none either, and the Flux Schnell model page answers "Model Not Found — the model you are looking for may have been retired or renamed".
- The API still serves. All five endpoints of `TheHiveProvider::MODEL_ENDPOINTS` answer a request without input with HTTP 400 and their defaults (Flux 4 steps, SDXL 20 steps), and one Flux Schnell image was generated with HTTP 200 on 2026-12-24. The answer names no cost.
- The image generation docs page still exists (last updated 2026-09-30): "Defaults to 4 steps", and moderated images are not charged.

So the values stay, labelled `approximate` in the catalog block since 2026-12-24. The billing unit is unchanged as far as the API shows (per image, default steps), so no issue is open for the unit.

- **`num_images` defaults to 2 at the API.** `TheHiveProvider` sends `num_images` explicitly (`n`, 1 by default), so one request is one image. A request without the field would be two images for the price of one catalog row.
- **To verify, the account owner must:** sign in to the provider's dashboard with the account the key belongs to, generate one image per model through Synaplan, and read the billed amount of that request in the usage or billing view; `amount / images` is the price per image. Record the five figures here with the date and the source "account".
- **To decide (owner):** the public pages read as if the image models were retired or renamed while the endpoints still answer. Ask the provider whether the five endpoints stay, or retire the rows when they stop; `app:models:check-availability` cannot see it (no listing endpoint), only failing requests do.

### Higgsfield (investigated 2026-07-13 — left unchanged, cannot verify)

We call `platform.higgsfield.ai` with key-auth (`Authorization: Key {key}:{secret}`). Billing is **credit-based, no public USD price table**:

- Official API docs (docs.higgsfield.ai) have **no pricing page**; consumption is tracked only in the cloud.higgsfield.ai dashboard.
- USD-per-credit depends on the plan/credit-pack the account bought (~$0.075/cr Basic → ~$0.043/cr Ultra), so a generation has **no single fixed USD price**.
- API response returns **no cost/credit field** (`parseImagePayload`/`parseVideoPayload` extract only URLs).
- Third-party numbers (WaveSpeedAI Soul $0.09/$0.19, blog credit counts) are OTHER resellers/consumer app, not our key-auth tier.

Current catalog values are labelled "approximate (credits → USD)" and were left as-is:
- Images (per_image): Soul Standard $0.05, Reve $0.05
- Videos (per_second): DoP Lite $0.25, Turbo $0.35, Standard $0.50, Kling 2.1 Pro $0.60, Master $0.90

**Structural issue:** videos are priced `per_second` but Higgsfield bills **per clip** (fixed credits per generation, e.g. blog "DoP Lite 3cr/3s"). Same class of unit mismatch as Whisper/gpt-image (#1314/#1315). Consider an issue.

**To verify, the account owner must:** log into cloud.higgsfield.ai → note plan price ÷ monthly credits = USD/credit, and the in-app credit cost per model → `USD_per_gen = credits × USD/credit`. Only the account holder can see this.

Positive: cancel/refund path is sound — FAQ confirms failed/NSFW/cancelled requests are auto-refunded, and our provider sends a cancel on Stop (`cancelRemote`).

### Mistral (verified 2026-12-24; cached-input rates added 2026-09-24; Large 4 raised to the published rate 2026-11-15; Large 3 pinned off the moving alias 2026-11-19; Mistral 5 Flash and Nano added 2026-12-18)

Use the **API** price page https://docs.mistral.ai/inference/pricing (the plain /pricing page is JS-rendered consumer Le Chat plans). Catalog entries match the Standard-tier rates:

| BID | Model | Catalog | Official |
| --- | ----- | ------- | -------- |
| 475 | Mistral 5 Flash (`mistral-5-flash`, Public Preview) | $0.21 / $0.60 per1M, cached $0.025 | $0.21 / $0.6, cached $0.025 (verified 2026-12-24) |
| 476 | 5 Flash Vision (same model id) | $0.21 / $0.60 per1M | $0.21 / $0.6 |
| 477 | Mistral 5 Nano (`mistral-5-nano`, Public Preview) | $0.105 / $0.30 per1M, cached $0.0125 | $0.105 / $0.3, cached $0.0125 (verified 2026-12-24) |
| 478 | 5 Nano Vision (same model id) | $0.105 / $0.30 per1M | $0.105 / $0.3 |
| 387 | Mistral Large 4 (`mistral-large-4`) | $0.70 / $2.10 per1M, cached $0.07 | $0.7 / $2.1, cached $0.07 (verified 2026-12-24) |
| 388 | Large 4 Vision (same model id) | $0.70 / $2.10 per1M | $0.70 / $2.10 |
| 485 | Voxtral Mini Transcribe 3 (`voxtral-mini-transcribe-3-0`, Public Preview) | $0.0035 permin | $0.0035/min (verified 2026-12-24) |
| 486 | Voxtral Mini TTS 3 (`voxtral-mini-tts-3-0`, Public Preview) | $0.000013 perChar | $13/1M chars (verified 2026-12-24) |
| 245 | Mistral Large 3 (`mistral-large-2512`), retired 2026-12-24 | $0.50 / $1.50 per1M | $0.50 / $1.50 (verified 2026-11-19) |
| 244 | Mistral Medium 3.5 (`mistral-medium-latest`), retired 2026-12-24 | $1.50 / $7.50 per1M | $1.50 / $7.50 |
| 248 | Medium 3.5 Vision (same model id), retired 2026-12-24 | $1.50 / $7.50 per1M | $1.50 / $7.50 |
| 246 | Voxtral Mini Transcribe (`voxtral-mini-latest`), retired 2026-12-24 | $0.003 permin | $0.003/min |
| 247 | Voxtral TTS (`voxtral-mini-tts-2603`), retired 2026-12-24 | $0.000016 perChar | $0.016/1k chars |

Rows 244–248 are retired on Mistral's deprecation notice; see §"Provider deprecation notices: Groq, Mistral, OpenAI, Perplexity (2026-12-24)". Their prices were not re-read on 2026-12-24: a retired row serves no request.

Read 2026-12-24 on https://docs.mistral.ai/inference/pricing (https://mistral.ai/pricing/api/ redirects to it): every active row matches. Also on the page without a catalog row: Voxtral 3.1 at the prices of Voxtral 3, Voxtral Realtime at $0.008 per minute, Voxtral Small Transcribe at $0.004 per minute, and a 10 percent surcharge for regional inference, which no request of ours asks for.

**Billing mechanics:** per-token for chat/vision (in/out separate), Voxtral STT per audio-minute, Voxtral TTS per character. 50% batch discount exists (we don't use it). Cached input bills at 10% of the input rate — $0.15 for Medium 3.5, $0.05 for Large 3, $0.07 for Large 4; Mistral 5 publishes its own cached rates, $0.025 for Flash and $0.0125 for Nano (about 12% of input) — all authored as `cache_read_price_per_1M`. Large 3 is pinned to `mistral-large-2512` (card still $0.50 / $1.50, read 2026-11-19; deprecated 2026-10-31, retirement 2027-04-30). The alias `mistral-large-latest` is an API name of Large 4. The October launch discount is over: the pricing page and the Large 4 model card publish $0.70 / $0.07 / $2.10 (read 2026-11-15). `reasoning_effort` is sent for `mistral-large-4`, `mistral-large-4-0` and that alias; Large 3's pinned id rejects it. Large 4 always thinks and takes only `low`, `medium` and `high` (`none`, `minimal` and `max` return HTTP 400, read live 2026-12-18; temperature and penalties are still accepted). Without a level Mistral runs `high`, so the catalog row sets `reasoning_effort_default: high` and the chat starts there. Mistral 5 Flash and Nano always think and take only `low`, `high` and `max` (`none` and `medium` return HTTP 400, read live 2026-12-18). Thinking off and every vision call send the cheapest level, `low` (`MistralReasoning`); reasoning tokens bill as output. Voxtral Transcribe (per-min) now carries `pricing_mode: per_second` and is metered via the shared duration path (#1314 fixed).

### Cloudflare Workers AI (verified 2026-12-24 — all correct, no change)

Official docs table (page dated 2026-12-23, read 2026-12-24). Billed in neurons ($0.011/1k neurons); the docs also show the per-token equivalent. Both our entries are embeddings and match:

| BID | Model | Catalog | Official |
| --- | ----- | ------- | -------- |
| 187 | `@cf/baai/bge-m3` | $0.012/1M | $0.012/1M (1075 neurons) |
| 188 | `@cf/qwen/qwen3-embedding-0.6b` | $0.012/1M | $0.012/1M (1075 neurons) |

**Billing mechanics:** everything is metered in **neurons** ($0.011/1k neurons, 10k/day free); the docs publish a per-token equivalent which is what we store. Embeddings bill input tokens only (output $0). No price-changing params sent by our code.

## `app:sync-model-prices` — mode-aware guard (#1318 fixed)

The command classifies every matched model into one of three buckets by comparing the catalog `pricing_mode` against the mode LiteLLM derives — so nothing is silently ignored:

1. **per_token on both sides** → compared and, on drift, **written** (price history + `BMODELS`). The auto-update path.
2. **Same non-per-token mode on both sides** (`per_second`/`per_image`/`per_character`) → both prices are normalised to a single unit via the *same* `CostCalculationService::normaliseToPerUnit()` billing uses, then **compared and reported as drift** — but **never auto-written** (these rows are hand-authored with unit conventions + tier JSON the flat sync can't reproduce). This is what makes whisper / tts / veo / imagen actually checked.
   - **Resolution tiers are compared individually.** `priceOut` only carries the headline (base-tier) rate, so a provider repricing 1080p or 4K alone would slip through. For a `per_second` row the check therefore walks `json.resolution_prices` — the table billing actually charges from — and resolves each tier against LiteLLM's `output_cost_per_second_<tier>` (`_1080p`, `_4k`). LiteLLM only publishes a tier key for tiers priced **above** its base rate, so an absent key means "bills at the base rate", not "unknown": Veo 3.1 Standard has no `_1080p` key because Google charges the 720p rate there, and that must not read as drift. Drifted tiers are named in the report (`resolution tiers: 1080p: 0.18 vs 0.12`) and a tier-only difference is enough to fail `--fail-on-drift`.
3. **Mode mismatch** (e.g. catalog `per_image` vs LiteLLM `per_token`, because LiteLLM counts the prompt tokens) → structurally not comparable. **Reported for human awareness, never written, and never counted as drift** (the mismatch is permanent — failing CI on it would go red forever). LiteLLM `rerank` entries priced per request (`input_cost_per_query`, Cohere) are reported as `litellm=per_request` here: billing has no per-request mode (#1778), so the row cannot be compared until it does.
4. **Known LiteLLM deviation** — the row is listed in `ModelCatalog::LITELLM_DEVIATIONS` and LiteLLM still says exactly the pinned value → **reported, never counted as drift**. See §"Known LiteLLM deviations" below.

Three comparison rules keep the same-mode bucket honest (the first two from #1772):

- **A row with `json.resolution_prices` is compared tier by tier and its headline `priceOut` is not compared at all.** Billing charges from the tier table; the headline is only its fallback. The two sides also author the headline differently — LiteLLM's base rate is its cheapest tier, our headline is the default render (xAI: 720p) — so headline-vs-base flagged two correctly priced rows. `ModelCatalogTest::testResolutionTieredRowsUseOneOfTheirOwnTiersAsHeadline()` keeps the headline equal to one of the row's own tiers, so the fallback stays a published rate.
- **LiteLLM `rerank` entries are compared on input only.** A reranker returns scores, never billable output, but LiteLLM mirrors the input rate into `output_cost_per_token` on some entries (Jina), which read as drift against our unbilled output.
- **A bare model id only matches when LiteLLM attributes it to our own vendor** (`SyncModelPricesCommand::BARE_MATCH_PROVIDERS`, from the 2026-09-14 drift log). A bare id is not unique across providers: a gateway resells an upstream model under the upstream's own id, so a gateway row would otherwise be priced against its upstream's first-party rate. A service missing from that map never matches bare and lands in `unmatched`, where a human verifies it — the safe direction for a reseller.

Every flagged line also prints LiteLLM's own `source` URL, so whoever verifies starts at the provider page LiteLLM used — and this repo does not keep a list of price URLs that go stale.

Models that no reference list carries (Higgsfield, Cloudflare `@cf/…`, Scaleway, A2Agent) land in **`unmatched`** — verify manually.

### The providers' own price lists

LiteLLM carries neither our HuggingFace pins nor TrustedTokens. Both publish their prices without a key, so a **dry run** (the daily check) also reads their own lists and compares those rows like any other, with the cached-input rate where the list prints one:

| Provider | List | How a row is matched |
| --- | --- | --- |
| HuggingFace | https://router.huggingface.co/v1/models (USD per 1M) | the pin `<model>:<partner>`, at that partner's price, while the partner is `live`. An id without a partner has no one price and is not compared |
| TrustedTokens | https://trustedtokens.eu/api/public/models (EUR per token) | the model name; converted at `ModelPriceReferences::USD_PER_EUR` and rounded to four decimals, as the catalog rows were |

- **Compared only, never written.** A live sync does not read these lists, so on an installation the rows stay under `unmatched` and keep the catalog price.
- **LiteLLM comes first.** Once LiteLLM carries one of these rows, it is the reference again.
- **A new euro rate** goes into `USD_PER_EUR` in the same change that converts the TrustedTokens rows. Until both agree, every TrustedTokens row reads as drift.
- **A list that cannot be read, or that names no price, is no drift.** The report names it under "Price list not loaded", its rows fall back to `unmatched`, and the Discord post says so. While a drift issue is open, the workflow does not comment on it that day, because the flagged set is incomplete.
- **A row its provider dropped from the list** is named under "Not on the provider's own price list", also in the Discord post. The run stays green, because no price moved. Check whether the provider still serves the model: see [Discontinuation detection](#discontinuation-detection--appmodelscheck-availability).

### Known LiteLLM deviations — `ModelCatalog::LITELLM_DEVIATIONS`

A drift is a signal to verify, not a value to copy: LiteLLM has carried wrong numbers for weeks (Veo 3.1 Fast, Jina rerank). When the official page confirms the catalog and LiteLLM is the one that is off, the check would otherwise stay red forever on that row — and a monitor that is "always that one row" stops being read. The registry records the verified error instead.

An entry pins the **LiteLLM value** we disagree with (both `litellm_in` and `litellm_out` for an in/out mismatch, and/or optional per-dimension keys such as `litellm_cache_read` / `litellm_cache_write` / `litellm_in_above`, in the unit the sync compares in: per 1M tokens for per_token rows, per billable unit for media rows), plus `source`, `verifiedOn` and `reason`. Because the value is pinned rather than the row, the entry silences exactly the figure a human verified and nothing else:

| LiteLLM now says | Sync reports | Do |
| --- | --- | --- |
| the pinned value | `Known LiteLLM deviations` — not drift | nothing |
| our catalog value | `Obsolete LiteLLM deviations` — not drift | delete the entry |
| a third value | ordinary drift (exit 2) | verify as usual |

A `litellm_cache_read` pin also guards the write. When the sync writes a new in/out price for that row, it keeps the catalog's cache-read rate in the row and in price history instead of LiteLLM's (the row's own rate when the catalog row has none). Without this, the pinned value the report calls known would be written and billed.

There is deliberately no date-based expiry — it would only re-create the noise the entry removes; LiteLLM's own movement is the expiry. Tiered rows cannot be pinned (their tiers are compared individually). `ModelCatalogTest::testLitellmDeviationsPointAtLiveRowsAndDifferFromTheCatalog()` fails the build on an entry that names a dead row or pins the catalog's own price. Every entry should come with an upstream PR to BerriAI/litellm, so it can retire; the entry's `reason` links it.

Current entries: **`scaleway:deepseek-v4-flash-0731`** — DeepSeek V4 Flash on Scaleway, BID 426. LiteLLM says in **0.40** / out **0.80** / cached read **0.08**, which is Scaleway's euro list copied into USD fields. The [official page](https://www.scaleway.com/en/pricing/model-as-a-service/) bills **€0.40 / €0.80**, cached **€0.08** (read 2026-11-15); the catalog keeps the USD conversion at the ECB rate of 2026-11-06 (1 EUR = 1.1165 → $0.4466 / $0.8932, cached $0.0893). **`groq:openai/gpt-oss-120b`** — gpt-oss-120b on Groq, BIDs 76 and 220, cache read only. LiteLLM says **0.165**, half the input rate; the [model page](https://console.groq.com/docs/model/openai/gpt-oss-120b) prints **$0.17** (read 2026-12-09), and the catalog bills that. The Mistral Large 4 entry retired on 2026-11-15 when LiteLLM moved to the published $0.70 / $2.10 rate (see the drift log below). The Jina Reranker v2 Multilingual entry retired on 2026-09-14 when the upstream fix landed.

Dry-run baseline 2026-07-13: **70 unchanged (per-token + same-mode media, no drift), 5 mode-mismatch, 19 unmatched, 0 drift**. Same-mode media rows now verified against LiteLLM (previously invisible):

| Model | Catalog mode | LiteLLM mode | Bucket |
| ----- | ------------ | ------------ | ------ |
| whisper-v3 / -turbo / whisper-1 | per_second | per_second | **checked** (same-mode) |
| tts-1 / tts-1-hd | per_character | per_character | **checked** (same-mode) |
| veo-3.1 / fast / lite | per_second | per_second | **checked** (same-mode) |
| imagen-4.0 / fast / ultra | per_image | per_image | **checked** (same-mode) |
| gpt-image-2.5 / 2.6 flare + sunburst | per_image (token-billed) | per_token | mode-mismatch (manual) |
| gemini-2.5/3.1-flash-image | per_image | per_token | mode-mismatch (manual) |
| gemini-2.5-flash-preview-tts | per_character | per_token | mode-mismatch (manual) |

**Writes stay conservative:** only per_token rows are auto-written. `--force` overrides admin-set prices but does **not** override the mode guard (reclassification always requires a human editing the catalog). Same-mode media drift is surfaced (and fails `--fail-on-drift`) but left for a human to apply in `ModelCatalog.php`.

### Who owns a per-token price (#2309)

LiteLLM owns the **live** per-token price. The catalog owns every other field, and it owns the price again in two cases:

1. **The catalog price changed** since the last successful sync. The sync stores that price in `BJSON.__catalog_price_at_sync` and refreshes `BJSON.__catalog_fingerprint`, so `ModelSeeder` does not mistake the write for an admin edit. The next `app:seed` applies the new catalog price. Until the catalog price changes, seed leaves the LiteLLM price in place (including when a release only changes the description or features). A later sync that runs before that seed keeps the older snapshot, so the catalog change is not recorded as already applied.
2. **The catalog entry sets `json.pricePinned: true`.** The sync reports the LiteLLM number and does not write it. Seed applies the catalog price. Use this when the official page and LiteLLM disagree and the catalog number must stick — the same intent as `LITELLM_DEVIATIONS`, which already silences a known-wrong LiteLLM pair. A pin is the override; a deviation entry is the drift-check silence. A row can have either or both.

Seed also makes sure the price a row shows is the one billed. Billing reads the open interval of `BMODEL_PRICE_HISTORY` before the `BMODELS` row, and a sync leaves one open. For every row seed does not preserve, it closes an open interval that says another price than the row (input, output, unit or cached-input rate) and names the model in its output (`CatalogPriceIntervals`). The closed interval stays as the record of what earlier requests cost. An interval an administrator opened (`source = admin`) is never closed.

An admin edit (the stored fingerprint no longer matches the row, and the row is not price-pinned) is still preserved. The sync only refreshes the fingerprint when the non-price fields still match the catalog, so a renamed model is not silently claimed back.

`ModelPriceHistory` is unchanged: a sync write is still `source = litellm`, and an admin price is still skipped unless `--force`.

### Automated daily drift check (CI)

`.github/workflows/price-drift.yml` runs every day at 06:00 UTC (and on manual dispatch): it seeds the catalog and runs `app:sync-model-prices --dry-run --fail-on-drift`. The flag exits with code **2** when any per-token model **or** any same-mode non-per-token model (whisper/tts/veo/imagen, individual resolution tiers included) differs from its reference price: LiteLLM, or the provider's own list for HuggingFace and TrustedTokens. Mode-mismatch and unmatched rows never trip it (no false alarms). It lives outside the PR CI on purpose: it depends on external sources, which must never turn a code PR red.

Two reporting paths, and they are deliberately different:

- **Discord `#report-logs`, every run.** The daily record: a status embed with the counter block and the flagged models. Its title says how many rows were compared (`104 of 171 models compared` on 2026-12-28), because a green check says nothing about the others. It is posted whether or not there is drift, and also when the check broke before it could compare anything (a monitor that silently stops reporting is worse than a noisy one). Needs the repository secret `DISCORD_REPORT_LOGS_WEBHOOK`, the webhook for that channel — the same secret the flaky-test report in `ci.yml` uses, because it is named after the destination rather than one producer. Without it the step is a no-op, exactly like the other optional Discord hooks in this repo.
- **GitHub issue, on drift only.** Opens — or comments on — an issue titled "Price drift detected …" carrying the full dry-run report and pointing at the resolution procedure (`docs/PRICE_DRIFT_PROCEDURE.md`), so a human or an agent verifies against the official page and either corrects `ModelCatalog.php` or records a LiteLLM error. Because the check is daily, the step first compares a `<!-- drift-signature: … -->` marker (a hash of the flagged model lines, timestamp excluded) against the issue body and its comments and stays silent while the same drift is unresolved. A **changed** flagged set always produces a new comment. The signature covers only the two actionable sections (`[DRY-RUN]` lines and `Non-per-token price drift`); known deviations, mode mismatches and unmatched rows are steady state and stay out of it.

Since the check is daily, the *absence* of a Discord post is itself a signal: the workflow did not run at all.

Two traps that already cost a broken run: the report file is written under `backend/` (the check step's `working-directory`), so any step reading it must set the same `working-directory` or use the explicit `backend/` prefix — otherwise `cat drift-report.txt` fails with `No such file or directory` and the step dies under `bash -e`. And the drift step sets `COLUMNS: 120` because Symfony's `Terminal` reads that variable while `SymfonyStyle` caps a block at its own `MAX_LINE_LENGTH` of 120: without it the report wraps at the CI default of 80 and the counter block breaks mid-sentence. 120 is the ceiling — the counter line is longer than that and will always occupy two lines, which is why the workflow extracts it as a block instead of grepping for one line.

You can run the same check locally: `docker compose exec -T backend php bin/console app:sync-model-prices --dry-run --fail-on-drift; echo $?` (0 = no drift, 2 = drift).

> Resolved drift (2027-01-02, #4439): the daily check flagged the two Kimi K3.1 Pro rows on in/out and on cache read. **HuggingFace Kimi K3.1 Pro `:together` (BIDs 402 / 403, in 2.00 → 1.00, out 10.00 → 5.00, cache read 0.20 → 0.10 per 1M) — the router lowered the price of the pin, and the catalog was high.** The [HuggingFace router](https://router.huggingface.co/v1/models) (read 2027-01-02) lists the partner `together` at `input` 1, `output` 5, `input_cache_read` 0.1. [Together's own page](https://www.together.ai/pricing) still prints $2.00 / $10.00 / $0.20, so the charge of real requests decided: 4,093 prompt tokens cost $0.004093 and 41 completion tokens $0.000205 on the first request, and the three repeats cost $0.000637 for the prompt with 3,840 of its tokens cached (`usage.cost_details`). Direction: overcharge, 2× on every call, since the router moved between the checks of 2026-12-31 and 2027-01-01. Rolled out by `Version20270102110000`, which finds the two catalog rows by their catalog key, not by BID, and leaves a row as it is while an administrator's price interval is in force. The same report of 2027-01-01 also named the Gemini 3.6 / 3.8 Flash and Gemini 3.8 TTS rows: that was LiteLLM still holding the prices from before the dated step of that day. It caught up by 2027-01-02, and the catalog needed no change.

> Resolved drift (2026-12-22, #4047): same defect as the Kimi K3 entry below. **HuggingFace Kimi K2.6 `:deepinfra` (BIDs 202 / 203, cache read 0.375 → 0.15 per 1M; in/out unchanged at 0.75 / 3.50) — the rows authored no cached-input rate.** DeepInfra's [model API](https://api.deepinfra.com/models/moonshotai/Kimi-K2.6) (read 2026-12-22) lists `rate_per_input_token_cached` 0.2 on an input rate of $0.75, and the [HuggingFace router](https://router.huggingface.co/v1/models) lists `input_cache_read` 0.15 for the same pin. Direction: overcharge, 2.5× on cached input since 2026-12-14 (#3715). Rolled out by `Version20261222180000`, which also writes the rows an install seeded before 2026-07-13: `Version20260713190000` had pinned them without refreshing the fingerprint, so the seeder has skipped them since.

> Resolved drift (2026-12-22, #4031): the daily check files the HuggingFace rows under "Unmatched" and never compares them. **HuggingFace Kimi K3 `:deepinfra` (BIDs 328 / 329, cache read 1.425 → 0.285 per 1M; in/out unchanged at 2.85 / 14.25) — the rows authored no cached-input rate.** DeepInfra's [model API](https://api.deepinfra.com/models/moonshotai/Kimi-K3) (read 2026-12-22) lists `rate_per_input_token_cached` 0.1 on an input rate of $2.85, and the [HuggingFace router](https://router.huggingface.co/v1/models) lists `input_cache_read` 0.285 for the same pin. Without a rate of its own a row bills cached input at half the input rate. Direction: overcharge, 5× on cached input since the adapter counts cached tokens (2026-12-14, #3715); before that, cached tokens were billed at the full input rate. Rolled out by `Version20261222140000`.

> Resolved drift (2026-12-10, manual verification): the daily check cannot see this one, because the catalog and LiteLLM both hold the right standard price; the bill did not. **HuggingFace Kimi K2.6 `:deepinfra` (BIDs 202 / 203) — part of the calls were billed at DeepInfra's priority rate.** Without `service_tier` in the request, 45 of 122 successful one-token calls came back `"service_tier": "priority"` and were billed **$1.125 / $5.25** per 1M instead of the catalog's **$0.75 / $3.50** (`usage.cost_details`; DeepInfra `rate_per_service_tier_priority: 1.5`, [priority tier](https://deepinfra.com/blog/priority-service-tier)). Direction: **we paid more than we billed** — a priority call cost 1.5× the catalog price and was resold at 1.1× (the markup was 10 % then). Since when is not known; the router serves priority endpoints in default routing ([OpenRouter service tiers](https://openrouter.ai/docs/guides/features/service-tiers)). K2.6 is the HuggingFace default for chat, tools, analyze, sort, plan, summarize and pic2text, the vision fallback, and the successor of BIDs 125, 128, 200, 201, 242 and 243. Fixed in the request, not in the price: `HuggingFaceProvider` sends `service_tier: "default"`. No catalog price changed and there is no migration. Details in §"Billing tier: every chat request asks for the standard tier".

> Dated price step (2026-12-10, manual verification): the daily check files both Gemini 3.8 TTS rows under "Pricing-mode mismatch" and never compares them, and it cannot see a dated price. **Google Gemini 3.8 Flash TTS (BID 451, $0.000015 → $0.00003 per character) and Gemini 3.8 Flash-Lite TTS (BID 452, $0.00001 → $0.00002 per character) from 2027-01-01.** Google's [pricing page](https://aistudio.google.com/docs/pricing) (read 2026-12-10) lists `gemini-3.8-flash-tts` at $9.00 per 1M audio tokens "through December 31, 2026" and $18.00 "starting January 1, 2027", `gemini-3.8-flash-lite-tts` at $6.00 and $12.00, and text input for both at $0.50 and $1.00. Both parts double, so the per-character rate doubles. `ScheduledPriceSteps` now takes per-character entries and switches both rows at 00:00 UTC, so no deploy is needed on the date. No catalog price changed and there is no migration; the seeder writes the new rate after the date. Without the step, every TTS request from 2027-01-01 would have been billed at the 2026 rate, half of Google's new price, until a manual change shipped. The time-boxed reminder this replaces named BIDs 449 / 450, which are Claude Haiku 5.5 (vision) and Nano Banana 2.1.

> Billed by token since 2026-12-24 (#4034): both Gemini 3.8 TTS rows now hold Google's own rates per 1M tokens, text input as `priceIn` and audio output as `priceOut` (BID 451: $0.50 / $9.00, BID 452: $0.50 / $6.00, doubling on 2027-01-01), and each call is billed from the tokens Google reports. The step entries moved to `per1M` with both sides, and `Version20261224120000` moves existing installs. The rows are per-token rows now, so the daily check compares them with LiteLLM like any chat row (LiteLLM lists $0.50 / $9.00 and $0.50 / $6.00, read 2026-12-24). See §"Text-to-speech billed by token".

> Resolved drift (2026-12-10, manual verification): the daily check files Gemini 3.5 Transcribe under "Pricing-mode mismatch" and never compares it. **Google Gemini 3.5 Transcribe (BID 360, out 0 `-` → 0.002 `permin`; in unchanged at 0.003 `permin`) — the row billed the audio and nothing for the transcript.** Google's [pricing page](https://aistudio.google.com/docs/pricing) (read 2026-12-10) lists $2.00 per 1M audio tokens, published as $0.003/min, and $12.00 per 1M text tokens, published as $0.002/min. We undercharged by about 40% since the row was added on 2026-09-11. `Version20261210143000` rolls it out. Details in §"Gemini 3.5 Transcribe: the transcript is billed too".

> Resolved drift (2026-12-09, manual verification): TrustedTokens is not in LiteLLM, so the daily check cannot see these rows. **TrustedTokens (BIDs 310, 311, 312, 331, 332, 333, 334) — the catalog held the provider's euro figures as dollars, and GLM-5.3-Flash at an earlier list.** [`/api/public/models`](https://trustedtokens.eu/api/public/models) and the rendered [model list](https://trustedtokens.eu/models) publish **EUR per 1M tokens** (input / output / cached, read 2026-12-09): Qwen3.6-35B-A3B-FP8 **€0.25 / €1.50 / €0.05**, gpt-oss-120b **€0.15 / €0.60 / €0.05**, GLM-5.3 **€1.50 / €4.50 / €0.30**, GLM-5.3-Flash **€0.30 / €0.60 / €0.06**, DeepSeek-TNG-R1T2-Chimera **€1.00 / €3.00 / €0.20**. The catalog carried those figures unconverted since the rows were added (2026-07-27 and 2026-08-29), and GLM-5.3-Flash (BIDs 332 / 333) still at **0.15 / 0.30 / cached 0.03**, the list verified on 2026-09-17; the day TrustedTokens raised it is not known. Each row now holds the euro figure times the ECB rate of 2026-11-06 (1 EUR = 1.1165 USD), the rate the Scaleway rows use: **0.2791 / 1.6748 / 0.0558**, **0.1675 / 0.6699 / 0.0558**, **1.6748 / 5.0243 / 0.3350**, **0.3350 / 0.6699 / 0.0670** and **1.1165 / 3.3495 / 0.2233**. Direction: **undercharge** in catalog dollars, about 10% on five rows and 55% on GLM-5.3-Flash, where the old figure was also below the provider's euro rate. Raised in `ModelCatalog.php` and rolled out by `Version20261209170000`. A row an operator edited keeps the operator's values, as with every catalog change. The old source `https://trustedtokens.eu/api/billing/models` answers `404`; the links in this file point to `/api/public/models`.

> Resolved drift (2026-12-09, #3332): the daily check flagged the three Groq gpt-oss rows and GPT-5.6 Sol. **Groq gpt-oss (BIDs 75, 76, 220): the provider raised the price, and the catalog was low.** The model pages ([gpt-oss-20b](https://console.groq.com/docs/model/openai/gpt-oss-20b), [gpt-oss-120b](https://console.groq.com/docs/model/openai/gpt-oss-120b), read 2026-12-09) list gpt-oss-20b at **$0.17 in / $0.09 cached / $0.36 out** per 1M (catalog 0.075 / 0.30, no cached rate) and gpt-oss-120b at **$0.33 / $0.17 cached / $0.71** (catalog 0.15 / 0.60). LiteLLM agrees on in and out. For the 120b cache it stores 0.165, half the input rate. Groq prints two decimals, so 0.165 may be the unrounded rate. The catalog bills the published $0.17, and `groq:openai/gpt-oss-120b` pins LiteLLM's cache read at 0.165. Direction: **undercharge**, by about 55% on input and 15–17% on output, since Groq moved the price (first flagged 2026-12-05; the 2026-12-03 run still matched). Raised in `ModelCatalog.php` and rolled out by `Version20261209150000`. That migration also catches chat rows 75 and 76 as `Version20260902120000` left them: it appended `features: ["tool_use"]` with a raw `JSON_SET` and kept the old fingerprint, so `ModelSeeder` took both rows for admin edits and never updated them again (76 still had the meta of its first seed). It also corrects a row a price sync already wrote, whether the sync stamped it or, on a frozen row, could not. Billing reads price history before the model row, so the migration closes an open sync or migration interval at another rate and opens the catalog rate; an open admin interval keeps the row and its history as the operator left them. The same append froze every other chat row in that migration's list. `Version20261209160000` hands those rows back to the seeder: where undoing the append reproduces the stored fingerprint, it refreshes the fingerprint, and the next seed applies the catalog. **GPT-5.6 Sol (BIDs 251/252): a retired row is not a price we bill.** Both rows were retired on 2026-11-27 and left the catalog, so `isFullyRetired()` no longer recognised them, and the check compared their old price and long-context tier with LiteLLM. Calls to a retired id go to its successor, so the check now skips every row with `BRETIREDON` set. No price changed for these two rows.

> Resolved drift (2026-11-19, #3187): the daily check flagged `mistral-large-latest` (BID 245) — catalog **0.50 / 1.50 / cached 0.05** vs LiteLLM **0.70 / 2.10 / cached 0.07**, source the [Large 4 model card](https://docs.mistral.ai/models/mistral-large-4-0). **The alias changed product; Large 3's price did not.** Mistral lists `mistral-large-latest` as an API name of Large 4 ($0.70 in / $0.07 cached / $2.10 out, read 2026-11-19). The [Large 3 card](https://docs.mistral.ai/models/mistral-large-3-25-12) lists only `mistral-large-2512` at **$0.50 / $1.50**, deprecated 2026-10-31, retirement 2027-04-30. LiteLLM's `mistral/mistral-large-2512` agrees, including cache at $0.05. Copying $0.70 onto this row would bill a second Large 4 (BID 387 already has that rate) and drop Large 3. The row now sends `mistral-large-2512` and keeps $0.50 / $0.05 / $1.50. Direction while the alias was in use: **undercharge** of about 29% on every Large 3 selection, from the day the alias moved (after the 2026-11-15 verification, which still saw it on Large 3) until this pin. Rolled out by `Version20261119190000`, including a row whose price sync had already written the alias rate. That repair also closes the open LiteLLM price-history interval at the alias rate and opens the Large 3 rate, because billing reads history before the model row, and it runs only when the stored fingerprint still matches the live row so an operator's unit edit is left alone. No `LITELLM_DEVIATIONS` entry: LiteLLM is right about both ids.

> Resolved drift (2026-11-15, #2957): the daily check flagged three per-token rows and five cache/tier lines. **Mistral Large 4 (BIDs 387 chat / 388 vision) — the provider's published rate moved and the catalog was low.** Catalog **0.68 / 2.09 / cached 0.068** vs LiteLLM **0.70 / 2.10 / cached 0.07**. The [pricing page](https://docs.mistral.ai/inference/pricing) and the [model card](https://docs.mistral.ai/models/mistral-large-4-0) both list **$0.7 in / $0.07 cached / $2.1 out** per 1M (read 2026-11-15), and the same page writes hundredths and thousandths for neighbouring models ($0.15, $0.015, $0.007), so $0.7 / $0.07 / $2.1 is the rate rather than a rounding of 0.68. Direction: **undercharge** since the row was authored at the October launch discount (2026-10-07). Raised in `ModelCatalog.php` and rolled out by `Version20261115140000`. LiteLLM now matches that rate, so the `mistral:mistral-large-4` deviation that pinned the old list rate 1.36 / 4.18 / 0.14 is deleted. **Scaleway DeepSeek V4 Flash 0731 (BID 426) — LiteLLM is wrong and the catalog is right.** Catalog **0.4466 / 0.8932 / cached 0.0893** vs LiteLLM **0.40 / 0.80 / cached 0.08**. The [Scaleway pricing page](https://www.scaleway.com/en/pricing/model-as-a-service/) bills **€0.40 / €0.80**, cached **€0.08** (read 2026-11-15). Those euro figures times the ECB rate the catalog was authored at (2026-11-06, 1 EUR = 1.1165 USD) are the catalog numbers. Copying LiteLLM would have lowered a correct USD price by about 10%. Recorded as `scaleway:deepseek-v4-flash-0731` pinning in 0.40 / out 0.80 / cached 0.08, so a later sync does not write the euro figures again. `Version20261115140000` also restores a row the production sync already wrote at 0.40 / 0.80 when that row still carries the LiteLLM owner stamp and the catalog's dollar snapshot; an admin price or a renamed row is left alone. The upstream correction to BerriAI/litellm is **not filed yet**. **Gemini 2.5 Pro (BIDs 61 and 65) — the missing long-context tier is not a price we sell.** Both rows were retired on 2026-11-03 and `CONTEXT_PRICING` dropped the tier with the last live row (see [Gemini 2.5 Pro and 2.5 Flash](#gemini-25-pro-and-25-flash-redirect-2026-12-01)). LiteLLM still publishes `above_200k`. The check now skips that "missing tier" finding when `ModelCatalog::isFullyRetired()` is true. No price changed and there is no migration for these two rows.

> Resolved drift (2026-11-01, #2859): the daily check flagged the Mistral Large 4 rows (BIDs 387 chat / 388 vision) on in/out and cache read — catalog **0.68 / 2.09 / 0.068** vs LiteLLM **1.36 / 4.18 / 0.14**. **LiteLLM was wrong and the catalog was right.** LiteLLM lists Mistral's pre-discount list rate — exactly the struck-through figure the catalog comment names — while the [official pricing page](https://docs.mistral.ai/inference/pricing) and the [model card](https://docs.mistral.ai/models/mistral-large-4-0) list the launch rate at **$0.7 in / $0.07 cached / $2.1 out** per 1M (read 2026-11-01). Those are the page's rounded display values; the catalog holds the same launch rate at full precision (0.68 and 2.09 are exactly half of LiteLLM's 1.36 / 4.18, cached is 10% of input). The billed rate was **not** re-read from the API/SKU response, so the 0.68 vs 0.70 (and 0.068 vs 0.07) gap is the page's display rounding as far as this verification goes — not an independently confirmed API figure. **No catalog price changed and there is no migration** — the fix is one `LITELLM_DEVIATIONS` entry `mistral:mistral-large-4` pinning in 1.36 / out 4.18 / cached read 0.14, which covers both rows (the key is service + providerId). The upstream correction to BerriAI/litellm is **not filed yet**; until it lands the entry is the silence. The entry retires only when LiteLLM **fully moves (both in and out)** to the launch rate — a partial move is ordinary drift (exit 2), and when an entry does go obsolete, delete only the dimensions the report lists as obsolete (in/out going obsolete while the cache pin still differs leaves the row in both lists).

> Resolved drift (2026-10-08, #2392): the daily check flagged the Claude Sonnet 5.5 rows (BIDs 379/380) under `Cache / long-context price drift` — cache read: catalog **0.20** (effective, the Anthropic-wide 0.1x fallback) vs LiteLLM **0.10**. **LiteLLM was right and our catalog was wrong.** The [official Anthropic pricing page](https://platform.claude.com/docs/en/about-claude/pricing) lists Claude Sonnet 5.5 at "$2 / MTok" base input and "$0.10 / MTok" for "Cache hits and refreshes", with the footnote "Cache hits and refreshes on Claude Opus 5.5 and Claude Sonnet 5.5 are priced at 0.05x the base input price." Input ($2), output ($10), 5-minute ($2.50) and 1-hour ($4) cache-write rates match the catalog; only the read multiplier differs. The rows authored no `cache_read_price_per_1M` when they were added on 2026-09-29 (the snapshot came from the model overview and migration guide, which do not price cache reads), so every Sonnet 5.5 cache hit was **overcharged 2×** since then. Catalog corrected to an explicit `cache_read_price_per_1M: 0.10` (same shape as the Opus 5.5 override) and rolled out by `Version20261008120000` (full row + fingerprint, guarded on the missing cache key and unchanged input/output prices so an operator's own price survives). No `LITELLM_DEVIATIONS` entry: LiteLLM agrees with the provider.

> Resolved drift (2026-09-24, #2160): the new cache / long-context drift check flagged catalog rows that either authored no `cache_read_price_per_1M` or authored the wrong one. **No LiteLLM input/output price moved** — only cache-read and one missing long-context tier. Official sources: [Google Gemini API pricing](https://ai.google.dev/gemini-api/docs/pricing) ("Context caching price" row, text/image/video, Standard paid tier), [Mistral pricing](https://docs.mistral.ai/inference/pricing) ("Cached input" column, Standard tier) and [xAI models / Text API pricing](https://docs.x.ai/docs/models). **Google Gemini Flash family — cache-hit overcharge 5×** (missing key → `CostCalculationService::CACHE_READ_DISCOUNT_DEFAULT` = 0.5× input): `gemini-2.5-flash` BIDs 170/171 (none → **$0.03**, row since #503 / 2026-03-04), `gemini-2.5-flash-lite` BIDs 226/227 (none → **$0.01**, since 2026-05-27), `gemini-3.1-flash-lite` BIDs 191/192 (none → **$0.025**, since #622 / 2026-03-25 as preview id; stable id later), `gemini-3.5-flash` BIDs 237/223 (none → **$0.15**, since 2026-05-27), `gemini-3-flash-preview` BIDs 224/225 (none → **$0.05**, since 2026-05-27). Audio and per-hour storage rates were not modelled. **xAI grok-4.7 BIDs 367/368 — cache-hit overcharge 4×** (`cache_read_price_per_1M` **2.00 → 0.50**) and **long-context undercharge** (no `CONTEXT_PRICING` entry → prompts ≥200k billed at half; added `4.00 / 12.00` with `cache_price_in_above` **1.00**). Wrong since the row was added in #2120 (2026-09-23), when the then-current model page listed input/output only. Rolled out by `Version20260924120000` (full row + fingerprint; Gemini and Mistral guarded on the missing cache key, grok-4.7 on the old 2.00, all on unchanged input/output prices so an operator's own price survives). **Mistral — cache-hit overcharge 5×** (same missing key): `mistral-medium-latest` BIDs 244/248 (none → **$0.15**) and `mistral-large-latest` BID 245 (none → **$0.05**), rows since #1102 / 2026-06-16. After this correction every Google/Mistral/xAI text/chat catalog row that the official pages price for context caching / cached input authors an explicit rate.

> Resolved drift (2026-09-14): the daily check flagged three rows and **no provider had moved a price — no catalog price changed, so there is no migration.** **A2Agent DeepSeek V4 Pro (BID 362, in 0.435 → 1.32, out 0.87 → 3.96) and V4 Flash (BID 363, in 0.14 → 0.30, out 0.28 → 1.20) were false alarms from a cross-vendor id collision.** Both rows are the A2Agent gateway, and the catalog matches its official page exactly (`DeepSeek V4 Pro … $0.435 $0.870`, `DeepSeek V4 Flash … $0.140 $0.280`, server-rendered at https://a2agent.me/models, read 2026-09-14); LiteLLM's numbers are DeepSeek's **first-party** rate (`deepseek-v4-pro`, `litellm_provider: deepseek`, source api-docs.deepseek.com) for a model the gateway resells under the same id. `findLiteLLMKey()` matched the bare id without looking at the vendor, so a 3× upstream rate read as drift on a correct row — and applying it would have overcharged every gateway call by ~200%. Fixed in the matcher, not the data: a bare id now needs LiteLLM to attribute it to our own vendor, which returns both rows to `unmatched` as this document already specified. The A2Agent section's other four rows collide with no bare LiteLLM key; a sweep of every matched row found this the only cross-vendor pair (all others already align, e.g. `jina` → `jina_ai`, `google` → `vertex_ai-*`). **Jina Reranker v2 Multilingual (BID 345) was the expected retirement:** LiteLLM now lists `input_cost_per_token: 5e-08` = our $0.05/1M (output 0), so the `LITELLM_DEVIATIONS` entry pinning 0.018 became obsolete and was deleted — the registry is now empty. The catalog price was already correct and did not change.

> Resolved drift (2026-09-10, #1772): the daily check flagged three rows, and all three were something other than a provider moving its price. **xAI Grok Imagine Video (BID 317, 0.07 vs LiteLLM 0.05) and Video 1.5 (BID 319, 0.14 vs 0.08) were false alarms of our own making:** LiteLLM lists the tiers correctly (`_480p 0.05 / _720p 0.07` and `_480p 0.08 / _720p 0.14 / _1080p 0.25`, identical to our `resolution_prices`), but its base `output_cost_per_second` is the cheapest tier while our headline `priceOut` is the 720p default render, and the check compared the two. Tiered rows are now compared per tier only (see the comparison rules above); the rows were not changed. **Jina Reranker v2 Multilingual (BID 345) was a real error, in both directions at once:** the catalog said $0.02/1M (Jina's pre-May-2025 rate), LiteLLM says $0.018/1M and mirrors it into an output price a reranker never bills, and Jina bills **$0.05/1M** input tokens (`GET https://api.jina.ai/v1/models`, `pricing.prompt = 0.00000005`). Catalog corrected to 0.05 and rolled out by `Version20260910130000` (full row + fingerprint, guarded on the old 0.02); LiteLLM's 0.018 recorded in `LITELLM_DEVIATIONS` so the check stays green until BerriAI merges the correction ([litellm#40569](https://github.com/BerriAI/litellm/pull/40569)) — at which point the sync reports the entry as obsolete and it gets deleted. No install has billed the wrong rate: rerank is not metered at all yet, and Cohere's row (BID 346, $2/1000 searches authored as `2.00 per1K` on the implicit per-token mode) would bill ~1000× too much the day it is — tracked in #1778. The check also moved from "reported for a human" to a procedure a human or an agent can execute without guessing: `docs/PRICE_DRIFT_PROCEDURE.md`.

> Resolved drift (2026-09-07, #1720): the check flagged `veo-3.1-fast-generate-preview` (BID 195, per_second, out 0.15 → 0.10). This one is the inverse of every other entry here — **LiteLLM was right and our catalog was wrong.** Verified against both official Google pages ([Gemini API pricing](https://ai.google.dev/gemini-api/docs/pricing) and [Google Cloud generative-AI pricing](https://cloud.google.com/gemini-enterprise-agent-platform/generative-ai/pricing)): Veo 3.1 Fast with audio is **$0.10 (720p) / $0.12 (1080p) / $0.30 (4K)** per second, and never was $0.15. #1316 raised the row to 0.15/0.18/0.45 on 2026-07-13 from LiteLLM's then-current flat `0.15` — which was a resale rate, not Google's (`runwayml/veo3.1_fast` still reads 0.15 today) — and derived 0.18/0.45 by scaling the previously correct tiers by the same 1.5. Costs are resold at raw + markup, so every Veo Fast second was billed 50% over cost for eight weeks. The check stayed silent that whole time because both sides read 0.15; BerriAI corrected LiteLLM to 0.10 + tier keys on 2026-08-31 (`7b4b92f5`), which reached `main` on 2026-09-05. Standard (BID 45, 0.40/0.40/0.60) and Lite (BID 196, 0.05/0.08) were verified against the same pages and are correct. Restored in `ModelCatalog.php` and rolled out by `Version20260907120000`, which also repairs the `__catalog_fingerprint` that `Version20260713190000` broke with a bare `UPDATE` — the same trap `Version20260904120000` had to fix for Sol, and the reason this row had been frozen out of every catalog update since July.

> Resolved drift (2026-08-30, #1561): the weekly check flagged `gpt-5.6-sol` (twice — chat + vision, in 5.00 → 4.00, out 30.00 → 20.00). Verified against the [official OpenAI pricing](https://openai.com/api/pricing/): OpenAI cut Sol on 2026-08-21 — input −20% (5 → 4), output −33% (30 → 20), cached input 0.50 → 0.40, long-context (>272k) 10/45 → 8/30. Not a LiteLLM error; keeping the old (higher) rate overcharged every Sol call. Applied to `ModelCatalog.php` (base rows 251/252 + `CONTEXT_PRICING` long-context tier) and rolled out to existing installs by `Version20260830190000`. Terra/Luna and the other GPT-5.x rows did not move.

> No-drift note (2026-08-12): Anthropic made Claude Sonnet 5's $2/$10 rate **permanent** and cancelled the $3/$15 increase that was scheduled for 2026-09-01. The catalog already read $2/$10, so no price change and no migration were needed; we only dropped the stale "revert to $3/$15" TODO (BID 249/250/222). The weekly drift check never surfaced this — it only diffs the current catalog number against LiteLLM (both $2/$10), and is blind to time-boxed manual reverts.

> Resolved drift (2026-08-03): the weekly check flagged `gpt-5.6-terra` and `gpt-5.6-luna` (each twice — chat + vision row). Verified against the [official OpenAI pricing](https://developers.openai.com/api/docs/pricing): OpenAI cut GPT-5.6 prices on 2026-07-30 — Terra 2.50/15 → **2.00/12** (−20%), Luna 1.00/6 → **0.20/1.20** (−80%), Sol unchanged. Not a LiteLLM error; keeping the old (higher) rate overcharged every Terra/Luna call. Applied to `ModelCatalog.php` (base rows + `CONTEXT_PRICING` long-context tiers: Terra 4.00/18, Luna 0.40/1.80) and rolled out to existing installs by `Version20260803120000`.

> History (2026-07-13): an earlier draft claimed whisper's `0.111 perhour` was "the same price" as the sync's per-second value. That was wrong at the time — `perhour` fell through `normaliseToPerUnit()` unchanged and whisper carried no `pricing_mode`. #1314 fixed both: whisper/Voxtral now carry `pricing_mode: per_second` and `normaliseToPerUnit()` converts `perhour`/`permin` down to per-second, and `AiFacade::transcribe()` records the provider-reported audio duration (see below).

## Time-boxed / reminders

- **Gemini 3.6 / 3.8 Flash and Gemini 3.8 TTS (2027-01-01) — switch by themselves.** All are entries in `ScheduledPriceSteps` (see "Dated price steps"), including the two TTS rows (`gemini-3.8-flash-tts` BID 451, `gemini-3.8-flash-lite-tts` BID 452; text input and audio output per 1M tokens since 2026-12-24). After the date, fold the step into the catalog rows, delete the entry and ship the migration that "Dated price steps" describes.
- **Gemini 4 cache writes (2027-01-12) — switch by themselves.** From that day Google bills the tokens a Gemini 4 request writes to its prompt cache at 1.25 times the input rate (see "Dated cache-write steps"). `ScheduledPriceSteps::CACHE_WRITE_STEPS` holds the date for `gemini-4-argon`, `-carbon`, `-hydrogen` and `-neon` (BIDs 400 / 401, 433 / 434, 435 / 436, 446 / 447). After the date: add `'cache_write_multiplier' => 1.25` to the eight rows, ship the migration that "Dated cache-write steps" describes, and only then delete the four entries. On or after the date, also look at a real response: once `usageMetadata` names a count of written tokens, `GoogleUsage::writtenTokens()` reads it instead of deriving one.
- _(cancelled)_ — the Claude Sonnet 5 "revert to $3/$15 after 2026-08-31" reminder was **cancelled** on 2026-08-12 (Anthropic made the $2/$10 rate permanent; see the drift-log note below). Do not reintroduce it.

## Anthropic catalog generations (snapshot 2026-09-24; Sonnet 5.5 cache read verified 2026-10-08; Opus 5.6 and Sonnet 5.6 added 2026-12-22)

Source: https://platform.claude.com/docs/en/about-claude/models/overview · pricing https://platform.claude.com/docs/en/about-claude/pricing

| Model | BIDs (chat / vision) | Price in/out per 1M | Cache read per 1M |
| ----- | -------------------- | ------------------- | ----------------- |
| Claude Fable 5.1 | 338 / 339 | $10 / $50 | $0.25 (0.025x base — override, see below) |
| Claude Fable 5 | 240 / 241 | $10 / $50 | $1.00 (0.1x base — Anthropic-wide default) |
| Claude Opus 5.6 | 479 / 480 | $4 / $20 | $0.20 (0.05x base — override, see below) |
| Claude Opus 5.5 | 373 / 374 | $4 / $20 | $0.20 (0.05x base — override, see below) |
| Claude Opus 5 | 257 / 258 | $5 / $25 | $0.50 (0.1x base — Anthropic-wide default) |
| Claude Sonnet 5.6 | 481 / 482 | $2 / $10 | $0.10 (0.05x base — override, see below) |
| Claude Sonnet 5.5 | 379 / 380 | $2 / $10 | $0.10 (0.05x base — override, see below) |
| Claude Sonnet 5 | 249 / 250 (+ 222 MEM) | $2 / $10 (permanent — see 2026-08-12 note) | $0.20 (0.1x base — Anthropic-wide default) |
| Claude Opus 4.8 | 238 / 239 | $5 / $25 | $0.50 (0.1x base — Anthropic-wide default) |
| Claude Haiku 5.5 | 448 / 449 | $0.10 / $0.50 (above 100K input: $0.50 / $2.50) | $0.01 (0.1x base — Anthropic-wide default; $0.05 above 100K) |

Claude Opus 5.6 and Claude Sonnet 5.6 (released 2026-12-21, read 2026-12-22 on the model pages for [Opus 5.6](https://platform.claude.com/docs/en/models/opus-5-6/overview) and [Sonnet 5.6](https://platform.claude.com/docs/en/models/sonnet-5-6/overview)) keep the prices of the 5.5 models, cache reads at 0.05x base input included, so all four rows carry an explicit `cache_read_price_per_1M` (0.20 / 0.10). Cache writes are the usual 1.25x and 2x ($5 / $8 and $2.50 / $4). No long-context tier. Both always think: `thinking.type` `disabled` and `between_tools` are a 400, so reasoning off sends effort `low`, and an image call gets room for thinking in `max_tokens`. Effort takes `low` to `max` and defaults to `medium`. Both reject forced `tool_choice` and sampling parameters. Opus 5.6 needs 30-day data retention; a zero-retention workspace gets a 400.

Claude Opus 5.5 (released 2026-09-22) sits between Opus 5 and Sonnet 5 on price ($4/$20). Cache reads are 0.05x base input ($0.20/1M), not the Anthropic-wide 0.1x — the catalog rows (BIDs 373/374) carry an explicit `cache_read_price_per_1M: 0.20` override. Adaptive thinking is always on (cannot be disabled); default effort is `medium`. Like Claude Fable 5.1, it rejects forced `tool_choice` (`{"type": "any"}` / `{"type": "tool", ...}`) with a 400 — see `AnthropicProvider` / `StructuredOutputCapability`.

Claude Sonnet 5.5 (released 2026-09-28, BIDs 379/380) keeps Sonnet 5's $2/$10 rate. Cache reads are 0.05x base input ($0.10/1M), not the Anthropic-wide 0.1x — the rows carry an explicit `cache_read_price_per_1M: 0.10` override (#2392). Omitting `thinking` turns adaptive thinking on, and `thinking.type: disabled` is a 400; reasoning off sends `thinking.type: between_tools` (no `display`) at `low` effort unless the caller picked `medium` or `high`. `between_tools` is rejected at `xhigh` and `max`, which this model accepts and which stay on adaptive thinking. The catalog default effort is `high`. It rejects forced `tool_choice` the same way Opus 5.5 does. `claude-sonnet-5` is a prefix of `claude-sonnet-5-5`, so the extended effort ladder and the `between_tools` path are matched on the longer id first.

Claude Fable 5.1 succeeds Claude Fable 5 at the same input/output price, but Anthropic cut cache-read pricing to a quarter of Fable 5's rate (0.025x base vs the 0.1x every other Anthropic model gets from `CostCalculationService::CACHE_READ_DISCOUNT_ANTHROPIC`). The catalog rows (`ModelCatalog.php` 338/339) carry an explicit `cache_read_price_per_1M: 0.25` override, which `CostCalculationService::getPriceSnapshot()` picks up ahead of the provider-wide discount — see `ModelCatalogTest::testClaudeFable51ModelsAreAvailableWithExpectedApiIds`. Claude Fable 5.1, Claude Mythos 5.1, Claude Opus 5.5 and Claude Sonnet 5.5 also reject forced `tool_choice` (`{"type": "any"}` / `{"type": "tool", ...}`) with a 400; only `"auto"`/`"none"` work — see the note in `AnthropicProvider`'s class docblock (the internal chat pipeline never sends `tool_choice`, so this only bites Messages Gateway clients that force it, and Anthropic's own 400 surfaces the mismatch through the verbatim passthrough).

#### Cache-write pricing: 5-minute vs. 1-hour TTL (fixed 2026-09-02)

Anthropic bills prompt-cache **writes** at two different multipliers of the base input price, per TTL — see [prompt caching](https://platform.claude.com/docs/en/build-with-claude/prompt-caching):

| Cache operation | Multiplier | Constant in `CostCalculationService` |
| ---------------- | ---------- | ------------------------------------- |
| 5-minute cache write (default) | 1.25x | `CACHE_WRITE_MULTIPLIER_ANTHROPIC` |
| 1-hour cache write (opt-in, `cache_control: {"type": "ephemeral", "ttl": "1h"}`, needs the client `anthropic-beta: extended-cache-ttl-2025-04-11` header) | 2.0x | `CACHE_WRITE_MULTIPLIER_ANTHROPIC_1H` |
| Cache read (hit) | 0.1x base (0.025x on Claude Fable 5.1 / Claude Mythos 5.1; 0.05x on Claude Opus 5.6 / 5.5 and Claude Sonnet 5.6 / 5.5, see above) | `CACHE_READ_DISCOUNT_ANTHROPIC` |

Both multipliers are **provider-wide constants**, not per-model catalog fields — Anthropic's pricing page confirms every current model (Fable 5.1, Fable 5, Opus 5.6, Opus 5.5, Opus 5, Opus 4.8, Sonnet 5.6, Sonnet 5.5, Sonnet 5, Haiku 5.5) uses the same 1.25x / 2.0x cache-write split; only cache-*read* pricing varies per model.

Before this fix, `CostCalculationService` applied the 1.25x multiplier to **every** cache-creation token regardless of TTL, under-billing any 1-hour-TTL write by 37.5% (2.0x actual vs. 1.25x charged). Anthropic's `usage` response breaks the aggregate `cache_creation_input_tokens` down by TTL in a nested `cache_creation: {ephemeral_5m_input_tokens, ephemeral_1h_input_tokens}` object; `MessagesUsage::extractCacheCreation1hTokens()` is the single parsing helper shared by every Anthropic usage-parsing call site (`AnthropicProvider` chat + stream, `AnthropicPassthroughTranslator` complete + both stream paths, `GatewayToolLoop`'s tool-loop stream collector), so the 1h slice flows through to `CostCalculationService::calculateCost()`'s new `$cacheCreation1hTokens` parameter and gets billed at 2.0x while the remainder stays at 1.25x. No `BUSELOG` schema change was needed — only the token *aggregate* is persisted (`BCACHE_CREATION_TOKENS`), and the row's `BCOST` now reflects the correctly blended multiplier.

Retired on 2026-07-27 by `Version20260727120000` (rows deactivated, never deleted — `BMESSAGES` FKs; BIDs must never be reused): Claude Sonnet 4.5 (112/109), Claude Opus 4.6 (160/164), Claude Sonnet 4.6 (161/163), Claude Opus 4.7 (165/166), plus the catalog-orphans Claude Opus 4.1 (69/93, deprecated upstream and retired by Anthropic on 2026-08-05) and Claude Opus 4.5 (121).

The same orphan cleanup continues in `Version20260727180000` for two non-Anthropic rows: **OpenAI `gpt-4.1` (BID 30)** → GPT-5.6 Terra (253) and **Groq `llama-4-maverick-17b-128e-instruct` (BID 49)** → Groq `gpt-oss-120b` (76).

### Orphan sweep 2026-07-28 (`Version20260728120000`)

Comparing the production catalog (`GET /api/v1/admin/models`) against `ModelCatalog::all()` surfaced seven more rows that were still `BACTIVE=1, BSELECTABLE=1` in the database with no catalog entry behind them. **Diffing prod against the catalog is the only way to find these** — the code alone cannot tell you what an old install still offers.

| Retired BID | Row | Successor |
| ----------- | --- | --------- |
| 70 / 106 | OpenAI `gpt-5`, `gpt-5.2-2025-12-11` | GPT-5.6 Terra (253) |
| 150 | OpenAI `gpt-5-mini` | GPT-5.4 mini (232) |
| 125 | HuggingFace `deepseek-ai/DeepSeek-R1` | Kimi K2.6 (202) |
| 128 | HuggingFace `Qwen/Qwen2.5-Coder-32B-Instruct` | Kimi K2.7 Code (242) |
| 126 | HuggingFace `stabilityai/stable-diffusion-xl-base-1.0` | TheHive SDXL (132) |
| 129 | HuggingFace `intfloat/multilingual-e5-large` (vectorize) | none — see below |

> **Never repoint `DEFAULTMODEL.VECTORIZE` from a migration.** Embedding models are not interchangeable: swapping the binding without re-vectorizing leaves every stored vector in the wrong space, which is exactly the failure mode of issue #948 (Qdrant HTTP 400, memory lost). The admin path pairs the switch with a re-vectorize run via `VectorizeBindingService`; a migration cannot. BID 129 is therefore deactivated only where nothing binds to it, guarded by a `NOT EXISTS` on `BCONFIG` — an install still using it keeps working search and switches through the UI.

### A non-zero price under a "free" unit is silently free

`normaliseToPerUnit()` maps `-`, `` and `free` to **0**, so a price stored under one of those units is displayed but never billed. Two Ollama rows shipped exactly that — BID 3 (`deepseek-r1:32b`, out 0.91) and BID 6 (`mistral:7b`, out 0.475) had `BOUTUNIT = '-'` while their input side was `per1M`, so their output tokens were free while input was charged. `Version20260727190000` corrects the unit only; the price values stay as they were, since Ollama rows are an operator-hosted synthetic resale basis and re-pricing them is a decision, not a fix.

`ModelCatalogTest::testNoCatalogPriceIsAuthoredUnderAUnitThatNormalisesToZero()` now fails the build if a catalog row is ever authored this way again. Note that `per_generation` (Higgsfield video, BIDs 302–308) is *not* this bug — unknown units fall through as per-1, which is what a flat per-clip fee needs.

> **Removing a model from the catalog is only half a retirement.** `ModelSeeder` never deletes or deactivates rows, so a model dropped from `ModelCatalog.php` on its own stays `BACTIVE=1, BSELECTABLE=1` in every existing database — still pickable in the UI and still billed at whatever price the stale row holds. That is how Opus 4.1/4.5 survived several releases. Since #1515 the second half is a data entry rather than a migration; see [Retiring a model](#retiring-a-model) below.

### Dated price steps

A provider sometimes publishes both sides of a price change in advance ("$2.00 through November 30, 2026. $4.00 starting December 1, 2026."). The catalog row keeps the earlier price and `ScheduledPriceSteps::STEPS` records the date and the later price, keyed by provider and model id:

| Model | Until | Before in/out (cache) | From | After in/out (cache) |
| ----- | ----- | --------------------- | ---- | -------------------- |
| `gemini-3.8-flash`, `gemini-3.6-flash` | 2026-12-31 | 0.75 / 3.75 (0.075) | 2027-01-01 | 1.50 / 7.50 (0.15) |
| `gemini-3.8-flash-tts` (BID 451) | 2026-12-31 | 0.50 text in / 9.00 audio out | 2027-01-01 | 1.00 text in / 18.00 audio out |
| `gemini-3.8-flash-lite-tts` (BID 452) | 2026-12-31 | 0.50 text in / 6.00 audio out | 2027-01-01 | 1.00 text in / 12.00 audio out |

All prices are USD per 1M tokens. Read from Google's [pricing page](https://aistudio.google.com/docs/pricing) on 2026-11-30, the TTS rows on 2026-12-24 (the page also says "Audio tokens correspond to 25 tokens per second of audio"). Gemini 4 Neon and Hydrogen have no dated price. The Gemini 4 Argon step was folded into its retired rows ($4 / $20, cache $0.20) on 2026-12-03, the Gemini 4 Carbon step into BIDs 433 / 434 at the same price on 2026-12-22 (#4038; read from Google's pricing page that day).

- **Billing** switches at the date by the request's own time. `CostCalculationService` asks the registry for every request it bills from a stored price (the TTS rows are per-token rows as well: text input and audio output), so no deploy is needed, and a usage row billed off the stored price records the step's date as `scheduled_step` in its price snapshot. The chat-run budget check (`ChatRunRates`) estimates with the same price in force.
- **`BMODELS`** follows on the next `app:seed` (every container start): `ModelCatalog::all()` hands out the price in force, so the seeder writes it like any other catalog price change, and a fresh install starts on it. Until that seed the admin list still shows the earlier price while billing already uses the later one.
- **A stored price that is neither side of the step is left alone.** An operator's own price, or a LiteLLM value that is neither, is billed as stored. A stored price that is the *other* side (a sync that moved early, or a row not seeded since the date) is billed at the side in force.
- **The step starts at 00:00 UTC.** Google does not publish the hour. UTC is the earliest reading, so a request is never billed below what Google charges for it.
- **One unit.** Every entry is `per1M` (USD per 1M tokens): input and output tokens of a chat row, text input and audio output tokens of a Gemini TTS row. A stored price in any other unit is left alone. The unit `perChar` existed from 2026-12-10 to 2026-12-24 for the two TTS rows and went with them (#4034): a TTS row an install still bills per character (an operator's price, which `Version20261224120000` keeps) has no step and is billed as stored.

To add a step, add one entry and run `make -C backend test`: `ScheduledPriceStepsTest` fails when an entry's earlier price is not what the live catalog rows author. After the date has passed everywhere, move the later price into the catalog rows and delete the entry. The registry also corrects an earlier price that is still stored where the seeder does not write: a row an administrator edited in another field, and an open price-history interval. Without the entry both would be billed at the earlier price, so the same pull request ships a migration that moves them (template: `Version20261222160000`). The daily drift check compares the price in force, so it can report the rows for a few days around the date while LiteLLM catches up. That includes the two TTS rows since 2026-12-24: they are per-token rows and no longer filed under "Pricing-mode mismatch".

### Dated cache-write steps

A provider can date what it charges for writing to its prompt cache and leave every price as it is. `ScheduledPriceSteps::CACHE_WRITE_STEPS` records the date and the multiple of the input rate on both sides, keyed like the price steps:

| Model | Until | Cache write | From | Cache write |
| ----- | ----- | ----------- | ---- | ----------- |
| `gemini-4-argon`, `gemini-4-carbon`, `gemini-4-hydrogen`, `gemini-4-neon` (BIDs 400 / 401, 433 / 434, 435 / 436, 446 / 447) | 2027-01-11 | 1.0 × input (no surcharge) | 2027-01-12 | 1.25 × input |

Read on 2026-12-24 from Google's [pricing page](https://aistudio.google.com/docs/pricing) ("Starting January 12, 2027, cache writes on all Gemini 4 models cost 1.25x your service tier's base input rate") and its [caching page](https://aistudio.google.com/docs/caching#gemini-4-caching-pricing-changes) (#4053). What the caching page adds:

- A written prefix stays eligible for the cached-read rate for at least 5 minutes. Cached reads stay at 0.05 × input, so the eight rows keep their `cache_read_price_per_1M`.
- Caching stays on by default. A request can turn new writes off with `cache_control: {"mode": "off"}` and then pays the plain input rate. **Synaplan sends no `cache_control`**: every call writes, as Google's default. Turning writes off for prompts that are sent once (sorting, a title, a search query, a single picture) would save the surcharge there and is not done.
- Gemini 3 and earlier models do not change. The Batch API is not part of the change for now; Synaplan does not use it.
- The pages name a count of cached tokens that were **read** (`cachedContentTokenCount`, `usage.total_cached_tokens`) and none for tokens that were **written**. A `generateContent` response of 2026-12-24 for `gemini-4-neon` carries `promptTokenCount`, `candidatesTokenCount`, `thoughtsTokenCount`, `totalTokenCount`, the two `…TokensDetails` lists and `serviceTier`, and no written count either.

How it is billed:

- **The count is derived** (`GoogleUsage::writtenTokens()`): on a public Gemini 4 id, a request whose prompt has at least 4,096 tokens (Google's minimum for Gemini 4) writes every prompt token it did not read from the cache. A smaller prompt writes nothing. This is the most Google can bill as written, so a request is never billed below what Google charges for it; where Google writes less (a prefix that was already cached but not reported as read), the charge is above it by a quarter of the input rate on those tokens. The count goes to billing as `cache_creation_tokens`, on the chat, vision and Messages gateway paths, and is stored with the usage row (`BUSELOG.BCACHE_CREATION_TOKENS`). It is reported before the date too, where it costs the input rate.
- **The multiple switches at the date by the request's own time.** `CachePriceResolver::cacheWriteMultiplier()` asks the registry for every request, so no deploy is needed on that day. The price snapshot of a usage row does not change: input, output and cached-read prices are the same on both sides.
- **`BMODELS`** follows on the next `app:seed`: from the date on `ModelCatalog::all()` hands out the eight rows with `cache_write_multiplier: 1.25`, the seeder writes it, and the drift check compares 1.25 × input with LiteLLM's `cache_creation_input_token_cost` once LiteLLM carries one. Before the date the rows author no multiple, which already means no surcharge.
- **A stored multiple that is neither side is left alone**, as with a price: an operator's own value is billed as stored. A stored value that is one of the two sides follows the date: a stored 1.25 is billed at 1.0 for a request from before the date, and a stored 1.0 at 1.25 from the date on. While the entry exists, an operator cannot keep either side as their own value.
- **The step starts at 00:00 UTC**, the earliest reading of the date.
- **The chat-run budget estimate and the row of a stopped stream follow the same rule** since 2026-12-25 (#4142), see "Estimates know cache writes and the long-context rates" below.

**Estimates know cache writes and the long-context rates** since 2026-12-25 (#4142). Two estimates priced every input token at the plain input rate, so they were low exactly where a call is expensive. Billing itself was right before and does not change.

- **The budget estimate of a chat run** (`ChatRunRates`, behind `ChatRunStartBudget`, `ChatLoopGate`, `ChatRunCostEstimate` and `WebTextRoom`) is the worst case the catalog knows for the model at that moment. The input is priced as written to the provider's cache, at the multiple billing uses (`CachePriceResolver::cacheWriteMultiplier()`: 1.25 for Anthropic, the row's `cache_write_multiplier` or a dated step for the others, so Gemini 4 counts 1.25 from 2027-01-12). A call whose context can pass a model's long-context limit (`CONTEXT_PRICING`) is priced at the rates above it, input and answer. The estimate counts 4 characters a token and compares the limit at 3, so text of three to four characters a token reaches the higher rates in the estimate before it does in the bill. Where more text would take a call past the limit, the room for it (`ChatRunRates::charsFor()`, behind `WebTextRoom`) first takes off what the characters already sent cost more at the higher rate. The next working call is assumed to write at least the text the model last wrote, also when the last call was billed for less input than the estimate takes off its charge (a prompt read from the cache). `ChatRunRatesTest` prices the same tokens with the rates and with `CostCalculationService` and fails when the estimate is the lower one.
- **It is a ceiling for the rates, not for the token count.** Characters stand in for tokens, four to one, as before this change. Text denser than that (Chinese or Japanese, long numbers, some code) holds more tokens than the estimate counts, so for such text the estimate can still be low. A prompt read from the cache costs a fraction of the input rate; the estimate does not assume a read. On a model with a write charge, a run therefore stops a little earlier before the end of a monthly budget than it did: by up to a quarter of its input on a 1.25 multiple, and by the step of the rates above a long-context limit.
- **A run in progress keeps the rates it started with.** They are stored with the run; a run stored before this change has no long-context rates and is estimated at its base rates until it ends.
- **The row of a stream the person stopped** holds the counts the provider had named by then, since 2026-12-28 (#4209). Claude names the whole input side with the first event (`message_start`): uncached, read from the cache, written to it. Gemini names its counts with every chunk, the tokens read from the cache included (seen in a stream of 2026-12-28 for `gemini-4-neon`). The Stop carries them out of the provider's stream loop (`UsageAtStop`) to `AiChatUsageMeter::recordStopped()`. Output the provider had not named yet is estimated from the text that streamed, reasoning and (since 2026-12-29) the text of tool calls included: on Claude nearly always, because it names it with its last events. Gemini's running count is used as it is, because it holds thinking the stream does not show. The row stays flagged as estimated. A model call of a chat run ends the same way since 2026-12-29: the run asks once a second whether it was stopped, with each piece of text and, while the model is silent, from the open request (`ConnectionHeartbeat::stoppable()`). Thinking that neither the stream nor a count shows is not in such a row.
- **A stream stopped before the provider named anything**, and any stopped stream of a provider that names its usage only at the end, is an estimate from the bytes of the prompt and of the text that streamed (a step of a chat run knows more, see below). It holds the tokens the prompt wrote to the cache where a rule gives them (`StoppedStreamUsage::of()`): on Gemini 4 the whole prompt from 4,096 tokens on (`GoogleUsage::writtenTokens()`); on Claude the part up to the last cache breakpoint Synaplan set (`AnthropicPromptCache`), which is the whole request when it declares tools (also next to a requested schema, where a model that refuses a forced tool keeps them; an order to search at its end is counted too, though it stands behind the breakpoint) or ends in a tool result, otherwise the thread before the current turn, and nothing for a call without a cache key. Messages of one role in a row reach Claude as one message, so the current turn is the whole last run of one role. The prompt and completion tokens are the ones of the byte estimate, and the row stays flagged as estimated.
- **A stopped step of a chat run is estimated from the step before it** since 2026-12-29 (`PromptSoFar`). The run keeps the prompt tokens the provider counted for that step and adds what joined the transcript since. On OpenAI (from 1,024 tokens on) and on Claude (with a cache key) the repeated part is counted as read from the cache. Measured with `gpt-6-luna`: a finished second step read 9,029 of its 9,108 prompt tokens from the cache, and without this rule a stopped one was billed higher than that finished one. The run falls back to the byte estimate where its next prompt does not start with the last one, or where that is not known: the first step, a project chat, a newly opened connected tool, a compacted transcript, the wrap-up, a run that waited, and a model that gets its tools as text.
- **The byte estimate is also a ceiling.** It counts no token as read from the cache, because what the provider found there is not known. On Claude it applies only when `message_start` named no input; until 2026-12-28 it applied to every stopped Claude stream, so one whose thread was already cached was charged the write rate on it where Anthropic charged the read rate. Claude's minimum prompt size for a cache write is not applied either: a short prompt Claude did not cache is counted as written.
- **Not covered:** what a stopped stream on OpenAI wrote to the cache (its write multiple needs a count only the response names), the input of a tool call Claude had not sent yet (it holds a long parameter back until it is whole, so a document stopped half way is hardly on the row), and a stop on the Messages gateway path. Rows written before either date are not corrected.

**A streamed tool loop on the Messages gateway** is billed for its input since 2026-12-24. Until then the loop summed its usage from the events of each round alone. For a Gemini or OpenAI upstream those events carry the output tokens only (the translator learns the prompt tokens when the upstream's stream ends, after `message_start` went out with 0), so with `AI.USAGE_HOOK` at `legacy` or `shadow` the row of such a run held no input tokens, read or written, and the budget check between rounds saw none. `MessagesTurnCollector` now takes the input side of such a round from the usage its call returns; a round whose events name their input (Anthropic) is counted from the events as before. Rows written before that are not corrected.

**A gateway run a later round fails in is billed for the rounds that were answered** since 2026-12-25 (#4140). The gateway writes one usage row after the whole run. Until then a round that failed after others were answered left no row: an exception (a refusal of the pipeline, a connection error, a tool that throws) passed the write, and a not-streamed round that answered HTTP 400 or more, or a body that is no JSON, skipped it. The operator paid the provider for the rounds before it and the account was charged nothing; with `AI.USAGE_HOOK` at `shadow` or `on` the contributions of those rounds stayed in the turn ledger until they expired. `GatewayToolLoop` now hands the usage of the answered rounds out with the failure (`GatewayRunInterrupted`), and `MessagesGateway` writes the row for it before the client gets the error it got before. The row holds `status: interrupted` in its metadata, next to the `cancelled` of a stopped chat stream. A run that fails on its first round has answered nothing and has no row. The round that failed is not on the row: what a provider charges for a round it did not finish is not known here. Rows of runs that failed before that date are not added.

**The long-context rates are judged on the largest request of a row** since 2026-12-25 (#4137). A gateway run is one usage row, and its prompt tokens are the sum over the requests of the run. Until then `CostCalculationService` applied `CONTEXT_PRICING` when that sum was above the limit, so a tool loop was billed at the long-context rates although none of its requests crossed the limit: ten rounds of 30,000 prompt tokens on a GPT-6 model sum to 300,000, above 272,000. That held for every row that sums several requests: a gateway tool loop, a turn summed from the ledger with `AI.USAGE_HOOK` at `on`, a task whose nodes the facade did not meter. Such a row now names the prompt of its largest request (`largest_prompt_tokens` in its usage, kept by `MessagesToolTurn::sumUsage()`, `TurnUsageLedger::billedUsage()` and `NodeUsageFold`), and `LongContextTier` compares the limit with that value. A live voice answer that a plan produced reads it from the same usage. A row without it is one request and is judged on its prompt tokens as before. The budget check between rounds (`GatewayToolLoop::spendGuard()`) and the cost preview (`AiUsageSpecBuilder`) use the same rule.

- **A row has one set of rates.** When some rounds of a run pass the limit and others do not, the whole row is billed at the long-context rates, the rounds below the limit included. A tool loop's prompt grows from round to round, so these are the first rounds of a run that ends above the limit. No run is billed higher than before the change. Costing each round on its own would be exact; it needs the rounds on the row, which holds one price snapshot today.
- **Rows written before that are not corrected.**
- **The chat-run budget estimate** (`ChatRunRates`) knows the long-context rates since #4142, see "Estimates know cache writes and the long-context rates" above.

**A new Gemini 4 model** needs both halves: its id in `Gemini4Models` (the request shape needs it anyway; written tokens are counted for those ids), and the multiple, as an entry here before the date or as `cache_write_multiplier: 1.25` on its rows after it. `ScheduledPriceStepsTest::testEveryGemini4RowIsChargedForCacheWritesFromTheDate` fails when a row of such an id has neither. `gemini-helium`, which Google's caching page lists with the same 4,096-token minimum, has no row yet.

To add such a step, add one entry: `ScheduledPriceStepsTest` fails when no catalog row matches it or a row already authors another multiple. After the date has passed everywhere, write the later multiple into the rows as `cache_write_multiplier`. The seeder has written that value since the date, but only into the rows it manages. A row it preserves (an operator changed it, or it has no catalog fingerprint) holds no multiple and is billed by the entry alone: without the entry it falls back to 1.0. So the entry is deleted only together with a migration that writes the multiple into every stored row of these ids that has none (raw idempotent SQL; a row with another multiple is the operator's and stays). Until that migration ships, the entry stays.

### Google catalog refresh (2026-11-27)

Checked against Google's [models](https://aistudio.google.com/docs/models), [deprecations](https://aistudio.google.com/docs/deprecations) and [pricing](https://aistudio.google.com/docs/pricing) pages on 2026-11-27. Every retired row follows the replacement Google names. `gemini-3.5-flash` and `gemini-3.7-flash` are off the models page and already auto-route to 3.6 and 3.8 Flash. `gemini-3.1-flash-lite` is deprecated (earliest shutdown 2027-05-07) in favour of `gemini-3.5-flash-lite`, and `gemini-2.5-flash-lite` is closed to new API keys, with Google pointing new projects to 3.5 Flash-Lite as well. 3.5 Flash-Lite ($0.30 / $2.50) therefore stays the cheap Google tier; there is no Flash-Lite in the 3.6 or later generation. Retired via the registry, no migration:

| BIDs | `providerId` | Successor |
| ---- | ------------ | --------- |
| 226 / 227 | `gemini-2.5-flash-lite` (closed to new keys) | `gemini-3.5-flash-lite` (356 / 357) |
| 191 / 192 | `gemini-3.1-flash-lite` (shutdown from 2027-05-07) | `gemini-3.5-flash-lite` (356 / 357) |
| 224 / 225 | `gemini-3-flash-preview` | `gemini-3.6-flash` (354 / 355) |
| 237 / 223 | `gemini-3.5-flash` (routes to 3.6 Flash) | `gemini-3.6-flash` (354 / 355) |
| 352 / 353 | `gemini-3.7-flash` (routes to 3.8 Flash) | `gemini-3.8-flash` (350 / 351) |
| 185 / 186 | `gemini-3.1-pro-preview` (no named successor) | `gemini-4-carbon` (433 / 434) |
| 118 | `gemini-2.5-flash-image` (shutdown from 2027-03-15) | `gemini-3.1-flash-lite-image` (358) |
| 37 | `gemini-2.5-flash-preview-tts` (shutdown 2026-12-18) | `gemini-3.8-flash-tts` (451) |
| 229 | `gemini-3.1-flash-tts-preview` (shutdown 2026-12-18) | `gemini-3.8-flash-tts` (451) |

`GoogleProvider`'s SORT, PLAN and SUMMARIZE bindings moved from 3.1 Flash-Lite ($0.25 / $1.50) to 3.5 Flash-Lite, the replacement Google names. The long-context tier for `gemini-3.1-pro-preview` left `CONTEXT_PRICING` with its last live row.

Added:

| BID | Model | `providerId` | Price |
| --- | ----- | ------------ | ----- |
| 450 | Nano Banana 2.1 | `gemini-nano-banana-2.1` | $0.0336 per 1K image (2K $0.0504, 4K $0.113) |
| 451 | Gemini 3.8 Flash TTS | `gemini-3.8-flash-tts` | $0.50 / 1M text input tokens and $9 / 1M audio output tokens through 2026-12-31, then $1.00 and $18 |
| 452 | Gemini 3.8 Flash-Lite TTS | `gemini-3.8-flash-lite-tts` | $0.50 / 1M text input tokens and $6 / 1M audio output tokens through 2026-12-31, then $1.00 and $12 |

`gemini-nano-banana-2.1` has no `-image` suffix, so `GoogleImageGeneration` also routes `gemini-nano-banana-*` ids to the native Gemini image path. The two TTS rows were billed per input character until 2026-12-24, converted from the audio rate at an assumed 15 characters per second; they are billed by the tokens of each answer now, see §"Text-to-speech billed by token".

### Nano Banana 3 (2026-12-09)

Checked against Google's [Nano Banana 3 model page](https://aistudio.google.com/docs/models/gemini-nano-banana-3) on 2026-12-09. The id is stable, with no preview suffix.

| BID | Model | `providerId` | Price |
| --- | ----- | ------------ | ----- |
| 460 | Nano Banana 3 | `gemini-nano-banana-3` | $0.0336 per 1K image (2K $0.0504, 4K $0.113, 8K $0.3402) |

Google bills $30 per 1M image-output tokens; a 1K image is 1,120 tokens. The row carries the 1K per-image rate, like Nano Banana 2.1. The existing `gemini-nano-banana-*` route in `GoogleImageGeneration` sends it to the native Gemini image path, so no provider code changed. It leads the Google model mix for TEXT2PIC and PIC2PIC; the system defaults are unchanged. BID 453 is skipped because an earlier, unshipped row used it.

### Gemini 3.5 Transcribe: the transcript is billed too (2026-12-10)

Read on 2026-12-10 from Google's [pricing page](https://aistudio.google.com/docs/pricing), the rendered page. `gemini-3.5-transcribe` has one tier and two parts: $2.00 per 1M audio input tokens, published as $0.003 per minute (25 tokens per second), and $12.00 per 1M text output tokens, published as $0.002 per minute (175 tokens per minute). Google names about $0.005 per minute for both.

| BID | `providerId` | Before | Now |
| --- | ------------ | ------ | --- |
| 360 | `gemini-3.5-transcribe` | 0.003 `permin` in, 0 `-` out | 0.003 `permin` in, 0.002 `permin` out |

The row held the audio part only since it was added on 2026-09-11 (#1825). A minute was billed at $0.003 against about $0.005 at Google, an undercharge of about 40%. `Version20261210143000` rolls the row out (full row and fingerprint, guarded on the old values).

The transcript is billed at Google's per-minute figure, not per token. A transcription reaches the cost calculation as its audio length only, and a `per_second` row bills `priceIn` and `priceOut` on that length. Never author this row's output per token: `12 per1M` would count seconds as tokens.

Measured on 2026-12-10 with two synthesized recordings without pauses: the audio was exactly 25 tokens per second, the transcript 219 (German) and 228 (English) tokens per minute. That is $0.0056 to $0.0057 per minute at Google, against $0.0055 charged with the 10% markup (the markup was 10 % then). At the default of 2.5% the same minute is charged $0.0051, which is 8 to 10% under what Google bills: the markup no longer covers the gap of this row. Speaker labels and word timestamps did not change the token count; they arrive as annotations. Billing the `candidatesTokenCount` Google reports would be exact. It needs that count carried from `GoogleSpeech` to `CostCalculationService`, and is worth it only if transcription volume grows.

The drift check does not compare this row. LiteLLM lists `gemini/gemini-3.5-transcribe` per token (`2e-06` in, `1.2e-05` out), so the row sits under "Pricing-mode mismatch". The entry already carries `mode: audio_transcription`. If LiteLLM also adds `input_cost_per_second` to it, as its Vertex entry has, the check reads the row as `per_second`, compares our `priceOut` against 0 and reports drift. Record a deviation then.

## Retiring a model

Every retirement above needed its own hand-written migration, and three of them existed *only* to clean up models an earlier release had dropped from the catalog while leaving them live in every install. #1515 replaced that with a registry: `ModelCatalog::RETIREMENTS`, applied by `ModelRetirementSeeder` on every deploy.

**The whole procedure is one entry in `ModelCatalog::RETIREMENTS`, keyed by the id the catalog gives the retired model:**

```php
129 => [
    'providerId' => 'intfloat/multilingual-e5-large', // guard: the row is skipped if the BID now holds something else
    'retiredOn' => '2026-07-28',                      // ships as BMODELS.BRETIREDON
    'successor' => null,                              // catalog key, or null for "no replacement" on purpose
    'reason' => 'Dropped from the HuggingFace inference catalog; a replacement embedding model requires re-indexing.',
],
```

Then `make -C backend test`. No migration, no SQL, and **no second edit on the catalog row**:
`ModelCatalog::rows()` derives `active`/`selectable` from this registry, so a row you keep is
switched off by the entry alone. Removing the row entirely is still fine, but then copy its key
into the entry as `'key' => '<service>:<provider id>:<tag>'` (`ModelCatalog::key()` of the row,
for example `groq:llama-3.1-8b-instant:chat`): an install may hold the model under another id, and once the row is gone the key is the only way to
it. `ModelCatalogRetirementTest` fails a dropped row without one. Setting the flags by
hand used to be a separate step, and forgetting it shipped fresh installs a model they would
offer, select and bill for after the provider had switched it off.

`app:models:check-availability` writes the entry for you. For every model it confirms Gone it
prints the block above, keyed by BID, dated today, with the closest live row of the same provider
and capability as the suggested successor — the same choice the last three retirements made by
hand. Confirm the successor against the provider's own notice before pasting: a matching price
does not prove a matching capability, and `null` stays the right answer when there is no
replacement.

**What the seeder does**, idempotently and on every container start, for each entry whose row exists and still matches `providerId`: stamps `BRETIREDON` and `BSUCCESSORID`, and forces `BACTIVE = BSELECTABLE = BISDEFAULT = 0`. The row is found by its catalog key (`BMODELS.BCATALOGKEY`), so a model that sits under another id on an install is still the one retired; an entry the catalog dropped is found by the `key` its entry keeps, then by the `__catalog_id` mark of a row moved to another id, then as the row at its old id that no live catalog entry claims. `BSUCCESSORID` is the successor's id on this install, also found by its key. A re-run writes nothing. A BID an operator repurposed is skipped with a warning. Rows are never deleted — `BMESSAGES` has FKs into `BMODELS` and **BIDs must never be reused**.

The health monitor (`app:model:health-check`) skips every row that carries `BRETIREDON`. A recorded retirement is expected to be missing, so it is not probed and it must not raise the incident mail. Operator-disabled rows without a date stay in the check so a recovery shows, but they never raise an alert and the status page counts them as "Switched off", not in the "need attention" count. A row the monitor switched off itself (auto-disable) still counts.

The incident mail and the Discord message wait until a model has failed `MODELHEALTH.CONSECUTIVE_FAILURES` checks in a row (default `5`, i.e. ~75 minutes on a 15-minute schedule) so brief provider or WAF blips do not page operators, and then name each model at most once per outage (`BALERTACTIVE`) and at most once per quiet period after recovery (`MODELHEALTH.ALERT_THROTTLE_MINUTES`, default 1440 = 24 hours; the message states the configured value). The state is kept on the health row (`BCONSECUTIVEFAILURES`, `BALERTACTIVE`, `BLASTALERTED`, `BLASTALERTEDKIND`), so a cache flush neither resets the quiet window nor drops the later all-clear, and an unfixed outage does not re-page every 24 hours. Inside the post-recovery quiet period a different model is still reported once it crosses the consecutive-failure threshold, and the same model is reported again only when its problem gets worse (degraded, then offline, then rejected credentials). The all-clear names the models of the incident and is held back while any of them still fails or is inconclusive.

Because nothing checks a retired row any more, its last `BMODELHEALTH` verdict would be frozen at whatever held before the retirement. Each health run therefore deletes the health rows of retired models (`ModelHealthRepository::pruneRetired()`), and the status page (`ModelHealthOverview`) lists retired models in their own collapsed "Retired models" section — with the retirement date and the successor — never inside a provider section and never in the "need attention" count or the Admin badge.

**Why a separate seeder from `ModelSeeder`:** that one treats `BACTIVE`/`BSELECTABLE`/`BISDEFAULT` as operator-owned and never overwrites them, which is right for a live model and wrong for a dead one. A retirement outranks an operator preference — "please keep offering this" on a model the provider switched off only produces a failing request. Keeping the override in its own seeder makes it explicit instead of punching a hole in `ModelSeeder`'s preservation rules.

**`successor: null` is a statement, not a gap.** It means no substitution may be made — an embedding model (a different model is a different vector space; see the `VECTORIZE` warning above) or a provider that shipped no replacement at all. Do not fill it with another provider's model to avoid the null: that assumes an API key the operator may not hold.

**The guard that makes this stick:** `ModelCatalogRetirementTest` snapshots every BID the catalog has ever shipped (`tests/Unit/Model/__snapshots__/model_bids.json`). Drop a model without a retirement entry and it fails, naming the BID. Adding models is expected — re-record and review that the diff is additions only:

```bash
docker compose exec -T -e UPDATE_MODEL_BID_SNAPSHOT=1 backend \
  ./vendor/bin/phpunit tests/Unit/Model/ModelCatalogRetirementTest.php
git diff backend/tests/Unit/Model/__snapshots__/
```

It also enforces that a recorded successor resolves to exactly one live catalog entry and is not itself retired, so a chain of retirements can never repoint an install at another dead model.

**The second guard, `RetiredModelReferenceTest`:** a retired id must not be what any class picks.
The registry switches the catalog row off and the seeder switches the database row off, but neither
can see an id another class spelled out itself — `GoogleProvider::generateImage()` read
`$options['model'] ?? 'imagen-4.0-generate-001'` for a month after Google shut that endpoint down,
on the one path where the caller passes no model. It is not a rare shape: thirteen provider classes
keep a `DEFAULT_CHAT_MODEL` / `DEFAULT_VISION_MODEL` constant, and `GroqProvider`'s still named
`meta-llama/llama-4-scout-17b-16e-instruct` when Groq dropped it (fixed by hand in #1513).

The test flags a retired id anywhere in `backend/src/` where a model is **chosen** — assigned
(`=`, `??=`, which covers a `const` and a parameter default), defaulted (`??`, `?:`) or returned —
and nowhere else on purpose: a retired id is legitimate in a family check
(`str_starts_with($model, 'gpt-5')`), in `AnthropicProvider`'s `SUPPORTED_MODELS` (the ids Claude
Code sends us), and in an OpenAPI `example`. What none of those do is decide which model a request
goes to; 23 such mentions exist and all of them are correct. When it fires, point the choice at the
successor the registry records for that BID.

`ModelCatalogRetirementTest` also fails when `CONTEXT_PRICING` still prices a long-context tier for
a model no live row carries any more — dead config that reads like a live rate. Retiring one tag of
a model whose other tag lives on changes nothing there: the tier is keyed by `providerId` and
applies to every row of that model.

**What the registry does not reach:** prose. `README.md` and `docs/CONFIGURATION.md` advertise
models per provider in editorial summaries, so no test can tell that "Imagen 4" became a lie — it
stayed in both for a month after the shutdown. When a retirement empties a family at a provider
(no live row of that family left), fix the provider's line in both files in the same PR.

### Taking a retirement back

An entry is permanent because a retired model stays retired. It leaves the registry only when the
retirement itself was wrong: the provider serves the model and never stopped. That happened once,
to xAI's `grok-tts` and `grok-stt` (retired 2026-08-20 for a `404` of `GET /v1/models/{name}`,
back on 2026-12-24, #4078). Removing the entry is not the whole way back:

1. **Prove it with the request the app sends**, not with the model endpoint: one real call through
   the provider class, and the provider's price page for the price.
2. **Remove the entry from `ModelCatalog::RETIREMENTS`.** A row the catalog kept is active and
   selectable again on a fresh install. A row the catalog dropped has to be added again.
3. **Ship a migration for existing installs.** `ModelRetirementSeeder` stamps `BRETIREDON`,
   `BACTIVE` and `BSELECTABLE` and never clears them. Template: `Version20261224110000`. It finds
   the row by what it is (service, tag, provider id), writes it only while it still carries that
   retirement's date, and deletes the row's health record, which can only repeat what retired it.
   What an administrator had chosen for `BACTIVE` / `BSELECTABLE` before the retirement is not
   known any more; both go to the catalog's value. Deleted bindings are not restored.
4. **Fix the check that was wrong**, or the monitor retires the row again within the hour: a name
   the provider's model endpoint does not know needs a check of its own in
   `ProviderModelInventory::probe()`.
5. **Give the row a release month** (`ModelReleaseMonths`), and fix the texts that state the
   retirement: the comments on the row, this document, a provider's defaults.

An install that still runs the release before keeps stamping the retirement on every start, and
the migration runs once. Roll every node to the release that carries it before relying on the row.

**Still open (follows separately, #1515):** surfacing retirement state in the admin UI. Stored
bindings (`DEFAULTMODEL`, a widget's `aiModelId`, a prompt's `aiModel`) are rewritten at
resolution time: `ModelConfigService` follows `BSUCCESSORID` to the live successor, and only
falls through to the capability default when the retirement recorded `successor: null`.

## Related issues

- #1313 — provider name casing standardization (P2)
- #1314 — Whisper per-hour/min unit + duration metering (P2) — **fixed in #1316**
- #1315 — gpt-image-1/1.5 flat rate ignores quality/resolution tiers (P2) — **fixed in #1316**
- #1317 — Higgsfield videos priced per_second but billed per-clip in credits (P2)
- #1318 — app:sync-model-prices clobbers non-per-token models (P2) — **fixed in #1316** (mode guard)
- #1319 — long-context token tier not applied (flat base rate above 200k/272k) (P3) — **fixed in #1316**

## Transcription (STT) metering — #1314

External speech-to-text (OpenAI/Groq Whisper, Mistral Voxtral) is billed on the audio duration the provider returns. Mistral returns it as `usage.prompt_audio_seconds` (read live on 2026-12-24); `MistralProvider::transcribe()` read another field until then, so a Voxtral transcription reported no duration and was recorded without a cost. `AiFacade::transcribe()` is the single choke point every external call passes through (local whisper.cpp bypasses it and is free), so `TranscriptionUsageRecorder` records the cost there exactly once, under its own `TRANSCRIPTION` action (kept separate from the zero-cost `FILE_ANALYSIS` quota event and from `AUDIOS`, which is TTS). Catalog: whisper/Voxtral carry `pricing_mode: per_second` with their natural `perhour`/`permin` unit; `normaliseToPerUnit()` converts to per-second.

The audio length is the only quantity a transcription is billed on, and `priceIn` and `priceOut` are both multiplied by it. Most providers charge the audio only, so `priceOut` is 0. Gemini 3.5 Transcribe (BID 360) also charges the transcript and authors it as a second per-minute price; see §"Gemini 3.5 Transcribe: the transcript is billed too".

## Text-to-speech billed by token — #4034

Google bills Gemini TTS for the text it reads and for the audio it returns, both by token. The two rows (BID 451 `gemini-3.8-flash-tts`, BID 452 `gemini-3.8-flash-lite-tts`) are plain per-token rows with Google's own rates: `priceIn` is the text input rate, `priceOut` the audio output rate, both per 1M tokens, and there is no `pricing_mode`. `json.audio_tokens_per_second` (25, from Google's pricing page: "Audio tokens correspond to 25 tokens per second of audio") marks a row as billed this way.

Until 2026-12-24 the rows held a price per input character, converted from the audio rate at an assumed 15 characters per second of speech. That holds for running text only. Four real calls of 2026-12-24 through `AiFacade::synthesize()` (voice Kore, one sentence of English prose of 108 characters and one line of numbers, a date and a phone number of 69 characters), each with the usage row it wrote:

| Model | Text | Audio | Text / audio tokens reported | Google charges, and the row now bills | Per character the row billed |
| ----- | ---- | ----- | ---------------------------- | ------------------------------------- | ---------------------------- |
| Flash TTS | prose, 108 chars | 6.36 s | 23 / 159 | $0.001443 | $0.001620 |
| Flash TTS | numbers, 69 chars | 21.04 s | 70 / 526 | $0.004769 | $0.001035 |
| Flash-Lite TTS | prose, 108 chars | 6.72 s | 23 / 168 | $0.001020 | $0.001080 |
| Flash-Lite TTS | numbers, 69 chars | 18.16 s | 70 / 454 | $0.002759 | $0.000690 |

The reported audio tokens are the length of the audio at 25 tokens a second, rounded up (7.06 s of audio were 177 tokens in a fifth call). The length is that of the `data` chunk of the WAV file Google returns; a `C2PA` provenance chunk of about 8 KB follows it and is not audio, so the size of the file overstates the length by about 0.15 seconds. For the numbers Google charged 4.0 to 4.6 times what the usage row billed.

**Where the tokens come from.** Both models answer `generateContent` with `usageMetadata.promptTokensDetails[{modality: "TEXT", tokenCount}]` and `usageMetadata.candidatesTokensDetails[{modality: "AUDIO", tokenCount}]`. `GoogleSpeech::synthesize()` keeps them with the length of the audio it stored (`App\Model\SpeechTokenUsage`), `GoogleProvider` hands them out once (`ReportsSpeechUsageInterface`), and `AiFacade::synthesize()` returns them as `speech_usage`. A streamed call (`synthesizeStream()`) goes through `synthesize()` and reports the same to the pipeline once its last chunk went out. Every writer of an `AUDIOS` usage row puts them into `media_usage` next to `characters`: `AiUsageSpecBuilder` (the pipeline hook), `VoiceReplyStep`, `EmailVoiceReply`, `WhatsAppSpeechUsage` (the spoken reply to a WhatsApp voice note, since 2026-12-25), `MediaGenerationRun`, and `SyncMediaJobGenerator` for a detached job. The row of a streamed call carries the same `media_usage` under its own action, see below. The call carries the id of the model it calls: a caller that names a model passes that model's `model_id` (`MediaGenerationRun`, `SyncMediaJobGenerator`, `DesktopGeneratedMediaService`), and without one the id of the `TEXT2SOUND` default is used only when the model called is that default. Before 2026-12-25 `synthesize()` reported the default's id for every model, so with `AI.USAGE_HOOK=on` the hook priced another model's row at the default's rates.

**The read-aloud of the web chat has a row of its own, `READ_ALOUD`, since 2026-12-25 (#4138).** The chat asks `/api/v1/tts/stream` for one stream per sentence. Until then such a request was made on the operator's key without a usage row in any mode of `AI.USAGE_HOOK`, and without a check before it. `App\Service\Media\ReadAloud` now admits each request before the provider is called (the limit of the action, then the cost budget where it is enforced, `PremiumFeatureGate::isCostBudgetEnforced()`; a refused request is answered with `429`, also when the hook refuses for the limit) and writes one `READ_ALOUD` row when the stream has ended, with the model id, the characters and the speech tokens the provider reported. It is priced like an `AUDIOS` row of the same model. With the hook on, the hook writes that row and the caller's writer returns it; the three modes store the same row.

The row is not an `AUDIOS` row on purpose. The `AUDIOS` allowance counts stored audio (a voice reply, a generated file): a plan allows 3 in total or 20 a month, and one answer read aloud has more sentences than that. A `READ_ALOUD` row counts toward the cost budget and uses up no `AUDIOS`. No limit on the number of read-aloud requests is seeded; `RateLimitService::checkLimit()` reads `READ_ALOUD_HOURLY`, `READ_ALOUD_MONTHLY` and `READ_ALOUD_TOTAL` from `RATELIMITS_<LEVEL>` like the limit of every other action, so a row there limits it. That table has no environment variable for any action, so such a limit is a database row today. A new installation closes read-aloud for the Free plan together with its other quotas: `FreshInstallDefaults` writes `READ_ALOUD_TOTAL` 0 to `RATELIMITS_NEW` when the first administrator is created. An installation that existed before has no such row. A listener who leaves after the first chunk still leaves the row, in every mode: the provider has made the sentence by then. That row holds the characters and not the tokens the provider reports after the last chunk, so its audio is estimated. A stream the provider fails in, or one nobody read a chunk of, leaves no row. Requests made before 2026-12-25 have no row and are not added.

**What a usage row is billed by.** `CostCalculationService::speechUsage()` turns `media_usage` into the tokens of the row (text input as prompt tokens, audio output as completion tokens) for a row with `audio_tokens_per_second`, from the best source the call has:

| `media_usage` holds | Audio tokens | `BESTIMATED` |
| ------------------- | ------------ | ------------ |
| `speech_tokens.audio_out` (Google reported them) | as reported | 0 |
| `audio_seconds` only (an answer without usage) | seconds × `audio_tokens_per_second`, rounded up, which is how Google counts them (see above) | 0 |
| `characters` only (no answer: a cancelled or a detached job before it ran) | characters ÷ 15 × `audio_tokens_per_second`, rounded up | 1 |

Text tokens are the reported ones, else characters ÷ 4. An answer without usage is therefore never billed at zero, and the estimate of a call without an answer is in the same unit as the charge. The estimate uses the 15 characters per second the per-character rate was converted with, so it equals what such a call cost before. `RateLimitService::recordUsage()` and `AiUsageSpecBuilder::preview()` both ask `speechUsage()`, then bill the tokens like any per-token call: price history, the dated step of 2027-01-01 by the request's own time, the markup.

**A row without speech costs nothing.** A "read this aloud" turn writes more rows that name the speech model than the row of the speech: the `MESSAGES` row of the turn (every channel writes one, with the model that answered). Until 2026-12-25 the chat stream added an `AUDIOS` row of its own when a job in the background made the audio (see below). Neither holds `media_usage`. A usage row without tokens is estimated from its text (bytes ÷ 4), and on a per-token row that estimate is priced: the request was charged at the text rate on each of these rows, and the placeholder answer at the audio rate, on top of the row of the speech. For a row with `audio_tokens_per_second` that has neither speech to count in `media_usage` nor a `usage` of its own, `speechUsage()` therefore answers with a usage of zero tokens marked `without_speech`, and `SpeechTokenUsage::billable()` drops what the estimate is made from (`input_text`, `input_bytes`, `response_text`, `response_bytes`, `tokens`): the row is written with 0 tokens and $0.00 and still counts the request for the limits. Rows of every other model are estimated as before. On a media row with a price per image, second or character the estimate is priced at that figure divided by 1,000,000, a few millionths of a dollar a turn.

**A file a job in the background makes has one row, the job's (#4139, since 2026-12-25).** The plan counts rows (`RateLimitService::checkLimit()` counts the `BUSELOG` rows of the action), and a turn whose image, film or audio a background job makes wrote two: one at the end of the turn, with no cost, and one when the job ended, with the model and the cost. One file used up two of the account's `IMAGES`, `VIDEOS` or `AUDIOS`. A turn now writes its media row only for a file it made itself (`App\Service\Media\TurnMediaRow`, used by the web stream, the mail turn, the webhook and the MCP chat tool); the job's row, written by `MediaJobUsageRecorder` when the job completes, is the record. A job that fails or is cancelled leaves no row. Because the row comes later, `MediaTurnBudget` holds the account's jobs that are still being made against what the plan has left, as `ChatRunMediaRoom` already did for a chat run: with two audios left and two being made, the next one is refused; the refusal names the limit that is used up, the hour's when it is the tighter one. A job whose chat was deleted while it ran is still billed when it completes (`MediaJobMessageSync`). A turn that was refused because the account already runs as many jobs as it may started no job and writes no row. Rows written before are not corrected, so a month that began before the change still holds the double rows.

Known limits of the held jobs: the check and the start of a job are not one step, so two requests at the same moment can both pass on the last place; the ceiling of jobs per account bounds that. With `AI.USAGE_HOOK` at `on`, an image job's row is written by the hook when the provider answers, a few seconds before the job is done: for that time the file counts as a row and as a running job, and a request can be refused although one place is left. A spoken reply made in the turn itself (`VoiceReplyStep`, the WhatsApp voice reply) asks the rows alone, not the running jobs.

A TTS row of a provider that bills the characters itself (Mistral Voxtral, xAI Grok TTS) keeps `pricing_mode: per_character` and is not touched by any of this.

**Existing installs.** `Version20261224120000` moves both rows from the price per character to the token rates of the same side of the 2027-01-01 step, removes `pricing_mode` and `mode_prices.input_cost_per_character`, and adds `audio_tokens_per_second`. It writes the price only: a name, description or voice an operator changed stays, and the catalog fingerprint is renewed only where it matched before. It keeps a row whose price is not the catalog's (another price per character, another unit) and a row with an open price-history interval at another price; such a row stays billed per character at the operator's price, and has no dated step any more. `down()` restores the price per character.

> Rolling deploy: a release older than this one reads a per-token TTS row without tokens and bills the call at zero. Between the migration and the last old container, a Gemini TTS call answered by an old container is not billed. Roll the containers promptly after the migration, and run `down()` before going back to an older release.

## Image quality/size tiers — #1315

gpt-image bills a different per-image price per quality × size (e.g. gpt-image-1 low 1024² = $0.011, high 1024² = $0.167). The catalog encodes this as `json.quality_prices[quality][size]` with `default_quality`/`default_size` fall-backs; `CostCalculationService::calculateMediaCost()` picks the exact tier from the `quality`/`size` carried in `media_usage`. The generation handlers/services forward the quality and the size; unknown/`auto` quality falls back to `default_quality`. Models without `quality_prices` keep their flat `priceOut` (no regression).

The size in `media_usage` is the one that was rendered, not the one that was asked for. `POST /api/v1/media/generate` measures the stored file, a chat turn takes the row of the shape the provider reports, or the requested size when it reports none, and `/v1/images/generations` stores no file and measures the first image the provider returned (without its bytes: the requested size, `auto` as 1024x1024). A caller can ask for any size (`size` or `aspect_ratio`), so a size often has no row of its own. `ImageTierSize::priced()` then picks the row of the same shape (square, portrait or landscape), or `default_size` when that shape has no row, and multiplies its price by the pixel count of the picture over the pixel count of the row, never by less than 1: a 2048x3072 picture costs four times the 1024x1536 row, a 768x1152 one costs the 1024x1536 row. Verified prices (per image):

| Quality | gpt-image-1 1024² / portrait+landscape | gpt-image-1.5 1024² / portrait+landscape | gpt-image-2.5 (both) 1024² / portrait+landscape |
| ------- | -------------------------------------- | ---------------------------------------- | ----------------------------------------------- |
| low | $0.011 / $0.016 | $0.009 / $0.013 | $0.00588 / $0.00474 |
| medium | $0.042 / $0.063 | $0.034 / $0.05 | $0.01317 / $0.01029 |
| high | $0.167 / $0.25 | $0.133 / $0.20 | $0.05268 / $0.04116 |
| xhigh | — | — | $0.09366 / $0.07377 |
| max | — | — | $0.21072 / $0.16464 |

GPT Image 2.5 Flare and Sunburst share OpenAI's token rates ($5/1M text in, $8/1M image in, $30/1M image out) and the same calculator token counts. `xhigh` / `max` are 2.5-only. Official source: [image generation guide](https://developers.openai.com/api/docs/guides/image-generation) calculator (output tokens × $30/1M; excludes prompt/input-image tokens).

### GPT Image 2.5 / 2.6: billed from the reported tokens

OpenAI bills GPT Image per token, and every answer reports the tokens, so these four rows (BID 348, 349, 457, 458) are billed exactly; the quality × size table above is only the fallback.

- **Images API** (`/v1/images/generations`, text2pic): `usage.input_tokens_details.{text_tokens,image_tokens}` and `usage.output_tokens`. No cached tokens on this endpoint.
- **Responses API** (pic2pic with the image tool): `tool_usage.image_gen` carries the same fields plus `cached_tokens_details.{cached_text_tokens,cached_image_tokens}`. The mainline model that calls the tool (`gpt-6.1-terra`, `OpenAIImageGeneration::pickResponsesModel()`) is reported separately in `usage` and billed at its own chat row.

`OpenAIImageGeneration` puts the parsed usage (`App\Model\ImageTokenUsage`) on the first returned image as `token_usage`. Every image billing site copies it into `media_usage.tokens` (`MediaTurnBilling`, `SyncMediaJobGenerator` for detached jobs, `AiUsageSpecBuilder`, `OpenAiImageGenerationService`, `MediaGenerationService`). `CostCalculationService::calculateMediaUsageCost()` then bills, at the rates in the row's `meta` (`ImageTokenRates`):

| Tokens | Rate per 1M |
| ------ | ----------- |
| text input, not cached | `text_input_price_per_1M` ($5) |
| text input, cached | `text_cached_input_price_per_1M` ($1.25) |
| image input, not cached | `image_input_price_per_1M` ($8) |
| image input, cached | `image_cached_input_price_per_1M` ($2) |
| output | `image_output_price_per_1M` ($30) |

OpenAI publishes no text-output rate for these models, so all output tokens are billed at the image output rate. A missing cached rate bills cached tokens at the full input rate. The price snapshot of the usage row says `pricing_mode: per_image_token` and keeps the token counts. An answer without a usage split is logged as a warning and billed from `quality_prices`, which for 2.6 reuses the 2.5 token budgets (no per-image prices are published for 2.6).

> Rollout caveat: catalog price/JSON changes reach the DB via `ModelSeeder` only for rows still matching their seeded fingerprint. Fresh installs get the correct values; rows an admin edited in the UI are **preserved** and must be updated by a data migration — see §"Production rollout to existing installs".

## Long-context tiers — #1319

Some providers charge a higher per-token rate for the **whole request** once the prompt crosses a token threshold (Gemini 3.1 Pro and Grok above 200k, GPT-5.x / GPT-6 above 272k — roughly input ×2, output ×1.5). Billing only the flat base rate under-bills large-context requests. The tiers live in `ModelCatalog::CONTEXT_PRICING` keyed by `providerId` (one place, applies to every BTAG row of a model — the tier is a model property, not a per-row one) and are read via `ModelCatalog::contextPricing()`. `CostCalculationService::calculateCost()` switches input, output **and the cached-input rate** to the above values when the prompt of one request is above the threshold (`LongContextTier`; a row that sums several requests is judged on the largest of them, see [Dated cache-write steps](#dated-cache-write-steps) — #4137); models without a tier are unaffected. Prices are per 1M tokens, same unit as base `priceIn`/`priceOut`, and are read from the current catalog (not the historical snapshot) — acceptable because tiers are stable and rare.

The cached rate rises with the tier at every provider ("2x input **and cache** rates" at OpenAI; Gemini and xAI publish an explicit long-context cache row), and it is always exactly 2× the short-context rate — `ModelCatalogTest::testLongContextTiersDoubleTheCachedInputRate()` enforces that, and also that no tiered model omits its cache rate. A model sold **without** a cached-input discount still states a cache rate, equal to its plain input rate, because an omitted rate would fall through to the 50% default discount and halve the bill.

| Model | Threshold | Base in/out (cache) | Above in/out (cache) |
| ----- | --------- | ------------------- | -------------------- |
| gpt-6-astra | 272k | 10.00 / 50 (1.00) | 20.00 / 75 (2.00) |
| gpt-6-sol | 272k | 2.00 / 10 (0.20) | 4.00 / 15 (0.40) |
| gpt-6.1-sol | 272k | 2.00 / 10 (0.10) | 4.00 / 15 (0.20) |
| gpt-6.1-terra | 272k | 1.00 / 5 (0.05) | 2.00 / 7.5 (0.10) |
| gpt-6.2-astra | 272k | 8.00 / 40 (0.40) | 16.00 / 60 (0.80) |
| gpt-6.3-astra | 272k | 8.00 / 40 (0.40) | 16.00 / 60 (0.80) |
| gpt-6.2-sol | 272k | 2.00 / 10 (0.10) | 4.00 / 15 (0.20) |
| gpt-6-luna | 272k | 0.10 / 0.50 (0.01) | 0.20 / 0.75 (0.02) |
| gemini-3.1-pro-preview | 200k | 2.00 / 12 (0.20) | 4.00 / 18 (0.40) |
| grok-4.5 | 200k | 2.00 / 6.00 (0.30) | 4.00 / 12.00 (0.60) |
| grok-4.6 | 200k | 2.00 / 6.00 (0.50) | 4.00 / 12.00 (1.00) |
| grok-4.7 | 200k | 2.00 / 6.00 (0.50) | 4.00 / 12.00 (1.00) |

## Prompt-cache mechanics — read before touching a cache rate

Cache billing has three independent knobs, and getting any of them wrong is invisible in normal testing because a cache hit needs a repeated prefix:

1. **Cache-read rate** — `json.cache_read_price_per_1M` on the model row. When a row authors nothing, `CostCalculationService` falls back to `CACHE_READ_DISCOUNT_DEFAULT` (50%), which is right for the GPT-4o generation but **5× too expensive for everything from GPT-5 up and for Gemini Pro**, where reads are 0.1× the input rate. Author the explicit price on every new row; `ModelCatalogTest::testCachedInputRateIsAuthoredOnEveryVariant()` pins the current lineup. A model sold with **no** cached-input discount gets its plain input rate authored as the cache rate — the fallback cuts in on a *missing* key, not on a missing discount, so leaving it blank would under-bill by 2× instead.
2. **Cache-write multiplier** — `json.cache_write_multiplier`. OpenAI began charging for cache *writes* with GPT-5.6 (1.25× the uncached input rate); GPT-5.5 and earlier incur "no additional cache-write charge", so the field belongs only on the GPT-5.6 family and GPT-6 (Astra / Sol / Luna). Anthropic keeps its provider-wide 1.25× / 2.0× (1-hour TTL) constants. Google charges 1.25× on Gemini 4 from 2027-01-12; until that date is folded into the rows it lives in `ScheduledPriceSteps` (see "Dated cache-write steps"), and the written tokens are derived, because Google reports no count.
3. **Long-context cache rate** — `cache_price_in_above` in `CONTEXT_PRICING`, see the table above.

The daily drift check (`app:sync-model-prices --dry-run --fail-on-drift`) compares the **effective** cache-read and cache-write rates billing would charge (authored `cache_read_price_per_1M` / `cache_write_multiplier`, or the provider fallback from `CachePriceResolver`) and the long-context tier in `CONTEXT_PRICING` against the matching LiteLLM fields. A missing override that would silently fall back to the wrong rate is drift. A cache or tier difference alone is only reported, never written.

The provider must also report the token counts, and the field names differ: OpenAI's Responses API returns `usage.input_tokens_details.cached_tokens` and `…cache_write_tokens`, Chat Completions uses `prompt_tokens_details`, Anthropic uses `cache_read_input_tokens` / `cache_creation_input_tokens`. The internal pipeline normalises all of them to `cached_tokens` / `cache_creation_tokens` — so an internal key that *looks* right can still be reading a provider key that never exists. `OpenAIProvider` did exactly that (`cache_creation_tokens` instead of `cache_write_tokens`), which kept written tokens at 0 and billed them as ordinary input. The right key was not enough either: the SDK (`openai-php/client` 0.22) keeps only `cached_tokens` of the Responses input details, so until 2026-12-29 the count was dropped before our code saw it. `OpenAIResponses` now takes it from the raw answer (`OpenAIResponsesFormat::withCacheWrites()`). When adding a provider, verify the key against the provider's own cost-calculation example, not against our internal name, and test it with a raw answer through the real client (`OpenAICacheWritesTest`). Rows written before that date are not corrected.

**What the prompt count includes differs too.** OpenAI's `prompt_tokens` / `input_tokens` and Google's `promptTokenCount` include the tokens read from the cache (and, on the Responses API, the ones written to it). Anthropic's `input_tokens` leaves both out. Billing takes the first form: `calculateCost()` subtracts cached and written tokens from the prompt count. The Messages gateway answers in Anthropic's form, and `MessagesUsage::toRateLimitUsage()` adds the cache fields back to `input_tokens` for billing. A translator for an upstream of the first form therefore builds its usage with `MessagesUsage::fromInclusivePrompt()`, which takes the cache tokens out of `input_tokens`. Until 2026-12-24 the OpenAI and Gemini translators handed the whole prompt count on as `input_tokens`: a cached token was billed at the input rate and again at the cache rate, and a client saw a context larger than it was. The gateway's Responses path also reads `cache_write_tokens` since that day; before, it billed written tokens as ordinary input.

> The `claude-sonnet-4-5` tier was dropped together with that model's catalog rows (retired 2026-07-27, see `Version20260727120000`). No current Claude model has a long-context tier — the 5-series bills one flat rate across its 1M window.

## Production rollout to existing installs

`ModelCatalog` is the source of truth, but a catalog change only reaches an **existing** DB row via `ModelSeeder` when that row still matches its seeded fingerprint. Rows an operator edited in the admin UI are **preserved** and never auto-updated — so a price correction can silently fail to reach production. The repo's convention (see `Version20260712120000/130000/140000`) is to ship a **Doctrine data migration** with idempotent, raw `UPDATE BMODELS ... WHERE BPROVID = :provid` for corrections that must land regardless. Rules:

- Raw `addSql()` only — never touch the `Schema` API (`hasTable()`/`getTable()`); the Galera comparator throws on the shared cluster.
- Idempotent: fixed value UPDATEs / `JSON_SET` re-run to the same result; a `providerId` change guards on the old `BPROVID` so a re-run is a no-op.
- Never touch operator-owned columns (`BSELECTABLE`, `BACTIVE`, `BISDEFAULT`, `BSHOWWHENFREE`).
- **Look at `BMODEL_PRICE_HISTORY` too.** Billing reads a model's open interval before its `BMODELS` row; only without one is the row the price. The next `app:seed` closes an interval that disagrees with a row the seeder manages (see "Who owns a per-token price"). A row that stays an operator's, and an interval an administrator opened, are left alone, so a correction that must reach them also closes the interval at the old price and opens one at the new (template: `Version20261222160000`).
- **A migration that force-updates a catalog-owned column MUST refresh `BJSON.__catalog_fingerprint` too.** This is the trap that cost us Sol: `Version20260830190000` rolled out the 2026-08-21 price cut with a bare `UPDATE BMODELS SET BPRICEIN/BPRICEOUT`, leaving the stored fingerprint describing the old 5/30 row. `ModelSeeder` recomputes the fingerprint from the row it reads, sees `stored !== recomputed`, and classifies the row as an operator edit — so BIDs 251/252 were **preserved out of every catalog update for the next two weeks**, and this release's cache rates would have skipped them as well (`Version20260904120000` repairs it). A force-update that "wins" once but freezes the row forever is worse than no migration at all. Write the full row with a matching fingerprint instead, following `Version20260819080000` / `Version20260904120000`: a frozen local copy of `ModelCatalog::fingerprint()` plus the exact catalog snapshot, json key order included, since the hash covers the encoded payload.
- After writing one, verify the row is genuinely back under catalog management: `make -C backend migrate && make -C backend seed` must report `preserved=0` for `models`. A non-zero count names rows that will silently ignore every future price change.

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 2: Administration, Security & Billing (7/9)**  
> **← Previous:** [2.6 Payment Channels & Store IAP](PAYMENTS_CHANNELS.md) · **Next:** [2.8 Resolving Model Price Drift →](PRICE_DRIFT_PROCEDURE.md)
