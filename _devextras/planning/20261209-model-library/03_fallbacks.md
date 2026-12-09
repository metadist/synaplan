# 03 — Backups per purpose

Part of [`00_master_plan.md`](./00_master_plan.md). Steps `ML8`–`ML11`.
Decisions 00 #20–#24.

## 1. Words

| Word | Meaning |
| ---- | ------- |
| **Purpose** | One `DEFAULTMODEL` slot: CHAT, SORT ("choosing a topic"), PIC2TEXT ("reading images"), SUMMARIZE |
| **First model** | The model a purpose has today: the person's, the group's or the workspace's `DEFAULTMODEL` value |
| **Backup** | A model that answers when the first model cannot. At most two per purpose |
| **Chain** | The first model and its backups, in order |

## 2. Storage and layers (ML8)

| Layer | Where | Value |
| ----- | ----- | ----- |
| Person | `BCONFIG`, owner = person, group `MODELFALLBACK`, setting = purpose | JSON list of at most two model keys, e.g. `["tensorx:z-ai/glm-5.3:chat", "groq:openai/gpt-oss-120b:chat"]` |
| Group | `BGROUPCONFIG`, same group and setting | Same; merge FIRST, like `DEFAULTMODEL`: one group's chain wins whole, chains are never mixed |
| Workspace | `BCONFIG`, owner 0 | Same |
| Cost guard | setting `<PURPOSE>_ALLOW_DEARER` at the same three layers | `0` or `1`, default `0` |

Keys, not ids: a key means the same model on every install, survives a row
being re-created, and matches how group policies and default seeds already
store models. A catalog key resolves through `ModelCatalog::findBidByKey()`,
a runtime key through the live match `GroupPolicyService` already uses for
allow-lists.

Group chains exist only for the purposes that have a group default today
(`PolicyAllowList::DEFAULT_MODEL_SETTINGS`: CHAT and PIC2TEXT among the v1
purposes). SORT and SUMMARIZE chains are set by a person or the workspace.

**A locked purpose stays locked.** When the administrator locks a purpose's
default, the member uses the workspace's chain and cannot set one; the UI
says "Set by your administrator". A backup answering would otherwise undo
the reason for the lock.

**Checks on save.** Every key must be a model this person may use now, must
fit the purpose (its tag, and structured output for SORT, image input for
PIC2TEXT), and must differ from the first model and from the other backup.

## 3. Before the call (ML8)

`FallbackChainResolver::firstUsable(?int $userId, string $purpose): ?int`
reads the chain through `LayeredConfigResolver`, skips every entry the
person may not use or that cannot serve now (no key, inactive, offline,
paused, off the shelf), and returns the first one left, or null.

Resolution order for a purpose, with the one new step in bold:

1. The configured first model (person, then group, then workspace).
2. Its catalog successor, when it was retired.
3. **The first usable backup.**
4. Today's last-resort pick (`firstUsableModelForCapability()`).
5. The configured binding, unchanged, when nothing can serve.

`ModelConfigService` is frozen at 1,327 lines. Step 3 enters
`getDefaultModel()` as one call in front of the existing last-resort call,
and the file must not grow: the last-resort call moves into the resolver
with it. `resolveUsableModelId()` falls back through `getDefaultModel()`
already, so it needs no change.

`FallbackModels::after()` (document steps) asks the person's CHAT chain
first, then today's choice by provider and price, and still returns at most
two models.

## 4. During the call (ML9)

### 4.1 The runner

`ModelFailover` wraps one call: purpose, person, first model, the request,
and the chunk callback. It sends the request. If the call fails before any
chunk reached the person, it applies §4.2 and sends the same request to the
next backup. An empty chain means no second call, exactly as today: the
reply shows the error and "Try again with another model".

"Reached the person" is the first content chunk **or** the first reasoning
chunk, because reasoning is shown live. The pipeline already marks that
moment (`AiCallPipeline::releaseOnFirstChunk()`).

### 4.2 What each failure does

| `ChatFailureReason` | Before the first chunk |
| ------------------- | ---------------------- |
| `RateLimited`, `Timeout`, `UpstreamUnavailable`, `ModelUnavailable` | Next backup |
| An open circuit (`AiCallRefusal::circuitOpen`) | Next backup at once, without waiting for a timeout |
| `ContextLengthExceeded`, `RequestTooLarge` | Next backup whose context window is larger than the first model's; none, no switch |
| `AuthFailed`, `QuotaExceeded` (at the provider) | Skip every backup of the same provider; next provider |
| `SchemaMismatch` | Only for SORT, after the structured-output healing loop has run |
| `ContentFiltered` | Never. Another model is not a way around a content rule |
| `Unknown` | Next backup, once |

Never: after the first chunk, after a stop by the person (`TurnStop`), and
when the Synaplan budget cannot cover the backup's estimate (the budget
check runs before each call, as for any call).

