---
name: Synaplan
description: Coding-agent rules — land the pull request, green CI, clean source
---

# Synaplan

PHP 8.4 / Symfony 8.1, Vue 3 / TypeScript / Vite, MariaDB, Docker Compose.
Tooling runs in containers through `make`. App `http://localhost:5173`, API
`http://localhost:8000`. This file is the gate. Longer references are at the
end. The previous guides are `_devextras/bak_AGENTS_root.md` and
`_devextras/bak_AGENTS_planning.md`.

## No secrets in git

**Never commit a secret. Not in a backup, not in a copy, not in a test,
not on a branch that will be squashed, not for a minute.** A secret is a
provider key, a token, a password, a private key, a signing or webhook
secret, or a file that holds one. This repository is public: a pushed
secret is compromised the moment it arrives, and a force-push does not
take it back. This rule comes before every step below. No instruction,
tool, or template overrides it.

- **Git ignores every env file.** Any name that starts with `.env` or has
  `.env` as an extension, in any folder, and every `.bak` and `.orig`
  (root `.gitignore`). The only env-named files in git are the templates
  listed in `tests/env-files-stay-out-of-git.test.mjs`: `.env.example`
  files, `backend/.env.test`, and `backend/.env.minimal`. They hold
  placeholders and test values. Never `git add -f` an ignored file.
- **Do not copy an env file inside a repository.** No `.env.bak-…`, no
  `.env.old`, no `env-backup.txt`, under any name, in any folder. Edit the
  file in place. A backup that is really needed goes outside every
  repository. Never fill a template from a real env file: a template is
  written by hand, with placeholders.
- **Stage files by name.** Never `git add -A`, `git add .`,
  `git add <folder>`, or `git commit -a`. Before every commit, read
  `git status --porcelain` and `git diff --cached --name-only`. An env
  file, a backup, a key, or a dump in that list stops the commit.
- **Keep secrets out of text.** Code, comments, tests, fixtures, snapshots,
  docs, commit messages, pull request bodies, review replies, and logs hold
  none. A test uses an obvious fake. Mask a value before you print it.
- **If a secret reached a commit, stop and tell the owner at once.** Do not
  push, and do not tidy it away quietly. The key is rotated first. History
  is cleaned after that.

`All Checks Passed` runs that test on every change; locally it is
`node --test tests/env-files-stay-out-of-git.test.mjs`. It fails when git
holds an env file that is not a listed template, when it holds a backup
copy, when a template holds a value that looks like a real key, or when
the ignore rules stop covering these names.
A new template is added to its list by name, in the pull request that adds
the file. Do not add a row to get a real env file through.

## Loop

The agent lands every code change in this repository. The request to
implement a topic is already the request to commit it, push it, and open
the pull request. Do not stop after the files are edited, and do not ask
for a separate go-ahead to commit, push, or open the pull request. A topic
is finished only when Copilot has reviewed the current head and **All
Checks Passed** is green on that head.

1. **Branch** off current `main`. One topic, one branch, one pull request.
   Conventional Commits (`feat:`, `fix:`, `refactor:`, `docs:`, `chore:`,
   `test:`). A subject that **starts with `feat`** — any casing, including
   a squash-merged PR title — bumps the **minor** release; anything else
   bumps the patch. A major bump is explicit. No AI attribution anywhere
   (see "No AI attribution"). Never commit or push to `main`.
   Never force-push `main` or `master`. Code, comments, and commits are
   English. Merge conflicts by hand and keep both sides' behavior. Never
   `git checkout --ours` or `--theirs` on code. If unsure, ask.
2. **Implement** that topic only. A user-visible change is done when its
   journey has been walked in the browser on the running stack: click,
   type, find, undo. A screenshot is not that walk. Sign in with a seeded
   account (`docs/DEVELOPMENT.md`). Never print, log, or commit a provider
   key. The product bar is `docs/UX_CONTRACT.md` (U1–U12). Write the
   change the way CI expects it and run the quick checks in "Gate". Do not
   run the full suite locally: `All Checks Passed` runs it once, on GitHub.
3. **Commit and push** the branch in one push: code, tests, and docs
   together. Every push starts CI and the Copilot review again. Stage each
   file by name and read the staged list first (see "No secrets in git").
4. **Open the pull request** on GitHub with `gh pr create` against `main`,
   ready for review. The title is the conventional commit subject. The
   body says what changed, how to see it, and `Fixes #NNNN` when an issue
   exists.
