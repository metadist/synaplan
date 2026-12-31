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

## The Seats: EDU, CORE, PRO

The release that brings the seats changes what a level code means. Read this before you update an installation that has paying users, or one that gets its accounts from another system.

- **New levels.** `EDU`, `CORE`, a new `PRO`, and Legacy Pro (`LPRO`). The migration `Version20261211150000` renames the Pro plan of before to Legacy Pro. Every account that was `PRO` is `LPRO` afterwards, with the same limits and the same models. Its level grants, its subscription record, and every sign-up code that promised Pro move with it. Legacy Pro is never sold through Stripe again; an administrator can still assign it. To give someone one of the new seats, assign `EDU`, `CORE`, or `PRO`.
- **An integration that creates accounts with the level `PRO`** creates them on the PRO seat from this release on. Send `LPRO` to give what `PRO` gave before.
- **If you bill through Stripe, do this before the update.** Move the value of `STRIPE_PRICE_PRO` to `STRIPE_PRICE_LPRO`. Then create a price for each seat you want to sell and put it into `STRIPE_PRICE_EDU`, `STRIPE_PRICE_CORE`, and `STRIPE_PRICE_PRO`. A seat without a price is not sold. If you skip this step, nobody loses a plan, but PRO is not sold. While an account still pays for the Pro plan of before and `STRIPE_PRICE_LPRO` is empty, the price in the PRO slot may be the old one. So the billing module reports itself unhealthy and names `STRIPE_PRICE_LPRO`, PRO is left out of the plan list and its checkout is refused, and your Pro subscribers stay Legacy Pro at their renewal. EDU, CORE, Team, and Business are sold as usual. Move the price and restart to end this.
- **In Stripe, take the old Pro price out of the customer portal.** The customer portal lets a subscriber switch to any price on its list of plans. Open the portal settings in the Stripe Dashboard, remove the price of the Pro plan of before from that list, and list the prices of the seats you sell. Otherwise a subscriber of a seat can switch to the old price there and is on Legacy Pro, which is never sold through Stripe again.
- **Markup.** The default drops from 10 % to 2.5 %. If you relied on 10 %, set `CONFIG_BILLING_MARKUP_PERCENT=10` before the update. An installation that sets no variables stores `10` in the setting `BILLING.MARKUP_PERCENT` itself instead; the update stores no value. A value that is already stored is kept.
- **App stores.** `IAP_PRODUCT_PRO` now grants Legacy Pro, and the app lists Legacy Pro while it is set. The seats have no store product, so the app does not list them.
- **Budgets.** The rows of the three seats come with a monthly budget of €3 (EDU), €10 (CORE), and €20 (PRO). The Legacy Pro row keeps the price and the budget the Pro row had. With or without Stripe, API calls and tool loops stop when an account's budget is used up, as they did for Pro.
- **A budget of 0 means no limit, and it stays 0.** Until this release `app:seed` wrote the default budget back into a plan row whose budget was 0, at every start. The seeder now inserts a row that is missing and never changes one that exists.
- **A top-up no longer limits a plan without a limit.** A level with a budget of 0 has no limit, whatever was topped up.
- **Request limits.** `EDU`, `CORE`, and `LPRO` start with a copy of the request limits Pro had, your own edits included (`RATELIMITS_<LEVEL>`).
- **Without Stripe nothing else changes**: no chat turn is refused and nothing is charged.

