> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 5: Developer & Contributor Guide (8/11)**  
> **← Previous:** [5.7 Realtime WebSocket Architecture](REALTIME.md) · **Next:** [5.9 UX Contract (Rules U1–U12) →](UX_CONTRACT.md)

# Database Migrations & Idempotent Seeding

> **In this guide:** How schema changes (`backend/migrations/Version*.php`), idempotent production catalog seeders (`app:seed` and `ModelSeeder` content fingerprints), and development fixtures (`UserFixtures`) are separated—plus the self-healing startup bootstrap and two-phase column drop rules for Galera clusters.

This project uses **Doctrine Migrations** for schema evolution and **idempotent seed
commands** for production-essential catalog data. Demo/test data lives in DataFixtures.


| Concern                          | Owned by                                                         | Runs in         |
| -------------------------------- | ---------------------------------------------------------------- | --------------- |
| Schema (CREATE / ALTER / DROP)   | `backend/migrations/Version*.php`                                | dev + prod      |
| AI model catalog (`BMODELS`)     | `App\Seed\ModelSeeder` / `app:model:seed`                        | dev + prod      |
| System prompts (`BPROMPTS`)      | `App\Seed\PromptSeeder` / `app:prompt:seed`                      | dev + prod      |
| Default model config (`BCONFIG`) | `App\Seed\DefaultModelConfigSeeder` / `app:config:seed-defaults` | dev + prod      |
| Rate-limit config (`BCONFIG`)    | `App\Seed\RateLimitConfigSeeder` / `app:ratelimit:seed-defaults` | dev + prod      |
| Subscription budgets (`BSUBSCRIPTIONS`) | `App\Seed\SubscriptionPlanSeeder`                         | dev + prod      |
| Multitask routing flags (`BCONFIG`) | `App\Seed\MultitaskConfigSeeder`                              | dev + prod      |
| Saved Tasks flag (`BCONFIG`)     | `App\Seed\SavedTaskConfigSeeder` / `app:seed`                | dev + prod      |
| Saved Tasks + connections (`BSAVEDTASKS`, `BSAVEDTASK_RUNS`, `BCONNECTIONS`, `BCREDENTIALS`) | Doctrine migration `Version20260815140000` | dev + prod      |
| Demo widget config (`BCONFIG`)   | `App\Seed\DemoWidgetConfigSeeder`                                | dev + test only |
| Synaform and Synamail install    | `FirstAdminCreator`, then `App\Seed\BundledPluginSeeder` / `app:seed` | dev + prod |
| Demo users (`BUSER`)             | `App\DataFixtures\UserFixtures`                                  | dev + test only |
| Local test accounts, one per seat (`BUSER`) | `App\Seed\LocalTestAccountSeeder` / `app:seed`          | dev with billing on and `SEED_DEMO_DATA=true` only; elsewhere it suspends one it finds |


The orchestrator `app:seed` runs all idempotent seeders in the correct dependency order
(models → prompts → defaults → rate-limits → subscriptions → multitask → demo-widget).
A failing step does not stop the later ones; the command then exits non-zero and names
the failed steps, so one broken seeder cannot silently skip model retirements.

## Daily Workflow

### I changed an entity — how do I migrate?

```bash
# 1. Generate the migration from ORM ↔ DB diff
make -C backend migrate-diff

# 2. Review the generated file in backend/migrations/Version*.php
#    - check VECTOR(...) columns, JSON columns, FK constraints
#    - delete spurious ALTER TABLEs (DBAL sometimes diffs CHARACTER SET noise)

# 3. Apply it (dev DB)
make -C backend migrate

# 4. Apply to test DB so PHPUnit picks it up
docker compose exec backend php bin/console doctrine:migrations:migrate --env=test

# 5. Run tests
make -C backend test
```

### I need to add a model / prompt / default config

Don't edit migrations or fixtures — extend the catalog source of truth:

- **Models** → add to `App\Model\ModelCatalog::all()`, then `make -C backend seed-models`
- **Prompts** → add to `App\Prompt\PromptCatalog`, then `make -C backend seed-prompts`
- **Default config** → add to `App\Seed\DefaultModelConfigSeeder::PROD_MODEL_DEFAULTS` / `PROD_FLAGS` (and `TEST_DEFAULTS` for PHPUnit/E2E coverage), then `make -C backend seed-defaults`. Model bindings use `service:providerId:tag` keys resolved via `ModelCatalog::localIdByKey()`; never hard-code numeric BIDs here.
- **Rate-limit defaults** → add to `App\Seed\RateLimitConfigSeeder::DEFAULTS`, then `make -C backend seed-ratelimits`

All seeders are idempotent and safe to re-run any number of times:

- **Models** use a **content-fingerprint protection** scheme on top of
  `INSERT … ON DUPLICATE KEY UPDATE` (see `App\Model\ModelCatalog::fingerprint()`).
  Every successful write embeds the SHA-256 of the row's catalog-owned fields into
  `BJSON.__catalog_fingerprint`. On the next seed run, `App\Seed\ModelSeeder` decides
  per row:

  | DB state                                         | Action     | Why |
  | ------------------------------------------------ | ---------- | --- |
  | No row has its key                               | INSERT     | New model in code |
  | Stored fingerprint matches row, code unchanged   | SKIP       | Already in sync, no write |
  | Stored fingerprint matches row, code changed     | UPDATE     | Roll out catalog update to a row nobody touched |
  | Stored fingerprint mismatches row                | PRESERVE   | Admin edited the row via `/config/ai-models`; never overwrite |
  | Legacy row with no fingerprint, matches catalog  | UPDATE     | Silently adopt as catalog-managed |
  | Legacy row with no fingerprint, diverges         | PRESERVE   | Could be a forgotten manual edit; err on safety |

  **A catalog model is found by its key, never by its number.**
  `BMODELS.BCATALOGKEY` holds `ModelCatalog::key()` (`service:providerId:tag`,
  lower case, a colon in the provider id as `-`) on every row the catalog
  wrote, under a unique index; a model an administrator added has none. A new
  catalog model goes under the id the catalog names while that is free, else
  under the next free id, and the seed notes say so. Code turns a key into
  this install's id through `ModelRepository::findIdByCatalogKey()`
  (services) or `ModelCatalog::localIdByKey()` (seeders), and a stored model
  setting (a BID or a catalog key) through
  `ModelRepository::findIdByStoredReference()`. Rows written before the
  column existed get their key on the first seed run
  (`ModelSeeder::adopt()`); the container entrypoint seeds right after the
  migrations. `ModelCatalog::upsert()` does not write the key, because older
  migrations call it on databases that predate the column; insert a catalog
  model through `ModelCatalog::insert()` or `add()`. The releases up to 6.4
  also marked a row under another id with `BJSON.__catalog_id`. The seeders
  still read that mark on the rows that carry it (to give the row its key,
  and to retire an entry the catalog dropped); nothing writes it any more.

  This means **container restarts no longer overwrite manual UI edits** to model
  prices, names, JSON, etc. — admin changes survive forever (until the admin
  deletes them or re-aligns the row with the catalog values exactly). Operator
  toggles (`BSELECTABLE`, `BACTIVE`, `BISDEFAULT`, `BSHOWWHENFREE`) are still
  excluded from the upsert UPDATE clause as a second layer of defence.

  The same check reads a migration's own write as an admin edit. A raw
  `UPDATE BMODELS` that changes a catalog-owned column or BJSON key (a
  `JSON_SET` or `JSON_ARRAY_APPEND` included) without refreshing
  `__catalog_fingerprint` freezes the row out of every later catalog update.
  Write the full catalog row with a matching fingerprint instead, as
  `Version20261115140000` does. `Version20260902120000` appended `tool_use`
  this way; `Version20261209160000` handed those rows back to the seeder.
  `Version20260713190000` repriced rows this way; `Version20261224090000`
  handed back the ones still in the catalog. Such a repair undoes the raw
  write in memory and refreshes the fingerprint only where the result hashes
  to the stored one, so a row an administrator edited stays as it is.

  An operator disable is one of those toggles. `app:model:disable` (including
  `--provider` and the Helm `models.providers.*` init step) sets `BACTIVE=0`
  and `BSELECTABLE=0` and **keeps the row**. The next `app:seed` — which runs
  on every container start — must not turn that model back on and must not
  insert a replacement. Catalog rows are never deleted by the CLI; a missing
  row would be re-inserted as a new model and would break `BMESSAGES` history
  that still points at the old BID. Re-enable with `app:model:enable`.
  Retirements (next bullet) are the only seeder path that forces those flags
  off on purpose.