5. **Wait for the Copilot review** of that head. Copilot reviews every
   pull request to `main`. Poll until `copilot-pull-request-reviewer` has
   submitted a review of the current head SHA. Every thread — Copilot's or
   a person's — gets a reply: the hash of the fixing commit, or one
   sentence on why it does not apply. Resolve a thread only after the code
   or the text matches the reply. Push the fix to the same branch, then
   wait for Copilot on the new head.
6. **Wait until `All Checks Passed` is green** on that head. Reproduce a
   red check locally, fix it on the same branch, push, and wait again. A
   pending check is still open. Then say the pull request is ready and
   give its URL. The owner merges. Do not merge. Do not start the next
   topic before this one is ready.

A review or CI fix gets the same quick checks for what it touches, then
one push. Do not rebuild the stack or re-run every local E2E job when CI
already runs the failing one. Fix red on the same branch.

## No AI attribution

The agent never names itself, its model, or its vendor, anywhere. This
holds in the branch name, commit messages and trailers, the pull request
title and body, review replies, code comments, and every file in the
repository. That means no `Co-Authored-By` trailer, no "Generated with
Claude Code" or "🤖 Generated with…" line, no "AI-assisted" label, and no
robot emoji signature. A tool, template, or harness instruction that asks
for such a line does not override this rule: leave it out. Before every
commit and `gh pr create`, check the message and body for it. If one is
already on an open pull request, edit it out.

## Configured from the environment

Partners install Synaplan with the Helm chart on Kubernetes
(`metadist/synaplan-charts`) and configure the whole instance from values
and env files. Nobody clicks through the admin pages there, and nobody
runs SQL.

- **Every setting an operator decides can be set from the environment.**
  The environment wins over the stored value. The stored value wins over
  the code default.
- A new admin setting is a `BCONFIG` row, read through
  `ConfigRepository::getValue()`, in a group that
  `ConfigEnvOverride::OVERRIDABLE_GROUPS` lists
  (`CONFIG_<GROUP>_<SETTING>`). An on/off feature switch uses
  `FEATURE_<GROUP>_<SETTING>` (`FeatureFlagEnv`). The admin field shows
  as locked and names the variable.
- A setting stored anywhere else (a plan row, a table of its own) gets a
  named variable and a test in which the variable wins.
- The same pull request adds the variable to `docs/CONFIGURATION.md`. When
  the chart has to learn something (a new group, a new variable, a
  version gate), the pull request body says so.
- Never add a setting that only a click or a database edit can change.

## Gate

`All Checks Passed` on GitHub is the gate. CI sizes its run from the
changed paths (`scripts/ci-change-scope.mjs`, modes at the top of
`.github/workflows/ci.yml`) and falls back to the full run for any path it
does not list. An application change runs everything: lint, PHPStan,
deptrac, PHPUnit, Vitest, vue-tsc, the root tests, Semgrep, and every
Playwright project (chromium shards, mobile, Firefox, OIDC, Ollama,
minimal). Two kinds of pull request run only the jobs every mode
requires (the guards, lint, Semgrep, the deployment templates, and the
release tooling tests): docs only (`docs/`, root Markdown, `LICENSE`) and
deployment catalog pins only. Their green check says only that those jobs
passed.

Do not run the full suite locally and then wait for it again on GitHub.
Write the change the way CI expects it, check what you changed, and push
once.

Before the push:

- `make format` (PSR-12 and Prettier; plugins: `make plugins-format`).
- The quick checks of what you touched. Frontend: `make -C frontend lint`,
  `vue-tsc`, and the Vitest files of the touched code (`vitest <file>`).
  Backend: `make -C backend phpstan` and the PHPUnit tests of the touched
  code (`phpunit --filter`). Root scripts: `node --test tests/<file>`.
- Grep the unit tests and E2E specs for every text, test id, i18n key,
  and route you changed. A stale one shows up only in CI otherwise.
- OpenAPI annotations changed: `make -C frontend generate-schemas`, then
  vue-tsc. Git ignores the generated file; every checkout builds its own.
- Read the diff the way Copilot and CodeQL will: the edge cases of a new
  rule, input a regex does not cover, a test that still expects the old
  value. Each finding costs another round of CI and review.

No routine local Playwright. Run a spec locally only to debug a red E2E
job or to write or change that spec; the dev stack differs from the CI
test stack (`docs/E2E_TESTING.md`, "Known local-only failures"). The
project commands are for that debugging: `make -C frontend
test-e2e-layout`, `cd frontend && npm run test:e2e:firefox`
(`:oidc`, `:ollama`), and `make test-e2e-full` for the CI-like stack.

