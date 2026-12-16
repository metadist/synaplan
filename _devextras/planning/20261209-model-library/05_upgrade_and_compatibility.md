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

## 2. A model is its key, not its id (ML0)

*Revised 2026-12-10 on the owner's review of #3630. The first version gave
catalog rows and runtime rows separate id ranges and raised the
auto-increment counter. The owner rejected ranges: an id must not matter
when a model is added.*

### 2.1 The problem, measured

- `ModelCatalog` assigns ids by hand: 221 rows, ids 13 to 459 (W5).
- Every row created at runtime takes the auto-increment id: an
  administrator's "Add model" (`AdminModelsService::createModel()`) and
  every endpoint import (`ModelImportApplier`).
- On this machine `BMODELS`' next auto-increment value is 460, the same id
  the next catalog row will get (W5).
- The code treated the catalog's id as the database id. When a release
  shipped catalog id 460, `ModelSeeder` found another model there and
  **preserved** it. The new catalog model never appeared on that install,
  and every key that resolved through `ModelCatalog::findBidByKey()` to 460
  landed on the hand-added model. A default seeded by key, a group default,
  a retirement's successor — all pointed at the wrong model.

This is a live bug today for any install where an administrator added or
imported a model. The library would create far more runtime rows, so it is
fixed first.

### 2.2 The fix

A model is identified by provider, provider model id and task: its key.
The numeric id is a detail of one database.

| Part | What |
| ---- | ---- |
| Seeder | The id in the catalog is where a row goes while that id is free. When another model holds it, the catalog model is inserted under the next free id. The run says so: "Id 460 holds {model}, so {catalog model} was added under id {n}." Rows with a free id are written first, so an insert without an id never takes a number another catalog row of the same run needs |
| Key column *(2026-12-15)* | `BMODELS.BCATALOGKEY` holds `ModelCatalog::key()` on every row the catalog wrote, under a unique index; a model an administrator added has none. It replaced the `__catalog_id` mark in `BJSON` (2026-12-10 to 12-15) and the guessing that went with it. Rows from before the column get their key on the first seed run (`ModelSeeder::adopt()`: the row at the catalog's id when it is the same model or fingerprinted, else the marked row, else a fingerprinted copy of the same model). A row under another id keeps the mark, and the seeder still writes it for one release: a node of the release before, running beside the new one in a rolling update, finds such a row only by it. Stop writing it in the release after |
| Lock | A seed run holds the shared lock `seed:models` (`LOCK_DSN`, Redis on every node) and reads the table inside it. `app:seed` runs on every container start; without the lock two runs that both saw a taken id would each add the model |
| Key lookup | One indexed query: `SELECT BID FROM BMODELS WHERE BCATALOGKEY = ?` (`ModelCatalog::localId()`). Null while the install holds no row for the key. Services use `ModelRepository::findIdByCatalogKey()`, seeders `ModelCatalog::localIdByKey()`. A stored model setting (a BID or a key) is read in one place, `ModelRepository::findIdByStoredReference()` |
| Callers | Every place that turned a key into an id through the catalog's own number now uses the lookup: defaults (seeded, recommended, per provider), group policies and allow-lists, agents and assistant aliases, prompt bundles, the Messages gateway, research, live voice, rerank, desktop media, process hints, retirements (the retired row and its successor), `app:model:enable`, `disable` and `set-default` |
| Migration | `Version20261215120000` adds the nullable column and its unique index (idempotent). No counter change |
| Tests | The collision is played on the real database: seed, find again, enable and disable, an administrator's rename (`CatalogModelIdentityTest`) |

`ModelCatalog::findBidByKey()` stays for code that only asks whether the
catalog knows a key (bundle validation, policy validation).

### 2.3 Collisions that already happened

An install that already holds such a collision from an earlier release heals
on the next `app:seed`: the catalog model is added under a free id, and keys
resolve to it. A default that was written as the number 460 while the
hand-added model sat there keeps pointing at the hand-added model, which is
what that install has been answering with. Nothing is moved or renumbered.

## 3. Migrations and seeders in this plan

| Step | Change | Notes |
| ---- | ------ | ----- |
| ML0 | none | Identity by key needs no schema change (§2) |
| ML3 | none | Settings default in code; shelves and chains are new `BCONFIG` rows |
| ML8 | none | Same |
| 00 #12 option (b), only if the owner picks it | `ALTER TABLE BMODELS ADD COLUMN IF NOT EXISTS BSCOPE VARCHAR(16) NOT NULL DEFAULT 'workspace'`, then a backfill from `BJSON` | Raw idempotent SQL; a later drop follows the two-phase rule of `docs/MIGRATIONS.md` |

Seeder rules:

- `ModelSeeder` iterates `ModelCatalog::all()` and matches each model by
  its key (§2), so it never touches a row made at runtime. Such rows carry no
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
Backups are safe to roll back: an older release ignores
`MODELFALLBACK.*`. ML0 changes no schema and no counter.

## 8. Upgrade notes (draft for the release)

> **Models you add yourself, and backups.** Nothing changes until you turn
> it on. A model is now found by its key, not its number, so a model you
> added by hand can no longer hide a model a later release ships; when the
> two meet, the seeder adds the new model under a free id and says so. If you roll
> back to an earlier release while people have added models, run
> `php bin/console app:models:library --suspend-personal` first.
