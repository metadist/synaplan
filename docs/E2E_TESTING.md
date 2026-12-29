> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 5: Developer & Contributor Guide (10/11)**  
> **← Previous:** [5.9 UX Contract (Rules U1–U12)](UX_CONTRACT.md) · **Next:** [5.11 Reviewing Renovate Dependency PRs →](DEPENDENCY_UPDATES.md)

# Playwright E2E Test Guidelines

> **In this guide:** How to write and run fast, deterministic Playwright end-to-end specs in `frontend/tests/e2e/`—covering `@ci` and matrix tags (`@crossbrowser`, `@layout`, `@oidc`, `@ollama`, `@minimal`, `@busy`, `@worker`), central `selectors.ts` rules, terminal-state racing, worker-scoped authentication, and known local-only differences between the dev stack and the CI test stack.

Goal: simple, readable, stable tests that fail fast.
No over-engineering. No unnecessary abstractions.

---

## File Structure

```
frontend/tests/e2e/
├── config/
│   ├── config.ts          # TIMEOUTS, INTERVALS, URLS, getApiUrl()
│   ├── credentials.ts     # CREDENTIALS helper (env-backed)
│   ├── test-data.ts       # WIDGET_DEFAULTS, WIDGET_TEST_URLS
│   └── integration-data.ts
├── helpers/
│   ├── selectors.ts       # ALL data-testid selectors (central registry)
│   ├── auth.ts            # login(), loginViaApi(), getAuthHeaders(), deleteUser()
│   ├── chat.ts            # ChatHelper class (sendMessage, waitForAnswer, startNewChat, …)
│   ├── widget.ts          # createTestWidget(), openWidgetOnTestPage(), waitForWidgetAnswer()
│   ├── email.ts           # MailHog helpers
│   ├── billing.ts         # Subscription/billing helpers
│   ├── projects.ts        # withNewProject(): a project that is deleted again
│   ├── webhook.ts         # Webhook test helpers
│   ├── ollama-stub.ts     # Ollama stub server control
│   └── whatsapp-stub.ts   # WhatsApp stub server control
├── stub-servers/          # Deterministic stub servers (ollama, whatsapp)
├── fixtures/              # Static test fixtures (widget-test.html, …)
├── tests/                 # All *.spec.ts files
├── live/                  # Live suite against a running installation; own config, not in CI (see README)
├── playwright.config.ts   # Global Playwright config
├── global-setup.ts        # Runs once before all tests (admin login, TestProvider defaults)
├── global-teardown.ts     # Runs once after all tests (restores the previous defaults locally)
└── test-setup.ts          # Worker fixtures: per-worker user + pre-authenticated storageState
```

---

## Running Tests

```bash
make -C frontend test-e2e                          # full suite (headless)
npx playwright test --grep "widget"                # single test by name
npx playwright test tests/chat.spec.ts             # single file
HEADED=1 make -C frontend test-e2e                 # opt-in: real browser windows
npx playwright test --headed                       # same, Playwright CLI flag
npx playwright test --ui                           # interactive UI mode
npx playwright show-report                         # view last report
```

Browsers stay **headless** locally and in CI. Four headed workers used to
open a window each and flood the desktop. Watch a run only with `HEADED=1`
or `--headed`.

Against the local test stack (`docker compose -f docker-compose.test.yml up -d`):

```bash
BASE_URL=http://localhost:8001 npm run test:e2e -- --grep "@ci"
```

If the dev stack's Ollama already occupies host port 11434, remap the stub
(`OLLAMA_STUB_URL=http://localhost:11435` plus a compose port override) — the
backend reaches it container-to-container either way.

The shared `page` fixture (`tests/e2e/test-setup.ts`) answers
`GET /api/v1/me/ai-literacy` with "nothing due", so a dev stack with the
organisation-wide "Using AI well" reminder switched on does not cover the
controls. A spec about the card registers its own route, which wins.

### Known local-only failures

These fail on the local dev stack and pass in CI. Confirm the failure matches
an entry, then move on — do not "fix" product code for them. A new
environment-only failure (fails the same on `main`) is added here with its
cause; a cause that can be fixed (a test depending on the local env or on
fixtures) is fixed instead.

