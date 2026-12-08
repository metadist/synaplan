> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 1: Getting Started & Deployment**
> **See also:** [Update a Self-Hosted Deployment](UPDATE_SELFHOST.md) · [Database Migrations](MIGRATIONS.md#the-upgrade-contract) · [Retiring a model](PRICING_MAINTENANCE.md#retiring-a-model)

# Upgrade Path & Long-Term Compatibility

> **In this guide:** The rule every release is held to. An installation moves from any release since 2.6.4 to any later one in one step, with its data, its settings, and a successor for every retired model. What the first start does, where the rule ends, and which code keeps it true.

An installation on 4.2.8 goes to 6.1.0 by setting the new `SYNAPLAN_VERSION` and starting the stack. Nothing is exported, imported, or run by hand, and the releases in between are not installed. Going through them one by one works as well.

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
| **Operator edits are kept** | `ModelSeeder` compares a content fingerprint and does not overwrite an edited row or an operator's switches. `BCONFIG` defaults are `INSERT IGNORE`. |

---

## What the First Start Does

1. **Migrations.** `run_migrations_with_retry` applies every pending migration. A failure is retried (`MIGRATION_MAX_ATTEMPTS`, default `5`). After that the container exits non-zero and names the migration. It does not serve from a half-updated database.
2. **Seeders.** `app:seed` brings models, prices, system prompts, and default settings up to the release. Every seeder is idempotent and runs on each start.
3. **Retirements.** `ModelRetirementSeeder` and `RetiredPromptModelSeeder` run inside `app:seed`, right after the models.

On a jump, every pending migration runs before `app:seed` runs once. The seeders of the releases in between never run. [The upgrade contract](MIGRATIONS.md#the-upgrade-contract) says what that means for a new migration.

---

## Retired Models

An installation that skipped a year of releases holds settings that point at models nobody serves any more.

- **The row is switched off and stays.** It carries `BRETIREDON` and `BSUCCESSORID`. **AI infrastructure → Model health** lists both under **Retired models**. A row is never deleted and a BID is never reused, so each old answer still shows the model that wrote it.
- **Stored bindings follow the successor when they are read.** That covers a personal or platform `DEFAULTMODEL`, a widget's model, a prompt's pinned model, and an "Again" pick (`ModelConfigService::resolveUsableModelId()`). Prompts pinned to a retired model are also rewritten on deploy.
- **The successor is a live model of the same provider**, so the key the installation already has keeps working. `ModelCatalogRetirementTest` fails when a successor is itself retired.
- **`successor: null` means no replacement.** The binding falls through to the installation's default for that capability.

The procedure for retiring a model is in [Model Catalog & Pricing Maintenance](PRICING_MAINTENANCE.md#retiring-a-model).

---

## Where the Rule Ends

- **Upgrades go forward.** A database that a newer release has migrated does not run under an older one. Going back means restoring the pre-update backup and the old version pin.
- **The path starts at 2.6.4** (April 2026), the first release with migrations. An older installation is outside this promise.
- **Several nodes.** From one release to the next, old and new nodes run side by side during the roll. That is what the [two-phase column drop](MIGRATIONS.md#production-notes) is for. Over a larger jump the old nodes can meet columns that are already gone. Stop them before the first new node starts, or go release by release.
- **Your own changes.** A fork that changes the schema, or a table edited by hand, is outside this promise.
- **A stored setting keeps its value**, including a default from an older release. A release that has to change it on existing installations does so in a migration of its own.

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 1: Getting Started & Deployment**