- **Model retirements** are the one deliberate exception to that preservation
  rule, and they run as a separate step (`ModelRetirementSeeder`, right after
  `models`). A model the provider switched off cannot serve a request, so
  "please keep offering this" is not a preference worth honouring: the seeder
  forces `BACTIVE = BSELECTABLE = BISDEFAULT = 0` and stamps `BRETIREDON` /
  `BSUCCESSORID` from `ModelCatalog::RETIREMENTS`. It is guarded on `BPROVID`
  (a BID an operator repurposed is skipped) and writes nothing on a re-run.
  **Retiring a model therefore needs no migration** — add the registry entry
  and the next deploy applies it. See `docs/PRICING_MAINTENANCE.md` →
  "Retiring a model".

- **Prompts** use `INSERT … ON DUPLICATE KEY UPDATE` on catalog-owned columns
  only — operator toggles are preserved across re-seeds, but corrected
  names/contents DO propagate to existing installs.
- **`BCONFIG`** (defaults + rate limits) uses `INSERT IGNORE`, race-safe via the
`UNIQUE(BOWNERID, BGROUP, BSETTING)` index added in `Version20260420000000`. This
means **`BCONFIG` defaults are bootstrap-only**: if you change a default value in
code, existing installs keep their stored value (operator override or stale default).
Defaults that need to be force-rolled-out across all instances must ship as a
dedicated migration that explicitly UPDATEs the rows.

### I want a clean dev DB

```bash
docker compose down -v       # blows away the db volume
make up                      # entrypoint runs migrations + fixtures + seed
```

## Container Startup Behaviour

`_docker/backend/docker-entrypoint.sh` does the following on every start:

1. Wait for the DB.
2. **Bootstrap migrations metadata** (self-healing) via the sourceable library
   `_docker/backend/lib/migrations-bootstrap.sh`. On every start the bootstrap inspects
   the DB and, if app tables (`BUSER`) exist, ensures both the `doctrine_migration_versions`
   table and the **baseline migration row** (`Version20260417000000`) are present — so the
   baseline DDL is never replayed against a pre-existing schema:
    ```sql
    CREATE TABLE IF NOT EXISTS doctrine_migration_versions (...)
        DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB;
    INSERT IGNORE INTO doctrine_migration_versions (version, executed_at, execution_time)
        VALUES ('DoctrineMigrations\\Version20260417000000', NOW(), 0);
    ```
   The bootstrap self-heals **every production-breaking state** a legacy DB can be in:
    | State                                                              | Action taken                         |
    |--------------------------------------------------------------------|--------------------------------------|
    | Fresh DB (no `BUSER`)                                              | no-op, Doctrine creates everything   |
    | Legacy schema, metadata table missing                              | create table + insert baseline row   |
    | Legacy schema, metadata table exists but empty                     | insert baseline row                  |
    | Legacy schema, metadata table has unrelated rows (no baseline row) | insert baseline row                  |
    | Legacy schema, metadata table already has baseline row             | no-op (idempotent)                   |

   **All post-baseline migrations are deliberately left unregistered** so step 3 below
   applies them against the legacy DB just like on a fresh install. This is critical:
   pre-marking later migrations as applied would silently skip schema changes on
   upgrade.

   We bypass `doctrine:migrations:sync-metadata-storage` + `version --add --all` because
   the DBAL MariaDB schema comparator wrongly reports the auto-created metadata table as
   "not up to date" (column-level charset mismatch on `version`), which then breaks every
   subsequent migrations command.

   The bootstrap logic is covered by `_docker/backend/tests/test-migrations-bootstrap.sh`,
   which runs in CI (backend job) and simulates each of the five states above in-process
   without touching a real database. Run it locally with:
    ```bash
    bash _docker/backend/tests/test-migrations-bootstrap.sh
    ```
