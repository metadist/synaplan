# 05 — Upgrades and compatibility

Part of [`00_master_plan.md`](./00_master_plan.md). Decision 00 #26 and the
compatibility rules every step of this plan follows. Binding:
[`docs/MIGRATIONS.md`](../../../docs/MIGRATIONS.md).

## 1. Five rules

1. **Additive only.** No column, field, route, setting or event is renamed,
   removed or given a new meaning. New state goes into new fields.
2. **Off means today.** With `MODELLIBRARY.ENABLED = 0` and every
   `MODELFALLBACK.*` empty, every answer, default, price and route is what it
   was before the upgrade. `RoutingCharacterizationTest` and the seeder tests
   pin it.
3. **Absent means default.** Every new setting has its default in code, so
   an install that upgrades needs no seeder run and no data migration to get
   it.
4. **Keys across installs, ids inside one.** Anything that may travel
   (group policies, backups, shelves, profiles pinned from the environment)
   names a model by key, never by id.
5. **Older clients keep working.** The app builds in the stores, Desktop,
   the Outlook add-in, the Nextcloud, OpenCloud and ownCloud apps, and API
   clients see more rows and new fields, never a changed or missing one.

## 2. Id ranges (ML0)

### 2.1 The problem, measured

- `ModelCatalog` assigns ids by hand: 221 rows, ids 13 to 459 (W5).
- Every row created at runtime takes the auto-increment id: an
  administrator's "Add model" (`AdminModelsService::createModel()`) and
  every endpoint import (`ModelImportApplier`).
- On this machine `BMODELS`' next auto-increment value is 460, the same id
  the next catalog row will get (W5).
- When a release then ships catalog id 460, `ModelSeeder` finds a row
  without a fingerprint whose values differ and **preserves** it. The new
  catalog model never appears on that install, and every key that resolves
  through `ModelCatalog::findBidByKey()` to 460 lands on the hand-added
  model instead. A default seeded by key, a group default, a retirement's
  successor — all would point at the wrong model.

This is a live bug today for any install where an administrator added or
imported a model. The library would create far more runtime rows, so it is
fixed first.

### 2.2 The fix

| Part | What |
| ---- | ---- |
| Migration | `ALTER TABLE BMODELS AUTO_INCREMENT = 1000000`. InnoDB never sets the counter at or below the highest id in use, so running it again changes nothing. Raw SQL, as production migrations are written. `down()` leaves the counter alone |
| Catalog band | New catalog rows take ids from 10,000. Ids from the highest catalog id on the day ML0 merges (459 today) up to 9,999 are never given to a catalog row, so a runtime row an install created before the upgrade can never meet one. ML0 should land before the next catalog row is added, because that row would take 460 |
| Test | Every `ModelCatalog` id is at most the legacy maximum (459 today) or in 10,000–99,999. `ModelSeeder::RESEARCH_TEST_MODEL` (900001) stays below 1,000,000, and its existing test (more than 100,000 above the highest catalog id) still holds |
| Scaffold | `app:provider:scaffold` prints the next free id from 10,000 |
| Seeder warning | When a catalog id is held by a row with another key, `app:model:seed` names it: "Catalog id {id} ({key}) is held by {other key}; the catalog row was not written." The admin Model status page shows the same line |

On a Galera cluster the `ALTER TABLE` runs as total-order DDL on every
node, and interleaved auto-increment steps keep their offsets above the
floor.

### 2.3 Collisions that already happened

An install may already hold such a collision from an earlier release. ML0's
warning finds it. Moving the runtime row is a separate, explicit command,
built only when an install reports one (`app:models:relocate --id=…
--dry-run`): it moves the row to a free id from 1,000,000 and rewrites every
reference in one transaction. The references, found by a schema scan in that
step and pinned by a test:

| Reference | Table and column |
| --------- | ---------------- |
| Usage | `BUSELOG.BMODEL_ID` |
| Price history | `BMODEL_PRICE_HISTORY.BMODEL_ID` |
| Health | `BMODELHEALTH.BMODELID` |
| Live voice sessions | `BVOICESESSIONS.BMODELID` |
| Re-embedding runs | `BREVECTORIZE_RUNS.BMODEL_FROM_ID`, `BMODEL_TO_ID` |
| Successors | `BMODELS.BSUCCESSORID` |
| Defaults | `BCONFIG` and `BGROUPCONFIG` rows of group `DEFAULTMODEL` holding the numeric id |
| Allow-lists | `id:<BID>` entries in `MODELS.ALLOWED` |
| Anything else that stores a model id | Listed by the scan: message meta, prompts, agents, widgets |

## 3. Migrations and seeders in this plan

| Step | Change | Notes |
| ---- | ------ | ----- |
| ML0 | The auto-increment floor | The only migration of v1 |
| ML3 | none | Settings default in code; shelves and chains are new `BCONFIG` rows |
| ML8 | none | Same |
| 00 #12 option (b), only if the owner picks it | `ALTER TABLE BMODELS ADD COLUMN IF NOT EXISTS BSCOPE VARCHAR(16) NOT NULL DEFAULT 'workspace'`, then a backfill from `BJSON` | Raw idempotent SQL; a later drop follows the two-phase rule of `docs/MIGRATIONS.md` |