- **Specs that need the test stack** (`docker-compose.test.yml`) fail under `make test-e2e` on the dev stack:
  - Mail specs (`email`, `registration`, `guest-registration`, `admin-panel`, `account-language`, `password-reset`): the runner defaults to MailHog `:8026` (test stack); run with `MAILHOG_URL=http://localhost:8025`.
  - Guest specs (`guest-chat`, `guest-registration`): the dev stack allows 5 guest sessions per IP (`GUEST_MAX_SESSIONS_PER_IP`, test stack: 100), so after a few runs the API answers `Too many guest sessions` and the guest banner never renders.
  - `@whatsapp` specs: the WhatsApp stub on `:3999` only runs in the test stack.
  - `@telegram` specs: the dev stack keeps the channel off and talks to the real Bot API. Start the stub and recreate backend and worker with `TELEGRAM_ENABLED=true TELEGRAM_API_BASE_URL=http://telegram-stub:3998 TELEGRAM_WEBHOOK_BASE_URL=https://e2e.synaplan.test docker compose --profile telegram-stub up -d telegram-stub backend worker` to run them there.
  - `subscription*.spec.ts` and `reload-by-hand.spec.ts`: need the fake Stripe secret and price IDs from `backend/.env.test`; real Stripe values in `backend/.env` fail the webhook signature or the level mapping. A reload is charged through a fake payment gateway only in the test stack (`when@test`); on the dev stack the same click goes to Stripe.
  - `workspace-tab.spec.ts` "flag off": compute is on in the dev stack.
  - `admin-panel.spec.ts` "users: server-side search": once the dev database holds more than 50 users (guest sessions and E2E workers pile up), the admin row is no longer on the first page of the unfiltered list.
  - `research.spec.ts`: the fixture search and pages (`when@test`) and the research test model (`ModelSeeder::RESEARCH_TEST_MODEL`) exist only in the test stack; on the dev stack Look deeper searches the live web.
  - `mcp-config.spec.ts`: the save answers 400 `This server URL is not allowed`. The spec's `crm.example.com` exists nowhere, and the SSRF guard refuses a name without an address. Only the test stack (`when@test`) swaps in `FixtureHostResolver`, which answers such names with a public address.
- **`cloud-connect.spec.ts`: the registration answers 429 `Too many registrations from this address`.** A cloud may register 10 times an hour per address without an initial access token, and revoking it afterwards does not give the attempt back. A fresh CI stack registers once; a dev stack that ran the spec more than 10 times in the last hour refuses the next. Wait, or delete the `oauth:register:*` keys in Redis. The spec also expects a new cloud to wait for an administrator, so it fails at the same step when `PLATFORM_LINKS_REGISTRATION` is `open` or `token` in `backend/.env`.
- **`multitask.spec.ts`: `task-plan` never appears.** The planner uses `DEFAULTMODEL.PLAN`, not the sorter. A dev database seeded outside `APP_ENV=test` binds PLAN to a real model (for example Claude Haiku); without a working key for it the planner falls back to one chat node and no plan is drawn. The test stack seeds PLAN to the test model (`DefaultModelConfigSeeder::TEST_DEFAULTS`). Set the global PLAN default to the test model to run the spec locally.
- **`chat-again.spec.ts`: the second answer ends in "The selected AI service is not set up correctly".** The spec retries with `test-model` from the Again menu, but the model list hides a model that costs nothing unless it is shown on free plans (`Model::isHiddenBecauseFree()`), and only the test stack seeds the test models with `BSHOWWHENFREE = 1` (`ModelSeeder`, `APP_ENV=test`). On a dev database the menu has no `test-model`, so the retry goes to a real model without a working key. To run the spec locally, run `UPDATE BMODELS SET BSHOWWHENFREE = 1 WHERE BID = -1` with `mariadb` in `db`; `test-model` then shows in every model menu of that database.
- **Admin specs that expect English text** (`account-doors`, `admin-panel` "admin tour", `admin-signup-codes`, `capacity`, `feature-status`, `ux-surfaces` J-UX-8) receive another language, for example `Sie sind mit diesem Server verbunden.` The seeded admin of the dev database has a stored interface language, because someone used that account in a browser set to it, and the app applies the account language after sign-in. CI seeds a fresh admin. To run them locally, set the admin's language to English under Settings → Language & appearance.
- **Tests that reset mid-test after a file under `frontend/` was saved** during the run: Vite HMR reloaded the page (the trace shows module requests with `?t=<timestamp>`). Never save frontend files while Playwright runs against `:5173`; rerun the affected specs.
- **`widget.spec.ts`: `Widget load error: Failed to fetch dynamically imported module: http://localhost:8000/widget.js`.** The `frontend-widgets` watcher was rebuilding `dist-widget/` after a change under `frontend/src/` (a rebuild takes over a minute; `docker compose logs frontend-widgets` ends with `built in …ms` when done). Rerun once the build has finished.
- **`Generated API schemas do not match the backend OpenAPI spec`** from `globalSetup`: the backend spec changed since the frontend generated `src/generated/api-schemas.ts`. Run `make -C frontend generate-schemas`. The Vite dev server also regenerates them on a page load (at most every 30 s).
- **`layout.spec.ts` "login page has no overflow and reachable submit" (chromium and chromium-mobile): `login submit: clipped bottom`.** The local login page shows a "Continue with Google" button because `GOOGLE_CLIENT_ID` is set in `backend/.env`; the test stack leaves it empty. Together with the fresh-demo card, which CI renders too, it pushes Sign In below the 720 px desktop and ~664 px mobile viewports. Run the spec with `GOOGLE_CLIENT_ID` empty. The same page's axe checks still pass.