3. Run `doctrine:migrations:migrate` (fresh DB → full schema; legacy DB → every migration
   newer than the baseline) **via `run_migrations_with_retry`** — a bounded retry wrapper
   that makes a failed first start self-heal *within the same container start* instead of
   crash-looping under `restart: unless-stopped`:

   - It re-runs the idempotent metadata bootstrap (step 2) **before every attempt**. So if
     the very first `migrate` dies mid-baseline (the baseline is non-transactional —
     MariaDB can't roll back DDL — and creates `BAPIKEYS` first, `BUSER` last), the next
     attempt's bootstrap detects the "`BAPIKEYS` without `BUSER`" half-applied state, drops
     the orphan tables, and the retry rebuilds the schema cleanly — no operator action.
   - Transient failures (DB still warming up behind the `SELECT 1` probe, lock contention,
     deadlocks, two instances racing the same migration) get a few more chances rather than
     instantly killing the container.
   - Tunable via env: `MIGRATION_MAX_ATTEMPTS` (default `5`) and
     `MIGRATION_RETRY_DELAY_SECONDS` (default `5`). After the attempts are exhausted the
     container exits non-zero (so a genuinely broken migration is still loud and visible).

   The retry wrapper is covered by the same bash test suite (cases 10–12): first-try
   success, fail-twice-then-succeed (asserts the bootstrap re-runs before each attempt),
   and always-fail (asserts it gives up after `MIGRATION_MAX_ATTEMPTS`).
4. Repeat steps 2 and 3 for the test DB (dev only).
5. **Dev/test only:** load `UserFixtures` if `BUSER` is empty (this purges entity tables first).
6. **Always:** run `app:seed` to (re-)populate models/prompts/config catalogs.

## Schema Validation in CI

CI runs `php bin/console doctrine:schema:validate` (without `--skip-sync`) on a
freshly migrated database. It fails any PR that changes an entity without also
shipping a matching Doctrine migration — no more silent drift, no more "closed by
code review".

### What finally unblocked full validation

Three independent fixes had to land before the `--skip-sync` gate could be
removed:

1. **doctrine/dbal 4.x upgrade** (#781). DBAL 4's schema comparator is the
   baseline for how column metadata is compared; DBAL 3 still works, but the
   new migrations-diff workflow assumes 4.x semantics.
2. **`server_version: 'mariadb-12.2.2'`** in `backend/config/packages/doctrine.yaml`
   (and the `serverVersion=mariadb-…` query string on every `DATABASE_*_URL`).
   DBAL detects MariaDB by a simple `stripos($version, 'mariadb') !== false`
   check (`AbstractMySQLDriver::getDatabasePlatform`). The previous value
   `'11.8'` did not contain the literal string `mariadb`, so DBAL routed all
   introspection through `MySQL84Platform`, whose string-default parsing does
   not strip the surrounding quotes that MariaDB >= 10.2.7 wraps around
   `information_schema.COLUMNS.COLUMN_DEFAULT`. That single config mismatch
   was the real cause of the "phantom diffs" that previously forced
   `--skip-sync` — not a DBAL bug.
3. **`Version20260423000000` + `Version20260429000000`** reconcile legacy
   drift in the live schema: column defaults / NOT NULL / JSON nullability
   (20260423), and the stale `DC2Type` column comments that DBAL 3 used to
   emit and DBAL 4 no longer expects (20260429).

### Gotchas when generating new migrations

- The `serverVersion=mariadb-…` prefix matters for **every** tool that reads
  the DSN — containers, CI workflow env, local `.env` files. If you add a new
  compose service, set `serverVersion=mariadb-12.2.2` (not bare `11.8`).
- For `decimal` columns with a zero default, write the default as a string
  that matches MariaDB's `information_schema` representation, e.g.
  `options: ['default' => '0.000000']` for `decimal(10,6)`. Writing
  `'default' => 0` will round-trip to `'0.000000'` in the DB and the
  comparator will flag a diff. See `Entity/UseLog::$cost` and
  `Entity/Subscription::$costBudgetMonthly` for the pattern.
- `LONGTEXT` cannot meaningfully carry a DB-level default in MariaDB's InnoDB
  without the comparator disagreeing about it. Prefer entity-level
  initialisation (`private string $field = ''`) and omit the `options.default`
  in the attribute.

## The Upgrade Contract

An installation on any release since 2.6.4 moves to the current one in a single start, without the
releases in between ([Upgrade Path & Long-Term Compatibility](UPGRADE_PATH.md)). Operators plan with
that. A migration or a seeder is therefore written for the oldest of those databases, not only for
yesterday's.

- **Do not change what a released migration does.** An installation that ran it never runs it again,
  and one that has not would end up with a different database. Fix forward with a new migration.
  Making a released statement safe to repeat (`IF EXISTS`) is fine.
- **Do not roll migrations up.** A new baseline ends the path for every installation older than it.
  A rollup therefore moves the first release named on the public upgrade page, and that is the
  owner's decision (see the `BASELINE_MIGRATION` note below).
- **A migration cannot rely on a seeder of the release before it.** On a jump, every pending
  migration runs before `app:seed` runs once, so the seeders of the releases in between never ran.
  A migration that needs a catalog row checks for it, or inserts it.
- **Data from older releases stays readable.** When a stored shape changes, migrate the rows in the
  same release or keep reading both shapes.
- **A model leaves through `ModelCatalog::RETIREMENTS`**, with its successor, and its row stays.
  `ModelCatalogRetirementTest` fails when a shipped BID disappears without an entry.
- **A default that has to reach existing installations ships as a migration `UPDATE`.** Editing a
  seeder's default list reaches new installations only. The one exception is a new value that needs
  a catalog row only `app:seed` inserts: that change is a guarded step in the seeder, as in
  `DefaultModelConfigSeeder::repointGlobalNanoBananaImageDefaults()`. It touches one owner and one
  old value, and only while the new row is active.
- **A migration that meets data it cannot decide on stops.** It does not delete or guess.
  `Version20260928120000` stops on two accounts with one sign-in email. Every such stop is listed
  for operators in [Where the Rule Ends](UPGRADE_PATH.md#where-the-rule-ends), with the query that
  finds the rows beforehand.
- **Dropping a column is two-phase** (below). That keeps a rolling update from one release to the
  next safe. It does not cover old and new nodes side by side across a larger jump, which is why the
  operator page tells a cluster to stop the old nodes first.

## Production Notes

- **Never run `doctrine:schema:update --force`** against production. It bypasses migrations,
leaves no audit trail, and can drop columns Doctrine doesn't know about.
- **Never load `doctrine:fixtures:load` in production.** It purges entity tables.
- The first `app` container start against a legacy production DB is safe: the
bootstrap step just registers the baseline as "applied".
- Adding a new migration follows the standard flow: commit the new
`backend/migrations/Version*.php`, deploy, and the entrypoint applies it on next start.
- **When combining migrations via `doctrine:migrations:rollup`** (i.e. collapsing the
existing migration history into a new single baseline), the `BASELINE_MIGRATION`
constant in `_docker/backend/lib/migrations-bootstrap.sh` MUST be updated in the
same commit to point at the new rolled-up version. Otherwise the self-healing
bootstrap will try to mark a version that no longer exists as applied, and
`doctrine:migrations:migrate` will fail on legacy DBs with "unknown version".
- **Dropping a column the previous release still maps must be two-phase**
(expand/contract). Migrations run on the FIRST new container start against the
shared Galera DB while web1/web2/web3 roll one node at a time — a `DROP COLUMN`
instantly breaks every node still running the old entity (its SELECTs name the
column). Phase 1: stop mapping the column and, until the drop, list it in
`App\Doctrine\RetiredColumnsSchemaListener`, which declares it to the schema tool,
so `doctrine:schema:validate` stays in sync without a mapping. The column needs a
default (or `NULL`) so INSERTs from the new entity still work.
Phase 2 (a later release, once the unmapping runs on every node): drop the
column with `DROP COLUMN IF EXISTS` and remove its listener entry (the listener
itself once it is empty). Unmapping and dropping in the same release is the bug
this rule prevents. Current open items: `BPROMPTS.BKEYWORDS` +
`BPROMPTS.BENABLED` (still mapped, see `Version20260608000000`) and
`BWIDGET_SESSIONS.BLAST_MESSAGE_PREVIEW` (unmapped and emptied by
`Version20261231120000`, listed in the listener; until the drop,
`WidgetSessionRepository::forgetSessionsOfChats()` empties it too, because nodes
of the previous release still write it).

## Testing the Migration Path Locally

Simulate a legacy production DB before deploying:

```bash
# 1. Reset
docker compose down -v && make up
# Wait for entrypoint to finish — you now have a freshly migrated dev DB.

# 2. Drop the migration metadata to simulate "legacy prod"
docker compose exec db mariadb -u root -proot_password synaplan \
    -e "DROP TABLE IF EXISTS doctrine_migration_versions"

# 3. Restart backend — bootstrap should run and re-register the baseline
docker compose restart backend
docker compose logs backend | grep -E "Existing schema|migrations"
```

You should see the bootstrap message and *no* DDL changes.

## Files of Interest

```
_docker/backend/
├── docker-entrypoint.sh              # Startup orchestrator
├── lib/
│   └── migrations-bootstrap.sh       # Self-healing bootstrap (sourced by entrypoint + tests)
└── tests/
    └── test-migrations-bootstrap.sh  # Bash test suite for the bootstrap library

backend/
├── migrations/
│   ├── Version20260417000000.php     # Baseline — full ORM-derived schema
│   ├── Version20260420000000.php     # UNIQUE(BOWNERID, BGROUP, BSETTING) on BCONFIG
│   ├── Version20260422000000.php     # Drop unused BRATELIMITS_CONFIG table
│   └── Version20260423000000.php     # Reconcile schema with entity defaults/nullability
├── src/
│   ├── Command/
│   │   ├── SeedAllCommand.php        # app:seed orchestrator
│   │   ├── ModelSeedCommand.php      # app:model:seed
│   │   ├── PromptSeedCommand.php     # app:prompt:seed
│   │   ├── ConfigSeedDefaultsCommand.php
│   │   └── RateLimitSeedDefaultsCommand.php
│   ├── Seed/
│   │   ├── SeedResult.php            # Reporting DTO
│   │   ├── BConfigSeeder.php         # INSERT-IF-NOT-EXISTS helper for BCONFIG
│   │   ├── ModelSeeder.php
│   │   ├── PromptSeeder.php
│   │   ├── DefaultModelConfigSeeder.php
│   │   ├── RateLimitConfigSeeder.php
│   │   ├── SubscriptionPlanSeeder.php
│   │   ├── MultitaskConfigSeeder.php
│   │   └── DemoWidgetConfigSeeder.php
│   ├── Model/ModelCatalog.php        # Source of truth for AI models
│   └── Prompt/PromptCatalog.php      # Source of truth for system prompts
└── Makefile                          # make migrate / migrate-diff / seed / fixtures
```

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 5: Developer & Contributor Guide (8/11)**  
> **← Previous:** [5.7 Realtime WebSocket Architecture](REALTIME.md) · **Next:** [5.9 UX Contract (Rules U1–U12) →](UX_CONTRACT.md)

