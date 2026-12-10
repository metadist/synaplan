> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 1: Getting Started & Deployment**
> **See also:** [Update a Self-Hosted Deployment](UPDATE_SELFHOST.md) · [Database Migrations](MIGRATIONS.md#the-upgrade-contract) · [Retiring a model](PRICING_MAINTENANCE.md#retiring-a-model)

# Upgrade Path & Long-Term Compatibility

> **In this guide:** The rule every release is held to. An installation moves from any release since 2.6.4 to any later one in one step, with its data, its settings, and a successor for every retired model. What the first start does, where the rule ends, and which code keeps it true.

An installation on 4.2.8 goes to 6.1.0 by setting the new `SYNAPLAN_VERSION` and starting the stack. No data is exported or imported, and the releases in between are not installed. Going through them one by one works as well. One migration stops when it meets data only a person can decide on. [Where the Rule Ends](#where-the-rule-ends) names it and the check to run first.

We maintain the code to this rule and will keep to it in the coming years. The architecture was built for it: every change to stored data ships as a migration inside the release, and the code keeps reading what older releases wrote. A hosting company moves customer environments on its own schedule, and a company that updates twice a year does not install every release in between.

The page for operators is [docs.synaplan.com/upgrades](https://docs.synaplan.com/upgrades). The commands for each platform: [self-hosted](UPDATE_SELFHOST.md), [Elestio](UPDATE_ELESTIO.md), [AWS](UPDATE_AWS.md), [Coolify](UPDATE_COOLIFY.md).

---

## The Rule

| Rule | What keeps it true |
| --- | --- |
| **Any release since 2.6.4 moves to any later one** | Every release ships all migrations since the baseline `Version20260417000000`. `doctrine:migrations:migrate` applies the ones the database has not recorded, in order. From 4.2.8 to 6.1.0 that is 105 migrations in one start. |
| **The data migrates itself** | The web role runs the migrations and `app:seed` on every start (`_docker/backend/docker-entrypoint.sh`). Worker, scheduler, and pump wait for it. |
| **Everything is kept** | Accounts, chats, files, vectors, memories, agents, widgets, API keys, and settings live in MariaDB, the upload volume, and the vector store. A release replaces the image and none of these. |
| **A retired model gets its successor** | `ModelCatalog::RETIREMENTS` names it. `ModelRetirementSeeder` switches the old row off and records `BSUCCESSORID`. |
| **Operator edits are kept** | `ModelSeeder` compares a content fingerprint and leaves an edited row and an operator's switches alone. Two things outrank an edit: a price the catalog pins (`pricePinned`) and a retirement. `BCONFIG` defaults are `INSERT IGNORE`. |

---

## What the First Start Does

1. **Migrations.** `run_migrations_with_retry` applies every pending migration. A failure is retried (`MIGRATION_MAX_ATTEMPTS`, default `5`). After that the container exits non-zero and names the migration. It does not serve from a half-updated database.
2. **Seeders.** `app:seed` brings models, prices, system prompts, and default settings up to the release. Every seeder is idempotent and runs on each start. A seeder that fails does not stop the start: the entrypoint logs `app:seed failed` and continues. A healthy container is therefore no proof that the catalog and the retirements are current. Look for `All seed steps completed.` in the web role's log. On a failure `app:seed` names each failed step and exits non-zero, and it is safe to run again.
3. **Retirements.** `ModelRetirementSeeder` and `RetiredPromptModelSeeder` run inside `app:seed`, right after the models.

On a jump, every pending migration runs before `app:seed` runs once. The seeders of the releases in between never run. [The upgrade contract](MIGRATIONS.md#the-upgrade-contract) says what that means for a new migration.

---

## Retired Models

An installation that skipped a year of releases holds settings that point at models nobody serves any more.

- **The row is switched off and stays.** It carries `BRETIREDON` and `BSUCCESSORID`. **AI infrastructure → Model health** lists both under **Retired models**. A row is never deleted and a BID is never reused, so each old answer still shows the model that wrote it.
- **Stored bindings follow the successor when they are read.** That covers a personal or platform `DEFAULTMODEL`, a widget's model, a prompt's pinned model, and an "Again" pick (`ModelConfigService::resolveUsableModelId()`). Prompts pinned to a retired model are also rewritten on deploy.
- **The successor is normally a live model of the same provider**, so the key the installation already has keeps working. Where a provider ended a capability without a replacement of its own, the registry names another provider's model: `tts-1` and `tts-1-hd` point at Gemini TTS. `ModelCatalogRetirementTest` fails when a successor is itself retired.
- **A successor answers only where the installation can use it**: its provider has a key and the person may use the model. Otherwise the installation's default for that capability answers. `successor: null` means no replacement, and the binding falls through to that default as well. When no usable model is left for the capability, nothing answers in its place: the request is refused (`no_media_model_configured` on the media path) until an operator sets a model whose provider has a key.

The procedure for retiring a model is in [Model Catalog & Pricing Maintenance](PRICING_MAINTENANCE.md#retiring-a-model).

---

## Where the Rule Ends

- **Upgrades go forward.** A database that a newer release has migrated does not run under an older one. Going back means restoring the pre-update backup and the old version pin.
- **The path starts at 2.6.4** (April 2026), the first release with migrations. An older installation is outside this promise.
- **Several nodes.** From one release to the next, old and new nodes run side by side during the roll. That is what the [two-phase column drop](MIGRATIONS.md#production-notes) is for. Over a larger jump the old nodes can meet columns that are already gone. Stop them before the first new node starts, or go release by release.
- **A migration stops when only a person can decide.** It does not delete or guess. One such stop exists. Since 5.0.6 a sign-in email is unique (`Version20260928120000`), and older releases could store the same address on two accounts. The migration stops on them and says so. Check before a jump from a release older than 5.0.6:

  ```sql
  SELECT BMAIL, COUNT(*) FROM BUSER GROUP BY BMAIL HAVING COUNT(*) > 1;
  ```

  An empty result is the normal case. Otherwise give one of the two accounts another address, then upgrade. If the upgrade has already stopped there, change the address in the database and start the container again. The migrations continue where they stopped.
- **An edit to a model row is kept, with these exceptions.** A catalog entry that pins its price (`pricePinned`) replaces a price-only edit. A retired model is switched off even when an operator had switched it on. And a release can overwrite a row on purpose in a migration, as `Version20260904120000` did for BIDs 251 and 252.
- **A stored setting keeps its value**, including a default from an older release, unless a release changes it on purpose. That is a migration, or a guarded step in a seeder when the new value needs a catalog row that only `app:seed` inserts. `DefaultModelConfigSeeder::repointGlobalNanoBananaImageDefaults()` moved the global image default that way.
- **API keys from before were narrowed on purpose** (`Version20261210120000`). A key with no scopes, or with only webhook scopes, used to reach the whole account. It now reaches the model gateway (`api`) and its webhooks. A key of an admin account with no scopes, or only `webhooks:*`, becomes `*` instead, so the Nextcloud and ownCloud apps keep provisioning users with it. An integration that called other `/api/*` routes with such a key answers `403 insufficient_scope` after the upgrade and needs a new key with the scopes it uses, or `*`. No key manages keys any more. Check before the jump which keys this touches:

  ```sql
  SELECT k.BID, k.BOWNERID, u.BUSERLEVEL, k.BNAME, k.BSCOPES, FROM_UNIXTIME(k.BLASTUSED) AS last_used
    FROM BAPIKEYS k LEFT JOIN BUSER u ON u.BID = k.BOWNERID
   WHERE k.BSTATUS = 'active' AND (k.BSCOPES IS NULL OR k.BSCOPES IN ('[]', '["webhooks:*"]', '["webhooks:email"]', '["webhooks:whatsapp"]', '["webhooks:email","webhooks:whatsapp"]'));
  ```

  See [key scopes](OPENAI_COMPATIBLE_API.md#key-scopes).
- **Your own changes.** A fork that changes the schema, or a table edited by hand, is outside this promise.

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 1: Getting Started & Deployment**
