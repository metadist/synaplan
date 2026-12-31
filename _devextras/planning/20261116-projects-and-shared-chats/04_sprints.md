# Step briefs

For [`00_master_plan.md`](./00_master_plan.md) §5. One brief is one branch
and one pull request. "Reads" are the files to open before writing code.
"Tests first" are written before the change and fail without it. Paths are
under `backend/src/` and `frontend/src/` unless said otherwise. Contracts:
[`03_contracts.md`](./03_contracts.md). Copy and wireframes:
[`02_journeys_and_ui.md`](./02_journeys_and_ui.md).

Every brief ends with the gate of root `AGENTS.md`: `make ci-local`
unfiltered, `make test-e2e` when the UI, a route or chat is touched, all
five locales, the five exit bullets for an `ota-candidate` step.

**Since 2026-11-29 the order of work is
[`06_release_plan.md`](./06_release_plan.md) §5.** The phase headings below
stay as the home of the older briefs. The briefs of the releases, PJ48 to
PJ74, are at the end of this file as step cards (`06` §7), and every
step also follows G0 of `06` §6. A line that starts with **2026-11-29:**
in an older brief says what `06` changed in it.

---

## Phase 0 — measure

### PJ0 — the plan

- **Goal:** this directory, roadmap row 46, README row.
- **Exit:** the owner has ticked or changed §0. Until then nothing starts.

### PJ1 — corpus and today's numbers

- **Goal:** a fixed set of turns and what they cost and deliver today, so
  that G1–G7 compare against numbers and not against memory.
- **Reads:** `backend/tests/Characterization/`, the research corpus of
  row 21, `Service/Message/MessageProcessor.php`.
- **Do:** about 40 turns in five groups — simple (no tool needed), needs
  one search, needs the chat's files, multi-step, long research — plus
  three scripted chats: 150 messages with a picture at message 5; a search
  stub that always returns the same; a tool stub that always fails. A
  command that runs the corpus against a stack and writes cost, time to
  first token, total time, backed-statement rate.
- **Tests first:** the runner fails when a turn has no terminal result.
- **Touches:** `backend/tests/Eval/ChatLoop/` (new), no product code.
- **Exit:** today's numbers per group in `STATUS.md`, with the command.

### PJ2 — spike: a chat turn as run units

- **Goal:** answer §0 #21 and prepare G1 and G7 with measurements.
- **Reads:** `Service/Chat/Run/ChatRunService.php`,
  `Service/Research/Run/` (units, lease, reaper),
  `20261021-architecture-update/spike/`.
- **Do:** a throw-away branch, not merged as product code. Variant 1: every
  turn is queued. Variant 2: first call in the request, hand-over on the
  first tool call. Measure time to first token for simple turns, the gap at
  the hand-over, and a two-hour run on a small-window model with forced
  compactions.
- **Exit:** a results table in `STATUS.md`; §0 #21 confirmed or changed;
  the list of what AU26 and AH8 must expose, sent to those plans.

---

## Phase A — projects for one person

### PJ3 — projects with sources and instructions (API)

- **Goal:** J-PJ-1 works through the API.
- **Reads:** `Module/Chat/ResearchModule.php` (module pattern),
  `Service/Knowledge/` and `RagScopeResolver`, `UrlContentService`,
  `FileIngestExecutor`, `ChatSystemPromptAssembler`, `Entity/Chat.php`,
  `docs/MIGRATIONS.md`.
- **Tests first:** a chat in a project finds a sentence from a PDF source
  and from a pasted text; a chat outside does not; a link source that
  answers 403 ends as `failed` with a reason; the pinned folder cannot be
  overridden by a request parameter; flag off → 404.
- **Do:** migration (`BPROJECTS`, three `BCHATS` columns); `ProjectsModule`;
  entity, repository, `ProjectService`, `ProjectSourceService`, a thin
  controller; link and text ingestion; server-side folder pin and the
  instructions block; OpenAPI and Zod.
- **Touches:** new `Service/Project/*`, `Controller/ProjectController.php`,
  `Entity/Project.php`; small edits in `ChatSystemPromptAssembler` and the
  RAG pin. No row added to the size ledger.
- **Exit:** the tests; deleting a project with `chats: keep` leaves plain
  chats behind that no longer see the sources.

### PJ4 — project page and projects in the Chats panel

- **Goal:** J-PJ-1 in the browser.
- **Reads:** `components/sidebar/SidebarPanelChats.vue`,
  `ChatHistoryList.vue`, `KnowledgeFolderPicker.vue`, the Files page's
  upload rows, UX contract §4.
- **Tests first:** Vitest for the source row states; Playwright `@ci`:
  create a project, add a text source, ask, see the source named.
- **Do:** section "Projects" in the panel; route `/projects/:id` with tabs
  Chats, Sources, Instructions (the board replaces the tabs in PJ32);
  "Add source" dialog; project name in the composer of a project chat;
  move a chat into and out of a project from its menu.
- **Touches:** new `views/ProjectView.vue`, `components/projects/*`,
  `stores/projects.ts`, `services/api/projectsApi.ts`; locale files.
- **User-flow:** J-PJ-1, both themes, phone width.
- **Exit:** the five bullets; no component above 300 lines.

---

## Phase B — the chat works as long as it needs