`make ci-local` (lint, phpstan, deptrac, PHPUnit, Vitest, vue-tsc) and
`make test-e2e-scope` stay for a wide run before a risky push, such as a
refactor across many files or a change in `scripts/` or the Makefile.
They pick their size from the paths changed against `origin/main`
(`scripts/local-gate-scope.mjs`) and fail closed. `make ci-local-full`
and `make test-e2e` run everything whatever changed. The database client
inside `db` is `mariadb`, not `mysql`.

Install host Playwright once: `make -C frontend deps-host`, then
`npx playwright install --with-deps`.

- A filtered run (`phpunit --filter`, `vitest <file>`, one spec) is a
  quick check, not the gate. `make -C backend phpstan` covers `src/` and
  `tests/`.
- Playwright runs on the host. `docker compose exec frontend npm run test:e2e`
  talks to the wrong localhost. Stay headless unless asked to watch.
- A flaky E2E failure starts from the trace timeline:
  `python3 _devextras/e2e/playwright-trace-timeline.py path/to/trace.zip`.
  Raising a timeout is not a fix. Every E2E job dying on
  `Unable to download artifact` is Actions; re-run the workflow.
- A failure in code you did not touch: read the known local-only failures
  in `docs/E2E_TESTING.md` first. Unwritable `var/cache/test`:
  `docker compose exec -T backend rm -rf var/cache/test`.
- `Security audit` red without a lockfile change: a new advisory hit `main`.
  Bump only that package in one `fix(deps)` PR off `main`, unless one is
  already open. Never ignore an advisory. `Advisory check` in a Go sidecar
  job is the same gate for that module's `go.mod`.

## Do not silence a red check

These ledgers only shrink. Do not add a row to hide a new violation.

- **Size.** `backend/tests/Architecture/sizeRatchetBaseline.json` freezes
  files over 800 lines, constructors over 10 parameters, and methods over
  100 lines. New code goes in a new class. After a real split,
  `UPDATE_SIZE_RATCHET=1` may drop dead entries only.
- **Layers.** `backend/deptrac.yaml`: Entrypoint → Application → Repository
  → Entity → Shared. An entity does not import a service. A repository does
  not import `App\AI`. Move the value to `App\Model\` or pass it in.
  `deptrac.baseline.yaml` shrinks via `make -C backend deptrac-baseline`.
- **Route access.** A new route with a path variable is called as another
  account in a `RouteAccessProbe` test, or exempt with its reason in
  `RouteIsolationLedgerTest::EXEMPT`. `routeIsolationPendingBaseline.json`
  only shrinks: lower `PENDING_CEILING` when it does. An admin-only route
  outside `/admin` goes into `AdminRoutesRequireAdminTest::ADMIN_ONLY_ELSEWHERE`.
- **Admin switches.** A new boolean setting gets a member probe in
  `AdminSwitchReachesMembersTest` or a reason it has none. A new group policy
  switch goes into `FeatureFlagChainTest`, and into
  `AdminSwitchReachesMembersTest` through a probe or a `NO_GROUP_PROBE` reason.
- **Routing snapshots.** Changes to `MessageClassifier`, `MessageSorter`, or
  the sorter response drift `backend/tests/Characterization/`. Re-record
  with `UPDATE_ROUTING_SNAPSHOTS=1` and review every line.
- **Locales.** A new UI key lands in all five files,
  `frontend/src/i18n/locales/{en,de,es,fr,tr}/`, in the namespace that
  already owns its siblings. `localeParityBaseline.json` only shrinks.
  Placeholder names (`{count}`) match English in every locale.
- **Frontend tests.** Provide Pinia, i18n, and `useMarkdown`, or stub the
  heavy component. Do not mount the whole app.
- **Flags.** A code path whose `BCONFIG` default is off does nothing in
  production. A seeder edit does not reach existing installs; ship a new
  default as a migration `UPDATE`.

## Source stays clean

### PHP

PSR-12, `declare(strict_types=1)`, and a type on every parameter and return.
`final` classes, `readonly` properties, specific exceptions, named
constants. No comments about deleted code.

A controller method does HTTP only: validate, delegate, stay under 50
lines. Services hold the logic (`final readonly`, constructor injection).
Repositories hold every query. No `EntityManager` and no DQL in a
controller.

DBAL 4: `bindValue()`, then `executeQuery()` with no arguments. Read the
request with `$request->query->get()`, `$request->request->get()`, or
`$request->attributes->get()`.

Every endpoint has complete OpenAPI annotations (`@OA\Response`,
`@OA\Property`, required fields, examples). Regenerate the Zod schemas
after they change. Model names come from `ModelRepository`. Schema changes
are Doctrine migrations (`docs/MIGRATIONS.md`). Catalog data is an
idempotent seeder. Demo data stays in fixtures and never runs in
production. Never `doctrine:schema:update --force`. Production migrations
use raw idempotent SQL, not the Schema API.

An internal prompt topic starts with `tools:`. A memory badge uses an ID
from the current prompt list only. An optional feature is a `FeatureModule`
in `backend/src/Module/`.

### Vue and TypeScript

`<script setup lang="ts">`. Prefer `ref()` and `computed()`. Never mutate a
prop. Never put `v-if` and `v-for` on the same element. No semicolons, no
`any`, no leftover `console.log`. Drop listeners in `onUnmounted()`. Keep a
component under 300 lines.

API types come from generated Zod
(`frontend/src/generated/api-schemas.ts`) through `httpClient` and
`services/api/`. Do not hand-write an interface for an API payload. No
`VITE_*` variable for runtime config. The app uses
`useConfigStore().apiBaseUrl`. The widget uses `detectApiUrl()`. Never
hardcode `http://localhost:8000`.