The price slots are in [Configuration](CONFIGURATION.md#seats-and-billing-billing), the setup in [Billing on a Self-Hosted Install](BILLING_SELFHOST.md#upgrading-to-the-seats).

---

## Seat Models by Service (after 6.3.0)

6.3.0 decided which models a seat reaches by price classes. The release after it decides by the service a model belongs to. Four settings of 6.3.0 are gone, and their variables and stored rows do nothing now:

- `CONFIG_BILLING_SEAT_MODEL_CLASSES`
- `CONFIG_BILLING_MODEL_CLASS_OVERRIDES`
- `CONFIG_BILLING_FRONTIER_MIN_OUT_USD`
- `CONFIG_BILLING_BASIC_MAX_OUT_USD`

If you set one of them, set their successors before the update. `CONFIG_BILLING_FRONTIER_SERVICES` names the services whose models a seat reaches only when a plan includes them (default `openai,anthropic,google,meta,xai`). `CONFIG_BILLING_PLAN_MODELS` gives the lowest plan of each of their models. The models of every other service are open to every seat. A name in the list that no model of the catalog has is kept, and the log warns of it. As before, the rule acts only while `CONFIG_BILLING_SEAT_MODEL_RULES` is on and Stripe billing is set up. The details are in [Configuration](CONFIGURATION.md#seats-and-billing-billing).

---

## Default Models of a Plan

An install with Stripe billing now gives EDU, CORE, and PRO default models of their own, whether `CONFIG_BILLING_SEAT_MODEL_RULES` is on or off. Before, only EDU had one, for chat, and only while the rule was on.

- **What changes for an account.** An EDU, CORE, or PRO account that chose no model itself starts on the models of its plan after the update, for chat, file analysis, reading pictures, images, video, speech, and transcription. A model the person chose stays, and so does the default of their group. A plan's model is used only when its provider key is set; otherwise the default of the installation answers as before.
- **What runs for the account follows.** The same models answer wherever the account runs without a named model: a chat widget of the account that has no model of its own, a call with one of its API keys that names none, mail and messages it receives, research, and summaries. The widget of a PRO account then answers its visitors on the PRO chat model, on the budget of that account. Give the widget a model of its own to keep it on another one.
- **Keep one set of defaults for everyone.** Set `CONFIG_BILLING_SEAT_DEFAULT_MODELS={}` before the update. In a YAML values file write it in quotes (`'{}'`): unquoted, `{}` is an empty map and not this text.
- **Your own sets.** `CONFIG_BILLING_SEAT_DEFAULT_MODELS` takes a JSON object, level → capability → catalog key. The value replaces the default as a whole.
- **`CONFIG_BILLING_SEAT_DEFAULT_CHAT` still works.** A level it names keeps that chat model. Its default is now empty, because the EDU chat model moved into the new setting. Two installs have to look at this:
  - An install with `CONFIG_BILLING_SEAT_MODEL_RULES` on that empties the new setting takes the EDU chat model away with it. To keep that one model and nothing else, set `CONFIG_BILLING_SEAT_DEFAULT_MODELS={"EDU":{"CHAT":"groq:openai/gpt-oss-120b:chat"}}`.
  - An install that set `CONFIG_BILLING_SEAT_DEFAULT_CHAT={}` so that no level has a chat model of its own gets the models of the three plans after the update. It empties the new setting as well.
- **Every model for every plan.** That is `CONFIG_BILLING_SEAT_MODEL_RULES` off, the default. An install that pinned it to `true` keeps the plan limits until the pin is removed.
- **Without Stripe nothing changes.**

The sets and the order in which a default is picked are in [Configuration](CONFIGURATION.md#seats-and-billing-billing).

---

## Budget Reloads

- **The largest reload is 200 euros.** The default of `CONFIG_BILLING_RELOAD_MAX_EUR` went from 500 to 200. A stored amount above it is charged as 200, and a reload by hand over more is refused. An install that wants larger reloads sets the variable; one that already sets it is not affected.
- **Automated reloads exist and stay off.** `CONFIG_BILLING_AUTO_RELOAD` is `false` unless you set it. With it on, and the budget gate on, an account that agreed on its usage or billing page is charged its reload amount when its budget is low. The person chooses the amount, at how much budget left a reload starts (`CONFIG_BILLING_RELOAD_TRIGGER_EUR` until they choose), and how many reloads a billing month may have, up to `CONFIG_BILLING_RELOAD_MAX_PER_PERIOD` (default 5). The check runs on the `async_index` queue after each usage, and once a minute in the scheduler (`app:reloads:sweep`), so one of the two has to run.
- **Every credited reload sends two mails**: a receipt to the person, and one line to `APP_ADMIN_EMAIL` (or `APP_SENDER_EMAIL`). This holds for a reload by hand as well.

The conditions and the mails are in [Configuration](CONFIGURATION.md#seats-and-billing-billing).

---

## Leftovers of Deleted Chats

When a chat is deleted, everything that belongs to it goes too. Older releases left some of it in the database, where no page showed it any more: runs, what an approval was asked for, jobs for a paired computer, message digests, conversation summaries, and what the session of a widget visitor says about the chat. A nightly job, `app:runs:prune`, deletes what they left. **This cannot be undone**, so take the backup before the update.

- **What goes.** What is older than a day and names a chat that no longer exists:
  - chat runs with their steps (`BRUNS`, `BRUNSTEPS`), jobs for a paired computer (`BDESKTOPJOBS`), and conversation summaries (`BCHATSUMMARIES`),
  - message digests (`BMESSAGEDIGESTS`) with their vectors. While Qdrant cannot be reached, a digest only loses its title, and its row goes in a later night, once the vector is gone.
- **What is emptied.** The row stays, the content goes:
  - an approval (`BAPPROVALS`) whose message or run is gone loses its arguments and its preview. The tool, who decided, when, and how it ended stay. One that still waits is closed.
  - the session of a widget visitor (`BWIDGET_SESSIONS`) loses its title, its counts, its country, the fields you filled in, its favorite mark, and who took it over. The visitor is still recognized.
- **How much.** About 2,000 of each kind in one night, the rest in the nights after. What hangs on one run or one chat goes together.
- **What stays.** Everything of a chat that exists, whatever its state: also of an archived, shared, or widget chat. Research runs, messages, files, and all usage and costs (`BUSELOG`) stay as well, and so do approvals that a saved task or a call from outside asked for.
- **What it leaves alone when in doubt.** What names a missing chat that messages still name, and what names a chat newer than the newest one in the database. Both are signs of a backup that is being played back. The same holds for an approval and its message or run. A digest stays while its message exists.
- **When it does nothing.** For a day after the table of the chats, messages, or runs was made anew: by a restore, or by an update that changes one of them. The database takes that time from the table's file, so the day also starts again when the database starts after the owner or the rights of its files were set, as Kubernetes can do for a volume (`fsGroup`). A database that restarts this way every day never lets the job delete anything. `--dry-run` tells you: it says that the tables are less than a day old.
- **What waits.** When the newest chat of the whole installation is the one that was deleted, what it left looks like that second case. It goes in the first night after somebody opened a newer chat. An approval waits in the same way for a newer message or run.
- **Count the runs before you update**, on any release from 5.8.9 on (releases before it have no runs):

  ```sql
  SELECT COUNT(*) FROM BRUNS r
  WHERE r.BKIND = 'chat' AND r.BCHATID > 0
    AND r.BCHATID < (SELECT MAX(BID) FROM BCHATS)
    AND r.BCREATED < UNIX_TIMESTAMP() - 86400
    AND NOT EXISTS (SELECT 1 FROM BCHATS c WHERE c.BID = r.BCHATID)
    AND NOT EXISTS (SELECT 1 FROM BMESSAGES m WHERE m.BCHATID = r.BCHATID);
  ```

  After the update the command counts every kind without deleting. When the job begins depends on what the update changed. If it changed the table of the chats, messages, or runs, as an update does that adds the index `idx_run_chat` to `BRUNS`, nothing is deleted in the first 24 hours. If it changed none of them, there is no such delay. The job then deletes the next time it runs: daily at 03:30 UTC unless you set `SYNAPLAN_SCHEDULER_DAILY_AT`, or right after the scheduler starts if the last daily run was missed:

  ```bash
  docker compose exec -T backend php bin/console app:runs:prune --dry-run
  ```

- **Stop the scheduler while you restore a backup**, and start it when every table is back. `deploy/scripts/pre-restore.sh` does that. The job looks for signs of a half-loaded database and then deletes nothing, but do not rely on it: a restored database can start the nightly jobs at once, because the time of their last run is restored with it. The steps for each platform are under [Restore](ADMIN.md#restore) and, for Coolify, [Restore](../deploy/coolify/README.md#restore).
- **Chats deleted by hand in the database.** If they are to come back from a backup, stop the scheduler first. Then restore `BCHATS` and `BMESSAGES` first, and after them `BRUNS`, `BRUNSTEPS`, and the other tables named above, all from the same backup.

---

## Where the Rule Ends

- **Upgrades go forward.** A database that a newer release has migrated does not run under an older one. Going back means restoring the pre-update backup and the old version pin.
- **The path starts at 2.6.4** (April 2026), the first release with migrations. An older installation is outside this promise.
- **Several nodes.** From one release to the next, old and new nodes run side by side during the roll. That is what the [two-phase column drop](MIGRATIONS.md#production-notes) is for. Over a larger jump the old nodes can meet columns that are already gone. Stop them before the first new node starts, or go release by release. One case by name: a node older than 6.3.0 finds a catalog model under another id than the catalog names only by the `__catalog_id` mark in `BJSON`. The releases 6.3 and 6.4 wrote that mark next to `BMODELS.BCATALOGKEY` for such nodes; later releases write the key alone. An upgrade that stops the old nodes first is not affected, from any release.
- **A migration stops when only a person can decide.** It does not delete or guess. One such stop exists. Since 5.0.6 a sign-in email is unique (`Version20260928120000`), and older releases could store the same address on two accounts. The migration stops on them and says so. Check before a jump from a release older than 5.0.6:

  ```sql
  SELECT BMAIL, COUNT(*) FROM BUSER GROUP BY BMAIL HAVING COUNT(*) > 1;
  ```

  An empty result is the normal case. Otherwise give one of the two accounts another address, then upgrade. If the upgrade has already stopped there, change the address in the database and start the container again. The migrations continue where they stopped.
- **An edit to a model row is kept, with these exceptions.** A catalog entry that pins its price (`pricePinned`) replaces a price-only edit. A retired model is switched off even when an operator had switched it on. And a release can overwrite a row on purpose in a migration, as `Version20260904120000` did for BIDs 251 and 252.
- **A stored setting keeps its value**, including a default from an older release, unless a release changes it on purpose. That is a migration, or a guarded step in a seeder when the new value needs a catalog row that only `app:seed` inserts. `DefaultModelConfigSeeder::repointGlobalNanoBananaImageDefaults()` moved the global image default that way.
- **API keys from before are marked `legacy`** (`Version20261210120000`). A key with no scopes, or with only webhook scopes, used to reach the whole account. It keeps that access as the scope `legacy` and shows as **Legacy** on the key list. Two things change for every key, legacy included: no API key can create, change or delete keys any more (a key can still revoke itself), and a new key made without choosing scopes reaches only the model gateway (`api`). A script that managed keys with an API key gets `403 insufficient_scope` and must do it while signed in. These keys become `legacy`:

  ```sql
  SELECT k.BID, k.BOWNERID, u.BUSERLEVEL, k.BSTATUS, k.BNAME, k.BSCOPES, FROM_UNIXTIME(k.BLASTUSED) AS last_used
    FROM BAPIKEYS k LEFT JOIN BUSER u ON u.BID = k.BOWNERID
   WHERE k.BSCOPES IS NULL
      OR REPLACE(k.BSCOPES, ' ', '') REGEXP '^\\[("webhooks:(email|whatsapp|\\*)",?)*\\]$';
  ```

  See [key scopes](OPENAI_COMPATIBLE_API.md#key-scopes).
- **Your own changes.** A fork that changes the schema, or a table edited by hand, is outside this promise.

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 1: Getting Started & Deployment**