---

## 0. Tags & CI Matrix

**`@ci` is the only authoritative tag.** The CI workflow runs `--grep "@ci"`
(chromium 5 shards, one firefox cross-browser smoke, chromium-mobile,
chromium-ollama, chromium-minimal, chromium-busy, chromium-worker) — a test
without `@ci` in its title chain does not run in CI, period. Other tags:

| Tag | Meaning |
|-----|---------|
| `@noci` | Excluded via project `grepInvert` even when the surrounding describe is `@ci`. Local/nightly only. |
| `@crossbrowser` | Also runs in the **firefox** project. Firefox only runs `@crossbrowser` tests (AND-ed with `@ci` in CI) — see convention below. |
| `@layout` | Layout guard — runs in chromium desktop + chromium-mobile only. |
| `@visual` | Snapshot tests — separate CI-only project (baselines from the ubuntu runner). |
| `@oidc`, `@oidc-redirect` | OIDC jobs only (dedicated matrix entries with Keycloak). |
| `@ollama` | Own **chromium-ollama** project and CI job, and excluded from the sharded chromium run. The tagged spec repoints the CHAT default model for the whole installation, so it needs a test stack to itself — see below. |
| `@minimal` | Own **chromium-minimal** project and CI job on the `docker-compose.minimal.yml` overlay. Proves every optional feature module is absent (chat + text upload still work; gated WhatsApp answers the uniform 404). Excluded from the sharded chromium run. |
| `@busy` | Own **chromium-busy** project and CI job on the `docker-compose.busy.yml` overlay. One stream worker, a one-second wait: the second slow chat stream is `server_busy` and `/api/health` still answers. Excluded from the sharded chromium run, which stays in classic mode. |
| `@worker` | Own **chromium-worker** project and CI job on the `docker-compose.worker.yml` overlay. The only stack with a Messenger worker: the steps of a chat run go through Redis to a second container, as on every install. On the other stacks a run finishes inside the request that started it, so a spec that acts while a run works belongs here. Excluded from the sharded chromium run. |
| `@smoke` | The tests every targeted local run includes (`make test-e2e-scope`, see `AGENTS.md` → Gate). No CI effect: CI always runs the full `@ci` suite. Tag one or two tests per core journey, not whole files of edge cases. |
| `@auth`, `@api`, … | Informational grouping — no CI effect, historically inconsistent. Don't rely on them for filtering. |

When adding a test, decide explicitly: `@ci` (stable, deterministic, runs on
every PR) or `@noci` (needs real providers/keys or is nightly-grade).

### Navigation journeys

`tests/nav-journeys.spec.ts` (`@ci Navigation journeys`) walks J-NV-1…5 from
the navigation consolidation plan — click, type, find, undo — without sending
a summarize turn. A moved route adds a redirect row in `redirects.spec.ts` in
the **same PR** that retires the old path. Bookmarks that only arm a chat tool
(`/?tool=summarize`) or need an admin session are dedicated tests in
`redirects-dedicated.spec.ts`: the query is stripped after the tool is ready,
so they cannot live in the path-equality loop.

### Cross-browser (firefox) — opt-in via `@crossbrowser`

Firefox is a **focused cross-browser smoke, not a second full suite.** The
firefox project (`playwright.config.ts`) runs `grep: /@crossbrowser/`; in CI
that is AND-ed with `--grep "@ci"`, so **only stable `@crossbrowser` tests run
in firefox.** Everything else is browser-agnostic app logic already covered by
chromium — running it twice only adds flake and couples every merge to a
firefox-only flake, without new signal.

**Tag a test `@crossbrowser` only when it exercises a genuine engine
(Gecko-vs-Blink) divergence**, e.g.:

- **SSE streaming** (`EventSource`) — the core chat/stream path.
- **Embeddable widget** — Shadow DOM mount + cross-origin behavior (runs on
  unknown customer browsers).
- **Upload / clipboard / WebSpeech** and other browser-API-heavy flows.
- **Auth / session cookies** — the gate to everything, with real cookie edges.

Do NOT tag browser-agnostic logic (chat rename/delete, memories, task prompts,
profile, settings CRUD, …) — chromium already covers it. Keep the
`@crossbrowser` set small and high-value; it is a required gate.