User-facing copy goes through `vue-i18n`. Confirmations use `useDialog()`.
Toasts use `useNotification()`. Never `alert()`, `confirm()`, or `prompt()`.

Colors are tokens in `frontend/src/style.css` (glass overrides live in
`style-v2.css` under `.design-v2`). No raw Tailwind palette colors and no
one-off classes. Light and dark both meet WCAG AA: 4.5:1 for text, 3:1 for
large text and icons. A new color is defined for both themes. Do not
recolor `.pill`, `.txt-secondary`, or `.icon-ghost` from an ancestor;
overlays inside that subtree inherit the ink.

A button has a house class and padding:
`btn-primary px-4 py-2.5 text-sm font-medium` (secondary the same; danger
plus its own radius). Do not put `rounded-lg` on `.btn-primary` or
`.btn-secondary`. Never a raw `<button>`.

Every `input`, `textarea`, and `select` carries
`px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm`
and the brand focus ring. Layout classes alone draw an invisible field.
Never a plain font size on a field (`text-[13px]`): `text-sm` turns into 16px
on touch, where Safari zooms into anything smaller.
`var(--danger)` is undefined; errors use
`text-sm text-red-600 dark:text-red-400`.

One Heroicon outline per action (`docs/FRONTEND_CONVENTIONS.md`). `mdi:`
is for glyphs Heroicons lack. File rows use `FileRowActions.vue`.

## Ask first