Seeder rules:

- `ModelSeeder` iterates `ModelCatalog::all()` and so never touches a row
  from 1,000,000 up. Rows created at runtime carry no
  `__catalog_fingerprint`, and the seeder never reads one for them.
- The catalog adoption of 02 §8 is one new branch on the insert path, with a
  test for each case (no runtime twin, a personal twin, a workspace twin).
- `ModelRetirementSeeder` and `BRETIREDON` stay as they are; adoption does
  not write that column.
- The LiteLLM price sync skips rows whose `meta.import.source` starts with
  `library:`. `pricePinned` keeps its meaning for catalog rows.

## 4. API compatibility

Measured in `frontend/src/generated/api-schemas.ts`, the schema file
generated from the OpenAPI spec (W5): 1,226 objects end in
`.passthrough()`, none in `.strict()`, and 301 fields are `z.enum`.
An older build therefore ignores a new field, and rejects a new value in an
old enum.

| Rule | Example in this plan |
| ---- | -------------------- |
| New fields only | A model row gains `origin` (`personal` or `workspace`), `states` and `source`; `GET /v1/models` rows gain nothing an OpenAI client would misread |
| Never a new value in an existing enum | `ModelRow.unavailableReason` and `DesktopCatalogEntry.unavailableReason` accept only `provider_unavailable` and `not_pulled`. A paused or withdrawn personal model reports `available: false` with `unavailableReason: provider_unavailable` and its real state in the new `states` field. Without this rule, one paused model would break the whole model list in every older build |
| Existing routes keep their contract | `POST /api/v1/config/models/defaults` gets no chain field; an older build that saves a default never clears a backup. `GET /api/v1/config/models` lists a person's own models as ordinary rows |
| New behaviour behind new routes | Library, shelf, backups and strategy routes are new paths |
| Free-text fields stay free text | `service` and `tag` are `z.string()` in `ModelRow`, so `openrouter` and `tensorx` rows parse in every older build |
| Regenerate after every annotation change | `make -C frontend generate-schemas`, then `vue-tsc` |

## 5. Older clients

| Client | What it sees after the upgrade |
| ------ | ------------------------------ |
| App builds in the stores (OTA bundle) | Personal models in the pickers as ordinary rows, chosen and saved like any model. No Library tab, no chain editor until the bundle that has them; the server applies backups for them anyway |
| Desktop | The Messages gateway and `GET /v1/models` list the person's own models for their key. The frozen job contract (`protocol: 1`) is untouched |
| Outlook add-in, Nextcloud, OpenCloud, ownCloud | They call Synaplan with the person's token; defaults and backups resolve on the server. Their contract tests pin paths and shapes, and nothing they call changes shape |
| API clients | `GET /v1/models` shows a personal model only to its owner, and keeps its shape |
| Widgets | A widget resolves its models for the widget's owner (`WidgetTurnGate` loads the owner), so the owner's shelf applies. ML2 confirms that path in the ledger before a personal model can reach a widget |

## 6. Behaviour compatibility

- `FallbackModels` returns what it returns today when the person has no
  CHAT chain.
- `canRetryModel` keeps its meaning; with a chain, its one-click retry
  proposes the next backup.
- Health: a failed attempt before a backup answers is recorded exactly like
  a failed call today, so auto-disable and the circuit breaker see the same
  events.
- Agents: an agent's model is a key. Today `ModelCatalog::findBidByKey()`
  resolves only catalog keys, so an agent pinned to an imported model
  already answers with the person's default (`model_fallback:chat`). With
  `ModelKeyResolver` (02 §3.1) the pin resolves; a personal model then works
  for its owner, and anyone else gets their own default, as today.
  Publishing warns the owner ("Others will not have {model}; offer it to the
  workspace or choose another model").

## 7. Rollout and rollback

**Rollout per install type.** Nothing is on after the upgrade, on any of the
install paths (compose, the Helm chart, Coolify, Umbrel, the AWS image,
`web.synaplan.com`). An administrator turns the library on for
administrators first, adds the sources whose keys exist, then widens it.
Backups work as soon as someone sets one.

**Rollback.** A release older than ML2 does not know the shelf rule and
shows every active row to everyone. Before rolling an install back below
ML2 while personal models exist, run
`app:models:library --suspend-personal`. It sets `BACTIVE = 0` on every
personal row and records that it did; `--resume-personal` reverses it after
the next upgrade. The upgrade notes say this in their first paragraph.
Backups and the id floor are safe to roll back: an older release ignores
`MODELFALLBACK.*`, and a higher auto-increment counter breaks nothing.

## 8. Upgrade notes (draft for the release)

> **Models you add yourself, and backups.** Nothing changes until you turn
> it on. Runtime model rows now get ids from 1,000,000, so a model you
> added by hand can no longer collide with a model a later release ships;
> if the seeder names a collision, see `docs/MODEL_LIBRARY.md`. If you roll
> back to an earlier release while people have added models, run
> `php bin/console app:models:library --suspend-personal` first.