### Visual snapshots (`@visual`)

`tests/visual.spec.ts` compares a few pictures (at most ten) with the ones
committed in `tests/visual.spec.ts-snapshots/`: the sidebar, the "+" menu, the
upload form, the assistants panel and the project page. The CI job **E2E Visual
Snapshots** fails when one of them differs by more than ten pixels; an icon that
is gone moves about twenty. Its artifact `playwright-results-visual` holds the
expected picture, the new one and the difference.

A difference nobody wanted is a bug. After a change made on purpose, record the
pictures again, always on GitHub: a laptop draws fonts differently.

1. Push the change to its pull request and wait until the CI run has ended. The
   workflow uses the image of that run, which is kept for one day.
2. `gh workflow run visual-baselines.yml --ref <branch>` records the pictures
   and commits them to the branch.
3. Look at every changed picture in the pull request.
4. Pull, then push a commit of your own, an empty one if there is nothing else
   to push: GitHub does not run the checks for the workflow's commit by itself
   (they stand at `action_required`).

A new picture must look the same every day, on every account and in every
release. Fix the time (`page.clock.setFixedTime`) and the time zone
(`test.use({ timezoneId })`), and mask the account, the version and what other
tests cover.

### Tests that change installation-wide state need their own project

The sharded chromium jobs run **four spec files at a time in one shared test
stack**. A test that changes settings for the whole installation — anything
posted with `global: true`, e.g. the default CHAT model — therefore changes them
under every test running beside it, which then talks to the wrong model and
fails.

Which files share a shard is decided by file (the config sets no
`fullyParallel`), from measured run time: `frontend/scripts/e2e-shard-files.mjs`
spreads the spec files over the shards by the seconds in
`frontend/tests/e2e/shard-weights.json`, so every shard carries about the same
load. A spec without a weight gets the median and still runs; `--weights` with
the shard reports of several CI runs rewrites the file with the median per
spec. So "it passes
today" only means the collision has not been scheduled yet: adding a spec file,
refreshing the weights, or changing the shard count reshuffles the assignment. This is not theoretical — it took down four tests at
once when the suite went from two shards to three, and the failures stopped the
moment the offending spec finished and restored the default.

If your test must change global state, give it its own project in
`playwright.config.ts` plus its own entry in the `e2e` matrix in
`.github/workflows/ci.yml`, and exclude its tag from the `chromium` project's
`grepInvert`. Every matrix entry starts its own stack, so the change stays
inside that job. `chromium-ollama` is the worked example.

Prefer not needing it: scope the change to the test's own user or workspace when
the API allows it. A dedicated job costs a runner and ~2 min.

---

## 1. Style

* Prioritize readability over brevity — when in doubt, write the more explicit version.
* Only add logic that the test actually needs.
* No unnecessary TypeScript tricks (mapped types, conditional types, template literal types in test code).
* Act like a user: navigate via UI (nav/buttons/links), not programmatic routing.
* DO NOT target hidden inputs unless the user can interact with them the same way.
  Exception: `setInputFiles()` is allowed for file uploads.
* Setup/teardown and external systems (e.g. MailHog) may bypass UI only when there is no UI path.
* When in doubt, choose simpler inline logic over a helper/abstraction.
* If a helper becomes complex, inline the logic into the test instead.

---

## 2. Locator Rules

### DO

* Locate elements fresh every time — never store a locator in a variable and reuse across navigations or state changes:

  ```ts
  await page.locator(selectors.chat.sendBtn).click()
  ```
* Prefer `data-testid` → `getByRole`/`getByLabel` → CSS selector (in that order).
* Define ALL `data-testid` patterns in `helpers/selectors.ts` — including prefix-match patterns (`^=`).
* Use container-scoped locators (scope counts and selections to the same container).
* Capture state first (e.g. `previousCount`) and assert relative change.
* `filter({ hasText })` is OK to narrow a list by unique test data (e.g. finding a card by its generated name).

### DON'T

* No inline `[data-testid="..."]` strings in test files — always use `selectors.*`.
* No CSS class selectors (`[class*="..."]`, `.my-class`) — classes are implementation details.
* No `i18n`/label/`hasText` for critical controls (buttons, inputs that have a testid).
* No `.first()` / `.last()` unless ordering is guaranteed. When only one element exists, omit `.first()`.
* No assumptions about implicit UI ordering, empty states, or default counts.

---

## 3. Waiting & Sync

### Timeout Tiers

Import from `config/config.ts`:

| Constant | Value | Use for |
|----------|-------|---------|
| `TIMEOUTS.SHORT` | 5 s | UI reaction (click, dropdown, toggle) |
| `TIMEOUTS.STANDARD` | 10 s | Page navigation, API response |
| `TIMEOUTS.LONG` | 15 s | First AI token, file upload |
| `TIMEOUTS.VERY_LONG` | 30 s | Full AI stream, heavy processing |
| `TIMEOUTS.EXTREME` | 60 s | Only with explicit justification |

`playwright.config.ts` sets global budgets: an action without its own timeout
fails after `TIMEOUTS.LONG`, a navigation after `TIMEOUTS.VERY_LONG`, and the
error names the element. A genuinely long wait (AI answer, job, upload) gets
its own timeout on that wait — never raise the global values.

Service workers are blocked (`serviceWorkers: 'block'`) so `page.route()` sees
every request. A test that needs the service worker opts in with
`test.use({ serviceWorkers: 'allow' })` and cannot rely on `page.route()`.

### DO

* Default to `SHORT` / `STANDARD` (fail fast).
* Maximum one long wait per test, only for real async work.
* After every state-changing action (click, submit, navigation), wait for the resulting state to be visible before the next action:

  ```ts
  await page.locator(selectors.widgets.simpleForm.createButton).click()
  await page.waitForSelector(selectors.widgets.successModal.modal, {
    timeout: TIMEOUTS.STANDARD,
  })
  ```
* Wait for a single, well-scoped terminal condition (not multiple sequential waits that add up).

### DON'T

* **No `waitForTimeout`.** Ever — as a synchronization mechanism. Wait for a DOM condition instead. (Sole exception: fixed-cadence *measurement sampling* loops that never gate correctness on the delay, e.g. `stableBoundingBox` in `layout.spec.ts` and the bubble-height sampler in `chat-bubble-monotonic.spec.ts`.)
* **No `networkidle`** on SSE/widget pages (SSE keeps connections open → never resolves or silently times out).
* No text-stabilization polling in tests. (Helpers like `ChatHelper.waitForAnswer` may poll internally — that is the single permitted place.)
* No chaining multiple clicks without verifying intermediate states (e.g. wizard step transitions).
* No stacking sequential waits that together behave like a long timeout.

### Deterministic Terminal State (non-negotiable)

Every async operation must expose exactly one terminal state:

* **success** → `[data-testid="message-done"]`
* **error** → `[data-testid="chat-error-notice"]`

Tests must race for exactly one of them. No implicit completion detection.

Pattern (see `ChatHelper.waitForAnswer` in `helpers/chat.ts` for the real implementation):

```ts
const result = await Promise.race([
  bubble.locator(selectors.chat.messageDone)
    .waitFor({ state: 'visible', timeout: TIMEOUTS.VERY_LONG })
    .then(() => 'done' as const),
  bubble.locator(selectors.chat.chatError)
    .waitFor({ state: 'visible', timeout: TIMEOUTS.VERY_LONG })
    .then(() => 'error' as const),
])
if (result === 'error') {
  throw new Error('Assistant message ended in error state')
}
```

### Fast-Fail on Error

* If success is expected: deterministic ERROR state appears → fail immediately.
* If error is expected: deterministic ERROR state appears → pass immediately.

Only use deterministic UI hooks (`data-testid`), never text scanning.

### Non-terminal states (recorded CI flakes)

Assert the **stable terminal DOM**, never an intermediate signal the app discards or that loading shares with another state. Three failures that passed on `retries: 1`:

* **Transient deep-link URLs.** `ChatView` reads `/?chat=<id>` from Saved Tasks "Run now" / "Show results" and immediately `router.replace`-strips the query. `toHaveURL(/[?&]chat=\d+/)` races that window (CI saw `/channels/tasks` then `/` with the chat already on screen). Wait for `selectors.pages.chat` + `ChatHelper.waitForAnswer`, not the query string.
* **Loading that unmounts the same nodes as empty.** Admin user search sets `usersLoading` and replaces the table with a spinner — `select-user-level-*` count drops to 0 while the request is still in flight. `toHaveCount(0)` then passes, the next `fill('')` overlaps, and a stale empty response overwrites the restored list ("No users found" with an empty search box). Wait for a dedicated empty-state testid that only renders **after** loading finishes (`admin-users-empty`), never for "zero of the loaded rows".
* **Keep-alive against stub control APIs.** A `beforeAll` Playwright `APIRequestContext` reused against `ollama-stub` `/__requests` after the chat (~6s idle) hits Node's default `keepAliveTimeout` (5s) → `socket hang up`. The chat UI had already succeeded. Retry once on that error in the stub helper; keep the stub's `keepAliveTimeout` above the longest chat wait. Do not treat a long-lived context as a live connection to a Node stub.
* **No global model-default mutations from a parallel `@ci` spec.** `POST /api/v1/config/models/defaults` with `global: true` is process-wide. `afterAll` restore is not isolation — other workers already raced. Pin defaults in `globalSetup` only (TestProvider). Per-spec provider switches must be user-scoped or a dedicated serial job.
* **Impersonation exit: banner hidden ≠ admin page mounted.** `refreshUser()` clears `impersonator` (banner hides) before `onExit` can `router.push({ name: 'admin' })`. Awaiting config reload / realtime inside `stopImpersonation` delayed that push; CI then sat on `/` for 15s waiting for `view-admin`. Return from stop as soon as the session is restored, and wait for `selectors.pages.admin`, not a pause after the banner.
* **Two loads of the same chat history.** `ChatView`'s mount and its `activeChatId` watcher both loaded the selected chat's messages. The stale-response guard dropped the first answer, so "Loading messages…" stayed up until the slower request returned and `state-empty` missed its wait. A selection triggers one load; the mount joins the watcher's load instead of starting its own.
* **A loading flag held by an unrelated request.** The sidebar's `data-chats-loading` waited for the incoming-shares lookup as well as the chat list. A loading marker covers only the data its section shows.
* **A click while the layout jumps.** After an upload on the Files page, the progress bar fades out for 200 ms and is then removed, so the folder grid below moves up by its height. Playwright saw a stable card, pressed the mouse on it, and released it after the jump: the card got focus but no click, and `btn-back-to-root` never appeared (Firefox, about 9 % of runs). The upload is over when `upload-progress` is hidden; wait for that before clicking anything below it.
* **Upgrade reminder over a UI login.** `LOGGED_OUT` contexts used to start with empty `localStorage`, so the daily paywall reminder (`synaplan.paywallLastShownAt`) was due. When `auth.spec.ts` logged in as a worker account that earlier tests had filled with chats, the paywall covered the page and swallowed the user-menu click. Both storage states in `test-setup.ts` now carry the throttle; a spec that tests the reminder clears it itself.

---

## 4. Assertions

### DO

* Normalize text before comparing (`.trim()`, `.toLowerCase()`) unless exact copy is required.
* Exact text assertions only for legal/pricing/onboarding copy.
* Use `expect.soft(...)` in loops to collect all failures rather than stop at the first.

### DON'T

* No regex unless strictly necessary.

### AI-Specific Assertions

* **Real (non-deterministic) AI providers** — never assert on specific AI-generated words. Valid assertions:
  1. The reply exists.
  2. Terminal `done` state reached.
  3. No deterministic error.
  4. Final text is non-empty.

* **Stub responses** (e.g. `ollama-stub`) — the response text is controlled by test infrastructure and identical in every run. Asserting on stub text (e.g. `expect(text).toContain('ollama stub response')`) **is allowed and encouraged**.

* Error detection must use deterministic hooks (`data-testid`), not text content scanning.

---

## 5. Loops & Dropdowns

Use standard `for` loops. Each iteration must:

1. Locate the toggle fresh.
2. Open the dropdown.
3. Select by `nth(i)`.
4. Read the label.
5. Conditionally act.

No implicit ordering assumptions.

```ts
const { options, optionCount } = await chat.openLatestAgainDropdown()

for (let i = 0; i < optionCount; i++) {
  // Re-open dropdown fresh each iteration (DOM may have changed)
  const { options: freshOptions } = await chat.openLatestAgainDropdown()
  const option = freshOptions.nth(i)
  await option.waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })

  const label = (await option.innerText()).trim()
  if (label.includes('ollama')) continue  // skip known-unavailable

  const countBefore = await chat.conversationBubbles().count()
  await option.click()
  const answer = await chat.waitForAnswer(countBefore)
  expect.soft(answer.length, `Model ${label} should respond`).toBeGreaterThan(0)
}
```

---

## 6. Helpers & Error Handling

### DO

* Let failures propagate — do not wrap Playwright calls in try/catch unless the catch takes a meaningful recovery action.
* Helpers may contain `expect` only for deterministic contracts (e.g. `ChatHelper.waitForAnswer` asserts no-error).
* Keep at most one long wait per helper (e.g. stream completion).

### DON'T

* No global defensive wrappers.
* **No silent `.catch(() => {})`** on critical paths — this hides real failures and makes debugging impossible.
* No hidden waits inside helpers that callers don't know about.

---

## 7. Test Data & Cleanup

### DO