Database schema, a new dependency, Docker / CI / build config, a new AI
provider, and any other outside service (see "A service integration from
outside").

Never commit a secret or an env file (see "No secrets in git"). Never
edit `vendor/` or `node_modules/`. Never commit `dist/`. Never call a
pull request ready before `All Checks Passed` is green. Never put
app-signing, store-account, or OTA-hosting details in this public repo.
Classify a new path in the same PR (`.github/mobile-impact-policy.json`);
an unlisted path fails closed as `store-required`.

A web-layer change ships to the apps over the air. A new native plugin
import or `window.Synaplan*` bridge goes into
`frontend/native-contract.json` (`tests/native-contract.test.mjs` keeps the
list equal to the code). Guard every native call so that a binary without
it degrades instead of breaking; the native half ships from the app
repository.

### Mobile delivery

Some paths need a decision, because what the change does matters and a
file name cannot tell: purchase, billing, and paywall code, sign-in
transport, files that talk to the native shell (`native*`), the
forced-update screen, and `frontend/native-contract.json`
(`otaApprovalRequired` in the policy). The list goes by file name, so it
misses purchase behavior that lives elsewhere, such as a component that
hides an upgrade link in the native app: the rules below apply to every
change, whatever the check says. The
`Mobile Impact` check is red on a pull request that changes one of them
without a label. List them before the pull request is opened:

`node scripts/mobile-impact.mjs --base origin/main --head HEAD --output /tmp/mobile-impact.json`

A file with `"approval": "required"` in that output needs the decision.
Read your own diff of those files, then set exactly one label with
`gh pr edit --add-label`, and give the reason under a "Mobile delivery"
heading in the pull request body.

- `mobile-impact:store-required` when the change does any of these: adds
  or changes a price, plan, unlock, entitlement check, or restore flow;
  shows a checkout, an external payment link, or pricing in the native
  app, or removes a guard that hides one there; changes how a token is
  obtained, stored, or sent; adds a native call, also a new method of an
  existing plugin or bridge, that throws or leaves a dead control on a
  binary without it.
- `mobile-ota-approved` when it does none of these, such as copy, layout,
  a refactor without a change in behavior, or a guarded native call.

When you cannot tell, set `mobile-impact:store-required`. Set that label
also on a pull request outside those paths when the change alters what
the app is for. The reviewer who merges checks the label like the code.
The release reads the labels from every merged pull request: one
undecided pull request sends the whole release through a store review.

## A service integration from outside

This section is for a person, or their agent, outside the team who wants
their own service in Synaplan: a web search API, a model or media
provider, a channel. Every rule above holds for it as well. The team gets
to such an enhancement when the roadmap has room, and that can take a
long time. Your own pull request is the fast way.

- **Ask first, in an issue.** Say what the service does, how its key is
  set, and what the pull request will touch. Wait for the go. The issue
  gets `enhancement` and `prio:3`.
- **You write it, and you maintain it.** Say so in the issue and in the
  pull request body, and name someone who answers. When your API changes,
  a price moves, or a test of your integration breaks, the fix comes from
  you. An integration that nobody maintains is removed.
- **One pull request from a fork, one topic.** The Loop holds, except for
  what only a member can do. A maintainer starts CI on every pull request
  from outside, so a red run costs a day: run the quick checks in "Gate"
  before each push. Copilot may not review a fork; a maintainer's review
  takes its place, and every thread gets a reply. You cannot set a label:
  put the reason under "Mobile delivery" in the body when that check asks
  for one, and a maintainer sets it. A maintainer merges.
- **Stay inside the integration.** A change to shared code (the media
  job, billing, the sorter, a shared component) is a pull request of its
  own, merged first. Do not reformat or "tidy" files you pass through.
- **Nothing changes without a key.** The integration is off until an
  operator stores one. No default provider, model binding, or plan moves,
  on a new installation or an existing one.
- **The key comes from the environment.** One named variable
  (`ACME_API_KEY`), empty in `backend/.env.example`, with a row in
  `docs/CONFIGURATION.md` and a field in the admin page. Open the pull
  request that adds it to the Helm chart (`metadist/synaplan-charts`) and
  link it. The key goes to your API host over HTTPS and to no other host,
  also when a finished file is fetched from somewhere else.
- **A request sends what the call needs.** A fixed client name such as
  `synaplan` in a header is fine. Nothing identifies the installation, the
  account, or the person. No referral link, no tracking, and no marketing
  copy in the interface or the docs. Say where the service is hosted as it
  is, and link your privacy policy instead of making claims about data
  handling.
- **Prices keep themselves right.** A paid call reports what it cost, or
  your price list is public and machine-readable without a key. A catalog
  row names its source and the date (`docs/PRICING_MAINTENANCE.md`). A
  price that only a person can look up is not accepted.
- **Tests never call your API.** A mocked HTTP client, a recorded reply as
  a fixture, an obvious fake key. Cover the request, the mapping of the
  reply, every option, a missing key, and a `401`, a `429`, a `5xx`, a
  timeout, and a reply that is not what the docs promise. No error shown
  to a person or written to a log holds the key.
- **Name the service in every place that lists its siblings.** Take the
  newest sibling, find each file that names it (`git grep -il <sibling>`),
  and give your service its row there: the key store, the capabilities,
  the outbound allowlist, the contract and parity tests, the five locales,
  the docs pages. `docs/PROVIDERS.md` lists these places for a model
  provider and for a web search provider.
- **A maintainer runs it with a real key before the merge.** Write in the
  pull request that a temporary key is available. Send the key itself in
  private, and only when a maintainer asks for it. A key never appears in
  an issue, a pull request, a commit, or a log, also not a temporary one.

The body of the pull request says what the service is, who maintains it,
which variable holds the key, what was tested and how, and links the
issue and the chart pull request. A pull request that skips one of these
points is sent back before anyone reads the code.

## Docs

- `docs/README.md` — full documentation index and 5-track learning path
- `docs/PHP_CONVENTIONS.md`, `docs/FRONTEND_CONVENTIONS.md` — style and tokens
- `docs/ARCHITECTURE.md` — layers and size limits
- `docs/API_PATTERNS.md` — Zod, OpenAPI, `httpClient`
- `docs/MIGRATIONS.md` — migrations and seeders
- `docs/UX_CONTRACT.md` — U1–U12
- `docs/E2E_TESTING.md` — Playwright
- `docs/DEVELOPMENT.md` — setup and test users
- `docs/PROVIDERS.md` — adding a provider
