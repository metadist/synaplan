> **Archived 2026-12-16.** Every step in this repository is on `main`:
> UP6 and UP7 ([#3053](https://github.com/metadist/synaplan/pull/3053)),
> UP1 ([#3574](https://github.com/metadist/synaplan/pull/3574)), UP2
> ([#3576](https://github.com/metadist/synaplan/pull/3576)), UP4
> ([#3577](https://github.com/metadist/synaplan/pull/3577)), UP3
> ([#3594](https://github.com/metadist/synaplan/pull/3594)), the D8 regroup
> ([#3597](https://github.com/metadist/synaplan/pull/3597)) and UP5
> ([#3619](https://github.com/metadist/synaplan/pull/3619)). Left for
> another repository: UP8, because Synaplan Desktop still says "Assistant"
> (`synaplan-desktop`, `src/i18n/*.json` and `assistant_not_bound`); the
> docs site already says agents. UP8 is archived only when the owner asks;
> archiving this folder does not close it. Parked by the owner for later, not steps
> of this plan: the sentence-case gate misses 14 headings (a list number, a
> one-word "Section:" prefix, "Art. 28 Abs. 3 lit. e" references); some
> English is typed into components instead of the locale files (the
> `SortingPromptConfiguration.vue` tabs, "Delete File" in `FilesView.vue`,
> the tool labels in `messageMapper.ts`, the `ShareModal.vue` expiry
> options); and the Library shows Desktop folders by their key
> (`DESKTOP:HARNESS…`), seen on the UP3 walk.

# UX polish and naming — status

Step log for [`00_master_plan.md`](./00_master_plan.md). A walk, a count
and a CI run are entries here, not chat messages.

## Steps

| Date | Step | Pull request | State | Notes |
| ---- | ---- | ------------ | ----- | ----- |
| 2026-10-23 | UP0 | — | written, not committed | plan, visual check, naming map |
| 2026-10-23 | §0 | — | ticked | owner interview: D1–D15 all as proposed (D1 option A — "agent"); UP1 and UP6 start now, beside rows 21 and 22 |
| 2026-11-09 | UP6, UP7 | [#3053](https://github.com/metadist/synaplan/pull/3053) | merged | as A0 and A1 of `2026-archive/20261109-assistants-are-agents/`; the docs in this repository followed in [#3214](https://github.com/metadist/synaplan/pull/3214). The D8 rail regroup was left out of A1 and is still open |
| 2026-12-09 | UP1 | [#3574](https://github.com/metadist/synaplan/pull/3574) | merged | a tour ends when its page is left: `useTour().endPageTour()`, called from a `router.afterEach` that `TourHost` registers and removes, closes a running tour and stops an automatic start that is still waiting for the account or its targets. A navigation that a guard stopped or a newer one replaced keeps the tour. People's search fits 320 px. `WidgetList.vue` is not rendered anywhere since [#2352](https://github.com/metadist/synaplan/pull/2352), so it is left as it is; the live Chat widgets page fits 320 px (walk below) |
| 2026-12-09 | UP2 | [#3576](https://github.com/metadist/synaplan/pull/3576) | merged | `--status-info-{muted,text}` in light and dark and `.status-pill` with five modifiers (D10), on the widget chips and session cards, Statistics (phone, plan status, both budget bars), the cost pills, Apps "Connected" / "Needs attention" and the System status state, version and tier badges. Brand counters (tab bar, "N models") take `--on-brand` ink; the red error texts and links in API keys and Desktop, which had no dark variant, use the house error copy; the watermark is 0.035 in dark and 0.025 under OLED (D15). Gates: `rawColorLedger.json` (D11, 544 uses in 102 files, the paired house error copy not counted) and the `@ci` `contrast.spec.ts` (D12); the walk's audit moved to `frontend/tests/e2e/helpers/contrastAudit.ts` |
| 2026-12-09 | UP4 | [#3577](https://github.com/metadist/synaplan/pull/3577) | merged | The file list rows carry `group_label` and the folder list `label` (OpenAPI `FileListItem`, `FileListPage`, `FileGroupList`), from `KnowledgeFolderLabels` with one query per owner kind per page: `TASKPROMPT:agent:{slug}` takes the agent's name, `TASKPROMPT:{topic}` the widget's when exactly one widget answers with it and the topic's description otherwise, `WIDGET:{id}` the widget's; an owner that is gone gives null and the screen says "Folder". D13 said null for plain folders too; a folder a person named keeps its own name as its label instead, so `group_label ?? "Folder"` holds everywhere. The Library tiles, file links, heading, breadcrumb, upload target, move menu and the chat's knowledge picker show names; the topic editor titles a topic by its description and says "Linked to: {name}" and "{n} passages"; purposes in plain words and "Email"; `files.introCta` was unused and is gone. Five locales |
| 2026-12-09 | UP3 | [#3594](https://github.com/metadist/synaplan/pull/3594) | merged | The heading scale of D9 as four `@utility` classes in `style.css`: `type-section` 18/600, `type-card` 16/600, `type-label` 12/600 uppercase `tracking-wide`, `type-meta` 12/400; size and weight only, the ink stays with `txt-*`. Applied to the walked surfaces: Apps (category 14 → 18 px over 16 px card titles), Library ("Storage quota" and "Your files"; file names were already 14 px), the Admin dashboard (its six peer panels are one level, `h2` `type-section`, where "Needs attention" was `h2` and "System info" `h3` at one size), AI settings and Topics, Statistics, Setup status, Settings (profile, appearance, chat, security, data), Memories (error and flag-off states `type-card`) and every sidebar group label (`type-label`, 12 px; the mobile drawer labels lose `opacity-60/70`). Every `text-[9px]` / `text-[10px]` in those files goes to `text-[11px]` (badges, counters) or `text-xs` / `type-meta` (text); `TabNav` counters too. The rail keeps its 10 px labels: the rail is not rebuilt (§4). The Topics tab had no duplicate `h2` left. Gate: `smallTextLedger.json` (D11), 86 uses in 37 files. `FRONTEND_CONVENTIONS.md` "Typography", pointed to from `PageHeader.vue`. Tag levels change only where peers had two (Admin); elsewhere sizes only, so `UsageStatistics.spec.ts` and `folder-names.spec.ts` keep their selectors. `ChatInput.vue` loses one comment line: `main` was 2543 against the frozen 2542 after two merges, which turned Frontend Unit Tests red on `main`. Copilot round 1: the ledger now counts the size whatever variant comes before it (`group-hover/f:`, `[&>span]:`) and with a line height after it (`/4`); no real use changed. The raw colour ledger of UP2 has the same blind spot for such variants, with no use in `src` today; left for its next change |
| 2026-12-09 | D8 | [#3597](https://github.com/metadist/synaplan/pull/3597) | merged | The sidebar regroup that UP7 left out: the Agents panel reads **Agents** (Agents, Shortcuts), **Automations** (Tasks, Approvals), **Settings** (AI settings). AI settings sets workspace defaults, so it leaves the agents group for a group of its own (`nav.groupSettings`, five locales: Settings, Einstellungen, Ajustes, Réglages, Ayarlar). The rail button now opens the first agent page (`/ai/agents`, or Shortcuts with `AGENTS.ENABLED` off) instead of AI settings; with the flag off the first group shows Shortcuts only and the rail keeps its name. The phone drawer shows the same four groups under Manage. `useNavItems` stays inside its size ratchet; unit tests and the `@ci` navigation and layout specs follow the new groups |
| 2026-12-09 | UP5 | [#3619](https://github.com/metadist/synaplan/pull/3619) | merged | English values only (D14). 660 Title Case labels in ten `en/*.json` files become sentence case, and 28 sentences that name one of them follow ("Danger zone", `Settings → AI models`, "the AI setup assistant"). Capitals stay on proper and product names (Synaplan, Synaplan Desktop, Google Gemini, App Store, Brave Search, Workers AI), on keys (Enter), on a page named after Open, Go to or Back to ("Open Approvals", "Back to Admin"), and on two strings kept with a reason (the plan name in "Everything in Team", the sample "Your Company GmbH"). Left as written: running text that names a section ("Turn it on in Features") and other products' consoles (TrustedTokens' "API Access", Cerebras' "API Keys"). Hand-set: the five capability names ("Vision (image → text)"), "OpenAI-compatible endpoints", "Rule-to-response mapping", "Open task prompts". Gate: "English sentence case" in `localeParity.spec.ts`, the detector in `tests/unit/i18n/sentenceCase.ts`, product names in `sentenceCaseNames.json`; every label was converted, so it has no ledger. Eight unit specs read the new text. Not in this step: English typed into components instead of the locale files (the `SortingPromptConfiguration.vue` tabs, `FilesView.vue` "Delete File", the tool labels in `messageMapper.ts`, the `ShareModal.vue` expiry options). Copilot round 1: labels led by a number or a placeholder ("7 Days", "{count} Chats") had slipped past the detector; it now counts them as words, and the 11 it found are converted |

## Baselines

Taken on `main` at `a9f75713b`. Commands in
[`01_visual_check.md`](./01_visual_check.md) §4.

| Date | What | Value |
| ---- | ---- | ----- |
| 2026-10-23 | `text-[10px]` / `text-[9px]` / `text-[11px]` in `*.vue` | 129 in 51 files / 2 / 79 |
| 2026-10-23 | Raw Tailwind status colours in `*.vue` | 740 in 125 files |
| 2026-10-23 | `--status-*-text` token uses | 65 |
| 2026-10-23 | `text-red-600` without a `dark:` variant | 7 |
| 2026-10-23 | Distinct sizes of `h1` / `h2` / `h3` | 6 / 6 / 6 |
| 2026-10-23 | English labels in Title Case | ~755 |
| 2026-10-23 | English strings with "assistant(s)" / "agent(s)" | 189 / 26 |
| 2026-10-23 | Contrast failures after settle, 13 pages | light 8, dark 4, OLED 2 (all chips, badges, the budget bar, one key badge) |
| 2026-12-09 | Raw Tailwind status colours in `*.vue`, before / after UP2 | 801 in 160 files / 763 in 159 |
| 2026-12-09 | The D11 ledger after UP2 (`*.vue` and `*.ts`, the pair `text-red-600 dark:text-red-400` not counted) | 544 uses in 102 files |
| 2026-12-09 | `--status-*-text` token uses, before / after UP2 | 103 / 121 |
| 2026-12-09 | `text-red-600` without a `dark:` variant, before / after UP2 | 6 (one text, four `text-red-500` links, one checkbox) / 1 (the checkbox accent) |
| 2026-12-09 | Contrast failures after settle, the six D12 pages and System status, before / after UP2 | light 18, dark 16, OLED 6 / 0, 0, 0 |
| 2026-12-09 | `text-[10px]` / `text-[9px]` in `*.vue` and `*.ts`, before / after UP3 (the D11 ledger) | 130 in 50 files / 86 in 37 |
| 2026-12-09 | Distinct size classes on `h2` / `h3`, before / after UP3 | 8 / 8 → 10 / 10; 25 `h2` and 14 `h3` on the scale, the rest left for their surfaces (D9) |
| 2026-12-09 | Section headings smaller than the text under them, walked pages (below) | 6, all on Apps / 0 of 172 |
| 2026-12-09 | English labels in Title Case, before / after UP5 (the D14 detector of `sentenceCase.ts`) | 661 / 2, both kept with a reason |

## Walks

### 2026-12-09 — English surfaces (UP5)

Dev stack on `main` `23bbe2ffc` plus the UP5 branch, `admin@synaplan.com`,
headless Chromium 1440 × 900, English. On each page every visible text,
placeholder, `aria-label` and `title` went through the gate's detector.

1. Signed out: Login, Register, Forgot password. No Title Case left;
   signed in with the button named "Sign in".
2. Chat: typed a draft, opened the tools menu, cleared the draft. One hit,
   the model picker's tooltip `Model {model}` with the value "Default".
3. Library, Library search, Memories: typed "pdf" in the filter, cleared
   it. Hits are data only: the storage line "37.67 MB / Unlimited" and
   memory titles written by people.
4. AI settings, Instructions, Routing: hits are model names from the
   catalog ("Claude Opus 5.5 (Vision)", "Nano Banana Pro").
5. Apps, API keys, Widgets (opened Create widget, closed it with Escape),
   Email, MCP, Tasks, Statistics, Subscription, Admin: no hit except key
   names ("Nextcloud Assistant") and the kept "Everything in Team".
6. Settings: Profile shows the kept "Your Company GmbH" placeholder;
   `/settings/delete` heads its section "Danger zone" over the button
   "Delete account".

Undo: the draft and the filter were cleared; nothing else was changed.

### 2026-12-09 — the Agents sidebar (D8)

Dev stack on `main` `f0a5504fa` plus the D8 branch, `admin@synaplan.com`,
headless Chromium 1440 × 900 (English and German) and 320 × 760.
**Before** is the same walk with `main`'s sources served.

1. Chats → the rail's **Agents**. **Before:** the page opens on
   `/ai/models` and the panel lists "Agents: AI settings · Agents ·
   Shortcuts", then "Automations". **After:** the page opens on
   `/ai/agents`; the panel lists "Agents: Agents · Shortcuts",
   "Automations: Tasks · Approvals", "Settings: AI settings". German:
   "Agenten: Agenten · Schnellbefehle", "Automatisierungen: Aufgaben ·
   Freigaben", "Einstellungen: KI-Einstellungen".
2. **AI settings** under Settings opens `/ai/models`; the panel and the
   rail's Agents mark stay. Back returns to `/ai/agents`.
3. 320 px: drawer → More → Manage shows Agents, Automations, Settings,
   Apps; Settings → AI settings opens the page; no sideways scroll.

18 checks, none failed (before: the first four failed in English, and the
walk stopped there). Undo: nothing to undo; only the last section the rail
remembers changed.

### 2026-12-09 — J-UP-3, heading half (UP3)

Dev stack on `main` `b9f2aa19a` plus the UP3 branch, `admin@synaplan.com`,
headless Chromium at 1440 × 900 and 320 × 760, English and German
(`?lang=de`, so the account's language stays as it was), light. The walk
script loads each page, waits for its content, and lists every visible
`h2`–`h4` outside the navigation with its size and the largest text under
it (figures such as "3" or "1.2 MB" left out), every text below 12 px, any
truncated heading and any sideways scroll. **Before** is the same walk with
the branch's changes stashed, so Vite served `main`'s sources.

Pages: Apps, Library, Admin dashboard, AI settings (Defaults, Models,
Topics), Statistics, Setup status, Settings (profile, appearance, chat,
security), Memories, and the Agents panel of the sidebar; 54 page loads.

| Check | Before | After |
| ----- | ------ | ----- |
| Section heading smaller than the text it heads | Apps: all six categories (14 px over 16 px card titles), 1440 and 320 px | 0 of 172 headings |
| Text below 11 px | Library 22 (folder counters, the Desktop folder key), Topics 10 (counters), AI models 10 ("Tools" pills), Statistics 4 ("~"), Apps 1 (the tab counter) | only the rail's "dev" build tag (10 px), left with the rail |
| Sidebar group labels | 11 px ("Agents", "Automations", "Preferences", "Account") | 12 px, uppercase, every panel |
| Truncated heading, 320 px | 0 | 0 |
| Sideways scroll, 320 px | none | none |

German labels are the longest ("Automatisierungen", "Einstellungen"); none
wraps mid-word or leaves the panel at 1440 px, and at 320 px no page scrolls
sideways. Theme does not change a size; contrast in light, dark and OLED
stays with the `@ci` `contrast.spec.ts` (UP2), which runs in the gate.

Seen on the walk, not part of this step: the Library shows Desktop folders
by their key (`DESKTOP:HARNESS…`) on the dev stack; the label work of UP4
does not cover that owner kind yet. Left as a follow-up.

### 2026-12-09 — J-UP-3, contrast half (UP2)

Dev stack on `main` `3f2e81f04` plus the UP2 branch, `admin@synaplan.com`,
headless Chromium 1440 × 900, the audit of
`frontend/tests/e2e/helpers/contrastAudit.ts` after every page settled. The
walk reports itself as a normal browser so the watermark shows, marks every
tour as seen, and creates one widget so the chips are on screen; it deletes
the widget at the end. **Before** is the same walk against `main`'s sources.

| Page | light | dark | OLED |
| ---- | ----- | ---- | ---- |
| Chat `/` | 0 | 0 | 0 |
| Library `/files` | 0 | 0 | 0 |
| AI settings `/ai/models` | 0 | 0 | 0 |
| Apps `/apps` | 0 | 0 (before 1: the tab counter, 2.86) | 0 |
| Chat widgets `/channels/widgets` | 0 (before 5: "Active" 2.91, "0 AI" 3.99, "0 Human" 2.52, "0 Waiting" 2.53, "0 Internal" 4.16) | 0 (before 1: "0 Internal" 4.47) | 0 |
| Statistics `/statistics` | 0 (before 2: "No limit" 2.22, "Active" 3.20) | 0 (before 2: "No limit" 2.22, "No" 3.49) | 0 (before 2: "No limit" 2.22, "No" 4.16) |
| System status `/admin/features`, categories open | 0 (before 11: "disabled" 2.54 ×7, info badges 3.68 ×3, "On" 3.30) | 0 (before 12: "N models" 2.86 ×8, info badges 2.54 ×3, "On" 1.74) | 0 (before 4: info badges 2.54 ×3, "On" 1.74) |

Every page also reports one approximate row, the avatar initial "A" in the
sidebar: its background is a gradient, so the audit assumes the page colour
(`~`); the spec reports such rows and does not fail on them. Where the
2026-10-23 walk measured the same chip (V3, V4), the before ratio matches it
to the hundredth; the Apps tab counter and the System status badges are new
on this list. On OLED the watermark over the Getting started card drops from
a clear grey bird (0.06) to a faint one (0.025); dark is fainter too (0.035,
was 0.06) and light is unchanged.

Exit checks: the `@ci` spec fails on `main`'s sources in all three themes
with the rows above and passes on the branch; the ledger spec fails on a
deliberate `text-green-600` in a clean file, an extra raw shade in a listed
file and one fewer in another (scratch edits, discarded).

Review follow-up: the audit keys an approximate row apart from an exact one
with the same colours (a spec case fails with the old key), each page waits
for content that renders only once its data is in, and a lone `text-red-600`
or `dark:text-red-400` counts on the ledger; only the adjacent pair does not.

### 2026-12-09 — J-UP-6 (UP4)

Dev stack on `main` `3f2e81f04` plus the UP4 branch, `admin@synaplan.com`,
headless Chromium 1440 × 900 and 320 × 760, video attached to the UP4 pull
request. The walk creates a topic, a widget that answers with it and one file
in the topic's folder, and deletes all three at the end. **Before** is the
same walk against `main`'s frontend.

1. Library: the folder tile, the file's folder link and the open folder's
   heading read the widget's name; no `TASKPROMPT:` text on the page. The
   folder opens 1.7 s after the page shows (findability, ten seconds).
   **Before:** tile, link and heading read `TASKPROMPT:walk-folder-…`.
2. AI settings → Topics: the list and the editor title name the topic by its
   description. **Before:** "(custom) walk-folder-… - Questions at the front
   desk …". The knowledge tab counts passages ("0 passages"). **Before:**
   "0 chunks · Currently linked to: default" — the lowercase `default` the
   backend sends slipped past the check for `DEFAULT`.
3. AI settings → Default models: "Choosing a topic", "Making files
   searchable", "Reading documents". Apps: the category reads "Email".
4. 320 px: the folder link truncates and keeps the widget's name in its
   title; no sideways scroll.

15 checks, none failed (before: 13 failed). The dev stack does not vectorize
the walk's upload, so "Linked to: {name}" and "1 passage" are proven in
`folder-names.spec.ts` on the test stack, from a second topic's knowledge tab.

Review follow-up: a shared folder takes its owner's label from the share card
(`meta.label`), never the viewer's own folder list, where the same key can be
another folder; the delete toasts keep the name they had before the list
refreshed; the topic editor loads folder names once and after a link, not on
every search keystroke.

### 2026-12-09 — J-UP-4 and 320 px (UP1)

Dev stack on `main` `3f2e81f04` plus the UP1 branch, `admin@synaplan.com`,
headless Chromium 1280 × 800, videos attached to [#3574](https://github.com/metadist/synaplan/pull/3574). The
walk reports itself as a normal browser (`navigator.webdriver` false) so
the Chat tour starts on its own, and it marks every other tour as seen
first so that a page change cannot start that page's first-visit tour.

1. Chat: the welcome tour opens by itself ("The areas"). Its first step
   highlights the rail; Library clicked in it. **Before the fix** (same
   walk against `main`'s `TourHost.vue`): the Library opens under "The
   areas · 1 of 6", dimmed, and the tour is not recorded as seen — V11.
   **After:** the Library shows no tour, is not dimmed, and `chats` is in
   `synaplan.toursSeen`.
2. Library: `?` opens its tour; the browser's Back returns to Chat with no
   tour and no dimming.
3. J-UP-4 as written: Tasks → `?` ("Describe a task"). The rail is not this
   step's highlight, so a click on Library lands on the tour's overlay and
   closes the tour; the next click opens the Library, not dimmed; `tasks`
   counts as seen. Back on Tasks, `?` starts it again; **End tour** closes it.
4. 320 × 760, light, dark and OLED: People and Chat widgets do not scroll
   sideways; the People search ends inside the screen.
5. Review follow-up: Chat reloaded with the account request held for 3 s,
   so its tour is still waiting, and Library clicked in the rail. **Before**
   (the first UP1 head): 6.5 s later "The areas · 1 of 2" opens over a
   dimmed Library, built from the two steps whose targets the Library also
   has. **After:** the Library stays clear and the Chat tour is not counted
   as seen; back on Chat without the hold, it still starts by itself.

27 checks, none failed. Undo: no data changed apart from the walked
account's seen tours, which every step above records as the app does.

### 2026-10-23 — visual check (UP0)

Dev stack on `main` at `a9f75713b`, `admin@synaplan.com`, V2 design,
English, Cursor browser with a 1440 × 900 viewport and 320 × 700 for
overflow. The audit was `walk/contrast-audit.js` (since UP2
[`frontend/tests/e2e/helpers/contrastAudit.ts`](../../../../frontend/tests/e2e/helpers/contrastAudit.ts)),
run in the page through CDP `Runtime.evaluate`.

1. Signed in with **Continue as administrator**. Chat opened on the last
   thread.
2. Light theme, 13 pages through the router (`/`, `/files`,
   `/ai/assistants`, `/ai/models`, `/tasks`, `/apps`, `/channels/widgets`,
   `/memories`, `/statistics`, `/admin`, `/admin/people`, `/setup/status`,
   `/settings`). Failures (after the oklch fix): Library 1 (`TASKPROMPT:`
   badge 4.20), Chat widgets 5 (stat chips 2.52–4.16), Statistics 2
   ("No limit" 2.22, "Active" 3.20). Others 0.
3. On `/ai/assistants` the **Tasks** tour ("Create a task · 1 of 2") was
   open, pointing at an empty box. It had started on `/tasks` during
   step 2. Navigated to `/files` and `/apps`: still open, page still dimmed
   (`driver-active driver-fade`). Closed with ×. → V11.
4. Dark theme (`localStorage.theme = 'dark'`, reload). The first run
   reported primary text at 3.2:1 on most pages; a screenshot showed white
   text and `getComputedStyle` gave `rgb(255,255,255)` with no opacity in
   the chain — the run had measured mid route-transition. Re-run after
   waiting for animations: Library 1 (3.58), Chat widgets 1 ("0 Internal"
   4.47), Statistics 2 ("No limit" 2.22, "No" 3.49). Others 0.
5. OLED theme: Statistics 2 ("No limit" 2.22, "No" 4.16); all other pages 0
   after settle. Visually the bird watermark is clearly visible through the
   Library cards. → V5.
6. Headings measured on Apps ("Website" `h2` 14 px vs card title 16 px),
   Library ("Storage Quota" `h3` 14 px, file names 12 px), Admin (`h2` and
   `h3` both 18 px), AI settings (cost pills 10 px). → V1, V2.
7. AI settings → Topics → "(custom) smoke-rag-2cc0c3e2": label **"Available
   Agents"** over the tool toggles; "1 chunks · Currently linked to:
   TASKPROMPT:smoke-rag-2cc0c3e2"; "Used by the AI sorter". → V8, `02` §3 b.
8. 320 px on 7 pages: no page wider than the screen; People search ends at
   329 px (`min-w-[300px]`). → V12.
9. Not walked: other locales on screen, the widget visitor side, mobile
   shell, Outlook add-in (`01` §5).

Undo: theme set back to light; no data was created or changed.

### 2026-10-23 — audit script re-verified after the Copilot review

After the per-group opacity compositing and the one-character fix
([#2664](https://github.com/metadist/synaplan/pull/2664)): `__uxAuditSelfTest()`
returned `{ ok: true, opacityGroup: 3.98, anchor: 21 }` in the dev app. A
re-run on `/apps`, `/statistics` and `/channels/widgets` (light, 573 px
window) reproduced the walk's rows exactly — Statistics "No limit" 2.22 and
"Active" 3.20; Chat widgets "Active" 2.91, "0 AI" 3.99, "0 Human" 2.52,
"0 Waiting" 2.53, "0 Internal" 4.16 — plus three rows from the closed mobile
drawer (`aside[aria-hidden="true"]`: Account, Logout, History). Those are not
on screen; the script now skips `aria-hidden` / `inert` / `hidden` subtrees,
and Apps reads 0 again.