* Generate unique data per test (timestamps, UUIDs, or `test.info().title`).
* **Resources owned by the worker user clean themselves up**: the worker
  fixture deletes its user on teardown, and `UserDeletionService` cascades
  chats, messages, files, widgets, prompts, memories, handlers, etc. Explicit
  cleanup is still required for anything created under OTHER accounts (admin,
  provisioned one-off users) or outside user scope.
* **Webhook senders must be unique per test** (`uniqueWaSender()`,
  `uniqueEmailSender()`): the backend maps each sender to an auto-created
  ANONYMOUS user whose MESSAGES limit is a lifetime total — a fixed sender
  works on a fresh CI database but starts failing with 429 on any long-lived
  local test DB.
* **Cleanup is mandatory** for tests that create persistent resources (handlers, widgets, prompts, etc.). Use `test.afterEach` with API calls to delete any resources matching the test's name prefix — this ensures cleanup even when the test fails mid-way:

  ```ts
  test.afterEach(async ({ request }) => {
    const headers = await getAuthHeaders(request)
    await request.delete(`${getApiUrl()}/api/v1/widgets/${widgetId}`, {
      headers,
    })
  })
  ```
* Validate the final result via UI.
* Define readiness by a stable UI state (not timing).

### DON'T

* No backend API calls for the action under test — API is only for setup/teardown.
* No assumptions about empty history or `count = 0`.

---

## 8. Test Scope & Isolation

* E2E tests only for critical user flows. Prefer component/unit tests for UI details.
* Fewer stable smoke tests > many fragile ones.
* **Tests must be independent** — never rely on execution order or state from a previous test.
* **A journey does not stub the app's own `/api`.** A spec that answers `**/api/v1/…` itself with `page.route()` shows how the page renders that answer. It stays green when the backend route breaks, so it does not count as the journey of the feature. Stub an own route only for a state the test stack cannot produce or must not hold for the specs beside it (an error answer, an installation-wide switch as one browser sees it), and say why in a comment at the stub or in the header of the spec, as `account-doors.spec.ts` does. How one answer is rendered is cheaper to check in a Vitest component test.
* The CI test stack has no `centrifugo` (realtime push) and no `collabora` (office conversion). A spec must not depend on either; check that something arrived via reload or navigation.
* Use `test.describe.configure({ mode: 'serial' })` only when tests share expensive setup (e.g. login + data creation) and document why.

---

## 9. Test Structure

Use `test.step` to separate phases (Arrange → Act → Assert):

```ts
test('user sends message and gets AI response', async ({ page }) => {
  const chat = new ChatHelper(page)

  await test.step('Arrange: login and open chat', async () => {
    await login(page)
    await chat.startNewChat()
  })

  let previousCount: number
  await test.step('Act: send message', async () => {
    previousCount = await chat.sendMessage('Hello')
  })

  await test.step('Assert: AI responds without error', async () => {
    const answer = await chat.waitForAnswer(previousCount!)
    expect(answer.length).toBeGreaterThan(0)
  })
})
```

---

## 10. Playwright Config Awareness

These are already configured in `playwright.config.ts` — do not duplicate or override:

| Setting | Value | Meaning |
|---------|-------|---------|
| `trace` | `'retain-on-failure'` | Traces auto-captured; no manual screenshots needed. |
| `video` | `'retain-on-failure'` | Videos auto-captured. |
| `screenshot` | `'only-on-failure'` | Do not add `page.screenshot()` unless debugging (remove before merge). |
| `retries` | `1` (CI) / `0` (local) | Safety net, not a fix for flaky tests. |
| `timeout` | `60_000` | Do not use `test.setTimeout()` unless genuinely needed (document why). |

Every job of the shared E2E matrix that ran to its end, green or red, keeps
the log of its containers for 7 days as
`test-results/backend-logs/containers.log` in its `playwright-results-*`
artifact (`gh run download <run-id> -p 'playwright-results-*'`). A flaky test that ran into a 500 is explained there:
its trace only shows the status.

The CI stack (`docker-compose.test.ci.yml`) runs the test environment with
`APP_DEBUG=0` and without OPcache timestamp checks, like prod. Debug mode and
per-request revalidation doubled every test's duration on the shared 4-vCPU
runner. PHP warnings still fail the request (`framework.php_errors.throw`
under `when@test`).

---

## 11. Authentication

Tests import `test` from `../test-setup`, which provides worker-scoped auth:

* **Each worker gets its own user** — created via the admin provisioning API
  (instantly verified, no MailHog) and deleted on worker teardown. Available
  as the `credentials` fixture.
* **Every test context starts pre-authenticated** — one API login per worker
  is injected via `storageState` (cookies + the `sh` session hint). Do NOT run
  a UI login as Arrange; call `openApp(page)` instead, which loads `/` and
  waits for the chat surface plus the initial chat-list response.