Limits per turn: two extra calls and 30 extra seconds. While it switches,
the stream sends a processing status ("Trying {model}…"), so a longer wait
has a reason on screen.

### 4.3 Where it runs

| Caller | Purpose | Notes |
| ------ | ------- | ----- |
| Chat, streamed and buffered (`ChatModelSelector`, the stream executor) | CHAT, PIC2TEXT | First |
| The chat loop of row 46 | CHAT | Uses the same runner, not its own copy |
| `MessageSorter` | SORT | The backup sorter runs before today's fallback to the `general` topic. An auth failure still rethrows when no backup of another provider is left |
| Summaries | SUMMARIZE | |
| Document steps (`ModelFallbackRecovery`) | CHAT | Reads the chain through `FallbackModels` (§3) |

Not in v1: tool calls inside a running loop (the loop retries on its own),
pictures, video, speech and live voice.

### 4.4 What is recorded

- The failed attempt is recorded like any failed call today, so the health
  monitor and the circuit breaker keep working unchanged.
- The answering call writes its usage row as usual, with
  `BMETADATA.fallback_from` (model id) and `fallback_reason`.
- The message stores `model_fallback {from, to, reason}`.
- The admin Model status page counts, per model, how often a backup
  answered for it today and the most common reason.

## 5. The cost guard

A backup whose output price is more than twice the first model's is
skipped, unless the person ticked "Allow a backup that costs more" for that
purpose. A backup without a known price counts as dearer. The Auto row
counts at its cap. A group or the workspace can set the tick for its
members; a person's own tick wins for their own chain.

## 6. What the person sees

The processing line of the reply:

| Situation | Line |
| --------- | ---- |
| Normal | Answered by {model} |
| Backup after a failure | Answered by {backup}. {first} {reason} |
| Backup before the call | Answered by {backup}. {first} {reason} |

`{reason}` is one short phrase per cause: "was busy" (rate limited), "did
not answer in time" (timeout), "was not reachable" (outage), "is no longer
offered" (withdrawn), "is paused because its price is above the workspace
limit", "is out of credit at {provider}", "cannot read a message this long".
Five locales. The failure copy rules of the UX contract apply (U8).

## 7. Strategies (ML11)

A strategy fills the chains for every purpose the person may change, from
the models they may use now, and shows the result before anything is saved.

| Strategy | Picks |
| -------- | ----- |
| Lowest cost | The cheapest models that fit, by blended price (3 × input + output) ÷ 4 |
| EU only | Models with `jurisdiction` EU, DE or local. A purpose without one keeps its model, and the preview says so |
| Best quality | The highest `BQUALITY`, the cheaper one on a tie |
| Fastest | The lowest median latency this install measured in `BUSELOG.BLATENCY` over seven days; a model without 20 calls is left out |

Every strategy takes backups from another provider than the first model
first, because one provider's outage takes all its models down at once.

The preview lists, per purpose, the current chain, the new chain, and why.
"Apply" writes the person's `DEFAULTMODEL` and `MODELFALLBACK` values;
locked purposes are not touched. "Restore my previous setup" brings back the
values before the last "Apply" (kept as `MODELFALLBACK.PREVIOUS`, one level).

## 8. API

| Method and path | Body | Answer |
| --------------- | ---- | ------ |
| `GET /api/v1/config/models/fallbacks` | — | Per purpose: `{chain: [{modelId, key, name, usable, reason}], allowDearer, source: user, group, workspace or admin, locked}` |
| `PUT /api/v1/config/models/fallbacks/{purpose}` | `{chain: [model id or key], allowDearer}` | The purpose's chain after the checks of §2. Administrators may pass `scope=instance` for the workspace, as on the defaults route |
| `POST /api/v1/config/models/strategy` | `{strategy, apply}` | The preview; with `apply: true`, the saved result |
| `POST /api/v1/config/models/strategy/restore` | — | The restored chains |

Group chains go through the existing group policy route with the
`MODELFALLBACK.*` keys. `POST /api/v1/config/models/defaults` keeps its
contract and has no chain field, so an older app that saves a default never
touches a chain. `{purpose}` is a fixed list, not an object id; the route
gets a `RouteAccessProbe` that proves another account's chain is untouched.

## 9. Tests

- `RoutingCharacterizationTest` stays as it is. A new test runs every
  existing resolution fixture with empty chains and asserts the same model
  id for every purpose.
- Unit tests for each row of §4.2, the first-chunk boundary for content and
  for reasoning, the cost guard, the provider-wide skip, the context-window
  rule, a stop, a budget refusal and the 30-second limit.
- `ModelSeeder::TEST_MODELS` gains two test-only models that fail on
  purpose before their first chunk (`test-fails-rate-limited`,
  `test-fails-timeout`, negative ids, dev and test only), served by the test
  provider.
- E2E: J-ML-4 and J-ML-5 on those models.