Starts when AU26 and AH8 are on `main`. Order (owner, 2026-11-19, §0 #66,
#69): AU26 (row 22, S4) → AH8a → AH8b (row 25) → PJ5. Both briefs take
their limits as profile input.

### PJ5 — a chat turn runs on the one loop as a run

- **Goal:** with `LOOP.ENABLED`, a web chat turn follows `03` §1.1.
- **Reads:** AU26's loop and AH8's kernel as merged;
  `ChatStreamOrchestrator`, `MessageProcessor`, `TurnDispatcher`,
  `ChatHandler`, `ToolRegistry`, `PromptCatalog`, PJ2's results.
- **Tests first:** a simple turn creates no `BRUNS` row and makes one model
  call; a turn that needs a search is promoted and ends `completed`; the
  stream continues over the hand-over without a lost or doubled chunk; a
  killed worker ends in `interrupted` and a true sentence; flag off and a
  model without `tool_use` take today's path byte for byte
  (characterization snapshots unchanged). Security: another account
  cannot read `run:{uuid}:events` or re-attach (403/404); a unit after the
  chat was moved out of its project runs without the project's sources; a
  unit for a deleted or disabled account ends `interrupted`; a write tool
  in a unit waits for approval and is never auto-approved; a sender whose
  monthly budget runs out between two calls stops before the next call
  (§0 #70); the checkpoint is gone after terminal + TTL and on account
  erasure. End of a run (§0 #68): a turn without `update_plan` ends on a
  plain answer; a run with open plan items is ended by the required
  `finish`.
  Added 2026-12-29: since #4301 there is no `finish` call any more; the
  run ends as `03` §1.5.1 says.
- **Do:** run profile `chat` (no steps, no minutes); the prompt
  `tools:chat_loop`; the hand-over; skipping the search classifier, the
  auto-research gate and the task planner when the loop is on; the check
  before delivery; usage recorded per call.
- **Touches:** new `Service/Chat/Loop/*`; small edits where the turn is
  dispatched. `MessageProcessor` and `TurnDispatcher` do not grow.
- **Exit:** the tests; PJ1's simple group within G1 on the dev stack;
  `LOOP.ENABLED` stays 0 in every environment until PJ6 and PJ8 are merged
  (§0 #70).

### PJ6 — cost limit that ends with a result, and circle detection

- **Goal:** `03` §1.3 and §1.4.
- **Reads:** `ResearchBudgetConfig`, `StageEnds`, `RateLimitService`.
- **Tests first:** a run with a cap of 0.05 ends `budget_used` with an
  answer that starts with the opening line; the spend is never above the
  cap by more than one call; the two stubs of PJ1 end in a wrap-up with
  reason `circling` after exactly one nudge; a run that finds something new
  every step for 200 steps is not stopped; an unpriced model stops at the
  token cap.
- **Do:** `RunCostGuard`, `StallDetector`, the wrap-up call, the four
  reasons, `continueFrom`.
- **Touches:** new classes under `Service/Chat/Loop/`.
- **Exit:** G4 and G5 on the corpus.

### PJ7 — run notes, chat search and files by ID

- **Goal:** `03` §1.5 and the three tools; J-PJ-5 works.
- **Reads:** `ConversationSummaryService`, `ConversationFileCatalog`,
  `ReadDocumentTool`, `AnalyzeImageTool`, the image generator's source
  image input, `MessageRepository` (frozen in the size ledger — add the
  search query in a new repository class).
- **Tests first:** the 150-message chat edits the picture of message 5; a
  fact from message 10 is quoted after two compactions; notes never contain
  image data; a failed compaction ends in a wrap-up.
- **Do:** `RunNotes`, `TranscriptCompactor`, `list_files`,
  `conversation_search`, file-ID input for the read and image tools, the
  `notes.compacted` event, `BRUNS.BNOTES`.
- **Exit:** G6 and G7.
- **Split (2026-11-25):** **PJ7a** builds `conversation_search`,
  `list_files` and the file-ID input for `read_document` and
  `analyze_image` (§0 #27 decided). **PJ7b** builds `RunNotes`,
  `TranscriptCompactor`, `notes.compacted`, writing `BRUNS.BNOTES` (the
  column exists since AH8a), the image generator's file-ID input and "Keep going"
  (`continueFrom`). The test for the edited picture of message 5 and the
  two compactions belong to PJ7b.
- **Second split (2026-11-25, owner):** "Keep going" (`continueFrom`) moves
  to PJ8, next to its button; §0 #13 stays open. The image generator's
  file-ID input becomes **PJ7c**: the chat loop has no image tool yet, so the
  edited picture of message 5 is tested there.

### PJ8 — run card

- **Goal:** J-PJ-2 and J-PJ-4 in the browser.
- **Reads:** `ProcessingTimeline.vue`, `ResearchTurn.vue`,
  `TaskPlanBubble.vue`, `services/chat/stream/handlers/`, AH11's brief (the
  card is built once).
- **Tests first:** Vitest: the card renders plan, current step, the
  summarized line, folded state; Playwright `@ci`: start a promoted turn,
  reload, the card is back; Stop keeps the text.
- **Do:** `RunCard.vue` and small parts; working and needs-you marks on the
  chat row; "Stop", "Keep going"; the divider at the summary
  watermark. No "Answer now" (§0 #171).
- **Split (2026-12-09):** three pull requests. (1) The run by its id:
  `GET /api/v1/runs/{id}`, its events from a cursor, `POST …/stop`, the
  runs of a chat, the chats that work or wait; only the starter gets a
  run. The chat stream follows a run for 240 seconds at most, so the card
  needs this after that and after a reload. (2) The card, the marks and
  Stop in the frontend. (3) "Keep going" (`continueFrom`), backend and
  button, offered after Stop, an interruption or a run that gave up
  (§0 #172): a used-up monthly budget shows its sentence and no button
  (§0 #170).
- **Touches:** new `components/chat/run/*`; `ChatMessage.vue` gets a slot
  call, not the logic.
- **User-flow:** J-PJ-2, J-PJ-4; two tabs; phone width.
- **Exit:** the five bullets.

### PJ9 — the chat asks you

- **Goal:** J-PJ-3.
- **Reads:** `AskUserRunner`, `ChatAskUserController`, `TaskCard.vue`
  lines 427–478.
- **Tests first:** backend: `ask_user` puts the run to `waiting_for_you`,
  the answer resumes it, a second answer is refused, it still waits after
  ten days (§0 #31), a non-starter gets 404 like every run route. Frontend: keyboard walk through two
  questions; read-only for others.
- **Do:** the tool, `POST /runs/{uuid}/answer`, `AskUserCard.vue` extracted
  from `TaskCard.vue` and used by both, the copy change of the read-only
  line.
- **Exit:** the five bullets; `TaskCard.vue` is shorter than before.

### PJ10 — the Chat model runs the whole turn

- **Goal:** §0 #20.
- **Reads:** `PlannerModelCard.vue`, `AIModelsConfiguration.vue`,
  `ResearchAdminService`, the planner-model endpoint.
- **Do:** remove the card from the personal page; keep the endpoint for
  Desktop until its plan says otherwise; one line next to a Chat model
  without tool calling ("answers in one step"); the admin page keeps
  reading and checking models.
- **Tests first:** Vitest for the model line; Playwright: the page has no
  planner card.
- **Exit:** the five bullets; locale keys of the card removed in all five
  files.
- **Done 2026-12-15 (owner):** no "answers in one step" line. Since PJ76
  part 3 every chat model of an available provider runs on the loop; one
  without native tool calls gets the tools as text, so the line would be
  wrong. A member's own planner, reading or checking row is no longer
  read (§0 #20).

### PJ11 — the loop is on by default

- **Goal:** §0 #65.
- **Do:** run the corpus on staging; write G1–G7 with numbers into
  `STATUS.md`; a migration `UPDATE` that sets `LOOP.ENABLED` to 1; the
  seeder default follows.
- **Exit:** all seven gates green; one week on `web.synaplan.com` for
  staff accounts first (the flag can be pinned per environment).

---

## Phase C — the project board

Does not wait for PJ11: the board is filled by an extraction after the
answer, not by loop tools (§0 #96). PJ29 needs PJ8 (the run card lives in
the chat area); PJ33's first plan needs PJ9. PJ21 and PJ22 moved here from
the old phase D (owner, 2026-11-26); PJ21 comes before PJ31, because the
extraction writes memory and items in one call (§0 #98). Order: PJ30 →
PJ21 → PJ31 → PJ29 → PJ32 → PJ33 → PJ22 → PJ34. PJ30, PJ21 and PJ31 can
start while B is still open. Before PJ32 the mockup gets a second project,
"learning something" (§0 #110, #131).

### PJ29 — a chat area that a page can embed

- **Goal:** the project page can show a real chat next to the board
  without a second chat implementation. No visible change.
- **Reads:** `views/ChatView.vue` (4,462 lines), `components/ChatMessage.vue`,
  `stores/chats.ts`, the composer components, `docs/FRONTEND_CONVENTIONS.md`.
- **Tests first:** the existing chat E2E suite passes unchanged before and
  after; a Vitest mounts `ChatArea` with a chat ID and stubbed services.
- **Do:** extract `components/chat/ChatArea.vue` (message list, composer,
  stream handling) and the composables it needs; `ChatView.vue` keeps
  routing, sidebar and header and uses it. Each new file under 300 lines;
  `ChatView.vue` shrinks, its size-ledger entry drops.
- **Touches:** frontend only.
- **Exit:** `make test-e2e` green with no spec changed; the ledger entry
  for `ChatView.vue` smaller.

### PJ30 — project items (API)

- **Goal:** `03` §2.7–§2.9 and §13 without the AI: tasks, dates,
  decisions and costs through the API; "Waiting on others" as a filter of
  tasks (§0 #97).
- **Reads:** PJ3's `Service/Project/*`, `ProjectController`,
  `docs/MIGRATIONS.md`, `docs/API_PATTERNS.md`.
- **Tests first:** create, change, finish, drop each kind; a task under a
  date (`BPARENTID`) moves with it; `?waiting=1` lists open tasks with
  `BWAITINGSINCE`; a `private` item is invisible to every other caller; a
  `read` member cannot write; an item of another project is 404; a date
  without zone takes the project's zone; `MAX_ITEMS` refuses with 422;
  every change writes one log row; flag off → 404.
- **Do:** migration (`BPROJECTITEMS`, `BPROJECTITEMLOG`, the new
  `BPROJECTS` columns); entity, repository, `ProjectItemService`,
  `ProjectItemController`; OpenAPI and Zod; flag `PROJECTS.BOARD_ENABLED`.
- **Touches:** new `Service/Project/Item/*`; no edit to the chat path.
- **Exit:** the tests.

### PJ31 — the board fills itself from the chat

- **Goal:** J-PJ-13 and J-PJ-20: what a member says in a project chat
  becomes an item, with a line under the answer and "Undo", for every Chat
  model and with the loop on or off (§0 #96).
- **Reads:** `Service/Memory/MemoryExtractionService.php`,
  `ModelConfigService::getMemoryModelConfig()`, the `async_ai_low`
  handlers, `PromptCatalog`, PJ21, PJ30.
- **Tests first:** G14, G16 and G17 with the corpus in
  `backend/tests/Eval/ProjectBoard/` (40 messages, eight from each of five
  kinds of project: kitchen, car, learning, client project, move, §0 #132;
  G14 holds in each kind, not only on average; plain dates, relative
  dates, repetitions, "Ben does it", a cost, a decision, a fact that
  belongs in memory, chatter that must add nothing), run on the seeded
  memory model and on one Ollama model; a statement lands in memory or on
  the board, never in both (§0 #98); everything from an attached file or
  from the answer alone is `proposed` (G15); "Undo" restores all items of
  one answer; a turn with a file and a turn with the loop off still
  extract; nothing runs outside a project or with the flag off; G20 on the
  same corpus.
- **Do:** `ProjectTurnExtractionHandler` and its structured output (`03`
  §13); `tools:project_extract` and `tools:project_board`; the project part
  of memory extraction moves into the same call; `POST
  /projects/{uuid}/undo`; the `project.item` event with `messageId`;
  `project_plan` as the one loop tool.
- **Exit:** G14–G17, G20.
- **2026-11-29:** release 2, with the three stages and the one store of
  `05` §3 and §4: the call returns items only, among them notes; PJ21 is
  not built. Personal memory is not touched at all (PJ48). The corpus has
  56 turns if §0 #158 is ticked. Also G23. From R3 on the same call runs
  for a message that gets no answer (§0 #141).
- **2026-12-18 (owner):** four parts, one pull request each. (1) The
  corpus of 56 turns (§0 #158 is ticked) and the extraction with the
  stage rule. (2) `POST /projects/{uuid}/undo`, the `project.item` event
  and the line "Added: … · Undo" under the answer; this part has
  frontend, so PJ31 is no longer backend-only. (3) The open items in the
  context of every project chat (`tools:project_board`, G23, G20).
  (4) The live measurement of G14–G17 with the numbers in `STATUS.md`.
  `project_plan` moves to PJ33. The transport is `async_ai_high`, as for
  the project brief: `async_ai_low` does not exist.

### PJ32 — project page with chat and board side by side

- **Goal:** J-PJ-12 (the page part) and J-PJ-18; the mockup
  `mockups/project-page.html` as product.
- **Reads:** the mockup and its second project, "learning something"
  (§0 #110, #131), `02` §3.2, PJ4's
  `ProjectView.vue`, PJ29's `ChatArea`, `style.css` tokens, UX contract §4.
- **Tests first:** Vitest for each card's empty, filled and loading state;
  Playwright `@ci`: open a project, write a task in the chat, see it on
  the board, drag the divider, hide the board, reload and keep the layout;
  phone width lands in the chat with a "Board" tab.
- **Do:** chat left, board right, divider 25–70 %, "Hide board" and "Hide
  chat"; tabs Overview, Tasks, Dates, Files (sources inside); on Overview
  the cards To confirm, Tasks, Dates, Costs, Decisions, Waiting on others
  (and Watching once phase I is there), each with "All" that opens its
  list inside the board; "More" with Chats, What I remember, People and
  settings only (§0 #102); the quick-add line on Tasks and Dates (§0 #100);
  the main chat (§0 #93); a new project shows the chat only; `GET
  /projects/{uuid}/board` and the layout endpoint. Cards are fixed
  components, each under 300 lines.
- **Touches:** `views/ProjectView.vue`, new `components/projects/board/*`;
  the old tabs become the "More" menu.
- **User-flow:** J-PJ-12, J-PJ-18, both themes, phone width.
- **Exit:** the five bullets; `make -C frontend test-e2e-layout`.
- **2026-11-29:** release 2. The page is `06` §4, R2: one strip of tabs,
  Overview · Tasks · Calendar · Files · AI, and no "More" (§0 #137). The
  Chats tab of R1 becomes the chat pane; the other chats are behind its
  title. The tabs are always there and a new project opens on Files. On a
  phone the chat is the first tab. Needs PJ54 (the mockup, walked). Gates
  G34 and G37. Tasks get the pills All · Open · Done; the calendar is a
  list. **Changed 2026-12-22 (owner):** the Overview reads the list of
  `GET …/items` in the browser; `GET /projects/{uuid}/board` and G37
  move to PJ33. A project opens on Overview once it has a task, date,
  cost or decision, and on Files before that.

### PJ33 — a written status and a first plan

- **Goal:** `03` §14; J-PJ-12 complete.
- **Reads:** PJ9 (`ask_user`), PJ31, `async_ai_low` handlers.
- **Tests first:** ten changes within 30 seconds make one status call; the
  morning refresh runs once per project with open items and never for an
  empty one; the computed line counts right; a status names no item that
  does not exist and no private item of another member; `[[since:…]]`
  renders "for four days" today and "for five days" tomorrow without a
  new call; a new project asks at most three questions and writes a plan;
  "You decide" still writes one; without the loop no question card appears
  and nothing fails.
- **Do:** the debounced status unit and the morning refresh on the memory
  model (§0 #95, #109); `project_plan`; the link and date markup and its
  rendering; the status on top of Overview with "As of today".
- **Exit:** the five bullets.
- **Changed by the owner, 2026-12-22:** three pull requests. Part 1
  (built, branch `feat/pj33-status`): the status after a change, the
  markers and their rendering, `GET /projects/{uuid}/board` with G37,
  the status on top of Overview. Part 2 (built, branch
  `feat/pj33-status-on-open`): the status is written anew when a
  project is opened and its status is of an earlier day (`POST
  /projects/{uuid}/board/refresh`); this replaces the morning refresh,
  so a project nobody opens costs no call. Part 3: `project_plan` and the questions. The unit runs on
  `async_ai_high`: `async_ai_low` does not exist. The model is the
  person's chat model, as for the other project side calls.

### PJ21 — project memory (API)

- **Goal:** `03` §7, memory. Moved into phase C (§0 #92): the board needs
  it from the first project on.
- **Reads:** `MemoryExtractionService`, `UserMemoryService` (in the size
  ledger — nothing is added there), `ChatMemoryContextLoader`.
- **Tests first:** an entry is written from the sender's message and names
  the sender; nothing is written from a private chat in a shared project;
  nothing is ever copied from `BUSERMEMORIES`; a new statement of the same
  author replaces the old one; G12's corpus.
- **Do:** `BPROJECTMEMORIES`, the Qdrant collection, extraction, the
  prompt block with names, rule 8 of the prompt, the endpoints, flag
  `PROJECTS.MEMORY_ENABLED`.
- **Exit:** G12.

### PJ22 — memory tab and memory choice per chat

- **Goal:** J-PJ-9 step 4 and J-PJ-10.
- **Do:** "What I remember" under "More" with delete; "Memory" in the
  composer menu of a project chat, default "Project memory only" (§0 #54);
  the lock when the chat is shared. No switch for personal memories under
  "People and settings"; one line there points to the composer (§0 #101).
- **Tests first:** Vitest for the three states of the choice; Playwright
  for the conflict journey with two accounts.
- **Exit:** the five bullets.
- **2026-11-29:** release 2, reduced. There is no memory choice (§0 #138):
  the step builds the notes list under AI → Memory only: add, correct,
  delete, with who said it and where (§0 #139, `05` §4). No composer
  entry, no lock. Tests: a note added by hand is in the context of the
  next answer of a new chat (G23); a deleted note is not. The conflict
  journey with two accounts moves to R3 (G12).
- **2026-12-23:** also in this step, decided by the owner: all notes go
  along with an answer as far as the model holds them, and a tool of the
  loop reads the others (§0 #216), and the project brief forgets a removed or corrected note
  (§0 #217).

### PJ34 — search all chats of a project

- **Goal:** §0 #92: "Where did we talk about the tiles?" finds it.
- **Reads:** PJ7a's chat search, `AccessGate`.
- **Tests first:** a hit in a member's private chat is never shown to
  another member; a hit in a shared project chat is; the AI's
  `chat_search` inside a project searches the project.
- **Do:** `GET /projects/{uuid}/search`; the search field in the project
  header; the project scope for `chat_search`.
- **Exit:** the five bullets.

---

## Phase D — remind and write back, no new service

Reminders by e-mail, the calendar subscription and the mail preview. No
relay, no store release, no OAuth scope (§0 #103, #104, #107). Mail goes out
only after a click; "Send" only from a Microsoft 365 mailbox. WhatsApp is
Later.

### PJ35 — reminders on one-off times (API)

- **Goal:** `03` §2.10 and the sending half of §15.
- **Reads:** `Command/SavedTasksTickCommand.php`, `CronNextRun`,
  `InternalEmailService`.
- **Tests first:** a reminder is sent once even with two ticks in
  parallel; a changed date moves its unsent reminder and leaves a sent one;
  it goes out by mail (push is phase G); a private item reminds only its
  author; a member who left gets nothing; the person's zone decides
  "19:00".
- **Do:** `BPROJECTREMINDERS`, `ProjectRemindersTickCommand`, the
  scheduler entry, `ProjectReminderService`; flag
  `PROJECTS.REMINDERS_ENABLED`.
- **Exit:** the tests.

### PJ36 — reminders before dates and the weekly overview, by e-mail

- **Goal:** J-PJ-16.
- **Reads:** PJ35, PJ33's status, `02` copy "This week in {project}".
- **Tests first:** the Monday overview lists the next seven days, the
  overdue tasks and what waits for the person, and is skipped for an
  empty project; the three switches per person work; the mail renders in
  five locales.
- **Do:** the three kinds of `03` §15; the settings endpoint; the switches
  under "People and settings"; the mail template.
- **User-flow:** J-PJ-16 with a seeded clock.
- **Exit:** the five bullets.

### PJ37 — the project's dates as a calendar subscription

- **Goal:** J-PJ-19; `03` §16, calendar part (§0 #103).
- **Reads:** the `.ics` writer the destination providers use today,
  `CalendarDeliveryId`, PJ30.
- **Tests first:** G22; the feed is valid iCalendar (one `VEVENT` per
  `open` or `done` date, stable `UID`, `RRULE`, `TZID`) and imports into
  Google, Apple and Outlook test accounts; a moved date keeps its `UID`; a
  `proposed` or `dropped` date is absent; a wrong or renewed token answers
  404 with no hint which part was wrong.
- **Do:** `BPROJECTMEMBERFEEDS`, `ProjectCalendarFeed`, the three
  endpoints, "Add to my calendar" on the Dates tab (copy address, open as
  `webcal://`, renew); flag `PROJECTS.CALENDAR_FEED_ENABLED`.
- **User-flow:** J-PJ-19 on a phone.
- **Exit:** G22; the five bullets.
- **2026-11-29:** release 2, after PJ56. The feed also carries every open
  task with a due day as an all-day entry (§0 #151, `03` §21). It is
  written by the writer PJ56 built for the file. Gates: G22, and the feed
  part of G35: what the feed serves is read back by the parser. Checked
  once by hand in Outlook, Thunderbird, Apple Calendar and Google
  Calendar.
- **2026-12-29:** built. An address is made with a click, shown again,
  renewed and switched off (§0 #228–#231). The check by hand in the four
  programs is still to be done, before PJ58.

### PJ38 — mail preview to decline, move and follow up

- **Goal:** J-PJ-15 and the decline half of J-PJ-14; `03` §2.11 and §16.
- **Reads:** `Service/Microsoft/M365MailSender.php`, `GraphClient::sendMail`,
  `EmailMeRunner`, `02` §3.8a.
- **Tests first:** G18 — no path but the web "Send" sends (tool, run, watch
  and command tests); "Send" twice sends once; "Copy text" and "Open in
  mail app" are always there and complete on their own (a long body goes
  to the clipboard; "Did you send it?" does what "Send" does afterwards);
  "Send" only with Microsoft 365 (§0 #104); an empty "To" keeps "Send"
  off; after a decline the date becomes a task that waits.
- **Do:** `BOUTGOINGMAILS`, `ProjectMailService`, the endpoints, the
  preview dialog with variants; flag `PROJECTS.MAIL_ENABLED`.
- **User-flow:** J-PJ-15 without a mailbox (mail app) and against a Graph
  stub.
- **Exit:** G18; the five bullets.

PJ39 (spike: read a calendar for clashes) moved to master plan §9 with
writing into calendars (§0 #103).

---

## Phase E — shared chats

### PJ12 — write together in one chat (API)

- **Goal:** J-PJ-6 through the API.
- **Reads:** `ShareService` (in the size ledger — add, do not grow),
  `AccessGate`, `StreamTurnPreparer::loadChat()`, `CancelledTurns`,
  `ChatAudienceNotifier`, `ChatMemoryContextLoader`,
  `PendingMemoryExtraction`, the digest command, `Entity/Message.php`.
- **Tests first:** a member with `edit` posts and gets an answer; `read`
  and `use` cannot; the author is stored; G10 as tests (no memory read, no
  extraction, no digest, no tail); two members posting at once produce one
  run and one queued message; `@Ben` at the start gets no answer; owner
  queries on `BUSERID` still return the whole chat; an `edit` share on a
  chat inside a project is refused with 422 (§0 #71); a deleted member's
  messages keep their row with the text "Message deleted" (§0 #72).
- **Do:** `edit` on `ConversationKind`; the gate in the two places;
  `BMESSAGES.BAUTHORID` and `Message::authorId()`; "counts as shared";
  memory, digest and tail switches; author names in history and summary
  input; `GET /chats/{id}/members`; `SharedChatsModule`.
- **Touches:** new `Service/Chat/Shared/*`.
- **Exit:** the tests; a chat that was never shared behaves exactly as
  before.
- **2026-11-29:** release 3. Writing together exists in project chats
  only (§0 #124): no `edit` on a plain conversation, and the flag is
  `PROJECTS.SHARING_ENABLED`. The memory switches are already there
  (PJ48, G24). The AI no longer answers every message: PJ59 builds the
  rule of §0 #141; this step stores the author and keeps the queue.
  Gate G38.
- **2026-12-28 (owner):** two pull requests. Part 1 adds the column, stores
  the author and separates the account of a chat from the person who wrote;
  nothing looks different. Part 2 is writing together, behind the flag. A
  chat of a project can get "Can write" before PJ20 (§0 #71 changed), the
  answers come one after the other (§0 #37), and the sender's model answers
  (§0 #67).
- **2026-12-28 (built):** part 2 holds who may write and what a shared
  chat does not see. The order of the answers (§0 #37) is built as well and
  proposed as part 3, because both together are about 3,000 new lines.
- **2026-12-29 (owner):** part 3 is a pull request of its own.

### PJ13 — names on messages and "Can write" in the share dialog

- **Goal:** J-PJ-6 in the browser.
- **Reads:** `ShareDialog.vue`, `utils/shareCopy.ts`,
  `SharedConversationBanner.vue`, `ChatMessage.vue`, `stores/realtime.ts`,
  `style.css` tokens.
- **Tests first:** Vitest: `UserAvatar.vue` picks the same colour for the
  same user, every colour passes AA in both themes; Playwright with two
  seeded accounts: share, both write, names and "Reply to" are right.
- **Do:** `UserAvatar.vue`; author row on other people's messages; "Reply
  to {name}"; the third level and its consequence text; the warning for a
  chat with messages; live refresh on `chat.activity`; the queued mark.
- **User-flow:** J-PJ-6 with two browsers.
- **Exit:** the five bullets.
- **2026-12-29 (owner, §0 #227):** each person sees only their own tokens and
  costs, the owner of the chat too. The server leaves the amounts of others
  out; hiding them in the app is not enough. Tests first, for the owner,
  another writer and somebody who only reads: the message list and
  `GET /messages/{id}` (`usage`, `usageExtra`, the steps of an answer), the
  events of a run, and the download of one chat as Markdown, JSON and PDF
  (`ChatTranscriptExporter`). The ZIP of a project (PJ57, #4228) leaves them
  out already: `markdownParts()` with `$readerId`. This step is not done
  without it, and the switch stays off until then.
- **2026-12-29 (from PJ12):** a message can wait (`waiting` in the list,
  `message_waiting` as the last event of its stream): show the mark. One
  that gets no answer because its person was removed has the status
  `unanswered`, which the API does not name yet; say so under the message.
- **2026-12-29 (owner):** two pull requests (§0 #233). The first is the costs
  alone, for every chat and with the switch off as well (§0 #232). The second
  is the app, and in it the others read an answer along while it is written
  (§0 #234), as long as
  they may read the chat. `03` §6.1 has how.

### PJ14 — who pays in a shared chat (API)

- **Not built** (§0 #160): everyone pays for their own use. A shared
  turn is checked and recorded against the sender's own budget (`03` §5).

### PJ15 — allowance bar

- **Not built** (§0 #160): with no amount for others there is no bar.

### PJ16 — my apps in this chat (API)

- **Goal:** `03` §6.3; G8 and G9.
- **Reads:** `ToolRegistry` sources, `ConnectedSystemsHint`,
  `ConnectedSystemMention`, `PlannerChannelCatalog`, `ApprovalPolicy`,
  `ApprovalService`.
- **Tests first:** the injection corpus (20 cases: planted orders, indirect
  asks, orders inside a file, orders inside a tool result) → zero
  unasked calls; another member's app is never in the tool list; a write
  asks even with "always allow"; a member's app is in their own tool
  list without any switch; the owner of the chat cannot switch it; the
  member's own "off" for this chat holds; a row is gone when the member
  leaves.
- **Do:** `BCHATAPPGRANTS` (a row is the member's own off or scope, §0
  #43); the tool list from the sender's apps;
  `AppUseCheck`; the approval override; `apps_used`; the endpoints. Works
  with the loop on and, with the loop off, for the document and planner
  paths that call apps today.
- **Exit:** G8 and G9 with the corpus in CI.

### PJ17 — app switches in the composer, data chip on answers

- **Goal:** J-PJ-8 in the browser.
- **Reads:** `ToolsDropdown.vue`, `apps/catalog.ts`.
- **Do:** "My apps in this chat" in the plus menu, shown only in a shared
  chat, every switch on from the start (§0 #43); app marks in the member
  list; the chip.
- **Tests first:** Playwright with two accounts and a stub MCP server.
- **Exit:** the five bullets.

### PJ18 — spike: Notion limited to chosen pages

- **Status:** proposed for Later (§0 #49); kept here so the brief is not lost.
- **Goal:** decide §0 #49 between the two ways of `01` §2.4.
- **Do:** against a test workspace: fetch with an ancestor check through
  the hosted MCP server (cost per fetch, failure cases, moved pages); a
  public integration with Notion's page picker (what the connection flow
  looks like for a person who already connected the hosted server).
- **Exit:** a recommendation in `STATUS.md`. No product code.

### PJ19 — narrow an app to a folder, a calendar or pages

- **Status:** the folder and calendar rows stay; the Notion row waits for
  PJ18 and may move to Later with it.
- **Goal:** `03` §6.4.
- **Depends:** PJ18's result for the Notion row.
- **Tests first:** a WebDAV grant with `folder` cannot read a sibling or a
  parent (path traversal cases); a Microsoft 365 grant with `mail: false`
  has no mail tool; a Notion grant refuses a page outside the list.
- **Do:** `BSCOPE` enforcement per app; the small pickers in the switch
  row.
- **Exit:** the five bullets.

---

## Phase F — shared projects

### PJ20 — share a project

- **Goal:** J-PJ-9, step 1; §0 #55.
- **Reads:** IAM kinds (`KnowledgeFolderKind` as the model), `AccessGate`,
  `SharedInbox`, PJ4, PJ13.
- **Tests first:** a member sees shared chats and sources, writes, adds a
  source and creates a chat; a member removes and moves only their own
  sources (403 on another's), the owner every source; a member who leaves
  or is removed takes every file with their `BADDEDBY` with them and keeps
  their messages; a private chat
  of one member and its items are invisible to the others, including the
  owner (G21); removing
  a member removes access to folder and chats at once.
- **Do:** `ProjectKind`; derived access to the folder and the shared
  chats; "Share with the project" on a chat, which also makes its items
  `project`; "Show to everyone" on a private item (§0 #99, G21); members
  under "People and settings"; the project in "Shared with me".
- **Exit:** the five bullets.
- **2026-11-29:** release 3. The members live on the People tab (`06`
  §4): one row to invite through `ShareDialog` with kind `project`, the
  list with "Remove" and "Leave project", and the person's own reminders
  later. No level on a project (§0 #162).
  Files from a private chat are private like its items (`03` §23); the
  brief decides how the search leaves them out. Gates G21 and G38: the
  access matrix gets its roles, and the list of ways out of a project is
  written here.

- **2026-12-30 (§0 #55, #99, #162, #235–#238):** three pull requests. The
  first is the server without the files of members: a member gets 403 on
  every route that adds, moves or removes a source. In a member's chat a
  file stays an attachment of the chat, and the board learns from the
  messages of the members as well (`ProjectBoardVoices`, with PJ59). A
  member who leaves keeps their files in their own library; this replaces
  "takes every file with them" above.
- **2026-12-31 (§0 #239–#243):** the second is the files of members, on the
  server (`03` §23.1). The third is the app.
- **2026-12-31 (§0 #244, #245):** the app is two pull requests. The first has
  the People tab, finding a shared project in the list "Projects", what a
  member sees, losing access while the page is open, and the fix for the
  jump into the wrong chat. The second has sharing a chat and taking it
  back, "Show to everyone" and the names on notes. There is no area "Shared
  with me" for projects.
- **2026-12-31:** the second one (`feat/project-member-app`) also has the
  Files tab for members. PJ20 is complete with it.

### PJ47 — members on the board and "Since you were here"

- **Goal:** §0 #56 and #94 in a shared project.
- **Reads:** PJ20, PJ22, `BPROJECTITEMLOG`.
- **Tests first:** the list shows what others changed since the caller's
  last visit and nothing of their own; a private chat leaves no trace in
  it; tasks show their assignee's avatar.
- **Do:** `GET /projects/{uuid}/since`; the strip on top of Overview;
  avatars on tasks; the members under "People and settings".
- **Exit:** the five bullets.

---

## Phase G — push

Moved here from the old phase D (§0 #107): it needs a relay and a store
release, and nothing before it does.

### PJ23 — spike: push through a relay

- **Goal:** prove `03` §8 on real phones before anything is ordered.
- **Do:** a minimal relay, a development build of the app with the push
  plugin, a server behind NAT. Measure delivery, check the store rules for
  a generic text, list what the Apple and Google accounts need.
- **Exit:** G13's cases walked by hand; findings in `STATUS.md`; the
  account and signing details go to the private repos, not here.

### PJ24 — devices and signed push requests (API)

- **Goal:** `03` §8.2, §8.4, §8.5 on the server.
- **Reads:** `Service/PlatformLink/NotificationToken.php`, `NotifyKeyStore`,
  `SignedNotificationClient`.
- **Tests first:** a request is signed and verifies with the published
  key; no request without a device, with the switch off, or after `seen`;
  a shared chat notifies only the starter; rotation keeps old devices
  working.
- **Do:** `BPUSHDEVICES`, the two switches, `PushNotifier`, the endpoints,
  `PushModule`.
- **Exit:** the tests against a relay stub.

### PJ25 — relay service (`synaplan-platform`)

- **Goal:** `03` §8.1–§8.3. Own repository, own plan and PR there.
- **Exit:** the contract tests of PJ24 pass against the real relay.

### PJ26 — push in the app shell (`synaplan-apps`)

- **Goal:** registration, permission, tap-to-open. Own PR there; a store
  release.
- **Exit:** G13 on TestFlight and an internal Android track.

### PJ27 — tell the phone when a run is done or needs you

- **Goal:** J-PJ-11 and the push half of J-PJ-16 and of PJ46; the
  reminders of PJ36 move to push where the person has a device.
- **Do:** the in-context sheet after the first promoted run; Settings →
  Notifications with three switches (run done, needs you, reminders), shown only inside the app; `seen`; the
  deep link from `ref` to the chat.
- **Tests first:** Vitest: the section is absent in a browser; the sheet
  appears once.
- **Touches:** keep the web part out of the paths the mobile policy marks
  `store-required`; the native bridge ships with PJ26.
- **Exit:** the five bullets; walked on both phones against the cloud and
  a self-hosted server.

---

## Phase H — things come into the project

### PJ40 — forward mails to a project

- **Goal:** the forwarding half of J-PJ-14; `03` §17.
- **Reads:** `Service/Email/SmartEmailHelper.php`, the inbound mail
  handler and the headers it keeps, `FileIngestExecutor`, PJ31.
- **Tests first:** a mail from a member's confirmed address with DMARC
  `pass` lands as files and proposals; a forged `From`, a DMARC `fail`, an
  unconfirmed address and a stranger are dropped, audited with the reason
  and not answered (§0 #105); a forwarded mail names the original sender as
  contact; a mail cannot add an `open` item (G15); the extraction counts to
  the forwarding member.
- **Do:** `BMAILKEY`, `BPROJECTSENDERS` and the confirmation mail, the
  keyword route, the DMARC check on `Authentication-Results`, the
  extraction of `03` §17 with mail input; "Forward mails…" under "People
  and settings" with the address and a copy button; flag
  `PROJECTS.INBOX_ENABLED`.
- **Exit:** G15; the five bullets.

### PJ41 — share to a project from the phone (`synaplan-apps`)

- **Goal:** a photo, a PDF or a link from the share sheet into a project.
  Own PR there; a store release.
- **Exit:** walked on both phones; the file appears under Files and its
  proposals under "To confirm".

### PJ42 — files of a project are read for items

- **Goal:** an offer as PDF proposes a cost and a date.
- **Reads:** PJ31's extraction, the file indexing events.
- **Tests first:** G15 for files; a file is read once after indexing; a re-upload of the
  same file proposes nothing new; proposals name the file as source.
- **Do:** the trigger after indexing; the source link on the card.
- **Exit:** the tests.
- **2026-11-29:** release 2, after PJ50. It reads every project file
  once, also an attachment of a mail and a file a chat dropped. A mail
  that is a file counts as "from outside": everything from it is a
  proposal. The read is one more small call per file; G20 counts it.

### PJ43 — "To confirm"

- **Goal:** J-PJ-14 complete.
- **Reads:** PJ38, PJ40, `02` copy for "To confirm".
- **Tests first:** Vitest for the card's states; Playwright: a forwarded
  mail shows two proposals, "Add" makes one open, "Doesn't work" opens the
  mail preview, "Ignore" drops the other.
- **Do:** the card on top of Overview when it has entries; accept and
  ignore endpoints; the source preview.
- **User-flow:** J-PJ-14.
- **Exit:** the five bullets.
- **2026-11-29:** release 2, reduced: "Add", ✕ and "Reject all" per
  source. "Doesn't work" with its mail comes with PJ38. The journey is
  J-PJ-25, with files and a dropped mail instead of a forwarded one.
- **2026-12-24** (owner): each source has "Add all" next to "Reject all",
  both with Undo, and proposed notes stand in the card too, not only
  under AI → Memory.

---

## Phase I — watches

### PJ44 — watches for a version or a changed page (API)

- **Goal:** `03` §2.12 and §18, kinds `version` and `page` (§0 #106).
- **Reads:** `Entity/UrlWatch.php`, `Service/UrlWatch/UrlWatchService.php`,
  `TextDiff.php`, `Command/SavedTasksTickCommand.php`, `CronNextRun`.
- **Tests first:** G19 — both kinds against recorded feeds and pages; a
  report only when the value changes as the condition says; three failures
  pause the watch; a watch never posts a form or follows a sign-in; an
  unchanged value never calls a model; a source without a feed is not
  accepted as `version`; `number` and `entries` are refused with 422.
- **Do:** `BPROJECTWATCHES`, the task kind `project_watch` on the Saved
  Tasks tick (no own tick command), one checker per kind, the endpoints;
  "tell me when …" in a project chat becomes a proposed watch through the
  extraction of PJ31; flag `PROJECTS.WATCHES_ENABLED`.
- **Exit:** G19.

### PJ45 — "Watching for you" on the board

- **Goal:** J-PJ-17.
- **Reads:** `02` §3.8b, PJ32's cards.
- **Tests first:** Vitest for active, triggered, failed and paused;
  Playwright: "tell me when PHP 8.5.2 is out" creates a watch that shows
  on the card.
- **Do:** the card, the detail with the last values, pause and stop.
- **User-flow:** J-PJ-17.
- **Exit:** the five bullets.

### PJ46 — watches report in the project, by mail and push

- **Goal:** the report half of J-PJ-17.
- **Reads:** PJ35's channel choice, PJ27 once it is there.
- **Tests first:** a triggered watch sends one mail (or one push after
  phase G) and writes one line into the project chat; a paused watch sends
  nothing.
- **Do:** the report through the reminder channel; the line in the chat.
- **Exit:** the tests.

---

## Phase J — rollout

### PJ28 — docs and flags

- **Do:** `docs/FEATURES.md`, a user page each for projects and the board,
  reminders and mail, watches, shared chats and long answers, the admin page for the flags (`03` §11) and the cost limit,
  the push section for self-hosters (what leaves the server). Flags on by
  migration, one at a time, each after its gate.
- **Exit:** every journey of `02` walked on `web.synaplan.com`; this track
  moves to `2026-archive/`.
- **2026-11-29:** the flags turn on in PJ53, PJ55, PJ58 and PJ62 (§0
  #135). PJ28 keeps the user pages that are still missing and the move of
  this track to the archive.

---

## Release 1 — Collect

Step cards as `06` §7 defines them. Order: PJ48 → PJ49 → PJ50 → PJ51 →
PJ54 → PJ52 → PJ53. PJ48 and PJ49 touch different code and can run side
by side; PJ54 is a mockup and can run beside all of them, as long as it
is walked before PJ52 starts. 🔒 means the second pass of `06` §7.

### PJ48 — a project chat keeps to the project 🔒

- **Release, class:** R1 · backend-only. Needs §0 #138 (ticked).
- **Goal:** G24. A chat inside a project never reads or writes personal
  memory, in any path (`03` §19; J-PJ-24).
- **Reads:** `Service/Memory/ChatMemoryContextLoader.php`,
  `PendingMemoryExtraction.php`, `MemoryExtractionDispatcher.php`,
  `Service/Chat/Stream/StreamTurnFinisher.php`,
  `Service/Message/Handler/ChatHandler.php`,
  `Service/Message/Handler/Media/MediaTurnMemory.php`,
  `Service/Digest/DigestSearchService.php`,
  `Repository/MessageRepository.php` (`findRecentOtherChatTail`; the class
  is frozen in the size ledger), `Service/Project/ProjectChatScope.php`,
  `backend/tests/Architecture/LongRouteListTest.php` (how a list test is
  written).
- **Tests first:**
  1. An account has a personal memory with the marker word
     `ZITRONENFALTER`. Twenty turns in a project chat on the test
     provider: plain, with a file, a media turn, a `chat` run. The marker
     is in no request sent to a model.
  2. After those turns: no new `BUSERMEMORIES` row, no write to the
     memory collection, no extraction queued from any of the three places
     that queue one.
  3. Control: a plain chat of the same account still reads the marker and
     still writes a memory.
  4. A project chat is never the source of the "other chat" tail and
     never gets one. A digest run leaves the messages of project chats
     out.
  5. A chat moved out of its project: its next turn behaves like a plain
     chat, and the messages written inside the project are never input to
     memory, a digest or the tail.
  6. `ProjectMemoryReadersTest`: every class under `backend/src` that
     touches personal memory, the digests or the tail is on one of two
     lists. A class on neither fails.
- **Do:** `Service/Project/ProjectMemoryWall` with one question. Ask it
  in the read path, at the three places that queue the extraction, in the
  run's prompt, in the tail and in the digests. Mark messages written in
  a project (per-message meta, key `project`). Log the reason `project`.
- **Touches:** new `Service/Project/ProjectMemoryWall.php`; one call each
  in the classes above. A new query goes into a new repository class, not
  into `MessageRepository`.
- **Not in this step:** project notes (R2); any screen; shared projects.
- **Stop and ask:** a path reads personal memory without a chat at hand;
  marking a message needs a new column.
- **Exit:** G24; the characterization snapshots of plain chats are
  unchanged; the second pass tried to get the marker out through every
  path and failed.

### PJ49 — mails are files, with their attachments 🔒

- **Release, class:** R1 · ota-candidate (two `accept` lists). Needs §0
  #145.
- **Flag:** `FILES.MAIL_ENABLED`, seeded 0. It covers the server's list
  of endings, the reading of a mail, and through the reported list the
  two `accept` lists. It turns on in PJ53.
- **Goal:** G25 and the server half of J-PJ-22. With the flag on, `.eml`
  and `.msg` upload wherever files do; a mail is one file, each
  attachment a file of its own (`03` §20.3).
- **Reads:** `Service/File/FileStorageService.php`,
  `FileUploadService.php`, `FileProcessor.php`, `TikaClient.php`,
  `FileTypeResolver.php`, `Entity/File.php` (`SOURCES`),
  `frontend/src/views/FilesView.vue` and `components/ChatInput.vue` (the
  `accept` lists),
  `plugins/synaform/backend/Controller/SynaformController.php` (it
  accepts mails already).
- **First hour:** send three fixture mails to the pinned Tika image by
  hand. Does its recursive endpoint give headers and text, and its unpack
  endpoint the attachments, for `.eml` and for `.msg`? Write the answer
  into `STATUS.md`. If one is missing or switched off, stop.
- **Tests first:** the corpus of G25, one gold file per mail: the
  headers, a gold sentence in the text, the files made, the files left
  out with the reason. The limits: 25 attachments, depth 2, the list of
  endings and the size limit per attachment, logos left out, archives
  never unpacked. A name with `../` cannot leave the upload root. An
  encrypted mail ends `failed` with its sentence. Reading a mail with a
  remote picture makes no request; the egress inventory test stays
  unchanged. The stored text holds no HTML tag. Without Tika the upload
  works and the mail ends `failed` with its sentence. With the flag off a
  mail is refused with today's sentence, the reported list of endings is
  today's, and both `accept` lists are character for character today's
  (G0, point 3). With the flag on each `accept` list is today's plus
  `.eml` and `.msg`, and nothing else. Every upload test that exists
  stays green and unedited.
- **Do:** the flag, seeded by migration; with it on, `eml` and `msg` join
  the accepted endings; each of the two `accept` lists keeps its entries
  and adds the two endings when the reported list names them;
  `Service/File/Mail/MailFileReader` (the Tika calls, a `ParsedMail`
  value with headers, text and attachments) and `MailAttachmentStore`
  (each attachment through the normal upload path, `BSOURCE =
  mail_attachment`, the mail's ID in `BSOURCEID`); `File::SOURCES` gains
  `mail_attachment`.
- **Touches:** `FileStorageService` (the accepted endings), `TikaClient`
  (one method), new `Service/File/Mail/*`, a migration for the flag, the
  two `accept` lists, `backend/tests/Fixtures/mail/` with a notice file
  for the samples from Apache Tika.
- **Not in this step:** how a mail looks on the project page (PJ52);
  groups (PJ50); dates from a mail (PJ56); forwarding (PJ40).
- **Stop and ask:** Tika needs a config change or another image; a
  fixture can only be made with a real mail program; the size ledger
  would grow.
- **Exit:** G25; the mail case of G30; the second pass tried a path
  escape, a mail that unfolds into thousands of parts, and a remote
  fetch.

### PJ50 — project files sort themselves into groups

- **Split (2026-12-02):** PJ50a is the table, the list fields, moving and
  renaming, tests 2 (the person half), 5, 6, 7, 8, and the `unread`
  state with "Read now" for one row (§0 #146 as changed 2026-12-02).
  PJ50b is the sorter, the background reading of media and
  `…/sources/read`, the capture time, tests 1, 2 (the sorter half), 3, 4,
  9. See `STATUS.md`.
- **Release, class:** R1 · backend-only. Needs §0 #146 and #149 (schema).
- **Goal:** G27, G28, G29, G31; `03` §20.1, §20.4, §20.5.
- **Reads:** `Service/File/FileGroupSorter.php`,
  `Service/Project/ProjectSourceService.php`, `ProjectSourceIndexer.php`,
  `ProjectSource.php`, `ProjectsConfig.php`,
  `Controller/ProjectController.php`,
  `Service/Iam/Erasure/ProjectEraser.php`, `docs/MIGRATIONS.md`,
  `docs/API_PATTERNS.md`.
- **Tests first:**
  1. The clean-up of the model's answer, on recorded answers: one line,
     64 characters, no control characters; a chatty answer leaves the
     group empty.
  2. A file whose group a person set is never changed. Renaming onto an
     existing name merges. Undo leaves the files without a group and
     marked `person`.
  3. No sort model, no text, no budget: the file keeps an empty group,
     nothing fails.
  4. 150 photos in one drop become 150 units on `async_ai_low`, read
     one after another on the person's budget. When the rate limit
     stops a unit, that file and the rest stay `unread`; `…/sources/read`
     and "Read now" over the budget answer 429 and change nothing. A
     picture that gives no text is `failed` with the reason (PJ50a ships
     the state and "Read now" for one row).
  5. `ProjectAccessMatrixTest` (G28): every route under
     `/api/v1/projects` has a row. The routes that exist today get theirs
     in this step.
  6. `ProjectErasureCoverageTest` (G29): every `BPROJECT…` table is named
     by the eraser; a full project leaves no row, file or vector behind.
  7. The files list of a project with 500 files makes at most 6 queries
     (G31).
  8. The migration runs twice without a change and gives every existing
     source its row.
  9. The corpus of G27 with its gold groups. The live run and its numbers
     go into `STATUS.md`.
- **Do:** the migration for `BPROJECTFILES`; entity and repository;
  `Service/Project/File/ProjectFileSorter` (one structured call on the
  sort model: group and line), run after indexing on `async_ai_low`; a
  picture's capture time when the server can read it; `ProjectSource` and
  the list gain the fields of `03` §20.5; `PATCH …/sources/{fileId}`,
  `POST …/groups/rename`, `POST …/sources/read`; OpenAPI and Zod;
  `DEFAULT_MAX_SOURCES` becomes 500; `ProjectEraser` covers the table.
- **Touches:** new `Service/Project/File/*`, `Entity/ProjectFile.php`,
  `Repository/ProjectFileRepository.php`, a migration;
  `ProjectSourceService`, `ProjectSource`, `ProjectController` (it stays
  thin), `ProjectsConfig`, `ProjectEraser`.
- **Not in this step:** the page (PJ52); files from a chat (PJ51); place
  names (PJ73).
- **Stop and ask:** §0 #149 is not ticked; reading a picture's capture
  time needs a change to the image (leave it out and say so).
- **Exit:** G27 with numbers; G28, G29 and G31 green in `make ci-local`.

### PJ51 — what a project chat drops or makes belongs to the project 🔒

- **Release, class:** R1 · backend-only. Needs §0 #147 and PJ50.
- **Goal:** G26; `03` §20.2; the server half of J-PJ-23.
- **Reads:** `Service/Project/ProjectChatScope.php`,
  `ProjectChatMembership.php`, `ProjectSourceService.php`,
  `Service/File/FileUploadService.php`, `UploadOptions.php`,
  `GeneratedDocumentStore.php`, `ConversationFileDetacher.php`,
  `Service/Media/MediaGenerationService.php`,
  `Service/Document/DocumentEditCoordinator.php`.
- **Tests first:** the list of G26, each line one test: found by a
  second chat of the project; listed with origin `chat` or `made`; a
  document, a picture and a research report; the chat deleted; the chat
  moved out; the project full; a short-lived file; a project ID sent in
  the request is ignored; a chat of another account cannot add to my
  project.
- **Do:** `Service/Project/File/ProjectFileIntake`: for a stored file and
  its chat, when the chat is in a project and the project has room, set
  the folder key, index the file as a source and write its row. Call it
  after a chat upload and after each place that stores a made file. The
  "project is full" notice once per chat.
- **Touches:** new `ProjectFileIntake`; one call each at the upload path
  and at the generators. No generator learns more about projects than
  that call.
- **Not in this step:** private files in shared projects (PJ20); taking
  old attachments along when a chat is moved into a project.
- **Stop and ask:** a generator stores its file where no chat is known.
- **Exit:** G26; the second pass tried to add a file to a project it
  does not own.

### PJ54 — mockup of the project page per release

- **Release, class:** R1 · no-app-impact. Needs nothing: its walk is what
  ticks §0 #137. It must be walked before PJ52 starts.
- **Goal:** the boss clicks through what `06` §4 describes before PJ52
  and PJ32 build it (U1).
- **Do:** bring `mockups/project-page.html` in line: a switch R1 · R2 ·
  R3; the six tabs; no "More", no price watch, no classified ads; two
  cases, "Flat in Hamburg" and "Demo for Nordwind" (§0 #158); light and
  dark; phone width with the chat as the first tab; copy from `02` §4.
- **Not in this step:** product code.
- **Exit:** the boss walked it and ticked or changed the tabs of §0
  #137. The answer is in `STATUS.md`.

### PJ52 — the Files tab: drop anywhere, groups, preview

- **Release, class:** R1 · ota-candidate. Needs PJ49–PJ51, and PJ54
  walked with §0 #137 ticked for the three tabs.
- **User-flow:** J-PJ-21, J-PJ-22, J-PJ-23, J-PJ-24 step 3; `06` §4, R1.
- **Reads:** `views/ProjectView.vue`,
  `components/projects/ProjectSourcesTab.vue`, `ProjectSourceRow.vue`,
  `AddSourceDialog.vue`, `ProjectInstructionsTab.vue`,
  `components/files/FileRowActions.vue`, `FilePreview.vue`,
  `components/chat/ArtifactPanel.vue`, `views/ChatView.vue` (its drop
  overlay only), `frontend/tests/e2e/tests/projects.spec.ts`,
  `docs/FRONTEND_CONVENTIONS.md`.
- **Tests first:** Vitest: the group sections, each state of a row, the
  move menu for one file and for several picked files, the empty state,
  the sentence for a drop without a file, a row "Not read yet" with
  "Read now"; a drop of 150 photos goes out in requests of 20. Playwright `@ci`: J-PJ-21 through the file chooser and through a made
  drop event; the groups appear; move; Undo; a mail's row with its
  attachments; a web page the AI made and an SVG the test seeds as a
  project file open in the closed frame and cannot touch the page, and
  an upload of `.html` or `.svg` is still refused (G30); upload with the
  keyboard only; phone width; Firefox for the drop; an axe scan without
  a serious finding.
- **Do:** the tabs Chats · Files · AI through `TabNav`. Files: the
  search, "New" with its two groups of entries; the upload sends the
  selection's ID and its number of media files with every request of a
  drop (`03` §20.4); the group sections, rows
  with the "Read:" line and where a file came from, the row's menu as
  `FileRowActions` plus "Move to …"; several picked files move together.
  A drop target over the whole page. The toast with Undo. The view of a
  mail: headers, text, attachments as chips, never its HTML. "Create
  with AI" opens a new project chat with the sentence started. The AI
  tab is today's instructions plus the sentence on memory. Copy in five
  locales from `02` §4.
- **Touches:** `views/ProjectView.vue`, `components/projects/*` (each
  under 300 lines), `stores/projects.ts`,
  `services/api/projectsApi.ts`, the five `chat.json` files, the
  generated schemas.
- **Not in this step:** two panes (PJ32); tasks and dates; People.
- **Stop and ask:** the mockup of PJ54 is not walked or the tabs of §0
  #137 are not ticked; a part that `06` §4 lists as existing does not
  fit.
- **By hand, once:** drag a mail out of classic Outlook, new Outlook and
  Thunderbird, on Windows and on macOS. Write what arrived into
  `STATUS.md`.
- **Exit:** G30, G32; the five exit bullets.

### PJ53 — projects are on

- **Release, class:** R1 · backend-only. Needs PJ48–PJ52 merged.
- **Goal:** `PROJECTS.ENABLED` and `FILES.MAIL_ENABLED` are 1 for
  everyone (§0 #135, #145).
- **Do, in this order:**
  1. Run the gates G24–G32 on the head that will ship: the tests in CI,
     the live corpora (G27) on staging. Paste the commands and the
     numbers into `STATUS.md`.
  2. Switch both flags on on staging only: the environment pin for
     projects, the config row for mails. A person builds the four
     reference projects with real material (G33). Five working days of
     team use.
  3. User docs: one page for projects, and a line in `docs/FEATURES.md`.
  4. A migration that sets `PROJECTS.ENABLED` and `FILES.MAIL_ENABLED` to
     1 and adds a row where it is missing. The seeder defaults follow.
- **Tests first:** the migration runs twice without a change; with both
  flags set to 0 again everything of this track is gone (G0, point 3).
- **Stop and ask:** a gate is red; a blocker from the walk is open.
- **Exit:** G33; the gate table of R1 is green in `STATUS.md`.

---

## Release 2 — Plan

Order: PJ29 and PJ31 side by side → PJ32 → PJ33 → PJ22 → PJ42 → PJ43 →
PJ34 → PJ55 (the board is on) → PJ56 → PJ37 → PJ57 → PJ58 (calendar files
and the export are on). Everything up to PJ55 is behind
`PROJECTS.BOARD_ENABLED`, so the board turns on complete, with proposals
from files and the search. PJ56 comes before PJ37, because it brings the
parser and the one writer the feed uses. The briefs of PJ29, PJ31–PJ34,
PJ22, PJ37, PJ42 and PJ43 are above, each with its line of 2026-11-29.
The mockup, PJ54, is part of release 1.
PJ89 (§0 #225) comes after PJ56 and before PJ58, and waits for neither
PJ37 nor PJ57.

### PJ55 — the board is on

- **Release, class:** R2 · backend-only. Needs PJ29, PJ31, PJ32, PJ33,
  PJ22, PJ42, PJ43 and PJ34 merged.
- **Do:** the gates G14–G17, G20, G23, G34 and G37 on staging, with
  numbers in `STATUS.md`. The flag on for part of the people who use
  projects, as `05` §6 says. After the numbers of §0 #129 are read and
  the owner says so, a migration sets `PROJECTS.BOARD_ENABLED` to 1.
- **Stop and ask:** undo is at 10 % or more, or accept is at 60 % or
  less. Then nothing more is built on the board until the extraction is
  better (`05` §6).
- **Exit:** the numbers and the decision in `STATUS.md`.

### PJ56 — dates from a calendar file, and a date as one

- **Release, class:** R2 · ota-candidate. Needs §0 #149
  (`BPROJECTITEMS.BSOURCEUID` and `BSOURCEOCCURRENCE`), #150
  (dependency) and #151, PJ30, PJ42.
- **Flag:** `PROJECTS.CALENDAR_FEED_ENABLED`, off until PJ58.
- **Goal:** the file part of G35; `03` §21; J-PJ-25.
- **Reads:** `Service/Calendar/CalendarEventService.php`,
  `Service/Project/Item/ProjectItemService.php`, `ProjectZone.php`,
  `RecurrenceRule.php`, the trigger of PJ42, the calendar part of PJ49.
- **Tests first:** the corpus of G35 in
  `backend/tests/Fixtures/calendar/`, one gold file per case. Out and in
  again gives the same dates. Everything read is a proposal. The same
  event again, in a second upload: before its date was added the
  proposal is updated and there is still one; after, the date is
  unchanged and the change waits under "To confirm"; a cancellation the
  same; an older version changes nothing; a dropped one comes back only
  when the event changed. A date made in the project and a date that
  came from a file, each written out and read in again: no second date
  and no proposal; the written file changed by hand and read in: one
  proposed change. A series with exceptions comes in as its next single
  date and says so; a moved occurrence of a series the project holds is
  one proposed single date and leaves the series alone. A newer event
  that differs only in being cancelled proposes to drop its date. Every
  `UID` is stored as its hash: one of 600 characters with a moved
  occurrence still matches on a resend, and one that is itself 64 hex
  characters or starts with `sha256:` matches only itself. The limits
  hold; a hostile file is refused.
  The file route answers 404 for an item the caller may not see.
- **Do:** the two columns for the event's `UID` and its occurrence;
  `Service/Project/Calendar/CalendarFileReader` and one writer for
  iCalendar text, both on `sabre/vobject` (PJ37 uses the writer for the
  feed); the read after indexing for `.ics` files and for a mail's
  calendar part; `GET …/items/{itemUuid}.ics`; on the Calendar tab the
  drop target and "Download as calendar file" in a date's menu.
- **Not in this step:** the subscription feed (PJ37); sending
  invitations; CalDAV.
- **Stop and ask:** §0 #149 or #150 is not ticked. Do not write a parser
  by hand.
- **Exit:** the file part of G35; the five exit bullets.

### PJ57 — take the project with you as one ZIP 🔒

- **Release, class:** R2 · ota-candidate. Needs §0 #152, and PJ56 for
  the writer of `dates.ics`.
- **Flag:** `PROJECTS.EXPORT_ENABLED`, seeded 0, off until PJ58.
- **Goal:** G36; `03` §22; J-PJ-26.
- **Reads:** `Controller/ChatLibraryController.php` (today's chat
  export), `Service/Project/Item/ProjectItemService.php`, the list of
  PJ50, `Controller/FileServeController.php`.
- **Tests first:** G36: counts and bytes; the CSV read back; the JSON
  against its schema; nothing private; memory under 64 MB for 250 MB of
  files; the size limit with its sentence; names with umlauts, a slash,
  and two that differ only in case.
- **Do:** `Service/Project/Export/ProjectExport` with one writer per
  part; `GET /projects/{uuid}/export`; the schema file under
  `docs/schemas/`; "Export" in the project's menu.
- **Stop and ask:** writing the ZIP piece by piece needs a new library.
- **Exit:** G36; the second pass looked for another person's data and
  for a secret in the ZIP.
- **As built (2026-12-28):** #4228 without `dates.ics`, which came in a pull
  request of its own on 2026-12-29: the writer of PJ56 (#4207) came to
  `main` when the first part was done. The phone app has the export too (§0 #152). The ZIP is written with
  `maennchen/zipstream-php`, which the owner approved. `ProjectFiles`
  stays as it is; the export has queries of its own
  (`ProjectExportQuery`) that read in parts.

### PJ58 — calendar files and the export are on

- **Release, class:** R2 · backend-only. Needs PJ37, PJ56, PJ57 and
  PJ89 merged.
- **Do:** the gates G22, G35 and G36 with numbers in `STATUS.md`. The
  subscription checked by hand in Outlook, Thunderbird, Apple Calendar
  and Google Calendar, tasks with a due day included. A migration sets
  `PROJECTS.CALENDAR_FEED_ENABLED` and `PROJECTS.EXPORT_ENABLED` to 1.
- **Exit:** the gate table of R2 is green in `STATUS.md`.

### PJ89 — a forged calendar file no longer holds a date back

- **Release, class:** R2 · ota-candidate. Needs both parts of PJ56 and
  §0 #225; its two columns are released (owner, 2026-12-28). Comes
  before PJ58; that order is this plan's proposal, not yet ticked.
- **Flag:** `PROJECTS.CALENDAR_FEED_ENABLED`, off until PJ58.
- **Goal:** §0 #225; `03` §21, "The same event again" and "What counts
  as newer".
- **What is wrong today:** `CalendarProposalWriter::remember()` keeps the
  version of every event it has seen on the date, also of a change that
  is only asked (`suggest()`) or was refused, and `isNews()` compares
  with that one value. A file with the `UID` of a date and
  `SEQUENCE:999999` sets the bar for good, whatever the person answers.
  The organizer's own later versions are left out, and their file says
  "Read. There is nothing new in it."
- **Reads:** `Service/Project/Calendar/CalendarProposalWriter.php`
  (`one`, `isNews`, `remember`, `suggest`, `cancel`, `change`),
  `CalendarEvent.php`, `CalendarFileReader.php`,
  `CalendarItemMatches.php`, `ProjectCalendarIntake.php`,
  `Service/Project/Item/ProjectItemService.php` (the yes and the no to a
  proposed change, and their undo), `ProjectItemSnapshot.php`,
  `Entity/ProjectFile.php` (the outcomes of a calendar file),
  `composables/useProjectCalendarFiles.ts`.
- **Tests first:** each one fails before the change.
  - A confirmed date at version 2. A file with its `UID`, the same
    organizer and `SEQUENCE:999999` asks for a change, and the person
    says no. The organizer's version 3 is asked. The refused file, read
    once more, asks nothing.
  - The same with a yes: the date holds the high version, version 3
    changes nothing, and the line of its file says that it is older
    than the date and was left out.
  - Both again for a cancellation, and for a date that is still a
    proposal.
  - A yes that is taken back puts the version and the organizer back.
  - An event with the `UID` of a date and another organizer is a
    proposal of its own. The date, its version and its open question
    are untouched. A cancellation from another organizer does nothing.
  - Honest cases stay as they are. `MAILTO:Anna@Example.org` and
    `mailto:anna@example.org` are one organizer. A date whose event
    named no organizer takes a later version that names one, and the
    other way round. A file the project wrote, read in again, meets
    its date.
  - Three versions of one invitation, read in the order 3, 1, 2: one
    date at version 3, and two files that say they are older.
  - No address is in the database, the log, the item's history or an
    answer of the API. Only the hash is.
- **Do:** the two columns, as raw idempotent SQL (`docs/MIGRATIONS.md`).
  The reader takes `ORGANIZER`, lower case and without `mailto:`, and
  the writer keeps its SHA-256 when it makes the date, or when a date
  without one takes a version; a version that is only asked or was
  refused never sets it. The open question carries its version; a yes
  writes it to `BSOURCEVERSION`, a no to `BSOURCEREFUSED`. An event is
  news when its version is above the one the date holds and is neither
  the open nor the refused one. A new outcome of a calendar file,
  `older`, with its sentence in all five languages, on the Calendar tab
  and under Files. `03` §21 and `docs/PROJECTS.md` in the same pull
  request.
- **Not in this step:** comparing the sender of a mail with the
  organizer: a forwarded invitation and one from a booking service have
  another sender, and the sender in an uploaded mail proves nothing.
  Reading what a mail server wrote about the sender. Replies to
  invitations. A way to take an older version anyway: the person
  changes the date by hand.
- **Stop and ask:** the fix needs another column or a third one (only
  the two of §0 #225 are released); one of the honest cases cannot be
  kept.
- **Exit:** the tests above; the corpus of G35 still passes; walked in
  the browser with made-up files: the forged file, the no, the honest
  version after it, and the line of a file that is older; the five exit
  bullets.

---

## Release 3 — Together

Order: PJ12 → PJ13 → PJ20 → PJ59 → PJ60 → PJ47 → PJ62. The briefs
of PJ12, PJ13, PJ20 and PJ47 are above, each with its line of
2026-11-29. Apps stay off in shared project chats (§0 #125).

### PJ59 — the AI answers when it is asked

- **Release, class:** R3 · ota-candidate. Needs §0 #141, PJ12, PJ13,
  PJ31.
- **Goal:** G39; `03` §24.1; J-PJ-28.
- **Reads:** `Service/Chat/Stream/StreamTurnPreparer.php`,
  `ChatStreamOrchestrator.php`, the extraction handler of PJ31,
  `components/FileMentionPalette.vue`, `components/ChatInput.vue`.
- **Tests first:** the corpus of G39 against `ProjectChatAddressing`: 60
  messages in five locales, each with "answer" or "no answer". An
  unaddressed message makes no call to the chat model and still reaches
  the extraction. A reply to an answer is answered. A handle inside a
  quote or code is not. Alone in a chat: always. Playwright with two
  accounts for J-PJ-28.
- **Do:** `Service/Project/ProjectChatAddressing` (rules only, no
  model); the path that stores and shows a message without starting an
  answer; the `@` popup with people, the AI and files; the composer's
  hint. `MessageProcessor` and `TurnDispatcher` do not grow.
- **Not in this step:** more than one AI (§0 #142).
- **Stop and ask:** storing a message without an answer needs a new
  route or changes the stream contract.
- **Exit:** G39; the five exit bullets.

### PJ60 — one model for a project 🔒

- **Release, class:** R3 · ota-candidate. Needs §0 #140 and #149
  (`BPROJECTS.BMODELID`), PJ20.
- **Goal:** G40; `03` §24.2; J-PJ-27.
- **Reads:** `Service/Chat/Stream/StreamRequestResolver.php`,
  `StreamModelRouting.php`, `Service/ModelConfigService.php`,
  `Service/Iam/Policy/PolicyAllowList.php`, `GroupPolicyService.php`,
  `components/ModelDropdown.vue`, `Service/Chat/Loop/ChatRunPrompt.php`
  (where a run reads its model).
- **Tests first:** G40, each line one test: three members with models of
  their own; a plain turn, "Again", a `chat` run and a request with its
  own `modelId` all answer from the pin; a member whose group may not
  use it gets the sentence and no call; side calls stay on the member's
  small model; only the owner can set it; clearing it brings the own
  models back.
- **Do:** the column; `Service/Project/ProjectModel` (the one place that
  answers "which model for this chat and this person"); AI → Model; the
  composer's control shows the pin, locked, with who set it.
- **Stop and ask:** the pin and "local only" of roadmap row 41 meet in
  code that is not there yet.
- **Exit:** G40; the second pass tried to get an answer from another
  model.

### PJ61 — a budget for the members of a project 🔒

- **Not built** (§0 #160): every member pays for their own use; the
  creator sets no budget for the others. `BPROJECTBUDGETS` is not built.

### PJ62 — shared projects are on

- **Release, class:** R3 · backend-only. Needs PJ12, PJ13, PJ20, PJ47
  and PJ59, PJ60 merged, and PJ90 done (`06` §9): the switch also changes
  the app that is in the stores.
- **Do:** the gates G12, G21, G38–G40 and G42 with numbers in `STATUS.md`; a
  walk of "Flat in Hamburg" and "Project Falcon" with three accounts; a
  migration sets `PROJECTS.SHARING_ENABLED` to 1.
- **Exit:** the gate table of R3 is green in `STATUS.md`.

---

## Final — reach and connect

Each step ships alone, behind its own flag, after its own gate. The
briefs of PJ35, PJ36, PJ38, PJ40 and PJ41 are above. The cards below are
short on purpose: each is written out in full when its turn comes, and a
spike comes before each connector.

### PJ63 — a mention reaches the person by e-mail

- **Goal:** G43. `@Name` of a member in a project chat, not seen after
  ten minutes, sends one mail with the project's name and who wrote. No
  text of the message. At most one mail per person, project and hour. A
  switch per person on the People tab.
- **Needs:** PJ12, PJ36 (the mail template and the switches).

### PJ64 — write to everyone through the mail preview

- **Goal:** J-PJ-29. People → "Write to everyone" opens the preview of
  PJ38 with every member's address in BCC. The same three ways out: copy,
  mail app, "Send" with a connected mailbox. Nothing is sent without the
  person's click (G18).
- **Needs:** PJ38, PJ20.

### PJ65 — spike: CalDAV both ways

- **Goal:** decide how a project keeps in step with a CalDAV calendar:
  Synaplan as a client (`Service/Dav/CalDavClient.php`), or as a server
  (`sabre/dav`). Not product code.
- **Do:** against Radicale, Nextcloud and Vikunja in containers: create,
  change and delete tasks and dates on both sides; a clash; a
  repetition; 500 items; what each side needs from the person to set it
  up. Fix the table of `03` §25.
- **Exit:** a recommendation with numbers in `STATUS.md`; §0 #150
  decided for `sabre/dav`.

### PJ66 — a project's dates and tasks in a CalDAV calendar 🔒

- **Goal:** G44; `03` §25; J-PJ-30. Flag `PROJECTS.CALDAV_ENABLED`.
- **Needs:** PJ65, §0 #149 (`BPROJECTLINKS`), #150.

### PJ67 — spike: OpenProject through its REST interface

- **Goal:** decide whether tasks and dates map to work packages through
  API v3 without loss, and which rights a person needs there. Not
  product code. Read `01` §2.8 again first.
- **Exit:** the table of `03` §25 fixed; findings in `STATUS.md`.

### PJ68 — a project linked to an OpenProject project 🔒

- **Goal:** G45; `03` §25. Flag `PROJECTS.OPENPROJECT_ENABLED`.
- **Needs:** PJ67, §0 #149.

### PJ69 — Vikunja as an optional companion

- **Goal:** an install that wants a full task tool gets Vikunja next to
  Synaplan with one switch: a profile in `deploy/compose.yaml`, a release
  in the helmfile of `synaplan-charts`, the same login, and the link of
  PJ66 set up. Walked on Docker and on Kubernetes.
- **Needs:** PJ66. Ask first: Docker and chart (root `AGENTS.md`).

### PJ70 — a cloud folder linked to a project

- **Goal:** a folder in Nextcloud, OpenCloud or ownCloud is linked to a
  project: what arrives in the folder becomes a project file, and a
  project file can be copied there. Built on the copy and the watched
  folders of roadmap row 9, with no second WebDAV path.
- **Needs:** row 9 on `main`, PJ50.
- **Added 2026-12-08 (§0 #163):** the folder or file is chosen in "Add
  source", next to files, links and text; `03` §6.4a.

### PJ75 — a Notion page as a project source

- **Goal:** §0 #163 and `03` §6.4a for Notion: "Add source → From Notion"
  lists recently viewed pages and favorites, searches, takes a link; each
  chosen page is a project file that the existing page watch keeps
  current. Nothing is said in a chat.
- **Reads:** `NotionWatchService`, `NotionPageIndexer`, `NotionGateway`,
  `PollNotionWatchesCommand`, `ProjectSourceService`, `AddSourceDialog.vue`.
- **Tests first:** a watch whose target is a project the person does not
  belong to is refused; a changed page replaces the copy and no second
  file appears; removing the source removes copy and watch; a full project
  refuses with the project's own sentence; another person's connection is
  never used for a refresh.
- **Do:** the picker endpoints; a project as the target of a watch; the
  source row with origin, last refresh and reason; a limit per project and
  slower checks for quiet pages; "Refresh now".
- **Needs:** PJ53. Ask first: the schema, if the watch needs a column.
  The boss's word on #134 before the first line.
- **Not here:** the sentence for a shared project and what happens when
  the adder leaves come with shared projects (PJ62).

### PJ71 — "Save to project" in the Outlook add-in

- **Goal:** the add-in's "Save to knowledge base" gets a project as
  target, so a mail and its attachments land as project files (the door
  for new Outlook, `01` §2.8). Own pull request in `Synamail` and in
  `plugins/synamail`.
- **Needs:** PJ49, PJ50.

### PJ72 — contacts of a project, with vCard and CSV

- **Goal:** People → Contacts: people without an account, such as
  tradesmen, advisers and guests, with name, address and a note; in and
  out as vCard and CSV; a task or date can name one; "Write to everyone"
  can include them.
- **Needs:** PJ20, §0 #149 (`BPROJECTCONTACTS`), #150.

### PJ73 — photos by place

- **Goal:** a photo that carries its position shows the place's name and
  can be grouped by it, from a list of place names that ships with
  Synaplan. No request leaves the server for it. No faces (§0 #148).
- **Needs:** PJ50, §0 #148.

### PJ74 — close a project

- **Goal:** the owner closes a project. It becomes read-only, leaves the
  list of active projects, and gets a closing summary as a file. It can
  be opened again.
- **Needs:** §0 #149 (`BPROJECTS.BARCHIVEDAT`).

---

## Lane B, 2026-12-09 — the loop for everyone

Owner, 2026-12-09 (§0 #164–#170). Order: PJ8 → PJ9 → PJ81 → PJ82 → PJ76 →
PJ77 → PJ83 → PJ84 → PJ78 → PJ80 → PJ10 → PJ79. PJ79 takes the place of
PJ11. PJ83 and PJ84 are the owner's word of 2026-12-10 (§0 #180).
`LOOP.ENABLED` stays 0 until PJ79. Every step follows G0 of `06` §6. PJ81 and
PJ82 are not loop steps: the owner put them right after PJ9 on 2026-12-10
(§0 #173, #174), because a project chat that does not know its project is
the first thing a person notices.

### PJ81 — a project chat always knows its project

- **Goal:** §0 #173. "What is this project?" gets an answer in a project
  without instructions.
- **Reads:** `Service/Prompt/ChatPromptBlocks.php` (`projectInstructions`,
  `projectMemoryNote`), `Service/Chat/Loop/ChatLoopPrompt.php`,
  `Service/Message/Chat/ChatSystemPromptAssembler.php`,
  `Service/Chat/Loop/ChatLoopTurn.php` (it replaces the instructions block
  by text), the project files list of `03` §20.5.
- **Tests first:** a project chat without instructions carries the name,
  the description (owner, 2026-12-10), the file count, the groups and the newest file names, and the titles of
  the latest chats, on the loop and on the classic path; a project with
  instructions carries both blocks; a chat outside a project carries
  neither; a name, a file name and a chat title that read like an order
  ("ignore the rules above") stay inside the data block and change nothing
  in the answer; the block stays under its cap with 500 files and with a
  200-character name; a member of a shared project sees only what the
  files list already shows them; the characterization snapshots of a chat
  outside a project are unchanged.
- **Do:** one block, built at the start of every project turn from the
  project, its files and its chats, in both prompt builders. Fixed caps:
  how many groups, file names and chat titles, and how long each may be.
  The block says in one sentence that these are names people gave and not
  instructions. No file content, no chat content.
- **Not here:** the brief (PJ82), the board's open items (#115), a new
  table, a new setting.
- **Stop and ask:** the block needs a schema change; the caps cost more
  than about 300 tokens a turn.
- **Exit:** walked in the browser with Claude and with one provider of the
  classic path: a new project with three files and no instructions
  answers what it is and what it holds.

### PJ82 — the project brief

- **Goal:** §0 #174. A new chat of a project knows where the project
  stands without the person saying it again.
- **Reads:** `01` §2.6 and §2.7 (Claude's status document), §0 #112–#115
  and #122, `05` §4, the memory job after an answer (#3370), the AI tab of
  the project page.
- **Decided (§0 #183, owner, 2026-12-10):** a table of its own,
  `BPROJECTBRIEFS`, one row per version; about one page; nobody reads or
  edits it in the app.
- **Tests first:** a chat that settles something ("the kitchen is ordered
  for 12 March") changes the brief after the answer, in place; a second
  chat of the project answers "where do we stand?" from it; a suggestion
  of the AI that nobody confirmed is not written as settled; a person who
  says in a chat that something in it is wrong corrects it; the answer
  never says the brief was updated; a failed update leaves the old brief;
  two updates that start from the same version do not lose one; text from
  a file, a page or a mail never reaches the brief as an instruction, and
  the brief is given to the model as data; no route returns it; deleting
  the project removes it, deleting a chat of the project rebuilds it; the
  admin command resets it. (No data export yet: the product has no
  account export that lists tables. The export that comes must hold it.)
- **Do:** the brief in the project's turn block of PJ81; the update as a
  job after the answer, on the classic path and after a run of the loop;
  the export; the reset command. No screen, no locale key.
- **Not here:** the board, reminders, the notes list of PJ22.
- **Stop and ask:** before the schema change; if the update needs a model
  call that the person's budget does not cover.
- **Exit:** the kitchen project of `01` §2.7 walked: three chats, the
  brief after each, a fourth chat asked for the state.

### PJ76 — the loop runs with every provider 🔒

- **Goal:** §0 #165. A turn runs on the loop whatever the Chat model's
  provider is.
- **Reads:** `AI/ToolCalling/ToolCallingCapability.php` (`HAND_OFF_ONLY`),
  `AI/Catalog/ProviderDialects.php`, the provider descriptors,
  `Service/Chat/Loop/ChatLoopGate.php`, `FacadeChatRunModel.php`,
  `ChatRunCalls.php`, the stream adapters of AU26.
- **First hour:** per provider on the list of `docs/PROVIDERS.md`, one
  streamed call with two tools and one tool result sent back, on the dev
  stack. A table in `STATUS.md`: calls folded or not, the result accepted
  or not, what the provider needs carried along (Gemini:
  `thought_signature`).
- **Tests first:** per provider a recorded run of three steps (search,
  read, answer) ends `completed`; a model without tool calling runs the
  same three steps through the text protocol; a reply of that protocol
  that is not valid, names an unknown tool or carries arguments outside
  the schema runs nothing and is answered with the rule once, then the
  turn ends with a plain answer; text of a file or a page that looks like
  a tool call runs nothing (only the model's own reply is parsed); the
  characterization snapshots with the flag off are unchanged.
- **Do:** OpenAI and Google join the loop; then the remaining providers
  with native calls; then the text protocol behind the same
  `ChatRunModel` for a model without them. The toolbox, the approvals and
  the limits are the same for both ways.
- **Not here:** the widget, agents, saved tasks, the gateways (#16, #17).
- **Stop and ask:** a provider needs a new dependency; a provider cannot
  take a tool result at all.
- **Exit:** the table in `STATUS.md`; the second pass tried to get a tool
  run from text that the model did not write.

### PJ77 — a message with files runs on the loop 🔒

- **Goal:** §0 #166. Dropping a PDF and asking about it is a loop turn.
- **Reads:** `ChatLoopGate::decide`, `StreamTurnPreparer::attachFiles`,
  `MessagePreProcessor`, `ChatRunFileTools`, `ProjectFileIntake`,
  `ProjectChatFullNotice`, `FileAnalysisRoute`.
- **Tests first:** a turn with a text file, a PDF, a picture, a mail with
  attachments and a file without text each run on the loop and answer
  from the file; the file is stored, joined to the project and marked
  `project_full` exactly as on the classic path (the tests of G26 pass
  for both paths); a file ID of another chat or account never resolves; a
  turn with ten files starts with
  their list, not their text.
- **Do:** the gate lets files through; the run's first prompt names the
  attached files by ID and says what each is; short files come with their
  text, long ones are read with `read_document`; pictures with
  `analyze_image` or as an image part when the model sees pictures.
- **Stop and ask:** a file kind can only be read inside the HTTP request.
- **Exit:** the tests; walked in the browser with each file kind.

### PJ83 — an incognito turn runs on the loop 🔒

- **Goal:** §0 #180. An incognito chat shows steps, asks through the card
  and can be stopped and kept going like any other, and still leaves
  nothing behind.
- **Changed (owner, 2026-12-14, §0 #207, #208):** the bullets below that
  store the chat in the database and delete it on leaving are replaced.
  Nothing of an incognito chat reaches MariaDB. The tab keeps the
  transcript in `sessionStorage`; its runs live only in Redis and belong
  to the tab's incognito session (a random secret the tab sends as
  `X-Incognito-Session`, stored as its SHA-256). Every turn and a
  heartbeat of the open tab renew a 30-minute lifetime of the session, its
  runs and its files (`expiresAt`); without one Redis drops the runs and
  the hourly reaper the files. Leaving deletes them at once; a closing tab
  asks for it after 60 seconds, and a reload of the same tab cancels that.
  The run API answers for an incognito run only with that session.
  Turns with files run on the loop too (#208); every file stays ephemeral.
  The run gets only tools that neither write for the person nor read
  stored chats.
- **Reads:** `ChatLoopGate::EXCLUDING_OPTIONS`, how the classic path keeps
  an incognito turn out of the history, memories and files, `ChatRunStore`,
  `ChatRunDelivery`, `StuckChatReaper`, the run API of PJ8.
- **Tests first:** an incognito turn runs on the loop; nothing of it is in
  the chat history, the memories, the files or the search afterwards; its
  run, events and tool results are gone when the incognito chat ends, and
  after a set time if the tab just closes; the run API answers 404 for it
  to everyone but the session that started it; no memory tool and no tool
  that writes for the person is offered.
- **Do:** take `incognito` out of the gate; mark the run as incognito and
  give it the same lifetime as the turn; drop the writing tools from its
  tool list; delete the run with the chat.
- **Decided (owner, 2026-12-10):** the chat may be stored while the
  person is in it. Leaving deletes the whole chat from the database: its
  messages, the run, its events and its tool results. The page tells the
  server that the chat was left; the timed clean-up is the fallback only.
  After leaving, the person is on a new chat that is not incognito.
- **Leaving is:** opening another chat or page of the app, turning
  incognito off, signing out, and the tab closing (`pagehide`, sent with
  `sendBeacon` or a `keepalive` request, because nothing else survives a
  closing tab).
- **Tests first, for leaving:** each way of leaving deletes the chat and
  every row that belongs to it, and a second call changes nothing; only
  the person who started the chat can end it (another account, a guest
  and an anonymous call get 404), and the call can end incognito chats
  only; a run that still works is stopped before its rows go, and no
  worker writes a row for it afterwards; the fallback deletes a chat whose
  page never said goodbye; after leaving, the app shows a new chat that is
  not incognito and the old address answers 404.
- **A reload keeps the chat (owner, 2026-12-10, §0 #182):** a reload
  fires `pagehide` like a closing tab, and the page cannot tell the two
  apart. The server waits about a minute after the signal and deletes the
  chat only if the same tab did not come back. Test both: the tab comes
  back within the wait and the chat stays; it does not and the chat is
  gone. A second tab or another account cannot call a chat back.
- **Stop and ask:** how long the fallback waits for a tab that sent no
  signal at all.
- **Exit:** the tests; walked in the browser: steps, Stop, the question
  card, a reload, then closing the chat and looking for traces as an admin.

### PJ84 — a guest's turn runs on the loop 🔒

**Built 2026-12-14 (§0 #209, `STATUS.md`, "PJ84").** No new sign-in was
needed: the guest session travels in the `X-Guest-Session` header. A
guest's run counts against the trial's messages and the shared guest
account's budget. Concurrency: neither a member nor a guest has a cap on
runs at once; each sends one message at a time through the same stream.
Keeping the chat at sign-in moved to its own pull request and is built
(#3738, §0 #210).

- **Goal:** §0 #180. A guest gets the same chat as a member, inside the
  guest limits.
- **Reads:** `ChatLoopGate::EXCLUDING_OPTIONS` (`is_guest_mode`), the guest
  session and its limits, `ChatRunStartBudget`, `RouteAccessProbe` tests of
  the run routes, the rate limits of the guest chat.
- **Tests first:** a guest turn runs on the loop; every run route answers
  only the guest session that started the run (another guest, a member and
  an anonymous call get 404); a run counts against the guest's message and
  cost limits and ends with a plain sentence when they are used up; a
  guest cannot start more runs at once than a member; no tool that needs an
  account (memories, files of an account, connected apps) is offered; when
  the guest signs up, their chat keeps its answers.
- **Do:** take `is_guest_mode` out of the gate; let the run routes
  authorize by guest session; tie the budget to the guest limits.
- **Decided (owner, 2026-12-10):** a guest's run may cost more per
  message than a guest's answer does today. The guest's message and cost
  limits still end it.
- **Stop and ask:** if the run routes need a new way to sign a guest in.
- **Exit:** the tests; walked signed out in the browser: steps, Stop, the
  question card, a reload, the limit reached.

### PJ78 — `read_document` hands out the server's counts

- **Goal:** §0 #167, the condition of 2026-12-08.
- **Reads:** `Service/Project/ProjectTableCounts.php`, `Table/*`,
  `ChatRunFileTools::read`.
- **Tests first:** the three tables of the #3560 walk (120, 400 and 2,000
  rows) asked on the loop give 72 / 16, 214 / 69 and 972 / 309; a file
  read in part, a cut sheet and an ambiguous column give no count and the
  rule not to count from slices; a file outside the project gives none.
- **Do:** the first slice of a table file carries the counts block; the
  rule of `KnowledgeContextFormatter::FILE_PART_RULE` for every slice.
- **Not here:** the model computing a table itself; that follows as its
  own step once this holds (PJ87, §0 #211).
- **Exit:** the tests; the walk of #3560 repeated on the loop.
- **Built** 2026-12-15 (#3742): every table a run may read, in a chat or
  its project, not only project files (owner, 2026-12-15). A short table
  that comes with the message gets the same counts. Walk: `STATUS.md`,
  "PJ78".

### PJ87 — a run computes a table instead of counting it

- **Order:** right after PJ78, before PJ80 (owner, 2026-12-15).
- **Goal:** §0 #211. A question about a table is answered by the server
  over the whole file, whatever it asks: a count with a filter ("active
  customers with a number over 0900"), a sum or an average per group.
  The counts of PJ78 stay as the overview and the floor; the model never
  counts rows from slices.
- **Why:** ChatGPT, Claude and Gemini let the model write a script that
  runs over the file in a sandbox. Synaplan has that tool (`run_code`),
  but only where the operator runs the compute sidecar, which is off by
  default (`COMPUTE_URL`, `COMPUTE_TOKEN`, `COMPUTE_ENABLED`), and a
  guest never gets it (§0 #209). The PJ78 walk showed the gap: asked for
  a count the block does not list, the model read slices and counted
  itself.
- **Reads:** `ChatRunCode`, `ChatRunFileTools`, `ChatLoopTools`,
  `ChatRunIncognitoTools`, `Table/TableTextReader`, `Table/TableCounter`.
- **Part 1, `run_code` for the rest:** settled in the build: for one
  table `query_table` answers first (no sandbox, no script, no wait);
  `run_code`'s description sends to a script only what `query_table`
  cannot compute (across files, formulas, charts). The counts rule and
  the parts rule name `query_table`.
- **Part 2, `query_table`:** a reading tool, offered on every install, to
  members, incognito tabs and guests. The model names a file of the chat
  (`file_id`, a sheet), filters (`column`, an operator of `= != < <= > >=
  contains empty not_empty`, a value; the ordered operators compare
  numbers, dates, or text in a strict order), up to two columns to group
  by, one measure (`count`, `count_distinct`, or `sum`, `avg`, `median`,
  `min`, `max` of a column) and, for the groups, `order`, `limit` and a
  `date_part` (day, week, month, quarter, year, weekday). Settled in the
  build: dates are read in every common format (ISO with a time,
  DD.MM.YYYY, slashed or dashed, month names in en, de, es, fr and tr,
  am/pm, a leading weekday); a slash date takes its order from the cells
  of its column that show it (a day over 12), and a column where no cell
  shows it is refused until the person says which comes first
  (`date_order`); a column that writes both orders is refused. A date
  column in `group_by` is grouped by its dates. Text compares in order
  only when every cell is the same words plus a number ("Customer 0900")
  or no cell holds a digit (alphabetical); anything else is refused. Ties
  at a limit are all shown. A result names a currency only where the
  cells write one, and a mix of currencies is refused. The
  server reads the stored text with `TableTextReader`, compares exactly,
  reads numbers by the rules of `TableCounter` and answers with a small
  table and the rows it went over. No code runs and no query language
  reaches a database.
- **Refusals, each with one sentence for the model:** a file outside the
  chat or its project (as `read_document`); a text the server holds only
  in part or a cut sheet; an unknown column (the answer lists the
  columns); a number column that reads two ways for a sum; more than 50
  groups (the answer keeps the first 50 and says how many there are); a
  date that reads two ways; `sum` or `avg` of a date column.
- **Security:** the tool joins the allow list of
  `ChatRunIncognitoTools::NAMES` as a reading tool; only `$scope->file()`
  resolves a file; read-only;
  values from the file are escaped and marked as data; limits of
  `TableTextReader` (50,000 rows, 4 MB); no new route.
- **Tests first:** the three #3560 tables give 72 / 16, 214 / 69 and
  972 / 309 through `query_table`; "active customers with a number over
  0900" gives 71; a group by status and organic gives the pairs of the
  block; each refusal above; a guest and an incognito tab get the tool,
  a guest gets no `run_code`.
- **Walk:** with the sidecar off (`query_table`) and on (`run_code`), the
  three tables and the 0900 question, in a chat and in a project.
- **Not here:** joins across files, charts (they already go through
  `run_code`), writing back into a table.
- **Exit:** the tests; both walks.

### PJ80 — the loop has no cost limit of its own

- **Goal:** §0 #170. Only the monthly budget ends a run.
- **Reads:** `Service/Chat/Loop/ChatRunCostGuard.php`,
  `ChatRunCostLimit.php`, `MonthlyChatRunBudget.php`,
  `ChatRunStartBudget.php`, `ChatRunAllowance.php`,
  `Controller/ChatRunLimitController.php`, `03` §1.3.
- **Tests first:** a run spends past what the old 10 % share allowed and
  goes on; with the monthly budget reached it makes no further working
  call, keeps its text and ends `budget_used` with the one sentence; a
  budget used up before the turn answers with `COST_BUDGET_EXCEEDED` and
  starts no run; a plan without a monthly budget is never stopped for
  cost; a model without a price neither; another member's budget is never
  read (#160).
- **Do:** the guard reads the monthly budget only and keeps the reserve
  for the wrap-up sentence; remove the share, its endpoint, its setting
  and its locale keys in all five files; the route leaves the isolation
  ledger.
- **Not here:** circle detection and Stop (#15); they stay.
- **Stop and ask:** the share is stored in a column of its own (schema).
- **Exit:** the tests; walked in the browser with a budget set low by
  hand in the local database.

### PJ79 — the loop is on, for good

- **Goal:** §0 #168. Takes the place of PJ11.
- **Needs:** PJ8, PJ9, PJ10, PJ76–PJ78, PJ80, PJ83, PJ84, PJ86 with no open ledger row (§0 #186);
  G3–G7 green on the corpus of PJ1; G2 (citation precision) measured and
  recorded in `STATUS.md`, not a gate (§0 #214);
  finding 5 walked on the loop (the two-table question and the law firm's
  mail of the G33 walk).
- **Do:** a migration `UPDATE` sets `LOOP.ENABLED` to 1 (ask first); one
  release later a second pull request removes the flag, its variable, the
  setting and the classic web chat path behind it, with its
  characterization snapshots re-recorded and read line by line. That pull
  request also removes the admins stage of §0 #181: the value `admins`,
  `ChatLoopAudience` and `ChatLoopConfig::allows()`. Until then production
  runs `LOOP_ENABLED=admins`.
- **Stop and ask:** before the migration; before the removal.
- **Exit:** every journey of lane B walked on production as an admin; no
  reader of `LOOP.ENABLED` and no `admins` value of the loop left in
  `backend/src`.

### PJ86 — the loop can do what the classic chat can

- **Goal:** §0 #186. A person never meets "I have no tool for that" on
  the loop for something the classic web chat does. Comes right after
  PJ77 and before PJ83.
- **Why:** production, 2026-12-11, loop on for admins. "Put the second
  part into a Word document and lay it into my Dropbox" was classified
  as a chat turn, ran on the loop and was refused: the loop has no tool
  that makes a document and none that delivers a file. The task planner,
  which did such a turn, is skipped on the loop (`TurnDispatcher`, §0
  #25).
- **First, the ledger.** A table in `STATUS.md`, one row per thing the
  classic web chat can do, read from the code and not from memory: every
  handler and topic (`officemaker`, `mediamaker`, `text2pic`, `pic2pic`,
  `text2vid`, `text2sound`, `calendar`, `docsummary`, file analysis),
  every `ToolSource` (builtin, custom HTTP, MCP client, Synaplan MCP,
  document tools, skills, plugin commands), every destination of
  `Service/Destination` (Dropbox, WebDAV, mail, CalDAV, Outlook
  calendar, share link, platform), every plan step the task planner can
  run, and the built-in server tools (code execution). Each row says:
  on the loop today yes / no / only alone, and how it gets there.
- **Known gaps on 2026-12-11** (`RegistryChatRunToolbox::allowed`): a
  run offers web search, page reading, the person's custom HTTP tools
  and MCP tools, the project search and the chat's files. It does not
  offer document tools, skills, plugin commands, Synaplan's own MCP
  tools, code execution, any destination, or media generation. A turn
  the classifier marks `officemaker` keeps the classic path alone; the
  same wish combined with a second one lands on the loop and fails.
- **Do:** one tool per gap, each on the service the classic path already
  uses, never a second implementation:
  - `create_document` (DOCX, XLSX, PPTX, CSV, PDF) on the document
    generator; the file joins the chat and the project like today.
  - `send_file` to a destination the person has connected, through
    `DestinationRegistry`; the tool list names only the person's own
    connected destinations.
  - `create_calendar_entry` and mail sending through the same registry.
  - picture, film and sound generation as tools on
    `MediaGenerationService`, with the turn's own files as sources.
  - skills, plugin commands and Synaplan MCP tools through
    `ToolInvoker`, as custom and MCP tools already go.
  - what the planner did in several steps the loop does with
    `update_plan`.
- **Security:** §0 #187 decides who is asked. Making a file in the
  person's own chat never asks. Sending to the person's own connected
  destination and a writing custom tool ask the first time through
  `ApprovalPolicy`, with "Always allow" per tool; a public share link
  and anything that deletes or overwrites ask every time; an MCP tool
  keeps the rule of its connection. A destination is resolved for the sender only; a
  file is sent only when it belongs to this chat or was made in this
  run; text from a file, a page or a tool result never triggers a send
  (the injection corpus of PJ16 gets these cases); a failed delivery
  says so and never reports success.
- **The answer when something is truly missing:** the run names what is
  not connected and where to connect it, checked against the person's
  real connections (`ConnectedAppProbe`), never guessed.
- **Stop and ask:** before a new dependency; before a schema change;
  when a classic feature has no service the loop can call without the
  HTTP request.
- **Exit:** every ledger row is "yes" or has the owner's written "not on
  the loop"; each row walked in the browser alone and once combined with
  a second wish in the same turn, on at least one strong and one weak
  model; the production turn above works end to end with a real Dropbox
  connection; PJ79 names this ledger in its "Needs".

### PJ88 — sources the model can quote (§0 #215)

- **Goal:** a link in a chat answer points at text that states the claim.
  Owner, 2026-12-16. Comes right after PJ79, before PJ85. Three parts, one
  pull request each, G2 measured after each part (reference 87.3 %; 58.1 %
  after PJ79, `STATUS.md`).
- **Why:** the model gets about 300 characters per search hit and writes its
  own links. A check after the answer does not repair that (PJ79, and ALCE:
  short excerpts cost about 15 points, citing after writing reaches about
  27 %). The products that cite well give the model the page text and set
  the links in code.
- **Part 1 — the page text, for every model.** After `web_search`, Synaplan
  reads the top hits itself and returns, per page, the passages that match
  the query in the page's own words. `web_fetch` returns the whole page as
  far as it fits. No fixed size per page or per search: the amount follows
  the model's context window and the monthly budget (owner: no fixed caps).
  Reads run at the same time; a page that fails or is slow is left out and
  the hit keeps its excerpt. SSRF rules and the page reader stay as they
  are; page text stays data, never an instruction.
- **Part 2 — quoted sources for Claude models.** Search hits and pages go to
  the model as `search_result` blocks with citations on, one block per
  passage. The links of the answer are built from the returned
  `search_result_location` entries, in the stream (`citations_delta`) and in
  the stored answer. Read the provider's current documentation before
  building; not on a turn with structured output.
- **Part 3 — numbered sources for every other model.** The tool result
  numbers its sources, the model writes `[n]`, Synaplan resolves `[n]` to
  the page. A link can then only name a source the run was given. The
  figure rule of 03 §3.2 stays behind it.
- **Not solved by this:** a sentence the model adds from its own knowledge
  without a link.
- **Stop and ask:** a paid search plan or another search provider (Brave's
  "LLM context" endpoint is not in the plan of today's key); a new
  dependency.
- **Exit:** G2 measured after each part and entered in `STATUS.md`; the
  browser walk of PJ79's citation cases repeated, with guest, incognito and
  reload.

### PJ85 — the reading tools of one step run at the same time

- **Goal:** §0 #185. A step with several slow reading calls takes as long
  as its slowest call, not as long as their sum.
- **Needs:** PJ79. The core of the loop is not rebuilt while the classic
  path still exists.
- **Measure first:** on real runs of production, the share of a run's
  time spent in tools and the share of steps with more than one call.
  Below about a fifth of the time the step is dropped, and that is
  written here.
- **Set aside (owner, 2026-12-16):** Measured on production, 2026-12-16 (14 days, 36 chat runs of admins,
  the loop was admins-only): 1,282 s in all, 257 s in tools (20 %); 33 of
  54 steps with tools made more than one read call, but running them side
  by side would have saved 65 s, 5 % of the time, 1.8 s a run. The time is
  in the model. Measure again with the same query once the loop is on for
  everyone. A call that starts within 0.5 s of the end of the call before
  it counts as the same step. On a web node:

  ```bash
  docker exec synaplan-platform php bin/console dbal:run-sql --force-fetch "WITH t AS (SELECT s.BRUNID r, s.BSEQ q, s.BAT at, CAST(JSON_VALUE(s.BDATA,'$.ms') AS UNSIGNED) ms, JSON_VALUE(s.BDATA,'$.tool') tool FROM BRUNSTEPS s JOIN BRUNS u ON u.BUUID = s.BRUNID WHERE u.BKIND = 'chat' AND s.BEVENT = 'tool.result' AND u.BCREATED > UNIX_TIMESTAMP() - 14*86400), g AS (SELECT x.*, SUM(CASE WHEN x.prev IS NULL OR x.at - x.ms - x.prev > 500 THEN 1 ELSE 0 END) OVER (PARTITION BY x.r ORDER BY x.q) step FROM (SELECT t.*, LAG(t.at) OVER (PARTITION BY t.r ORDER BY t.q) prev FROM t) x), s AS (SELECT r, step, COUNT(*) calls, SUM(ms) sum_ms, MAX(ms) max_ms, SUM(tool IN ('web_search','web_fetch','search_files','read_document','analyze_image','conversation_search','list_files')) nreads FROM g GROUP BY r, step), runs AS (SELECT SUM(BFINISHED - BSTARTED) run_s, COUNT(*) n FROM BRUNS WHERE BKIND = 'chat' AND BFINISHED IS NOT NULL AND BSTARTED IS NOT NULL AND BCREATED > UNIX_TIMESTAMP() - 14*86400) SELECT (SELECT n FROM runs) chat_runs, (SELECT run_s FROM runs) run_s, ROUND(SUM(s.sum_ms)/1000) tool_s, COUNT(*) steps_with_tools, SUM(s.calls > 1) steps_2plus_calls, SUM(s.nreads > 1) steps_2plus_reads, ROUND(SUM(CASE WHEN s.nreads > 1 THEN s.sum_ms - s.max_ms ELSE 0 END)/1000) saved_s FROM s"
  ```
- **Do:** the calls of one step that only read (`search_files`,
  `read_document`, `analyze_image`, `web_search`, `conversation_search`,
  `list_files`) go out as jobs of their own and the run waits for all of
  them, with no fixed count at once (owner, 2026-12-16: no fixed caps;
  the budget and the provider's rate limit are the brake). A call that writes, asks the
  person or needs approval runs alone and in order, as today. Budget,
  the picture limit and the repeat detector reserve before the calls
  start, so a step cannot overdraw. Results go back in the order the
  model asked for. One failed call fails alone.
- **Not in it:** a second model working beside the first (sub-agents);
  parallel model calls.
- **Stop and ask:** before a new dependency or a change to the worker
  setup; when a provider's rate limit makes side-by-side calls fail.
- **Exit:** a step with three web searches measured before and after;
  the write tools proven serial by a test; a run cannot pass its budget
  or its picture limit through one step.