* **Specs that must start logged out** (login, registration, guest flows) opt
  out with `test.use(LOGGED_OUT)` at file level. This also applies to
  API specs asserting 401 for unauthenticated requests — the `request` fixture
  inherits the worker cookies otherwise.
* `login(page, creds)` (UI login) is reserved for tests whose SUBJECT is the
  login flow, and for admin-account steps (`CREDENTIALS.getAdminCredentials()`).
* Use `loginViaApi()` / `getAuthHeaders()` for API-only setup/teardown; use
  `provisionUser()` when a test needs a disposable extra user (delete it in
  a `finally`/`afterEach`).
* Never hardcode user IDs — look them up via API or use `config/credentials.ts`.
* **OIDC specs are exempt from all of this**: they import the base
  `@playwright/test`, run in dedicated CI jobs against Keycloak, and their
  login logic must not be changed as part of general test refactoring.

---

## 12. Change Discipline

* Do not change application code unless essential for the test. Acceptable: `data-testid` additions, test-only config/fixtures.
* One PR = one change type. Touch only files listed in the PR scope.
* If a helper signature changes → update all call sites → run full affected suite.
* Do not modify unrelated files.
* Before committing:

  ```bash
  make format && make lint && make test
  ```

---

## 13. Research fixtures

A research run never calls the live web in the `test` environment, in
PHPUnit or on the test stack. Three doubles exist only there:

* `TestWebSearchAdapter` answers from `backend/tests/Fixtures/research/search/<slug>.json`.
  Each file has a `query` and a `results` list. Result URLs use
  `https://fixture.synaplan.test/<page>`. An unknown query is an empty set.
  A research run searches through it; the chat's own web search keeps the
  provider the installation configured.
* `FixtureSourceReader` serves `backend/tests/Fixtures/research/pages/<page>`
  for that host and refuses every other host without a network call.
* `FixtureResearchPageSource` is what a research run opens: the fixture page
  as text.

To add a page: drop the HTML or text file in `pages/`, and add a search JSON
whose result URL ends with that file name. The synthetic knowledge files for
the eval corpus come from `app:research:eval --write-documents=DIR`. Upload
those into the evaluation account; the command does not upload them.

### The test model in a research run

`TestProvider` answers the steps of a run (`TestResearchStages`):

| Step | The test model answers |
|------|------------------------|
| Brief | The goal is the question. A question written as `<instruction>: <topic>` has the topic as goal. English, a report, no question back. |
| Plan | One point, titled and searched with the goal. Only `eu artificial intelligence act` (any case) finds a result: `search/eu-ai-act.json`. |
| Triage | Every result is read. |
| Read | One finding from the page's first passage, quoted word for word. |
| Next step | Every point is answered; the run finishes. |
| Write | One sentence per finding, cited with its id. |
| Check | Every statement is supported. |

So `Research this: EU artificial intelligence act` (the sorter hands it to
research) and Look deeper under `Latest news: EU artificial intelligence act`
(the sorter keeps it short) both end in a report that cites
`https://fixture.synaplan.test/ai-act.html`. The run's units go through the
sync transport, so the run is finished when the request that started it
answers.

A research run takes only a model with an id above 0 for its jobs, and the
seeded test model has id -1. The tests give the account a second row of the
test model for chat and sorting: `ResearchRunTest` persists one, and
`ModelSeeder::RESEARCH_TEST_MODEL` seeds `test-model-research` at id 900001 in
the `test` environment only, far above the catalog range.
`helpers/research.ts` binds it to the worker account and gives the account its
models back afterwards. No run creates a model row.

`frontend/tests/e2e/tests/research.spec.ts` (`@ci`) walks a real run with
nothing of ours stubbed: Look deeper turns a short answer into a report that
cites the fixture page, survives a reload and downloads as HTML. It needs the
test stack: the dev stack has neither the fixture search nor the seeded
research model. Research switched off needs no browser test: `ResearchRunTest`
sends the admin page's save and checks that a member's next request is refused,
the research store counts a refused answer as off and keeps no capabilities
from it (`stores/research.spec.ts`), so on a fresh load Look deeper stays
hidden (`LookDeeperAction.spec.ts`), and the chat's own automatic start is
refused server-side (`AutoResearchGateTest`). A run is
finished before the page sees it, so the working reply (step of, Answer now,
draft) is covered by Vitest (`ResearchTurn.spec.ts`).

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 5: Developer & Contributor Guide (10/11)**  
> **← Previous:** [5.9 UX Contract (Rules U1–U12)](UX_CONTRACT.md) · **Next:** [5.11 Reviewing Renovate Dependency PRs →](DEPENDENCY_UPDATES.md)
