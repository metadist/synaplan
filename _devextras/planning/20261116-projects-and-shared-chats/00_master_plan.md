# Projects, shared chats and a chat that works as long as it needs

**Status:** 2026-11-29. Phase 0 and A and the items API (PJ30) are on
`main`, with every flag off; phase B is under way (PJ5a–PJ7b merged,
[`STATUS.md`](./STATUS.md)). Next is release 1, PJ48
([`06_release_plan.md`](./06_release_plan.md)). On 2026-11-26 the
owner reshaped the track after a whiteboard session: a project gets its own
state that the AI keeps (tasks, dates, decisions, waiting on, costs), the
project page becomes chat plus board, and reminders, mail and watching move
into the plan (§0 #74–#95, §10). A review of the same day (§0 #96–#111)
decouples the board from the loop, narrows calendar, mail and watches, and
moves push behind sharing. A hands-on comparison with ChatGPT and Claude
Projects (§0 #112–#119) adds: update instead of append, confirm before
write, generated files stay in the project, and a first cut for one
person. A discussion of 2026-11-27 (§0 #120–#130) fixes v1 in
[`05_v1_spec.md`](./05_v1_spec.md): three stages for writing to the board,
one store for board and memory, sharing only in projects with a project
budget, a general core for every purpose (#128, #131, #132), and the
numbers that decide what comes after v1.
On 2026-11-29 the boss set the direction (§0 #133–#158):
projects are easy places to research and manage one undertaking, data is
exchanged in open standards only, the track ships in three releases and a
final set, each behind its own flag and gate, and coding agents write it.
[`06_release_plan.md`](./06_release_plan.md) is the order of work from
then on.
§0 records what the owner said; rows marked ☐ wait for the owner.
**Owner:** product owner.
**Roadmap:** row 46. Steps `PJ0`–`PJ74`, journeys `J-PJ-1`–`J-PJ-30`.
**Mockup:** [`mockups/project-page.html`](./mockups/project-page.html), the
look of the project page per release (open it in a browser; the strip on
top switches the release R1 · R2 · R3, the two cases of §0 #158, a new or
a filled project, and light / dark).
**Binding:** [`docs/UX_CONTRACT.md`](../../../docs/UX_CONTRACT.md) (U1–U12),
root [`AGENTS.md`](../../../AGENTS.md), and the plans this one builds on:
row 22 [`20261021-architecture-update`](../20261021-architecture-update/00_master_plan.md)
(AU26, one tool loop) and row 25
[`20261023-agent-handling`](../20261023-agent-handling/00_master_plan.md)
(AH8, the run kernel).
**Code map taken on:** `main` @ `0d228e323` (2026-11-16).

## Goal

1. **Projects.** A person creates a project ("New kitchen"), puts in what
   belongs to it — PDFs, links, texts, screenshots — and chats inside it. The
   sources are indexed once when they are added. Every chat in the project
   can find them without reading them again.
2. **A chat that decides for itself how much work a question needs.** Two
   minutes or two hours. It decides when to search the web, when to read the
   files, how often, and when it is done. There is no step limit, no round
   limit and no time limit. Two things end the work early: a cost limit and
   going in circles. Both end with a result, never with an error.
3. **Writing together.** A chat, and a project, can be shared so that several
   people write in the same conversation. Everyone sees who wrote what and
   who the answer is for. Each person pays for their own messages; nobody
   pays for someone else (§0 #160).
4. **Nothing leaks between people.** In a shared chat, personal memories are
   off. A member's connected apps stay on and nobody else can switch them
   (§0 #43); only that person's own messages can use them, and only when
   the message asks for it (§0 #44, #45).
5. **The phone says when it is done.** A push when a long answer is ready,
   when the chat needs the person, or when a project reminds them. It also
   works when the app is pointed at a self-hosted server.
6. **A project knows where it stands.** Tasks, dates, decisions, who we wait
   for and what it costs are part of the project, not buried in chats. The
   AI keeps them up to date from what people write and forward. The project
   page shows them as a board next to the chat, with a written status on
   top. Claude, ChatGPT, Gemini and Perplexity have no such state in their
   projects (`01` §2.6).
7. **The project acts, after a yes.** It reminds before dates, sends a
   weekly overview, puts its dates into the person's calendar as a
   subscription, and drafts the mail that declines, moves or follows up.
   Nothing leaves without a preview and a click.
8. **Things come into the project by themselves.** A mail forwarded to the
   project becomes a file and proposals ("two dates wait for your yes").
   Watches look out for a new version or a changed page and say when
   something changed (prices and classified ads later, §0 #106).
9. **Everything comes in and goes out in open formats.** Mails, Office
   files, pictures and films go in. Calendar files, CSV, JSON and one ZIP
   come out. At the end a project keeps in step with a CalDAV calendar or
   an OpenProject project (§0 #134, #143, #151, #152).
10. **It ships in small releases.** Collect, Plan, Together, then a final
    set of steps that each ship alone (§0 #135,
    [`06_release_plan.md`](./06_release_plan.md)).

## Phases

The order of the table is the order of work (owner, 2026-11-26, §0 #85;
proposed change §0 #107). Phases were relettered on 2026-11-26; the step
numbers did not change. Old → new on the owner's reshape: C → E, D → F,
E → D, F → I. Old → new on the review (#107): push PJ23–PJ27 leaves D and
becomes G; G → H, H → I, I → J; D keeps reminders, the calendar and the
mail preview, all without a new service.

| Phase | What ships | Needs |
| ----- | ---------- | ----- |
| 0 — Measure | This plan, a test corpus with today's numbers, one runtime spike | — |
| A — Projects for one person | Project, sources, instructions, chats in it | — |
| B — The chat works as long as it needs | Chat turn on the one loop as a run, cost limit with a result, circle detection, notes, question card, run card | AU26, AH8 |
| C — The project board | Chat area that a page can embed, project items (tasks, dates, decisions, costs) extracted after every answer, project page with chat left and board right, written status, a plan from two questions, project memory and search over the project's chats | A; PJ29 needs PJ8; the first plan needs PJ9 |
| D — Remind and write back | Reminders and the weekly overview by e-mail, the calendar subscription, the mail preview (copy, mail app, Send with Microsoft 365) | C |
| E — Shared chats | Write together, names on messages, apps per person | — (app switches use B when it is on) |
| F — Shared projects | Share a project, members on the board, "since you were here" | C, E |
| G — Push | Relay, app, push for runs and reminders | B (PJ8, PJ9), D; store release of the app |
| H — Into the project | Mails forwarded to a project become files and proposals; share to a project from the phone | C (G for the phone) |
| I — Watches | A new version or a changed page, reported in the project | C |
| J — Rollout | Flags on, user docs | all |

C does not wait for PJ11: items are extracted after the answer, not by loop
tools (§0 #96). Until G, every reminder goes out by e-mail.

**Since 2026-11-29 the order of work is the releases of
[`06_release_plan.md`](./06_release_plan.md) §5, not the letters** (§0
#135). The letters stay as names for groups of steps:

| Release | Holds |
| ------- | ----- |
| R1 Collect | A (done) and the new steps PJ48–PJ54 |
| R2 Plan | C, with PJ42, PJ43 and PJ37 pulled in and the new steps PJ55–PJ58 |
| R3 Together | E and F, in projects only (§0 #124), with the new steps PJ59–PJ62 |
| Final | D first, then connectors (PJ65–PJ74), then G, H, I as demand says |
| Beside them | B (§0 #157) |

J is no longer one step at the end: each release turns its own flags on.

## Start here

1. [`06_release_plan.md`](./06_release_plan.md) — what a project is, the
   releases, the page, the steps in order, the gates, and how a coding
   agent works on a step. It wins where `00`–`05` differ.
2. [`05_v1_spec.md`](./05_v1_spec.md) — what v1 is (release 2 in `06`), what
   comes after, and how it is measured. It wins where `00`–`04` differ.
3. §0 — every decision, what the owner already said, what is still open.
   The rows of 2026-11-26 (#74–#95) reshape C–H; the review rows
   (#96–#111) narrow them; the rows of 2026-11-29 (#133–#158) set the
   releases.
4. §2 — the target shape in one page.
5. [`02_journeys_and_ui.md`](./02_journeys_and_ui.md) — what people see.
6. [`03_contracts.md`](./03_contracts.md) — tables, events, endpoints, flags.
7. [`04_sprints.md`](./04_sprints.md) — one brief per step.
8. [`01_research.md`](./01_research.md) — what was read and measured.
9. [`STATUS.md`](./STATUS.md) — step log.
10. [`mockups/project-page.html`](./mockups/project-page.html) — the page
    per release, as `06` §4 draws it (PJ54): the flat in Hamburg and the
    demo for Nordwind, R1 · R2 · R3, light and dark, phone width. §0 #137
    is ticked by the owner's walk of it.

## Rules for the AI assistant

- Start with `06` §7: the step card, when to stop and ask, the second pass,
  and what is left for the next session.
- One step is one branch and one pull request (root `AGENTS.md`, Loop).
- A row marked **Ask** in §0 is a stop. Do not write the migration, add the
  dependency or the service before the owner ticks it.
- Do not build a second loop, a second run table or a second share model.
  §4 names what exists. Extend it.
- A limit that counts steps, rounds or minutes is not allowed in the `chat`
  run profile. If a test needs one, the test is wrong.
- Every flag in this plan defaults to off. A default flips with a migration
  `UPDATE`, in its own step, after the gate in §6 and `06` §6, with the
  green run pasted into `STATUS.md` (§0 #153).
- A gate is not bent. A corpus and its gold files are created in the step
  that needs them. Once merged, no gold file, threshold or timeout
  changes in a pull request that also changes the code it judges.
- Copy comes from `02` §4, in all five locales, in the PR that paints it.
- A fact about the code in this plan has a path. If the path moved, fix the
  plan in the same PR.

---

## 0. Decisions

"Yes" rows quote the owner (2026-11-12 / 2026-11-13). ☐ rows are this plan's
proposal and wait for a tick. **Ask** rows are ask-first by `AGENTS.md`.

### Projects

| # | Decision | Default | Agree? |
| - | -------- | ------- | ------ |
| 1 | Projects exist: a name, sources, instructions, chats, later members. | As written | Yes — owner |
| 2 | No project templates. | None | Yes — owner |
| 3 | Sources: files, images and screenshots, links, pasted text. Indexed once on insert; a chat searches them, it does not re-read them. | As written | Yes — owner |
| 4 | A project's sources are a knowledge folder (`BFILES.BGROUPKEY`, `BRAG`). No second store, no second search. | Reuse | Yes — owner, 2026-11-17 |
| 5 | A link is a snapshot of the page at the time it was added. "Refresh" fetches it again. A source does not watch itself; looking out for changes is a watch (#90, phase H). | Snapshot | Yes — owner, 2026-11-17; watches added 2026-11-26 |
| 6 | Where projects live: a "Projects" section in the Chats panel and a project page. No new rail item (U2). | Chats panel | Yes — owner, 2026-11-17 |
| 7 | A chat can be moved into a project and out of it. Moving out removes access to the project's sources and memory for later turns. | Movable | Yes — owner, 2026-11-17 |

### The chat that works as long as it needs

| # | Decision | Default | Agree? |
| - | -------- | ------- | ------ |
| 8 | The model decides: when to search, what to read, how often, how long, when it is done. | As written | Yes — owner |
| 9 | No fixed time, no maximum number of steps or rounds. | None | Yes — owner |
| 10 | Two guard rails: a cost limit per run and going-in-circles detection. Stop is always there. | As written | Yes — owner |
| 11 | At the cost limit the run does not abort. It writes the result from what it has and says what is still open. | Wrap-up | Yes — owner |
| 12 | Value of the cost limit: the person chooses it, as a share of their own monthly budget (5, 10, 20, 25, 50 or 100 %, default 10 %), in Settings → Chat. Never above what the payer has left this month. A plan without a monthly budget has no cost limit per run. | Person chooses a share, default 10 % | Replaced by #170 (2026-12-09): no share per answer |
| 13 | After a wrap-up the person can press "Keep going". That is a new run with a new limit that starts from the notes of the old one. | Offered | ☐ |
| 14 | Models without a price (local Ollama) never reach a cost limit. There is no token limit for them; circle detection and Stop end a stuck run. | No token cap | Yes — owner, 2026-11-20 |
| 15 | Circle detection is deterministic and counts repetition, not work: the same call with the same input three times, six steps in a row that bring nothing new, five tool errors in a row. First a nudge, then the wrap-up. | 3 / 6 / 5 | Yes — owner, 2026-11-20 |
| 16 | Scope: web chat and projects. Not the widget. | As written | Yes — owner |
| 17 | The loop is not used in WhatsApp, Telegram, e-mail, the two gateway APIs, Saved Tasks, Desktop. They keep today's paths. Reminders and project mail use e-mail and push (#84); WhatsApp and Telegram come later as extra channels. | Later (§9) | ☐ |
| 18 | The Chat model runs every step. No list of "verified" models. A weak model gives a weak result. | Chat model | Yes — owner |
| 19 | A Chat model without tool calling (`tool_use` feature) answers as today, in one call. The model page says so next to that model. | As today | Replaced by #165 (2026-12-09) |
| 20 | Settings → AI Models loses the card "Task planning / Reading sources / Fact-checking" (`PlannerModelCard.vue`). Admin → Research keeps its optional reading and checking models (removed later, §0 #212). | Remove | Yes — owner, 2026-12-15 (PJ10): a member's own planner, reading or checking model saved before is no longer read; the instance rows apply (`InstanceModelSlots`). `/config/routing/planner-model` stays for older clients: GET answers with the models a run takes, and POST is refused with 410 and stores nothing (owner, same day: a save that answers success and keeps nothing misleads). No "answers in one step" line: every chat model runs on the loop (PJ76 part 3). |
| 21 | A simple question stays as fast and as cheap as today: the first model call runs in the request. Only when the model asks for a tool does the turn become a run in the worker. | Inline first | Yes — owner, 2026-11-19 (PJ2 measured it) |
| 22 | Built on AU26 (one loop) and AH8 (run kernel, `BRUNS`). Ordering row 46 phase B orders those two steps first. | Reuse | Yes — owner, 2026-11-19; order AU26 → AH8a → AH8b → PJ5 (#69) |
| 23 | For web chat this plan replaces three rows of row 25 §0: #12 (no `MAX_STEPS`, no `MAX_MINUTES` for the `chat` profile), #8 (no "Let it work" button needed in chat; every message can become long work), #6 (no model conformance list). Agents keep row 25's rules. | Replace for chat | Yes — owner, 2026-11-19 |
| 24 | The router keeps what is not a judgement about effort: language, topic, and the direct paths for "make an image / a video / audio". Web search, depth and multi-step are the loop's. | Keep fast paths | Yes — owner, 2026-11-19 |
| 25 | The research engine and the task planner stay for Desktop, the API and Saved Tasks. In web chat they are not called when the loop is on. The citation check of the engine runs on a loop answer that cites web sources. | Keep, reuse check | Yes — owner, 2026-11-19 |

### Notes and long chats

| # | Decision | Default | Agree? |
| - | -------- | ------- | ------ |
| 26 | It works after 100 messages. Inside a run the transcript is compacted into notes before the model's window is full. The chat shows a short line: "Conversation summarized". | As written | Yes — owner |
| 27 | Earlier messages stay findable word for word: the loop has a tool that searches the whole chat. The summary is the map, not the only copy. | Tool | Yes — owner, 2026-11-25 |
| 28 | Files and pictures of the chat stay usable by ID for the whole chat. "Change the picture from earlier" works after any number of messages. | As written | Yes — owner |

### Questions to the person

| # | Decision | Default | Agree? |
| - | -------- | ------- | ------ |
| 29 | The AI asks when it needs something: a card with options A, B, C … and a free-text field, several questions after each other. | As written | Yes — owner |
| 30 | Up to four questions per card, up to five options each, one may be marked "recommended", "You decide" skips. It asks early, not after ten minutes of work. | As written | Yes — owner |
| 31 | **A question waits until it is answered.** No deadline: the run stays at "Needs you" until its person answers or presses "You decide". Nothing is charged while it waits. (Owner, 2026-12-09; the proposal was to go on after 24 hours.) | no deadline | ☑ |
| 32 | In a shared chat only the person whose message started the run can answer. Others see the card read-only. | Starter only | Yes — owner |

### Shared chats

| # | Decision | Default | Agree? |
| - | -------- | ------- | ------ |
| 33 | A chat can be shared so that others write in it — in plain chats and in projects. | As written | Yes — owner |
| 34 | It is the existing share (`BSHARES`, kind `conversation`) with a third level, "Can write" (`edit`). People and groups, not "everyone". "Can read" and "Can continue as a copy" stay. | Extend | Yes — owner, 2026-12-28: for one chat of a project at a time (#124), before a whole project can be shared (PJ20). A person or a group, never "everyone". The owner knows that whoever writes learns from the answers what the project's files and instructions say; they cannot change its files, notes or board. `PROJECTS.SHARING_ENABLED` stays off until the end of R3 |
| 35 | Who wrote what: every message stores its author. Other people's messages show an avatar with initials and the name. The answer shows "Reply to {name}". Avatar colours come from a fixed set of tokens that meet AA in both themes. | Avatar + name | ☐ |
| 36 | The AI answers every message. A message that starts with `@Name` of a member is for that person, and the AI stays quiet. | Always, except @member | Replaced by #141 (2026-11-29) |
| 37 | One run per chat. A new message from the same person steers the run. A message from someone else appears at once; its answer is queued and starts when the current run ends. | Queue | Yes — owner, 2026-12-28: one after the other. Both messages are seen at once; the second answer starts when the first is finished, and knows it. An answer that waits for its own person (a question, an approval) does not hold up the others |
| 38 | Each person pays for their own messages. | Sender pays | Yes — owner |
| 39 | The owner can pay instead: one amount for the chat. Only the others' usage counts against it, not the owner's. When it is used up, everyone pays for themselves again, automatically. The chat shows which mode is on and a bar. | As written | Yes — owner; replaced by #126, dropped by #160 (2026-12-01) |
| 40 | Members see the bar and a percentage. The amount is shown to the owner only. | Percent only | Falls away with #160 (2026-12-01) |
| 41 | Personal memories are neither used nor created in a shared chat. A shared plain chat has no memory at all. | Off | Yes — owner |
| 42 | Sharing a chat that already has messages shows a warning first: the others will see everything written so far. | Warn | Yes — owner |

### Apps in shared chats

| # | Decision | Default | Agree? |
| - | -------- | ------- | ------ |
| 43 | A member's own connected apps work in a shared chat and in a project chat as they do in any chat of theirs, with no switch to turn on first. Nobody else can forbid or switch them: not the owner of the chat, not the owner of the project, not another member. The app's owner can switch one of their own apps off for a chat, and the installation's admin keeps the switches that exist today for the whole installation. Changed 2026-12-08; first text: "Every connected app is off in a shared chat. A member switches each of their own apps on, per chat." #44 to #47 are what makes "on" safe and stay as written. | On | Yes — owner, 2026-12-08 |
| 44 | Only the app's owner can make the AI use it. "Tell me what is in Ben's Notion" does not work, whoever asks. Enforced in code: the tools of a turn are built from the sender's switches only. | As written | Yes — owner |
| 45 | Against instructions another member planted earlier: before an app is used in a shared chat, a check that sees only the sender's own message confirms that the sender asked for it. The app named in the message passes without a model call. Otherwise one small call decides, and "not sure" means no. | Sender-only check | Yes — owner, 2026-12-08 (it is the condition of #43: an app that is on without a switch is only used when the sender's own message asks for it) |
| 46 | A write through an app in a shared chat always asks the app's owner, even when "always allow" is on for that app. | Always ask | ☐ |
| 47 | An answer that used an app says so: "Contains data from {name}'s {app}". | Chip | Yes — owner |
| 48 | Narrower than on/off, second step: a sub-folder for WebDAV / Nextcloud, mail or calendar for Microsoft 365. A CalDAV connection is already one calendar. Dropbox cannot be read today (save only), so there is nothing to narrow. | v2 | ☐ |
| 49 | Notion: "Only these pages" — the member searches their Notion in the switch and picks pages; the chat can open those pages and their sub-pages and nothing else. Not "Followed pages". Needs the spike PJ18 first; until then Notion is on or off. Proposal 2026-11-26: PJ18 and PJ19 move to §9, on/off per app is enough for v1. | Later | ☐ |

### Project memory

| # | Decision | Default | Agree? |
| - | -------- | ------- | ------ |
| 50 | A project has its own memory. Every entry names the member it belongs to. | As written | Yes — owner |
| 51 | Entries come only from what a member wrote in the project. Personal memories are never copied in. | As written | Yes — owner |
| 52 | Conflicts are pointed out by the model ("…, but Cristian does not like green"). No rule list. A test corpus proves it (§6). | Model + corpus | Yes — owner |
| 53 | In a chat that is not shared, inside a project, the person chooses: "Project memory only" or "Project memory and my memories". | Choice | Yes — owner; replaced by #138 (2026-11-29) |
| 54 | The default of that choice. | Project memory only | Yes — owner, 2026-11-26; replaced by #138 (2026-11-29) |
| 55 | In a shared project a chat is private until its author shares it with the project. Private chats read the project memory and do not add to it. That holds for the owner's chats from before the first invitation too: none is shared by inviting somebody. | Private first | Yes — owner, 2026-12-30 |
| 56 | Everyone in the project sees the memory list. A member deletes their own entries; the owner any. The list is the shared notes of the board. | As written | Yes — owner, 2026-12-30 |

### Push

| # | Decision | Default | Agree? |
| - | -------- | ------- | ------ |
| 57 | Push on the phone when a long run is done and when it needs the person. Nothing in the browser. | As written | Yes — owner |
| 58 | "Long" means the run left the request (it used a tool) and the person is not looking at that chat. | As written | ☐ |
| 59 | Self-hosted servers reach the official app through a relay that Synaplan runs. The server signs a request, the relay holds the Apple and Google keys. | Relay | ☐ |
| 60 | A push carries no content: a kind ("done" / "needs you") and an opaque reference. The text on the lock screen is a fixed sentence. The app loads the rest from its own server after it is opened. | No content | ☐ |
| 61 | **Ask — dependency.** `@capacitor/push-notifications` in `synaplan-apps`, with the Apple push capability and Firebase for Android. A store release. | — | ☐ Ask |
| 62 | **Ask — new service.** The relay, in `synaplan-platform`. | — | ☐ Ask |

### Cross-cutting

| # | Decision | Default | Agree? |
| - | -------- | ------- | ------ |
| 63 | **Ask — schema.** New tables `BPROJECTS`, `BPROJECTMEMORIES`, `BCHATAPPGRANTS`, `BPUSHDEVICES`, and from 2026-11-26 `BPROJECTITEMS`, `BPROJECTITEMLOG`, `BPROJECTREMINDERS`, `BPROJECTWATCHES`, `BOUTGOINGMAILS`, and from the review `BPROJECTMEMBERFEEDS`, `BPROJECTSENDERS` (`03` §2.7–§2.12); new columns `BPROJECTS.BSTATUSTEXT`, `BPROJECTS.BSTATUSAT`, `BPROJECTS.BBUDGET`, `BPROJECTS.BMAILKEY`, `BPROJECTS.BMAINCHATID`; `BCHATS.BPROJECTID`, `BCHATS.BPROJECTSHARED`, `BCHATS.BMEMORYMODE`, `BMESSAGES.BAUTHORID`, `BRUNS.BNOTES`; `BRUNS.BKIND` gets the value `chat`; two switches in `BUSERDETAILS` (`03` §2). | — | `BPROJECTS`, `BCHATS.BPROJECTID/BPROJECTSHARED/BMEMORYMODE`: Yes — owner (PJ3); `BPROJECTS.BPINNEDAT` shipped with PJ4; `BRUNS.BKIND = chat` and `BRUNS.BNOTES`: Yes — owner, 2026-11-19, in AH8a's `BRUNS` migration; `BPROJECTITEMS` (with kind `note`), `BPROJECTITEMLOG` (with `BSTAGE`), `BPROJECTS.BTIMEZONE` and `BCURRENCY`: Yes — owner, 2026-11-27, lean for v1 (PJ30); `BPROJECTMEMORIES` not built (#122); `BMESSAGES.BAUTHORID`: Yes — owner, 2026-12-28 (PJ12); `BPROJECTMEMBERFEEDS`, with `BTOKENSEALED` and `BTIMEZONE` (#228, #230): Yes — owner, 2026-12-29 (PJ37); the rest ☐ Ask, each in its step |
| 64 | Four flags, all off: `LOOP.ENABLED`, `SHARED_CHATS.ENABLED`, `PROJECTS.ENABLED`, `PUSH.ENABLED`. Projects and shared chats are feature modules. Phases C, D, H and I add `PROJECTS.BOARD_ENABLED`, `PROJECTS.REMINDERS_ENABLED`, `PROJECTS.CALENDAR_FEED_ENABLED`, `PROJECTS.MAIL_ENABLED`, `PROJECTS.INBOX_ENABLED`, `PROJECTS.WATCHES_ENABLED` (`03` §11), all off. Since 2026-11-29: writing together exists in projects only (#124), so its flag is `PROJECTS.SHARING_ENABLED` and `SHARED_CHATS.ENABLED` is not built; mails as files have `FILES.MAIL_ENABLED` (#145); the export has `PROJECTS.EXPORT_ENABLED` (#152); the connectors add `PROJECTS.CALDAV_ENABLED` and `PROJECTS.OPENPROJECT_ENABLED`. Each flag turns on in its release (#135). | Off | ☐ |
| 65 | `LOOP.ENABLED` turns on for everyone only after the gate in §6 is green on the corpus of PJ1. | Gate first | Changed by #168 and #169 (2026-12-09) |
| 66 | Order: 0, then A and C in either order, B as soon as AU26 and AH8 are on `main`, then D, E, F. | As written | Yes — owner, 2026-11-19: after A comes AU26, then AH8a, AH8b, then PJ5. Replaced by #85 (2026-11-26) for everything after B |
| 67 | In a shared chat the Chat model is the sender's, and so is the cost (#160). | Sender's model | Yes — owner, 2026-12-28; a model the owner pinned comes first (#140, 2026-11-29) |
| 68 | How a `chat` run ends. A turn without a work list ends when the model answers without a tool. A run with open `update_plan` items or ledger values is ended by the loop: one required `finish`, checked against the work list (`03` §1.5.1). Resolves the conflict between `03` §3 and §1.5.1. Added 2026-12-29: since #4301 there is no `finish` call any more; the run ends as `03` §1.5.1 says. | Staged | Yes — owner, 2026-11-19 |
| 69 | AU26 and AH8 take their limits as profile input. `ToolLimits` keeps today's numbers as defaults; the `chat` profile sets no iteration cap, no deadline, no step and no minute budget. Their briefs say so (row 22 S4, row 25 `04_sprints.md`). AH8 is split: AH8a kernel and `BRUNS` extracted from the research engine, no consumer; AH8b research runs on it, no behaviour change. | Profile input; split | Yes — owner, 2026-11-19 |
| 70 | Until PJ6, a `chat` run checks the payer's monthly budget before every model call and ends cleanly when it is empty. `LOOP.ENABLED` stays 0 in every environment until PJ6 and PJ8 are merged. | Budget per call, flag off | Yes — owner, 2026-11-19 |
| 71 | A chat inside a project cannot get a "Can write" share until projects can be shared (PJ20). "Can read" stays possible. The share dialog says why in one sentence. | Not before PJ20 | Yes — owner, 2026-11-19; changed 2026-12-28: a chat of a project can get "Can write" from PJ12 on, behind `PROJECTS.SHARING_ENABLED` (#34) |
| 72 | When a member's account is deleted, their messages in other people's shared chats stay as rows, but the text becomes "Message deleted" and the name a neutral label. The AI's answers stay. | Replace text | Yes — owner, 2026-11-19. An answer still being written goes: #226 |
| 73 | `PROJECTS.ENABLED` turns on with PJ28, together with the other flags, not in its own step. | With PJ28 | Yes — owner, 2026-11-19; replaced by #135 (2026-11-29): it turns on with PJ53 |


### The project board (2026-11-26)

Owner session of 2026-11-26 on the boss's whiteboard ("Syna Projects": DIY
kitchen, buying a flat; dates with reminders, to-dos, files, memory,
research, communication and interfaces, agents and alerts, models) and the
mockup. "Yes" rows quote what the owner said in that session.

| # | Decision | Default | Agree? |
| - | -------- | ------- | ------ |
| 74 | A project has its own state: tasks, dates, decisions, waiting on (who owes us what) and costs. Each item has a status, a date or due date where it applies, a person, and a link to the message, mail or file it came from. | As written | Yes — owner, 2026-11-26 |
| 75 | The AI writes items from the person's own messages directly, with "Undo" under the message. Items from a forwarded mail, a file or a watch are only proposed ("Zum Bestätigen") and need a yes. The AI never ticks a task off silently; it proposes it. | Write own, propose the rest | Yes — owner, 2026-11-26 |
| 76 | Built for every kind of project, not for one niche: the same items fit a kitchen, a flat purchase, a PHP upgrade or a client project. No templates (#2 stays); when a project is created the AI asks two or three questions and writes the first plan. | General core | Yes — owner, 2026-11-26 |
| 77 | The project page is chat and board side by side: the chat on the left, about 40 % and at least 420 px, the board on the right. A divider can be dragged, either side can be hidden, and the choice is remembered per person. No free layout and no switch to swap the sides. | As written | Yes — owner, 2026-11-26 |
| 78 | A new project shows only the chat, full width. The board slides in with the first item. On the phone chat and board are two tabs, the chat first; a new project has no tabs. | As written | Yes — owner, 2026-11-26; changed by #137 (2026-11-29): the tabs are always there, and on the phone the chat is the first tab |
| 79 | The board is calm. Four tabs: Overview, Tasks, Dates, Files, and "More" (Costs, Watching for you, Decisions, Waiting on others, What I remember, Chats, People and settings). The overview starts with a written status of two or three sentences and one line "As of today, 14:05. 4 of 11 steps done.", then the cards "To confirm", Tasks, Dates, Watching, Costs; Decisions, Waiting on and Remembered sit behind "Show more". A card appears only when it has content. Everyday words, no product words (`02` §4). | As the mockup | Yes — owner, 2026-11-26; the tabs changed by #137 (2026-11-29), the overview stays |
| 80 | The board is fixed building blocks that the AI fills with data. The AI never writes HTML or UI. What does not fit a block becomes a document in the project (a comparison table, a checklist). | Fixed blocks | Yes — owner, 2026-11-26 |
| 81 | A proposed date has three answers: "Add", "Doesn't work" and "Ignore". "Doesn't work" opens a mail that declines or proposes other times; a confirmed date can be moved the same way. "Follow up" on a waiting item opens a reminder mail. | As written | Yes — owner, 2026-11-26 |
| 82 | Every outgoing mail is shown first: from, to, subject and an editable text, with variants (decline / other times). It is sent only when the person clicks "Send". No agent, watch or run sends a mail on its own. | Preview and click | Yes — owner, 2026-11-26 |
| 83 | Who sends: with a connected mailbox the mail goes out from the person's own address and lies in their sent mails (Microsoft 365 today, `M365MailSender`). Without one, the same preview offers "Copy text" and "Open in mail app". Synaplan never sends in the person's name from a Synaplan address. A recipient whose address is unknown (the date came from the chat, not from a mail) is asked for first. | Own mailbox, else template | ☐ — narrowed by #104 |
| 84 | Channels: push and e-mail first; push moves forward into phase D. WhatsApp and Telegram come later as extra channels (Meta's rules for AI assistants on the business API, no bot in existing groups, paid templates outside 24 hours; `01` §2.6). | Push and mail first | Yes — owner, 2026-11-26 |
| 85 | Order after B: C board, D remind and write back (with push), E shared chats, F shared projects, G into the project, H watches, I rollout. | As written | Yes — owner, 2026-11-26 |
| 86 | No model picker per project. Whoever triggers a turn uses their own Chat model and pays (#38, #67). Vision, image and sound models are tools the loop calls. A project default model is not planned. | None | Yes — owner, 2026-11-26; changed by #140 (2026-11-29): the owner can pin one model |
| 87 | Nothing is bought automatically. A watch says "Oven at 439 €, here is the link". | Alert and link | ☐ |
| 88 | Project dates are written into the person's calendar (Outlook, CalDAV) and stay linked; moving them in the project updates the calendar entry. The calendar is read only to warn about a clash ("You already have something on Monday at 10"); it is never shown in the project. | Write and link, read for clashes | ☐ — replaced by #103 (proposal) |
| 89 | Reminders: the evening before a date at 19:00, a weekly overview on Monday at 08:00, and one notice the day after something became overdue. Push when the app has it, e-mail otherwise. Each switch is per project in "People and settings". | As written | ☐ |
| 90 | Watches have one fixed frame (what is watched as one sentence, when it reports, last checked with sources, history, pause, stop) and a value the AI picks from five kinds: number with a threshold, version or text, new entries, yes / no, page changed. A check is cheap; the model is called only when something changed. A check that fails says "Could not check" with the reason. | As written | ☐ — narrowed by #106 |
| 91 | "Forward mails to this project": every project gets an address made from the person's existing smart address and a project keyword (`smart+kueche-3f@…`, `SmartEmailHelper`). A forwarded mail becomes a file and proposals; it is not a mailbox and sends nothing. Only mails from the project's members are accepted. | Keyword address | ☐ — with #105 |
| 92 | Project memory and search work in a project of one person, before projects can be shared: "What I remember" lists the entries, each can be corrected or deleted; one search finds a word in all chats of the project. PJ21 and PJ22 move from F into C. | Move into C | ☐ |
| 93 | Every project has a main chat that the page opens; other chats are reachable through the switcher in the chat header and "More → Chats". | Main chat | ☐ |
| 94 | A member of a shared project sees "Since you were here" on top of the overview: what changed, who did it. | As written | ☐ |
| 95 | The written status is refreshed when an item changes and once in the morning of a day on which the project has open items, so the time words stay true. One call of the memory model of whoever made the last change (#109), counted to them; the morning call to the owner. Time words are computed by the client, not written by the model (`03` §14). | On change and daily | ☐ (changed by the review, 2026-11-26) |

### Review of the reshaped plan (2026-11-26)

A read of the plan, the mockup and the code after #3283. The rows below are
proposals; each names the row or step it changes. Rows that change an owner
"Yes" (#74, #79, #84, #85) need the owner's tick before a step builds them.
The rest of this plan already follows these rows.

| # | Decision | Default | Agree? |
| - | -------- | ------- | ------ |
| 96 | **The board does not depend on the loop.** Items are extracted after every answer in a project chat by one unit on `async_ai_low`, with structured output, in the same call that extracts project memory (#98). It runs for every Chat model, for turns with files, and with `LOOP.ENABLED` off. Reason: `ChatLoopGate` keeps turns with files, "Again", agents and models that do not call tools while streaming on today's path, so a dropped PDF or a person on Gemini or Ollama would never fill the board. The line "Added: … · Undo" arrives by event a few seconds after the answer. The loop keeps one board tool, `project_plan`, for the first plan and "make a plan for …". Phase C starts after PJ29, not after PJ11. | Extract after the answer | Yes — owner, 2026-11-27, as `05` and #120–#130 read it; on 2026-12-30 also for what is on the board already: from the first invitation on, items, notes and files that came from the owner's private chats are the owner's alone. The invite dialog gets a tick box "Share my chats so far too", off by default |
| 97 | **Four kinds instead of five:** task, date, decision, cost. "Waiting on others" is a view: open tasks whose assignee is another member or an outside contact, with the date since when. An item can belong to another item (`BPARENTID`: the task "Have the kitchen measured" to the date "Measuring"); tasks of a plan have an order (`BSORT`); a cost can be an estimate (`BESTIMATED`). A decision with state `open` is an open question. Changes #74 (owner) and `03` §2.8. | Four kinds | ☐ Owner (changes #74) |
| 98 | **One statement, one place.** Project memory holds facts and preferences ("The niche is 560 × 590 mm", "Ben does not like green"); the board holds choices and work ("No green fronts"). The one extraction call of #96 decides where a statement goes and never writes it to both. | Memory or board | Yes — owner, 2026-11-27, as `05` and #120–#130 read it |
| 99 | **Items from a private chat stay private.** In a shared project, an item that came from a member's private chat is seen only by that member until the chat is shared with the project or the member shares the item ("Show to everyone" in its menu). Replaces the last bullet of `03` §13 ("visible to all members"). | Private first, like #55 | Yes — owner, 2026-11-27, as `05` and #120–#130 read it |
| 100 | **Add by hand.** Tasks and Dates have one quick-add line on top ("Add a task …"); what is typed goes through the same extraction (date, person) and lands as `open` with source `manual`. The board still needs no upkeep; it only allows it. Changes the mockup's "Neu anlegen geht im Chat". | Quick-add line | Yes — owner, 2026-11-27, as `05` and #120–#130 read it |
| 101 | **Personal memories are chosen per chat** (#53, #54), in the composer menu. The switch "Meine persönlichen Erinnerungen in diesem Projekt nutzen" under "People and settings" in the mockup goes; that section shows one line that points to the composer. | Per chat, as #53 | Yes — owner, 2026-11-27, as `05` and #120–#130 read it; replaced by #138 (2026-11-29) |
| 102 | **Fewer places on the board.** Tabs: Overview, Tasks, Dates, Files. "More" holds only Chats, What I remember, People and settings. Costs, Decisions, Waiting on others and Watching for you are cards on the overview; "All" on a card opens its full list in the board, not a tab. Changes #79 (owner). | 4 tabs + 3 in More | Replaced by #137 (2026-11-29): six tabs, no "More"; the cards on the overview stay |
| 103 | **Calendar as a subscription.** Every member gets a private calendar address per project (`webcal://…/projects/feed/{token}.ics`, read-only, can be renewed and switched off). Google, Apple and Outlook show the project's dates and keep them current by themselves. No OAuth, no write access to anyone's calendar, no drift when an entry is moved in the calendar, no question whose calendar a shared date goes to. Writing into Outlook or CalDAV and reading for clashes move to §9. Replaces #88. | Subscription | Yes — owner, 2026-11-27, as `05` and #120–#130 read it |
| 104 | **Mail out: copy and mail app first.** Every mail preview offers "Copy text" and "Open in mail app" (`mailto:` with subject and body); "Send" from the person's own mailbox is an extra where a Microsoft 365 connection with `Mail.Send` exists. The private persona (GMX, Gmail) has no such connection, so the copy path is the main path and must be complete on its own. Narrows #83. | Copy first, Send where possible | Yes — owner, 2026-11-27, as `05` and #120–#130 read it |
| 105 | **Forwarded mail must be authentic.** A mail to a project's address is accepted only when its `From` is a member's address and that domain's DMARC check passes (SPF or DKIM aligned). A member can add further own sender addresses, each confirmed by a link mailed to it. Anything else is dropped and audited. Extends #91. | DMARC pass + confirmed addresses | Yes — owner, 2026-11-27, as `05` and #120–#130 read it |
| 106 | **Watches v1: version and page only.** `version` (release feeds, GitHub, Packagist, npm) and `page` (today's `UrlWatch`) ship. Prices across shops (`number`) and new classified ads (`entries`) move to §9: shops block automated reads, prices load by script, and classified sites forbid scraping in their terms; such a watch would mostly say "Could not check". `yesno` comes with `number`. A watch extends `UrlWatch` and the Saved Tasks tick; no third scheduler. Narrows #90. | Two kinds | Yes — owner, 2026-11-27, as `05` and #120–#130 read it |
| 107 | **Order after B.** C board → D remind and write back without a new service (e-mail reminders, the calendar subscription, the mail preview) → E shared chats → F shared projects → G push → H into the project → I watches → J rollout. Push leaves D because it needs a store release and a relay and nothing in C, D or E needs it (e-mail stands in). Sharing comes before push because the board is worth most with a second person (the mockup's "after two weeks" needs F). Changes #85 and the phase named in #84 (owner). | As written | ☐ Owner (changes #84, #85) |
| 108 | **A project turn has its own cost gate.** The board adds to every project turn: the open items block (at most 40 items and 2,000 tokens), the extraction call and the status call. G20 (§6) bounds it. | G20 | Yes — owner, 2026-11-27, as `05` and #120–#130 read it |
| 109 | **Small model for the side calls.** Extraction (#96) and the status (#95) use the person's memory model (`ModelConfigService::getMemoryModelConfig()`), as memory extraction does today, not the Chat model. #86 is about the answer; these are not answers. | Memory model | Yes — owner, 2026-11-27, as `05` and #120–#130 read it |
| 110 | **A second case before PJ32.** The mockup gets a second project of another kind (a PHP upgrade or a client project) before PJ32 builds the page, to prove that the fixed blocks fit more than a kitchen (#76). | Second mockup | Decided by #131 (learning something) |
| 111 | **Whom C is for first.** Households (Ana: GMX or Gmail, phone first) or teams and businesses (Microsoft 365, Nextcloud, desktop first). It decides the examples, the mail path of #104 and whether Gmail sending moves up from §9. | — | Answered by #128 |

### Hands-on comparison with ChatGPT and Claude (2026-11-26)

The same kitchen project (offer, measurements, a phone call, an oven search,
a research question, a reminder) was run in ChatGPT Projects and in Claude
Projects. Findings are in `01` §2.7. ChatGPT keeps no project state: every
answer builds a new checklist, and a new chat learns the state only after
about ten minutes. Claude keeps one status document in the project, writes
it only after asking, updates it in place, and every new chat reads it at
once. Neither puts generated files into the project, and neither has a
board or a group chat in a project. The rows below are proposals; each
names the row it changes.

| # | Decision | Default | Agree? |
| - | -------- | ------- | ------ |
| 112 | **Update, never append.** The extraction of #96 first matches a statement against the open items. News about an item that exists (moved date, new price, done) changes that item and its history; it never adds a second one. A plan from `project_plan` replaces the open tasks of the plan it continues. Reason: ChatGPT built a new checklist with every answer (31, then 39 items) and the old ones went stale. Extends #96 and G14. | Match first | Yes — owner, 2026-11-27, as `05` and #120–#130 read it |
| 113 | **Recommended is not decided.** What the AI suggests (an oven, a date, a budget split) is never written as `decided` or `done`. It becomes an item only when a person says it or confirms it ("Add" on the offer, or "yes" in the chat). Both products kept recommendation and decision apart, and Claude asked before every write. Narrows #96. | Confirm before write | Yes — owner, 2026-11-27, as `05` and #120–#130 read it |
| 114 | **The answer claims only what was written.** The answer never says "added to the board" or "noted"; the "Added: … · Undo" line of #96 is the only receipt, and it lists what the extraction really wrote. If the extraction fails, the line says so. Reason: the extraction runs after the answer, so the answer cannot know. | Receipt only | Yes — owner, 2026-11-27, as `05` and #120–#130 read it |
| 115 | **Every chat knows the board at once.** The open items block (#108) is built at the start of every project turn from the board, not from a chat index. A new chat sees an item written a few seconds earlier. Gate G23. | Read at turn start | Yes — owner, 2026-11-27, as `05` and #120–#130 read it |
| 116 | **What a project makes stays in the project.** A file the AI makes in a project chat (sheet, document, research report, picture) lands in the project's Files and is a source for later chats. A research result goes through the extraction of #96 like an answer, so its dates, costs and tasks reach the board as offers. Both products put such files into a global gallery outside the project. | Project files | Yes — owner, 2026-11-27, as `05` and #120–#130 read it |
| 117 | **A reminder is a project item with a confirmed time.** "Remind me on 2 December" offers a date item with the time and the person's time zone said back ("2 Dec, 18:00, Berlin · Add"); nothing is scheduled before "Add". ChatGPT scheduled a task at 08:00 on one click without asking, Claude at 18:00 without saying why. Reminders and watches belong to the project and are listed on its board, not only in a global list. Extends #81 and G16. | Offer, then add | Yes — owner, 2026-11-27, as `05` and #120–#130 read it |
| 118 | **A watch reports only when something is worth telling.** A check that finds nothing new sends nothing; "Last checked" on the board shows it ran. Claude's scheduled tasks offer exactly this switch. Extends #106. | Quiet when unchanged | Yes — owner, 2026-11-27, as `05` and #120–#130 read it |
| 119 | **First cut for one person.** Ship C and D without the calendar subscription (board, e-mail reminders, mail preview) before deciding on E–I. Shared chats (E), push (G), forwarded mail (#91, #105) and the calendar subscription (#103) wait until C and D have real use. Neither product has a board or a group chat in a project, so the board is the bet to test first. Changes #107 (owner). | C and D first | Refined by #130 (v1 is C only) |

### Discussion of the plan (2026-11-27)

The owner went through an outside review of the plan and the mockup, point
by point. The rows below are what the owner decided.
[`05_v1_spec.md`](./05_v1_spec.md) spells them out; `02`–`04` follow in the
step that builds each part.

| # | Decision | Default | Agree? |
| - | -------- | ------- | ------ |
| 120 | **Three stages for writing to the board.** (1) Written at once with "Undo": what the person says plainly as a fact or a commitment, or a yes to a proposal. (2) Proposed in the chat with one tap: what the AI derives or suggests, what the person hedges, the first plan. (3) "To confirm": everything from a mail, a file or a watch. A decision, closing an item and an estimated cost are never stage 1. Replaces #75 and #113 with one rule (`05` §3). | Three stages | Yes — owner, 2026-11-27 |
| 121 | **A proposal stays visible until someone decides.** It shows under the message and under "To confirm" (one item, two places), never expires, and "Reject all" clears one source. Only `open` and `done` items go into the open items block of a turn; a `proposed` item is never given to the model as a fact. Extends #115. | Visible until decided | Yes — owner, 2026-11-27 |
| 122 | **One store for board and memory.** `BPROJECTITEMS` gets a fifth kind, `note` (facts and preferences); `BPROJECTMEMORIES` is not built; PJ21 falls away; PJ22 becomes the notes list and the memory choice per chat. Notes get their own budget in a turn. #51, #53, #54 stay. Changes #50, #97 and #98 (`05` §4). | One store | Yes — owner, 2026-11-27 |
| 123 | "Remembered" stays behind "Show more" on the overview; no own tab. | As the mockup | Yes — owner, 2026-11-27; changed by #139 (2026-11-29, ☐): the notes are under AI → Memory |
| 124 | **Writing together only in projects.** Plain chats keep "Can read" and "Can continue as a copy". "Can write" in a plain chat may come later. Changes #33. | Projects only | Yes — owner, 2026-11-27 |
| 125 | **Apps when sharing starts:** off in the shared chats of a project, on in a member's private chats inside a shared project. Apps in shared chats with the per-person switches of #43–#46 follow after the first sharing step; the owner wants them then. | Off in shared chats first | Yes — owner, 2026-11-27 |
| 126 | **Project budget.** The creator sets an amount per month for the members of a project; the creator's own use never counts; when it is used up, a member's messages draw on their own budget automatically; a member without a budget gets one sentence that names who can raise it. Per project, not per chat. Replaces #39; #40 stays. | Per project, monthly | Yes — owner, 2026-11-27; dropped by #160 (2026-12-01): everyone uses their own budget |
| 127 | **The partner first.** The common case is a member who chats along. ~~A guest link without an account comes later.~~ No guest link (#161). | Member first | Yes — owner, 2026-11-27; guest link dropped by #161 (2026-12-01) |
| 128 | **General, for every purpose.** Projects are not built for one audience or one kind of project: a kitchen, tuning a car, learning something, a client project. The core works without any setup and without any connection, for one person and a small group. Connections for companies (cloud storage as sources, Jira or Asana through MCP, finer roles, a model restriction per project) are an optional layer after it, never a precondition. Answers #111; reworded 2026-11-27 (first text: "Households first"). | General core, connections later | Yes — owner, 2026-11-27 |
| 129 | **How v1 is judged.** Undo rate of stage-1 items below 10 %, accept rate of proposals above 60 %, projects still used in week 3 clearly more often with board than without, G20. Counted on the server without content: `BPROJECTITEMLOG` gets `accepted`, `rejected`, `undone` and `BSTAGE`; one counter for "board opened"; the board flag on for part of the people who use projects. Team use first, then a beta (`05` §6). | As written | Yes — owner, 2026-11-27 |
| 131 | **The second mockup case is "learning something".** It is the case furthest from the kitchen: hardly any dates or costs, a lot of progress, material, notes and open questions. The mockup shows whether the board is still worth a look when cards stay empty (#79), whether progress fits ordered tasks (`BSORT`), and whether the status text reads well ("3 of 12 chapters"). Decides #110. | Learning | Yes — owner, 2026-11-27 |
| 132 | **The board corpus is spread wide.** The 40 turns of G14 come from five kinds of project, eight each: a kitchen renovation, tuning a car, learning something (a language to B1), a client project, a move. If the core fails one of them, it is not general, and that shows before PJ31 is built. | Five spread cases | Yes — owner, 2026-11-27 |
| 130 | **Order.** v1 = phase C for one person, measured → sharing with the partner → phase D (reminders, mail preview, calendar subscription) → apps in shared chats, push, forwarded mail and watches, each decided on the numbers of #129. Refines #107 and #119. | As written | Yes — owner, 2026-11-27; refined by #135 and #136 (2026-11-29): R1 Collect comes before it, and each release turns its own flags on |

### Direction of 2026-11-29

The boss, whose whiteboard started the reshape of 2026-11-26, read the plan
and described the product. "Yes — boss" marks what he wrote or clicked that
day; "(click)" is an answer to one of six questions put to him with a
recommendation. ☐ rows are this plan's proposal for everything he left
open. [`06_release_plan.md`](./06_release_plan.md) spells the rows out and
wins where `00`–`05` differ. Research behind them: `01` §1.14 and §2.8.

| # | Decision | Default | Agree? |
| - | -------- | ------- | ------ |
| 133 | **What a project is.** An easy place to research and manage one undertaking: buying and renovating a flat, a sales demo with film clips and generated pages, buying a company, a 50th birthday with 120 guests. These four are the reference projects every release is walked on. It is not a project-management suite: no Gantt chart, no sprints, no time tracking. | As written | The purpose and the four cases: Yes — boss, 2026-11-29. No Gantt chart, sprints or time tracking: ☐ |
| 134 | **Open standards only** for exchanging data in this track: iCalendar files and feeds, CalDAV, WebDAV, CSV, JSON, HTML, and the documented REST interfaces of open source products. This track builds no connector to a closed product; those stay reachable through a person's own MCP connection (#128) and through roadmap rows 39 and 40. Whatever is added is open source and runs on Kubernetes, on Docker and on bare metal. | As written | Yes — boss, 2026-11-29 |
| 135 | **Releases instead of one rollout.** R1 Collect, R2 Plan, R3 Together, then a final set of steps that each ship alone (`06` §2). Each release turns its own flags on by migration, in its own step, after its gate. Replaces #73 and phase J as "all flags at once". Reminders and mail (phase D) become the first block of the final set. | As `06` §2 | Three to four releases, quick and often: Yes — boss, 2026-11-29. The cut of `06` §2 beyond R1: ☐ |
| 136 | **R1 first.** The research place for one person (files of every kind, groups, chats, the memory wall) ships before the board. The board for one person, `05`'s v1, is R2. Refines #130. | R1 before the board | Yes — boss, 2026-11-29 (click) |
| 137 | **The page.** Two panes as in #77: the chat on the left, the work on the right. The right side groups its functions in one strip of tabs: Overview · Tasks · Calendar · Files · People · AI. No "More" menu. The tabs are always there; a new project opens on Files. On a phone the chat is the first tab. Changes #78, #79, #102 and #123. | Six tabs | Two panes, with tabs that group the functions: Yes — boss, 2026-11-29 ("Like A, but we could work with tabs for better grouping of functionality", A being chat left and tabs right). The six tabs and what each holds (`06` §4): Yes — owner, 2026-12-07, after the walk of the mockup of PJ54 ("Ja, Tabs so freigegeben") |
| 138 | **No personal memories in a project.** A project chat never reads and never writes personal memories and takes no part in the digests or in the "other chat" tail. What is said in a project stays there, also after the chat is moved out. No switch. Replaces #53, #54 and #101; the choice of PJ22 falls away; `BCHATS.BMEMORYMODE` stays unused. Today personal memories are read and written in project chats (`01` §1.14). | Never | Yes — boss, 2026-11-29 (click: never, no switch) |
| 139 | **A project's memory can be seen and changed.** It is the notes of #122, under AI → Memory. Every note names who said it and where, and a person can add, correct and delete notes by hand. Changes #123. | Under AI | Yes — owner, 2026-12-17 |
| 140 | **Which model answers.** Each person's own Chat model, as #86 has it. The project's owner can pin one model for everyone, for example a local model for a confidential project. A pinned model answers every member's message and a request cannot override it. A member whose group may not use that model (`MODELS.ALLOWED`) gets one sentence instead of an answer. Side calls stay on each member's small model (#109). Changes #67 and #86. | Own model; the owner can pin one | Yes — boss, 2026-11-29 (click); the details ☐ |
| 141 | **When the AI answers.** Alone in a project chat: always. In a chat that other members write in: only when the message names the AI (`@AI` and its forms, `03` §24) or replies to one of its answers. It reads every message either way and keeps tasks, dates and notes from it (#96). Replaces #36. | When asked | Yes — boss, 2026-11-29 (click) |
| 142 | **One AI per project until R3 is out.** Several AI participants addressed by name (an agent as a member) come later. | One | ☐ |
| 143 | **The outside project tool.** Synaplan's own board is the store and works without setup (#128 stays). The final set adds connectors: CalDAV first (Vikunja, Nextcloud, OX App Suite and every CalDAV server), OpenProject second (REST API v3). Vikunja can ship as an optional companion next to Synaplan. No outside tool is ever needed (`01` §2.8). | Own board; CalDAV; OpenProject | Yes — boss, 2026-11-29 (click) |
| 144 | **The group chat is Synaplan's own.** It runs on the realtime service that is already deployed. This track bundles no chat server and builds no Slack or Teams connector (roadmap row 39 has those). A bridge to Matrix is Later. | Own chat | ☐ |
| 145 | **Mails are files.** `.eml` and `.msg` are accepted wherever files are, behind a flag of their own (`FILES.MAIL_ENABLED`) that turns on with R1. A mail becomes one file with its headers and text, and each attachment a file of its own. A mail's HTML is never shown and nothing is loaded from the internet for it. Dragging a mail straight out of a mail program works only where the program hands the browser a file (classic Outlook, `01` §2.8); otherwise one sentence says what to do. Forwarding (PJ40) and the Outlook add-in (PJ71) are the other doors. | As written | Yes — owner, 2026-11-30 |
| 146 | **Files sort themselves.** Every project file has one group. The AI picks an existing group or names a new one from what is in the file, and writes one line of what it read. It is written at once, with Undo. A person can move a file and rename a group; the AI never changes a group a person set. Groups are flat. Pictures, films and recordings are read on their own, one after another in the background. The person's budget and rate limit are the only brake: what is left when they run out waits as "Not read yet" with "Read now"; nothing is read without being paid for and nothing spins on "Reading…" forever. A project holds up to 500 files (`PROJECTS.MAX_SOURCES`, 50 today). | As written | Yes — owner, 2026-11-30; media reading changed by the owner, 2026-12-02 |
| 147 | **What a project chat drops or makes belongs to the project.** A file attached in a project chat and a file the AI makes there are project files. Confirms #116 and moves it into R1. | As written | Yes — owner, 2026-11-30 |
| 148 | **Photos.** Grouped by what they show and ordered by the day they were taken (R1); by place, from the picture's own position and an offline list of place names (Final). **People on photos:** a person sorts them by hand into groups of their own ("Family", "Friends", "Service"), several photos at once. Recognising faces is not planned: it makes biometric data of people who never agreed (GDPR Art. 9). If it is ever wanted: opt-in, a local model only, after a legal check. | No face recognition | ☐ Ask |
| 149 | **Ask — schema.** R1: `BPROJECTFILES` (`03` §20). R2: `BPROJECTITEMS.BSOURCEUID` and `BSOURCEOCCURRENCE` (`03` §21). R3: `BPROJECTS.BMODELID` and the columns of #63 for authors and private chats. Final: `BPROJECTS.BARCHIVEDAT`, `BPROJECTLINKS`, `BPROJECTCONTACTS`. Each in its step. `BCHATALLOWANCES` and `BPROJECTBUDGETS` are not built (#160). | — | R1 (`BPROJECTFILES`): Yes — owner, 2026-11-30. R2: Yes, with two columns more, `BSOURCEVERSION` and `BPLACE` — owner, 2026-12-28 (#221). R3, authors (`BMESSAGES.BAUTHORID`): Yes — owner, 2026-12-28. The rest of R3, Final: ☐ Ask |
| 150 | **Ask — dependency.** `sabre/vobject` (BSD-3-Clause) to read and write iCalendar and vCard, from PJ56 on. `sabre/dav` only if the spike PJ65 picks the server side. | — | `sabre/vobject`: Yes — owner, 2026-12-28, and `johngrogg/ics-parser` (MIT) for the tests only, as the independent parser of G35. `sabre/dav`: ☐ Ask |
| 151 | **Dates in open formats, step by step.** R2: the subscription of #103, a date as an `.ics` file, and dates read from an `.ics` file or from the invitation inside a mail, always as proposals. A task with a due day is in the subscription as an all-day entry. Final: CalDAV both ways, and invitations with replies. Extends #103. | As written | Yes for the files: always as proposals — owner, 2026-12-28. Yes for the subscription — owner, 2026-12-29 (#228–#231). The final set: ☐ |
| 152 | **Take it with you.** From R2 on a project exports as one ZIP: the files in their groups, `tasks.csv`, `dates.ics`, `notes.md`, `project.json`, the chats as Markdown. | ☑ **As written** (owner, 2026-12-28), with these answers. 1) Stored links and texts come along as `.md`, `project.json` also holds proposed and dropped items, `costs.csv` and `decisions.csv` are written when there are some; Google's Open Knowledge Format is left out. 2) **No size limit by default**; an operator may set `PROJECTS.EXPORT_MAX_MB`, and above it the person takes the files group by group. 3) `maennchen/zipstream-php` becomes a direct dependency. 4) The export runs in the pool for long answers, one at a time per person; all exports together take at most a quarter of its places per server, and at least one (added 2026-12-28, so that slow downloads of many people leave the chat answers their places). 5) Where the administrator turned the export of chats off, the ZIP has no chats and the app says so. 6) CSV with English column names, a comma and a UTF-8 BOM. 7) "Export" stands in the project's menu in the sidebar and as an icon on top of the project page. 8) **The phone app has it too** (the proposal was to leave it out there): the system writes the file to the phone, never through the app's memory. 9) `dates.ics` also holds the open tasks that have a due day, each as an all-day entry, as the subscription of #151 has them (owner, 2026-12-29). | ☑ |
| 153 | **Gates are tests.** Every release gate is a test or a corpus run in the repository, with a number (`06` §6). A flag flips only in the step that pastes the green run into `STATUS.md`. A corpus and its gold files are created in the step that needs them; once merged, they and the thresholds change only in a pull request of their own. | As written | Hard gates: Yes — boss, 2026-11-29 ("be brutal in testing gates"). The gates of `06` §6: ☐ |
| 154 | **Built by coding agents.** One step is one agent session, one branch and one pull request, with a step card that names what to read, the tests to write first, where code may change and when to stop (`06` §7). A step that touches who may see what, money, or what leaves the server gets a second agent pass that tries to break it. | As written | Agents write it: Yes — boss, 2026-11-29 ("we will vibe code the plan"). The rules of `06` §7: ☐ |
| 155 | **Ask — dependency, development only.** Mutation testing (Infection) on the rule classes under `Service/Project/`, with a floor of 80 %, run before a release's flag flips. Reason: a test written by an agent can pass without checking anything; a mutation run shows whether a wrong line would be noticed. | — | ☐ Ask |
| 156 | **Projects for other programs.** A project's tasks, dates and files can be read and written through the documented REST interface with an API key and through Synaplan's own MCP server. Later; it needs the roles of R3. | Later | ☐ |
| 157 | **Lane B runs beside the releases.** The chat that works as long as it needs (PJ7c, PJ8–PJ11) ships when G1–G7 are green. No release waits for it; the first plan of PJ33 works without it (owner, 2026-11-27). | As written | Replaced by #164 (2026-12-09): PJ53 waits for the loop |
| 158 | **The reference projects feed the checks.** The mockup of PJ54 shows the flat and the sales demo; the sales demo takes the part #131 gave to "learning something": hardly any dates or costs. The board corpus keeps its five kinds (#132) and gains two, a party with guests and buying a company, eight turns each, 56 in all. | As written | Yes — owner, 2026-12-18 (click: 56 turns) |
| 159 | **Feedback stops at the wall.** "Not correct" and a positive example are stored with the person's own memories and loaded into every turn. A project chat loads none, a message written in a project takes none (the API answers 409), and the action is not shown there. Extends #138 to the feedback path, which `03` §19 did not name. | The wall also holds for feedback | Yes — owner, 2026-11-30 (click) |
| 160 | **Everyone pays for their own use.** In a shared chat and in a shared project every member's messages, runs and watches draw on that member's own budget, always. Nobody sets an amount for others: no amount per chat (#39), no budget for the members of a project (#126), no bar for it (#40). A member whose budget is used up gets today's sentence (`COST_BUDGET_EXCEEDED`), inside a run the wrap-up `budget_used`. PJ14, PJ15 and PJ61 fall away, and with them G11, G41, `BCHATALLOWANCES` and `BPROJECTBUDGETS`. | Sender pays | Yes — owner, 2026-12-01 |
| 161 | **No guest link.** Only a person with an account is invited into a project. Nobody joins a project, sees its board or ticks its tasks through a link without an account. A contact without an account (PJ72) stays a row on the Contacts tab and is reached by mail. Drops the guest link of #127. | As written | Yes — owner, 2026-12-01 |
| 162 | **Two roles in a project, no levels.** The owner and members. An invited person is a member at once and can do everything in the project: read, write in its chats, add sources. There is no "Can view" and no "Can write" on a project. A member manages their own sources; the owner manages every source, the members, the instructions, and deletes the project. A member can leave on their own. **Changed on 2026-12-30:** a member's files leave the project with them at once and **stay in the member's own Files library**; they count on the member's storage from the start. As written on 2026-12-02: a member who leaves or is removed takes their sources with them: every file of the project with `BADDEDBY` = that member (uploads, links, notes, mails and their attachments, files from their chats) is deleted from the project, after a confirmation that says so, like their memory entries. Their messages stay (`03` §6.6). Shares of a single chat keep their levels (#34, #124). Replaces the table of `03` §7. | As written | Yes — owner, 2026-12-02; the files on 2026-12-30 |
| 163 | **A page or a folder of a connected app is a project source.** "Add source" offers the person's connected apps next to files, links and text. Nothing has to be said in a chat. Notion: the dialog shows the pages the person viewed last and their favorites at once, a search field finds the others, and a pasted link works; each chosen page becomes a project file and is kept current by the page watch that exists (`NotionWatch`, PJ75). Nextcloud, OpenCloud, ownCloud: a folder or a file, on the watched folders of roadmap row 9 (PJ70). Any other MCP server: only where it lists its documents as MCP resources, later (§9); otherwise it stays a tool of the chat. The copy belongs to the project: in a shared project every member reads it, and the dialog says so before the source is added. It is refreshed with the account of the person who added it; when that person leaves or disconnects the app, the copy stays and is marked as no longer refreshed. After the switch-on of projects. Open: whether a Notion page as a source fits #134 is the boss's word. | As written | Yes — owner, 2026-12-08 |
| 164 | **The loop comes before projects are switched on.** Lane B (PJ8–PJ11 and PJ76–PJ79) is built first; PJ53 waits for it. Finding 5 of the G33 walk (short sources lose to long ones, a file the search did not return is said not to exist) is closed by the loop, which lists, searches and reads the project's files itself. No fix for it is built on the classic path. Findings 7 and 8 are built beside the loop. Replaces #157 and the order of the handoff of 2026-12-08. | Loop first | Yes — owner, 2026-12-09 |
| 165 | **Every web chat turn of a signed-in person runs on the loop, with every provider.** Not only the providers flagged `nativeToolRouting` today (Anthropic, Groq). OpenAI and Google hand their streamed tool calls back already and are held off the loop by a list (`ToolCallingCapability::HAND_OFF_ONLY`); they join first. A model that cannot call tools at all gets the loop through a tool protocol written in text, so it also lists, searches and reads; a weak model still gives a weak result (#18). Replaces #19. PJ76. | Every provider | Yes — owner, 2026-12-09 |
| 166 | **A message with attached files runs on the loop.** `ChatLoopGate` keeps such a turn on the classic path today. The files are stored and read as today, and the loop gets them by ID. PJ77. | On the loop | Yes — owner, 2026-12-09 |
| 167 | **Tables stay counted by the server for now.** `read_document` hands out the server's counts (`ProjectTableCounts`) before the loop is on; this is the condition of 2026-12-08. Letting the model compute a table itself (a code run over the whole file) comes after that, where it can be exact. PJ78. | Server counts first | Yes — owner, 2026-12-09 |
| 168 | **Once the loop is on, it cannot be switched off.** PJ79 turns it on for everyone and removes `LOOP.ENABLED`, its variable and the classic web chat path behind it in the same release: no setting for a person, none for an admin. Until PJ79 the flag stays, and stays 0, as the way to build it in steps. Replaces #65 where it says "flag"; the gates G2–G7 stay. | No switch | Yes — owner, 2026-12-09 |
| 169 | **Cost is not a gate for the loop.** G1 no longer bounds what a turn on the loop costs against today's path; it keeps its two time numbers (first token, total for a simple turn) as a report, not a stop. What a person pays is bounded by their monthly budget alone (#170, #160). | No cost gate | Yes — owner, 2026-12-09 ("I do not care what it costs") |
| 170 | **The loop has no cost limit of its own.** A person sets nothing for it: the share per answer of #12 and its setting in Settings → Chat go, with `ChatRunLimitController` and `ChatRunCostLimit`. The only amount that ends a run is the payer's monthly budget. When it is used up, a running turn stops, keeps what it has written and says in one sentence that the monthly budget is used up (the wrap-up `budget_used` of #11); a new turn gets today's sentence (`COST_BUDGET_EXCEEDED`). A plan without a monthly budget has no cost limit at all. Circle detection (#15) and Stop stay: they end a stuck run, not an expensive one. Replaces #12; narrows #10 to the monthly budget. PJ80. | Monthly budget only Settled by PJ80 (2026-12-15): `ChatRunCostLimit`, `ChatRunLimitController`, the setting and its locale keys are gone; a stored `LOOP.RUN_COST_PERCENT` row is no longer read. | Yes — owner, 2026-12-09 |
| 171 | **A chat run has no "Answer now".** The run card carries Stop and nothing beside it while a run works. The loop ends a turn when the model has what it needs; a person who wants it to end presses Stop and keeps what was written. No `answer_now` wrap-up and no button are built for chat runs. The "Answer now" of research (`ResearchTurn`) is not touched by this. PJ8. | No "Answer now" on the loop | Yes — owner, 2026-12-09 |
| 172 | **An ended answer can keep going.** After Stop, a lost worker or a failed model call the answer shows "Keep going". A run that circles or makes no progress first gets one fresh start in the same run (told what went wrong, counters reset); only the next dead end ends it, and then it shows the button too. A conversation that outgrows the window never ends a run: when the notes cannot be written, the older steps are dropped and the run goes on. "Keep going" starts a new run from the old one's transcript, notes and plan (`POST /api/v1/runs`, `continueFrom`), writes below the same answer and is offered once, to the starter, within 48 hours, while that answer is the last message. A used-up monthly budget keeps its sentence and gets no button (#170). Widens the "after a circling wrap-up only" of PJ8. | One retry, then the button | Yes — owner, 2026-12-09 |
| 173 | **A project chat always knows its project.** Every turn of a project chat carries the project's name and description (owner, 2026-12-10: the description answers "what is this project?" most directly), how many files it holds with their groups and newest names, and the titles of its latest chats, whether or not the owner wrote instructions. Today the name travels only inside the instructions block, so a project without instructions answers "I have no information about this project". These lines are data the people of the project wrote: they stand in a block marked as such, capped in count and length, and nothing in a name or a title is an instruction to the model. Whole files and whole chats are never sent along; the model reads them through its tools when a turn needs them. PJ81. | Always, as marked data | Yes — owner, 2026-12-10 |
| 174 | **A project has a brief the AI keeps.** One short text per project: what it is for, where it stands, what is open. Every project turn reads it at its start (as #115 does for the board); the AI updates it in place after a chat (#112), never claims in the answer to have done so (#114) and never writes a suggestion of its own as decided (#113). The person sees it under AI, edits it and can undo the last change. Pulled forward from the board (Phase C): without it a project is a folder of chats. It comes right after PJ81 and before PJ76. Storage, length and who sees it: #183, which takes back "sees it under AI, edits it and can undo". PJ82. | Right after PJ81; see #183 | Yes — owner, 2026-12-10 |
| 175 | **An answer without a word yet has no bubble.** While a run works or waits for its person, the chat shows the line of its steps and nothing under it; the bubble appears with the first word of the answer. A run that waits for an approval keeps its bubble, because the approval card stands in it. Extends #171. | Steps only | Yes — owner, 2026-12-10 |
| 176 | **The question card has no "You decide".** A question is answered: by an option, or by the last row "Something else", which alone opens the field to type in. A question without options is the field alone. An option is marked "Recommended" only with a reason from the chat, its files or what the run found, never where the answer is the person's own circumstance or taste (a budget, a size, a place, a date). This replaces the "You decide" of #30 and #31 and of journeys J-CH-2 and the card sketch in `02_journeys_and_ui.md`; the API still takes `skipped` and treats a missing answer as left to the run. The plan-first questions of PJ53 follow the same card. *(owner, 2026-12-10)* |
| 177 | **A chat message answers an open question.** While a run waits with its question card, a normal message in that chat is the answer: the run ends there without another word, its step says "Answered with a message", the card leaves, and the message's own turn is told what was asked and does not ask it again. Only a run the sender started in that chat is closed, under the run's claim, so card answers that arrive first win. The answer of a run that still works or waits is never failed by the stuck-chat sweep: a question has no deadline (#31). | Owner, 2026-12-10 |
| 178 | **A question can take several answers.** `ask_user` marks a question `multiple` when several options can be true at once ("which of these matter most to you"). The card then shows tick boxes instead of lettered rows, says "You can pick more than one", and what is typed under "Something else" stands beside the ticked options. Nothing is recommended on such a question. The server takes only indexes of that question's options, each once, in the question's order. | Owner, 2026-12-10 |
| 179 | **Arrows instead of "Question 1 of 4".** The card shows "1 of 4" at its top right between an arrow back and an arrow forward. Both move freely: going back shows the answer as it was given, going forward without an answer leaves that question to the run ("Left to the AI"). The answers are sent from the last question; at least one question needs an answer. | Owner, 2026-12-10 |
| 180 | **The loop is for every chat turn a person writes: with files, incognito, and as a guest.** A turn with attached files runs on the loop (#166, PJ77). An incognito turn runs on the loop too and still leaves nothing behind once the chat is closed (PJ83). A guest's turn runs on the loop within the guest limits (PJ84). Steps, Stop, the question card and "Keep going" work the same in all three. Without them the loop reaches too few turns to be worth turning on, so PJ79 needs PJ77, PJ83 and PJ84. The widget, agents and saved tasks stay as they are. **Incognito:** while the person is in the incognito chat its run may be stored, so a reload and the question card work; when they leave the chat, the whole chat is deleted from the database: its messages, the run, its events and its tool results. The page tells the server that the chat was left (another chat, incognito turned off, signing out, the tab closing); a timed clean-up is only the fallback for a tab that could not say so. After leaving, the person is on a new chat that is not incognito. **Guest:** a guest's run may cost more per message than a guest's answer does today; the guest limits still count. | Owner, 2026-12-10 |
| 181 | **Admins test on production first, and that stage is removed at the end.** The loop switch gets the third value the projects switch already has: `LOOP_ENABLED=admins` or the row `LOOP.ENABLED=admins` turns the loop on for accounts with the admin level and leaves everyone else on what "off" gives. On production projects and the loop are set to `admins` (`PROJECTS_ENABLED=admins`, `LOOP_ENABLED=admins`) until the plan is through. It is a stage, not a feature: when projects and the loop go on for everyone, the value `admins`, `ChatLoopAudience`, `ProjectsAudience`, `ProjectsAccess` and every reader of them are removed in the same pull request that removes the switch (PJ79 for the loop, the switch-on step of projects for projects). Nothing may stay admins-only by accident. | Owner, 2026-12-10 |
| 182 | **A reload keeps the incognito chat.** The page cannot tell a reload from a closing tab, so the server waits about a minute after the leave signal. If the same tab comes back in that time the chat stays; otherwise the whole chat is deleted. The longer timed clean-up is the fallback for a tab that sent no signal at all. | Owner, 2026-12-10 |
| 183 | **The brief belongs to the AI alone.** Changes #174. Nobody reads or edits it in the app: not the owner, not a member; there is no field under AI and no undo. What people see of a project's state is the board (Phase C); the brief is the AI's working memory. A person corrects it by saying so in a chat. Once the board exists it is the truth and the brief never contradicts it. Stored in a table of its own, `BPROJECTBRIEFS`, one row per version, the newest counts, about the last 20 kept: two chats that end together cannot overwrite each other, a broken version can be taken back, and the project's own row is not touched by every answer. About one page (400 to 600 words) as a target in the prompt, no hard line for the person; a technical ceiling far above it is only a safety stop. Without a screen it still has: correction through the chat, removal with the project, a rebuild when a chat of the project is deleted or leaves it, a place in the person's data export once the product has one (it has none today), an admin command that resets one project's brief, and later the rule that it learns from shared chats only. Schema: yes. | Owner, 2026-12-10 |
| 184 | **On the loop the vision model looks at every picture, and the chosen model answers.** Owner, 2026-12-11. Changes the picture part of #166. The account's vision model is a setting, so it holds for every picture of a loop turn: the chat model gets no picture part and is not swapped, also when it could see pictures itself. It asks the vision model through `analyze_image` with the person's question, asks again when the answer is not enough, and passes up to three pictures in one call to compare them. Without a set vision model the turn keeps the old behaviour. The classic path is unchanged and ends with PJ79. The price is known: picture answers are as good as the set vision model, and each look is one more call. |
| 185 | **The reading tools of one step run at the same time; no second AI works beside the first.** Owner, 2026-12-11. The model already decides: it may return several tool calls in one reply, and it returns dependent calls one after another. Only the execution is serial today (`ChatRunAnswer`, `$state->pending`). PJ85, after PJ79: tools that only read (search, read a file, look at a picture, web search) of one step run side by side, with no fixed count at once (owner, 2026-12-16: no fixed caps; the budget and the provider's rate limit are the brake); anything that writes, asks the person or needs approval stays one at a time. Measured first on real runs: when tools take less than about a fifth of a run, the step is dropped. No sub-agents. Until then the loop rules ask for independent calls in one reply, which saves whole model steps (in PJ77's pull request). |
| 186 | **The loop can do everything the classic web chat can, or it has failed.** Owner, 2026-12-11, after a production turn: "put this part into a Word document and lay it into my Dropbox" ran on the loop, which had neither tool, while the task planner that did such a turn is skipped on the loop (#25). Every tool, app, MCP server, skill, plugin command, file kind and destination a person can use in the classic web chat is usable on the loop, alone and combined in one turn. PJ86, right after PJ77 and before PJ83, builds the missing tools from a written ledger of what the classic path can do. PJ79 may not remove the classic path while one row of that ledger is open. |
| 187 | **A loop tool that sends does not ask every time.** Owner, 2026-12-11. Making a file in the person's own chat (document, picture, film, sound) never asks. Sending to the person's own connected destination (folder, own mail address, own calendar, Notion) and a writing custom tool ask the first time, with "Always allow" on the card; after that they run. "Always allow" is per tool and destination kind. A public share link and anything that deletes or overwrites ask every time. MCP tools keep their rule per connection. The loop passes its assistant key to the approval policy, which it did not do before, so "Always allow" had no effect on a run. |
| 188 | **A run changes a document into a copy.** 2026-12-11, follows from #187. `edit_document` never overwrites the file it was given: the changed file is new, the original stays in the chat. So it needs no approval, an upload is never changed, and `DOCUMENT_TOOLS.ALLOW_UPLOAD_EDIT` does not apply to it. Overwriting in place stays with the classic document turn. |
| 189 | **Every model can change a document, and a run's own slips do not end it.** Owner, 2026-12-11 ("this must work perfectly"). (a) `edit_document` runs on a model that makes its own tool calls: the run's model, else the tools model, else the default chat model (`ChatRunEditorModel`); it refuses only when none exists, and the change is billed to the run. (b) A text-protocol call with a near-miss value is fitted (`"112"` for an integer), the calls before an unreadable block still run, the problem text names the call and the rule it broke, and a run ends as circling only after two rejected replies in a row that ran nothing. (c) A file a run made and then corrected is replaced only when the model sets `replaces_draft` and the file was made in this run; a person's file is never removed. (d) A call that names a file changed in the same reply works on the changed copy and says so; in a later reply it runs as written and the result names the copy. (e) Content with a paired role tag (`<system_x>…</system_x>`) that the person did not type is refused for a file: a guard against text a model made up, not a security boundary. |
| 190 | **A run may mail anyone, and one "Always allow" covers every address.** Owner, 2026-12-11. `send_mail` sends to the person's own address and to other people's addresses. After one "Always allow" on a mail card, a run mails any address without asking. The owner chose this knowing the risk: text in a file, page or mail a run reads could name an address. The card always shows the recipients, the subject and the files, so the first approval is an informed one. |
| 191 | **Mail to other people goes only through the person's own mailbox.** Owner, 2026-12-11. A mail to another address leaves from the person's connected Microsoft 365 mailbox. Without one, `send_mail` reaches the person's own address only, through the system mailer, and says so. The system sender never mails strangers. |
| 192 | **A run sends files to a linked platform and makes public links in part 3.** Owner, 2026-12-11. `send_to_platform` copies files of the chat into the Synaplan folder of a linked cloud (Nextcloud, ownCloud, OpenCloud); asks the first time, "Always allow" per tool. `share_link` makes a public download link with an end date, table `BFILELINKS` (migration `Version20261211100000`); it asks every time, "Always allow" never applies (`ChatRunSendToolSource::ASKS_EVERY_TIME`). |
| 193 | **A public link is revoked where the file is.** Owner, 2026-12-11. Every file row under Files and every card under AI-created has a Share action (`FileShareDialog`): it shows the live link and its end, copies it, makes a new one and revokes it after a confirmation. The old `ShareModal` that nothing opened is gone. |
| 194 | **Notion follows its connection's rule.** 2026-12-11. `save_to_notion` creates a page through the person's Notion connection and obeys that connection's create-pages setting (Auto, Approve, Block), like every MCP tool (§0 #187). |
| 195 | **A film runs beside the run, and the run waits only when it needs it.** Owner, 2026-12-14. `create_image`, `create_video` and `create_speech` start a media job and return at once; the run keeps working meanwhile. It waits (`wait_for_media`, status waiting, reason `media`) only when the next step needs the file, for example to put the film into Dropbox, and never answers while a job it started is still untold. A finished job wakes the run (`WakeChatRunOnMediaListener`); the reaper is the fallback. Stop ends a waiting run at once and cancels its open jobs. |
| 196 | **No fixed count per run.** Owner, 2026-12-14: "solange das Kontingent ausreicht". A run makes as many pictures, films and sounds as it is asked for. The account's quota is checked before each paid job; the run is visible and can be stopped; the loop's circling guards stop a run that repeats itself; a job above the person's job ceiling waits for room instead of being refused. |
| 197 | **A media turn goes to the loop when the loop is on.** Owner, 2026-12-14. A turn the classifier marks `image_generation`, `video_generation` or `text2sound` runs on the loop for a person who has the loop, so "a picture in a Word file" keeps the Word file. One plain picture costs one extra model step. Without the loop, in incognito and without the option, the media handler answers as before. |
| 198 | **#25 stays: no research engine in the web chat.** Owner, 2026-12-14. Ledger row 24 closes as deliberately not: a run researches with its own web search and page reading. The engine stays for desktop, API and saved tasks. |
| 199 | **PJ86 part 5 is two pull requests.** Owner, 2026-12-14. 5a: mailbox search, files from a connected folder or linked cloud, text into the knowledge base. 5b: code run and plugin commands. |
| 200 | ☑ **A run gets no tool to save a memory.** Decided by the owner, 2026-12-14 (part 6, ledger row 22). Synaplan saves memories in the same step after the answer as the classic chat (#3370), with the same rules: only the person's own messages are read, the profile switch and the request's opt-out count, and personal memory stays closed in a project chat. Only a run that completes runs the step; a stopped, failed or budget-ended run learns nothing. A run that is continued after it stopped or failed takes the decision over and learns once, when it completes. A run that waits for an approval learns after the approval, when it completes. |
| 201 | **With no source named, a run looks in every folder source.** Owner, 2026-12-14. A list covers all connected folders and linked clouds, and each result says where it is from. A fetch goes to the one source that has the files; files in more than one source are shown and the run asks which, it never fetches on a guess. A source that fails keeps its sentence and does not stop the others. Reading only: saving to a folder still asks when several targets fit. |
| 202 | **A chat outside a project does not use project files.** Owner, 2026-12-14. The knowledge search of a personal chat leaves out the folders of the owner's projects (`project:<id>`), as the Library and the file pickers already do. No switch. Today the search has no such filter (`01` gap found in the part 5a walk). Its own pull request. |
| 203 | **Plugin commands need no tool in a run.** Owner, 2026-12-14. A plugin command is a slash command the browser sends straight to the plugin; it never passes the chat pipeline, with or without the loop. What a plugin looked up for a message is part of the turn context, and a run starts from that context (test in `ChatLoopHandOverTest`). Ledger row 21 is closed. A run that calls a plugin command by itself would be a new feature with its own approval path, not part of PJ86. |
| 204 | **Code in a run follows the operator's file-work policy.** Owner, 2026-12-14. `auto` (the default) runs a script without a question and the quota is the limit; `approve` shows the approval card with the whole script and "Always allow". The same rule as the classic chat. |
| 205 | **Code in a run never reaches a website.** Owner, 2026-12-14. A script of a run gets no egress, whatever the operator switched on for file work elsewhere. What a run needs from the web it reads with its own web tools and hands to the script as a file. Egress for a run's scripts can come later as its own step. |
| 206 | **The note on a declined action reaches the model.** Owner, 2026-12-14. The person types the note on their own approval card, so the run reads it as their words and may try a changed action once. The note never stands for an approval: the changed action passes the same gate, and a note that asks to skip the card changes nothing. Without a note a declined action stays declined for the run. Applies to every tool of the loop. |
| 207 | **An incognito chat never reaches the database; it lives in Redis and runs out by itself.** Owner, 2026-12-14, after research (ChatGPT, Claude and Gemini keep temporary chats 30 days to two months for their own abuse review; Duck.ai keeps them on the device). Changes #180 and #182: nothing of an incognito chat is written to MariaDB and later deleted, because a row would reach the backups and a leave signal is unreliable. No law requires keeping the chat (GDPR storage limitation, AI Act Art. 50 without a logging duty for a chat, DSA Art. 8 without a monitoring duty); the providers Synaplan calls already keep their own abuse logs. The browser tab holds the transcript, in its `sessionStorage` (gone with the tab), so a reload keeps the chat. A run of an incognito turn lives only in Redis (the dev stack keeps nothing on disk; the operator templates in `deploy/` turn on the append-only file, where deleted and expired keys stay until Redis rewrites that file, so they never reach a MariaDB backup but can sit in a volume backup of Redis for that time); the tab's incognito session owns its runs and files and is the only one that may read, answer, stop or continue them (any other tab, account, guest or anonymous call gets 404). Every sign of life (a turn, the tab's heartbeat) renews a lifetime of 30 minutes; without one, Redis drops the run and the files run out (`expiresAt`, swept by the hourly ephemeral-file reaper). Leaving (another chat, turning incognito off, a new chat, signing out) deletes the runs and files at once; a closing tab asks for the same after 60 seconds, which a reload of the same tab cancels. Redis is required infrastructure (CONFIGURATION.md), so there is no path without it. Files an incognito run makes stay ephemeral and are never attached to a message. The run gets no tool that writes for the person or reads stored chats: no mail, calendar, links, folders, Notion, platforms, knowledge, mailbox, conversation search, custom or MCP tools. | Owner, 2026-12-14 |
| 208 | **Incognito turns with files run on the loop in the same pull request.** Owner, 2026-12-14. Attached files, made documents and PDFs, pictures, films, speech and code all work in an incognito run; every file stays ephemeral and belongs to the tab's incognito session. | Owner, 2026-12-14 |
| 209 | **A guest's turn runs on the loop (PJ84).** Owner, 2026-12-10 (#180), built 2026-12-14. Only while the loop is on for everyone (`LOOP/ENABLED`); with the loop on for admins only, a guest keeps today's path. Every guest's run belongs to the one account all guests share (`guest-processor`), so that account proves nothing: a run of a guest's chat is reached only with the guest's own session, sent in the `X-Guest-Session` header (`/api/v1/guest/runs`, show, events, steps, stop, answer, continue). Another guest, a member, an expired or unknown session and a call without one get 404, never 401, so a guest is never sent to the sign-in page. A guest's run gets only the tools that need no account (the incognito set without running code: web, the chat's own files, documents, media; a script would run in the shared account's name); it sends nothing on anyone's behalf, asked or not, and learns no memories. A run counts as one of the trial's messages, as before; "Keep going" counts as another and is refused with 429 once they are used up. | Owner, 2026-12-14 |
| 210 | ☑ **A guest keeps the guest chat at sign-in.** Owner, 2026-12-14; built as #3738. Every sign-in in a browser that holds an open guest chat moves it into that account: password, a new account after the mail check, Google and the mail link; never while impersonating. The chat, its messages, the guest's files attached to them, its runs and its summary move in one transaction, each row only while it still belongs to the shared guest account. While an answer is still being written the move waits (409, the browser tries again); a run waiting for the person moves with the chat. The guest session lets go of the chat but stays counted, so a sign-in never gives the address its free messages back. The waiting entry is bound to the account that signed in. | Owner, 2026-12-14 |
| 211 | **A question about a table is computed over the whole file, not counted by the model (PJ87).** Owner, 2026-12-15, after research (ChatGPT, Claude and Gemini run a script over the uploaded file in a sandbox). Where the compute sidecar runs, `run_code` comes first for every count, sum or filter over a table. Every install, guests and incognito tabs included, gets the reading tool `query_table`: filters, up to two group columns and one measure, computed by the server over the stored text, with no code and no query language. The counts of PJ78 (#167) stay as the overview and the floor. Settled in the build (PJ87, 2026-12-15): for one table `query_table` answers first, because it needs no sandbox and no script; `run_code` takes what it cannot (across files, formulas, charts). `<`, `<=`, `>`, `>=` compare numbers, dates in every common format (a slash date takes its order from the cells that show it, else the person is asked), or text in a strict order (the same words plus a number, or alphabetical; anything else is refused). Groups take `order`, `limit` (ties shown) and a `date_part`; the measures add `median` and `count_distinct`. A result, from `query_table` or `run_code`, names a currency only where the file writes one. | Owner, 2026-12-15 |
| 212 | **Reading sources and fact-checking use the "Choosing a topic" model; they have no model setting of their own.** Owner, 2026-12-15. `DEFAULTMODEL.READ`, `DEFAULTMODEL.VERIFY` and `RESEARCH.VERIFY_CANDIDATES` are no longer read; the Admin → Research model fields go. Reader and checker take `SORT`, then `ANALYZE`, then `CHAT`, skipping a model the person may not use or that is down. The loop's check before delivery runs on the same model for every chat with a usable topic model, and judges every cited statement, in as many calls as the answer needs: only the monthly budget, a stop or a checker that does not answer ends it (owner: "no limits"). The checker may share the chat model's family. Measured before deciding, 48 crafted statements with their pages (31 false, 17 true): the free check alone caught 7 of 31 and flagged 3 true ones; gpt-oss-120b as topic model caught 31 of 31 and flagged 1 arguable one for about $0.00014 a statement; Claude Sonnet 5 also caught 31 of 31 at about 8 times the cost. `DEFAULTMODEL.PLAN` stays until PJ79. | Owner, 2026-12-15 |
| 213 | **No note under a chat answer; an unbacked statement is corrected, else it loses its link (PJ79).** Owner, 2026-12-15. The check before delivery no longer appends "Not clearly backed by the sources read … please check". A failing statement is rewritten by the "Choosing a topic" model when the rewrite holds up; what still fails keeps its words without its link. Replaces the note of §0 PJ5c (2026-11-20). Research reports keep their own "Not confirmed" section. The rewrite by a model is superseded by #214. |
| 214 | **The check before delivery is a fixed rule on figures; no model checks or rewrites a chat answer (PJ79).** Owner, 2026-12-16. Replaces the model check of #212 for the loop and the rewrite of #213; the "no note" part of #213 stays. A cited statement whose number, price or date is not in the text of its pages gets the pages of the run that do hold it; when no page of the run holds it, it keeps its words and loses its links. `web_fetch` returns the page's own passages instead of a model summary, and a message that asks for a search is told to search first. Why: three measurements of the model check with the same code gave 64 %, 53 % and 47 % backed statements, it cost a model call per answer, and the rewrite changed answers after the person had read them. Citation precision (G2) is recorded in `STATUS.md` and is not a gate for PJ79. Native citations through the provider are a later topic of their own. Research keeps its check on the "Choosing a topic" model. | Owner, 2026-12-16 |
| 215 | **After PJ79: the model gets the page text and Synaplan sets the links (PJ88).** Owner, 2026-12-16. After a search Synaplan reads the top hits itself and hands the model the matching passages in the page's own words; `web_fetch` gives the whole page as far as it fits; no fixed size, the amount follows the context window and the budget. Claude models then get the sources as quotable blocks and the links come from the returned citations; every other model writes `[n]` for a numbered source and Synaplan resolves it. Brief: `04_sprints.md`, PJ88. | Owner, 2026-12-16 |
| 216 | **All notes go along as far as the model holds them; a tool reads the rest.** Owner, 2026-12-23. No fixed number: an answer in a project is told every note word for word while they fit into at most half of the model's context window. Above that the newest go along, the answer is told how many are not shown, and the loop's tool `project_notes` searches and reads the others. Notes are not summarized: a figure can only be lost that way. An operator may set a lower limit. Replaces the start value of `05` §4 (60 notes or 1,000 tokens, then a search). |
| 217 | **A removed or corrected note leaves the project brief too.** Owner, 2026-12-23. The brief the AI keeps per project is rewritten in the background after a note was removed or corrected, one small model call each; its earlier versions go. The chat messages stay as they are. Without this the AI could go on naming a figure the person had deleted. |
| 218 | **The 150 KB of gate G37 are what is sent, so after compression.** Owner, 2026-12-28, after the measurement: the list of 1,000 items is about 640 KB of JSON, 100 to 124 KB as sent, and makes 5 queries. Nothing is rebuilt. Numbers in `STATUS.md`, 2026-12-28. |
| 219 | **No fixed limit on the items and the files of a project.** Owner, 2026-12-28; built the same day. A project refused more than 1,000 items (`PROJECTS.MAX_ITEMS`) and 500 files (`PROJECTS.MAX_SOURCES`), and the AI stopped reading files while the items were full. Both limits are gone. Lists load in parts of 1,000 and a group draws its first 100 rows, so the page stays fast. Only the quota limits hold. Replaces the two numbers in `03` §2.8 and §10. |
| 220 | **An operator may set a limit of their own on items and files; none is set by default.** Owner, 2026-12-28, as for notes (#216). `PROJECTS.MAX_ITEMS` and `PROJECTS.MAX_SOURCES` stay as settings without a default, and a number above 500 is no longer capped. Where one is set, the project says "This project is full" as before, in five languages. |
| 221 | **A date keeps the version of its calendar file, and its place.** Owner, 2026-12-28. Two columns beside those of #149: `BSOURCEVERSION`, so that an old invitation that arrives late cannot overwrite a newer one and a refused change is not asked again, and `BPLACE`, so that the place of an invitation is the place in the phone's calendar and not a line in the free text. |
| 222 | **Only running and coming dates are proposed from a calendar file.** Owner, 2026-12-28. Past ones are left out, as the AI already does with other files. Replaces "every event" in `03` §21. |
| 223 | **A calendar file has at most 1 MB and 500 events.** Owner, 2026-12-28, as an exception from the rule of no fixed limits, because the file may come from a stranger. The operator can change the 500 (`PROJECTS.CALENDAR_FILE_MAX_EVENTS`). A larger file is refused with one sentence. |
| 224 | **PJ56 is two pull requests.** Owner, 2026-12-28. First the columns, the place, the writer and "Download as calendar file"; then the reader, the proposals and the drop target on the Calendar tab. With the switch on the program reads calendar files, not the AI. Attendees and their addresses are not taken over. |
| 225 | **A forged calendar file must not hold a date back: a step of its own, PJ89.** Owner, 2026-12-28, after the review of #4227. Today a file that carries the `UID` of a date and a very high `SEQUENCE` counts as its newest version, also when the person says no to it, and later honest versions of that date change nothing. A file cannot prove who sent it: whoever knows the `UID` has the invitation and can copy its organizer, and the sender of an uploaded mail is as easy to write. So the step does three things. Only a version the date holds counts as its version; one that was refused is remembered apart, so it is not asked again and holds nothing back. The organizer is kept as a hash, never as an address (#224), and an event with the `UID` of a date but another organizer is another event: it is proposed on its own and cannot change, cancel or hold back that date. A file that is left out as older although it says something else says so on its line. PJ89 before PJ58 is this plan's proposal: ☐. **Ask — schema:** `BPROJECTITEMS.BSOURCEORGANIZER`, char(64) null, and `BSOURCEREFUSED`, varchar(32) null: ☑ released by the owner, 2026-12-28. Invitations with replies (#151, final) need the address itself; that is asked there. |
| 226 | **An answer that is being written when its person's account is deleted is dropped.** Owner, 2026-12-29. Answers that already stand in the chat stay (#72). Built with PJ12, for a stream, for a message that waits its turn and for a run in the background: no answer, no error message and no half-written row stays, and the question gets the status `unanswered`, which the model never reads. |
| 227 | **In a shared chat each person sees only their own tokens and costs.** Owner, 2026-12-29. In the app and in every download, so in a single chat and in the ZIP of a project. The owner of the chat does not see those of the others either. Follows from #160. Built with PJ13, before `PROJECTS.SHARING_ENABLED` goes on. |
| 228 | **The address of a subscription is kept twice: as a hash and sealed.** Owner, 2026-12-29. The hash finds it; the sealed one shows it again in the dialog. `03` said "stored hashed" while J-PJ-19 shows the address at any time, and a hash alone cannot do that. It is sealed like every other credential, with the key of the installation from the environment, so a look into the database gives no working address. When it cannot be opened (another key), the subscription goes on by the hash and the dialog offers to renew. |
| 229 | **An address is made only with a click, and it can be switched off.** Owner, 2026-12-29. Opening the dialog makes none. "Switch off" ends it at once; a new one can be made at any time. One more route, `DELETE`. |
| 230 | **The time zone of the screen is remembered with the address.** Owner, 2026-12-29. A calendar app names none. The order is: the project's, this one, the person's profile, UTC. |
| 231 | **A subscription holds everything a date says.** Owner, 2026-12-29: title, time, repetition, place, details and contact, mail addresses in them included; nothing is taken out of a text. Proposed and dropped items stay out, and so does the name of a file or mail the person may not see. The dialog says before the address is made: whoever has it can read all dates with their details and contacts, and the calendar service stores them. No further confirmation. |
| 232 | **The rule of #227 holds for every chat, also with the switch off.** Owner, 2026-12-29. Whoever is only shown a chat ("Can view", "Can use") sees no tokens and no costs of its owner, and through a public link nobody sees any. A person's own chats stay as they are for them. |
| 233 | **PJ13 is two pull requests.** Owner, 2026-12-29. First the costs, on the server; then the app: names, "Can write" in the share dialog, the waiting mark, the right buttons, live messages and #234. A third one is possible if the second gets too large to review; ask first. |
| 234 | **The others in a chat read an answer along while it is written, word by word.** Owner, 2026-12-29. Exactly those who may see the finished answer in that chat, decided in the same single place, and only as long as they may: whoever is removed gets not one more word. They get what the finished answer would show them and nothing more. Not through a public link. Only the person who asked can stop or continue the answer. Many readers must not take the places of the chat answers. |
| 235 | **A chat a member shared stays when they leave.** Owner, 2026-12-30. It passes to the owner of the project, and every message keeps the name of who wrote it. After the account is deleted their words are gone from it ("Message deleted", #72). Their private chats go with them as ordinary chats. |
| 236 | **A group is invited and removed as a whole.** Owner, 2026-12-30. No single person of a group is left out (that would need a table). The People tab says "through group X". Whoever leaves the group is out of the project at once, without a question, and keeps their files as in #162. |
| 237 | **A free account can be invited.** Owner, 2026-12-30. The plan and the switches of the project's owner count for everything in the project, as in PJ12. Everybody pays for their own use (#160). An invited person cannot make projects of their own unless their plan has them. |
| 238 | **PJ20 is three pull requests, all behind `PROJECTS.SHARING_ENABLED`.** Owner, 2026-12-30. (1) Server: roles, inviting, removing, leaving, private stays private on every way out; members cannot add files yet. (2) Server: the files of members and what happens to them on leaving. (3) The app: People tab, share, leave, "Shared with me". No change of the database. Only the owner can pin a shared project for now. Single people are found for an invitation in a common group only, while user search is off. |
| 239 | **What the owner removes from a member's files.** Owner, 2026-12-31. A file of a member the owner removes leaves the project only and stays in the member's library. Whoever deletes their own file in the project deletes it for good, as before. |
| 240 | **Renaming a group in a shared project.** Owner, 2026-12-31. The owner always; a member only while every file they see in the group is their own, otherwise 403. Files somebody else keeps private neither stop it nor move. |
| 241 | **Attachments of a shared chat whose person left.** Owner, 2026-12-31. Whoever may read the chat opens them from the chat. They are gone from Files, the search, the export and what the AI knows of the project. Deleted in the person's library means gone in the chat too. |
| 242 | **Sharing switched off for a while.** Owner, 2026-12-31. The owner sees only their own files, those of the members are hidden. Nothing is deleted; all are back once the switch is on. |
| 243 | **Files after leaving lie in no folder.** Owner, 2026-12-31. In the person's own library, as files without a folder. |
| 244 | **The app part of PJ20 is two pull requests**, one after the other, both behind `PROJECTS.SHARING_ENABLED`. Owner, 2026-12-31. First: the People tab (invite with "Share my chats so far too", remove, leave), finding a shared project, members see only the buttons they may use, losing access while the page is open, and the jump into the wrong chat. Second: share a chat with the project and take it back, "Show to everyone", the names on other people's notes. |
| 245 | **Shared projects stand in the list "Projects".** Owner, 2026-12-31. In the sidebar and in the phone menu, with "from Ana" and a dot for "new" until the project was opened. No area "Shared with me" for them; this replaces "the project in 'Shared with me'" in `04` PJ20. A chat that is shared through the project stands in the project only, not again under "Incoming chats". |

---

## 1. What is true today

Paths are under `backend/src/` and `frontend/src/` unless said otherwise.
Details and numbers: [`01_research.md`](./01_research.md).

**The chat turn**

- A web turn is `StreamController` → `ChatStreamOrchestrator` →
  `MessageProcessor::processStream()`. A classifier decides search, effort
  and multi-step before the model sees the message (`TurnWebSearch`,
  `AutoResearchGate`, `TaskPlanExecutor` behind `MULTITASK.ROUTING_ENABLED`).
- The plain chat model call has no tools. A tool loop runs only for document
  editing (`ChatToolLoop` via `DocumentEditCoordinator`) and in the two
  gateways. There are three loops, each with 8 iterations, 240 seconds and
  16 tools (`ToolLimits`). AU26 makes them one; it is not merged.
- Long work exists only as research: units on `async_ai_high`, state in
  Redis for 48 hours, budgets per effort (thorough: 30 searches, 8 rounds,
  20 minutes, cost 5.00). When the budget is used it writes the report from
  what it has. That is the behaviour §0 #11 asks for, in one place.
- `BRUNS` and `App\Service\Run\*` (AH8) do not exist. `ChatRunService` makes
  a chat turn re-attachable; the pump flags are off.
- History is the last 15 messages or 15,000 characters
  (`TurnHistoryLoader`), plus a rolling summary of up to 4,000 characters
  over at most 200 messages (`ConversationSummaryService`,
  `BCHATSUMMARIES`), refreshed after the reply. Nothing in the UI says a
  summary exists.
- The file inventory given to the model holds 8 files per category from the
  last 30 messages (`ConversationFileCatalog`).
- The question card exists only inside a multi-step plan
  (`AskUserRunner`, `TaskCard.vue`): one question, up to 5 options, free
  text, skip, 24 hours. A plain turn can never ask. Research has an
  `ask_user` action with no card in the UI.
- Settings → AI Models has a card with three models: task planning, reading
  sources, fact-checking (`PlannerModelCard.vue`). The summary uses the
  `ANALYZE` model, else the Chat model.

**Sharing**

- Shares are `BSHARES` (`ShareService`), with people, groups or everyone.
  A conversation can be shared "read" or "use". "Use" means *continue as my
  copy*. Nobody but the owner can post: `StreamTurnPreparer::loadChat()`
  compares the caller with `BCHATS.BUSERID`.
- A message has no author. `BMESSAGES.BUSERID` is the account the row lies
  under.
- Realtime is per user (`user:{id}`); `ChatAudienceNotifier` tells the owner
  and the people a chat is shared with that something changed, never the
  text.
- Cost is checked before a turn only (`RateLimitService::checkCostBudget`),
  always against the caller. Nothing can charge another account, except the
  widget, where the owner pays.
- Memories are per user (`BUSERMEMORIES`, Qdrant). They can be switched off
  per request and per account, not per chat. Digests and the "most recent
  other chat" tail read a user's messages across chats.

**Knowledge and apps**

- A knowledge folder is `BFILES.BGROUPKEY`; it can be shared
  (`knowledge_folder`: read, use, edit, manage) and pinned per turn
  (`ragGroupKey`). There is no endpoint that adds a link or a pasted text as
  a document. `FileIngestExecutor` (text → file → vectors) and
  `UrlContentService` (page → text) exist.
- Connections are `BCONNECTIONS`. Dropbox can save, not read. WebDAV reads
  below the connection's folder. A CalDAV connection is one calendar.
  Microsoft 365 has mail search, mail send, calendar. Notion runs through
  the hosted MCP server with the whole account's rights. Nothing switches
  an app per chat.
- Write actions go through `ApprovalPolicy` and `ApprovalService`; only the
  owner of the action can approve.

**Board, reminders and mail** (checked 2026-11-26)

- A project has no items. Tasks, dates and decisions exist only as text in
  chats.
- Calendars can be written, not read: `Service/Destination/OutlookCalendarDestinationProvider.php`
  and `CalDavDestinationProvider.php` (and an `.ics` file), through
  `GraphClient::createEvent()` for Microsoft 365.
- Sending from the person's own mailbox exists for Microsoft 365 only:
  `Service/Microsoft/M365MailSender.php` (delegated `Mail.Send`,
  `GraphClient::sendMail()`), used today only by `EmailMeRunner` ("mail me
  the result"). Everything else goes through the system SMTP
  (`Service/Email/InternalEmailService.php`). There is no Gmail sending.
- Inbound mail is one address per person with a keyword
  (`smart+keyword@…`, `Service/Email/SmartEmailHelper.php`); there is no
  address per project.
- Proactive messages: e-mail only. WhatsApp and Telegram answer, they do not
  start a conversation. There is no one-off schedule ("Monday 08:00");
  Saved Tasks run on cron expressions (`Service/SavedTask/Schedule/CronNextRun.php`).
- `UrlWatch` (`Entity/UrlWatch.php`, `Service/UrlWatch/UrlWatchService.php`)
  compares a page with its last copy (`TextDiff`); it knows no project and
  no threshold.
- `views/ChatView.vue` has 4,462 lines and is bound to `MainLayout`; it
  cannot be placed inside the project page without first extracting a chat
  area.

**Phone**

- `synaplan-apps` (Capacitor 8) has no push plugin, no Apple push
  capability and no Firebase file. The server picker lets the app talk to
  any server.
- The backend can sign short notification tokens (`NotificationToken`,
  Ed25519) and publish its key; today only for Platform Links.

**Files, memory, models and standards** (checked 2026-11-29 on `main` @
`1e8c11736`; details `01` §1.14)

- Projects (PJ3, PJ4) and the items API (PJ30) are merged and off:
  `PROJECTS.ENABLED` and `PROJECTS.BOARD_ENABLED` are 0. Nothing of this
  track has reached a user.
- `.eml` and `.msg` are refused (`FileStorageService::ALLOWED_EXTENSIONS`);
  Tika reads both formats but is called for plain text only
  (`TikaClient::extractText`).
- A project's files share one folder key; there is no group inside a
  project. `FileGroupSorter` suggests a folder for a library file, and
  only on the "Describe" action.
- A file attached in a project chat stays a chat attachment. A file the
  AI makes there is not linked to the project. The project page has no
  drop zone. A project holds 50 sources (`ProjectsConfig`).
- Personal memories, the digests and the "other chat" tail are read and
  written in project chats like in any chat. `BCHATS.BMEMORYMODE` is read
  nowhere.
- A person picks a model per message (`modelId`, `ModelDropdown.vue`);
  a group can be limited to a list of models (`MODELS.ALLOWED`). There is
  no model per project.
- iCalendar text is written by `CalendarEventService::buildIcs`; nothing
  reads an `.ics` file. CalDAV and WebDAV exist as clients
  (`Service/Dav/`); Synaplan serves neither. Its REST interface is
  documented at `/api/doc`, and it is an MCP server at `/mcp`.

---

## 2. Target shape

```
            ┌───────────────────────── Project ─────────────────────────┐
            │ name · instructions · sources (one knowledge folder)      │
            │ members (share) · project memory (entries name a member)  │
            └───────────────┬───────────────────────────────────────────┘
                            │ has
                 ┌──────────▼──────────┐        members write
                 │        Chat         │◄──────────────────────────────
                 │ private | shared    │   each message: author
                 └──────────┬──────────┘
                            │ a message arrives
              ┌─────────────▼─────────────┐
              │ first model call, in the  │  no tool asked → answer, done
              │ request (Chat model)      │  (same cost and speed as today)
              └─────────────┬─────────────┘
                            │ tool asked
              ┌─────────────▼─────────────┐   run kernel (AH8), kind chat
              │ run: step, step, step …   │   one loop (AU26)
              │ tools: web, pages, files, │   ── notes when the window fills
              │ knowledge, apps, ask,     │   ── cost limit → write result
              │ plan, search this chat    │   ── circling → nudge → result
              └─────────────┬─────────────┘   ── Stop
                            │ answers without a tool
              answer in the chat · run card · push to the phone
```

**The loop.** One `chat` run profile on the loop of AU26 and the kernel of
AH8. The profile has no step count and no deadline. A step is one model call
and the tool calls it asked for; each step is a unit of at most 120 seconds
in the worker, so no PHP request waits. The tools are the ones that exist
(`web_search`, `web_fetch`, `knowledge_search`, `read_document`,
`analyze_image`, `code_execution`, the `skill:*` capabilities, MCP and app
tools, document tools) plus four new ones: `list_files`, `conversation_search`,
`update_plan` and `ask_user`. Files are read by ID. The run ends when the
model answers without asking for a tool.

**Guard rails.** Before every model call the run compares what it has spent
with its limit minus a reserve. If the next call does not fit, the last call
gets no tools and one instruction: write the result from what you have, name
what is open. The run ends as `budget_used` with an answer. A detector
watches repetition; it nudges once and then triggers the same wrap-up. Stop
ends the run and keeps what was written. There is no "Answer now" on a
chat run (§0 #171).

**Notes.** When the transcript of a run reaches a share of the model's
context window, the oldest part is replaced by run notes: goal, plan state,
facts with their source, decisions, open questions, file IDs. Sources stay
re-openable by reference. The chat shows "Conversation summarized". Between
turns the rolling summary stays; in shared chats it names authors.

**Shared chats.** `edit` on a conversation lets a member post. The turn
runs as the sender: their memories setting (off here), their apps (off until
switched on), their budget (§0 #160).

**Projects.** A row in `BPROJECTS`, a knowledge folder for its sources, a
flag on its chats. Sharing a project shares its sources, instructions,
memory and the chats their authors shared with it.

**The board.** A project has items (`BPROJECTITEMS`): task, date,
decision, cost (§0 #97). "Waiting on others" is a view of open tasks that
wait for another member or an outside contact. After every answer in a
project chat, one unit on `async_ai_low` reads the sender's message and the
answer and returns, in one structured call on the memory model, the items
to add or change and the memory entries (§0 #96, #98, #109). It does not
depend on the loop: it runs for every Chat model, for turns with files and
with the loop off. Items from the sender's own message are written at once
and logged (`BPROJECTITEMLOG`) so "Undo" restores the state before;
everything from a forwarded mail, a file, a watch or another member's
earlier message is written `proposed` and shows under "To confirm". The
loop has one board tool, `project_plan`, for the first plan and "make a
plan for …". Tasks and Dates have a quick-add line (§0 #100). The project
page embeds the same chat area as the normal chat (no second chat), on the
left; the board on the right reads the items. Items from a private chat are
seen only by its author until shared (§0 #99). When an item changes, and
once each morning, one small call rewrites the status text
(`BPROJECTS.BSTATUSTEXT`); time words in it are computed by the client.

**Acting.** A reminder is a row with a due time (`BPROJECTREMINDERS`), sent
by a tick command by e-mail, and by push once phase G is there. A mail to a
third person is a draft (`BOUTGOINGMAILS`); the person copies it or opens it
in their mail app, or, with a Microsoft 365 mailbox, clicks "Send" (§0
#104). Dates reach the person's calendar as a subscription: one private
`.ics` address per member and project that every calendar app polls (§0
#103). Nothing writes into anyone's calendar.

**Coming in.** A mail to the project's address is accepted only from a
member's confirmed address with a passing DMARC check (§0 #105); it lands as
a file in the project's folder and the same extraction proposes items. A
watch (`BPROJECTWATCHES`, kinds `version` and `page` in v1, §0 #106) is
checked by the Saved Tasks tick, compares cheaply, and calls the model only
when the value changed.

**Push.** The server knows a device only as an ID from the relay. It sends
the relay a signed request with that ID and a kind. The relay sends the
push. Text and content never leave the server.

**Files** (R1, §0 #145–#147). A project file is a `BFILES` row under the
project's folder key plus one row in `BPROJECTFILES`: its group, one line
of what was read, where it came from, the mail it was attached to. Files
arrive by drop, through the "New" menu, as a mail with its attachments,
and from a project chat, attached by a person or made by the AI. After a
file is read, one small call picks its group and writes the line. A person
can move it; the AI never moves it back.

**The memory wall** (R1, §0 #138). One class answers "is this chat in a
project?" for every path that reads or writes personal memory. A list test
fails when a new path does not ask it.

**The AI in a group** (R3, §0 #140, #141). In a chat that others write in,
a message starts an answer only when it names the AI or replies to an
answer. Every message still goes to the extraction of the board. The model
is the sender's own, or the one the owner pinned for the project.

**Open formats** (R2 and Final, §0 #143, #151, #152). Dates leave as an
`.ics` subscription and file, and come in from `.ics` files and
invitations, as proposals. A project leaves as one ZIP. In the final set a
project can keep in step with a CalDAV calendar or an OpenProject project.
The board stays the store; a connector mirrors it.

---

## 3. Journeys

Full text, wireframes and copy: [`02_journeys_and_ui.md`](./02_journeys_and_ui.md).

| Journey | Persona | Steps |
| ------- | ------- | ----- |
| **J-PJ-1** — Ana creates "New kitchen", drops in the floor plan, two offers as PDF, three links and a note; asks which offer fits the plan | Ana | PJ3, PJ4 |
| **J-PJ-2** — Ana asks for a comparison of induction hobs; the chat works 25 minutes, she closes the tab, comes back, reads the answer and the steps it took | Ana | PJ5, PJ8 |
| **J-PJ-3** — The chat asks Ana two things before it starts (budget, width); she taps B, types the width, the work goes on | Ana | PJ9 |
| **J-PJ-4** — A run that circles ends with a result and "what is open"; Ana presses Keep going. A used-up monthly budget ends a run with one sentence and no button (§0 #170) | Ana | PJ6, PJ8 |
| **J-PJ-5** — Message 140 in the same chat: "make the cabinet in the picture from the beginning darker"; the right picture is changed | Ana | PJ7 |
| **J-PJ-6** — Ana shares the chat with Ben, "Can write"; both write, each sees who wrote and who the answer is for | Ana, Ben | PJ12, PJ13 |
| **J-PJ-8** — Ben switches his Notion on for this chat; his question uses it; Ana asking for "Ben's Notion" gets a plain no | Ana, Ben | PJ16, PJ17 |
| **J-PJ-9** — Ana shares the project; Ben wrote earlier that he dislikes green; Ana asks for green fronts and the answer points it out | Ana, Ben | PJ20–PJ22 |
| **J-PJ-10** — In her private chat in the project Ana switches from "Project memory only" to "Project memory and my memories" | Ana | PJ22 |
| **J-PJ-11** — Cem hosts Synaplan himself, picks his server in the app, starts a long question, locks the phone, gets the push | Cem | PJ23–PJ27 |
| **J-PJ-12** — Ana creates "DIY kitchen"; the chat asks two things, writes eleven steps, and the board slides in next to the chat | Ana | PJ29–PJ33 |
| **J-PJ-13** — Ben writes "I'm home on Monday and will deal with the measurer"; the task gets Ben and the date, a line under his message offers "Undo" | Ana, Ben | PJ30, PJ31 |
| **J-PJ-14** — Ana forwards the mail of the worktop supplier to the project; two dates wait for her yes; one she adds, one she declines with a mail | Ana | PJ40, PJ38, PJ43 |
| **J-PJ-15** — The electrician has not called back for four days; Ana presses "Follow up", reads the mail, changes a word, opens it in her mail app (or sends it from Microsoft 365) | Ana | PJ38 |
| **J-PJ-16** — The evening before the measuring Ben gets a reminder (mail, push once G is there); on Monday morning Ana gets the week in one message | Ana, Ben | PJ36, PJ27 |
| **J-PJ-17** — "Tell me when PHP 8.5.2 is out" and "tell me when the opening hours page of the recycling centre changes": two watches, two kinds, one frame | Ana | PJ44, PJ45 |
| **J-PJ-19** — Ana subscribes to the project's calendar in her phone's calendar app; a date the chat adds shows up there after the app's next refresh (Google: up to a day) | Ana | PJ37 |
| **J-PJ-20** — Ana drops an offer as PDF into the project chat while her Chat model is Gemini; the answer comes as today, without the loop, and "To confirm" still shows the offer's cost and delivery date | Ana | PJ31 |
| **J-PJ-18** — Ana drags the divider, hides the board to read a long answer, opens the project on the phone and lands in the chat | Ana | PJ32 |
| **J-PJ-21** — Mira creates "Flat in Hamburg", drops the exposé, three loan offers, eight photos and a mail saved from Thunderbird; the files sort themselves into groups; she asks which offer is cheapest over ten years | Mira | PJ49–PJ52 |
| **J-PJ-22** — Mira drags a mail straight out of classic Outlook; it lands with its two attachments as files. From new Outlook nothing arrives, and the page says what to do | Mira | PJ49, PJ52 |
| **J-PJ-23** — Tom asks in "Demo for Nordwind" for a one-page web demo and a Word handout; both appear under Files; he drops a 90 MB film clip and the chat quotes what is said in it | Tom | PJ50–PJ52 |
| **J-PJ-24** — Mira's personal memory says she is a vegetarian; nothing of it shows in the project, and what she says in the project shows up in no other chat | Mira | PJ48 |
| **J-PJ-25** — Jo drops the caterer's offer and the castle's mail with an invitation; "To confirm" proposes the tasting date and the deposit; she adds both, and the date is in her phone's calendar | Jo | PJ42, PJ43, PJ56, PJ37 |
| **J-PJ-26** — Jo takes the project with her: one ZIP with the files, the tasks as CSV, the dates as a calendar file and the notes | Jo | PJ57 |
| **J-PJ-27** — Kim pins a local model for "Project Falcon" and invites two advisers; every answer comes from that model, whatever each person's own setting is | Kim | PJ60, PJ20 |
| **J-PJ-28** — Three people sort out who does what without an answer from the AI; the tasks appear under their messages; Kim writes `@AI` and gets "Reply to Kim" | Kim | PJ59, PJ12, PJ13, PJ31 |
| **J-PJ-29** — Jo writes to all helpers: the preview opens her mail program with everyone in BCC | Jo | PJ64 |
| **J-PJ-30** — Kim links the project to the team's task list on a CalDAV server; a task ticked there is done in Synaplan a minute later | Kim | PJ66 |

---

## 4. What we do not rebuild

| Need | Exists | This plan |
| ---- | ------ | --------- |
| A tool loop | AU26 `AgentToolLoop` (planned, row 22) | Adds a profile without iteration cap and deadline. AU26 must take limits as input, not constants. |
| Runs that outlive a request | AH8 run kernel, `BRUNS` (planned, row 25) | Adds kind `chat`. The kernel must accept "no step budget, no minute budget". |
| The run card in chat | AH11 (planned) | One card. Whichever of AH11 and PJ8 lands first builds it; the other adds its rows. |
| Tools, approvals, audit | `ToolRegistry`, `ToolInvoker`, `ApprovalPolicy`, `ApprovalService` | Every loop tool goes through them. |
| Web search, page reading | `WebSearchTool`, `WebFetchTool`, research searcher | Called as tools. |
| The citation check | Research engine check stage (row 21) | Runs on a loop answer with web sources. |
| A question card | `AskUserRunner`, `TaskCard.vue` lines 427–478 | Extracted into one `AskUserCard.vue`, used by both (U12). |
| Rolling summary | `ConversationSummaryService`, `BCHATSUMMARIES` | Kept. Author names added for shared chats. |
| Files of a chat | `ConversationFileCatalog` | The tools read through it; the 8-per-category limit applies to the prompt block only. |
| Sharing | `ShareService`, `AccessGate`, `ShareDialog.vue`, `SharedInbox` | New permission on `conversation`, new kind `project`. |
| Sources of a project | Knowledge folders, `RagScopeResolver`, upload pipeline | A project owns one folder. |
| Link and text as a document | `UrlContentService`, `FileIngestExecutor` | One small endpoint in front of them. |
| Budgets | `RateLimitService`, `BUSELOG`, top-ups | Unchanged: the sender is always the one who pays (§0 #160). |
| Memories | `UserMemoryService`, `MemoryExtractionService` | A second, small store for project memory; the personal one is untouched. |
| Signed notifications | `NotificationToken`, `NotifyKeyStore` | Same token form with a push key. |
| The chat UI | `views/ChatView.vue` | A chat area extracted once (PJ29) and used by the chat page and the project page. |
| Writing to a calendar | `OutlookCalendarDestinationProvider`, `CalDavDestinationProvider`, the `.ics` file | v1 serves a subscription (`.ics` feed, §0 #103); the providers stay for §9 (write into a calendar). |
| Sending from the person's mailbox | `M365MailSender`, `GraphClient::sendMail()` | "Send" in the mail preview where a Microsoft 365 connection exists; otherwise copy and mail app (§0 #104). |
| Extracting from a turn | `MemoryExtractionService`, the memory model | Board items and project memory in one call after the answer (§0 #96, #98). |
| Inbound mail | `SmartEmailHelper`, the inbound mail channel | A project keyword routes a mail into the project. |
| Watching a page | `UrlWatch`, `UrlWatchService`, `TextDiff` | The "page changed" kind of a watch; `version` is new; prices and ads are §9 (§0 #106). |
| Schedules | Saved Tasks, `SavedTasksTickCommand`, `CronNextRun` | Watches run on the Saved Tasks tick, no third scheduler; the weekly overview reuses the pattern; one-off reminders are new. |
| Asking two things at the start | `ask_user` and the question card (PJ9) | The first plan of a project uses them. |
| Reading a mail file | Tika reads `.eml` and `.msg` (`TikaClient`) | One more call for headers and attachments; no mail parser of our own (PJ49). |
| A group for a file | `FileGroupSorter` (prompt, clean-up of the answer) | The same idea per project, after every file is read, with one line of what was read (PJ50). |
| Showing a made web page safely | `ArtifactPanel.vue` (a frame without same origin) | The preview of an HTML file in a project (PJ52). |
| A model per message | `modelId` on the stream, `ModelDropdown.vue` | The pin overrides it on the server; the control shows it (PJ60). |
| Limiting a group to models | `MODELS.ALLOWED`, `PolicyAllowList`, `GroupPolicyService` | A pinned model is checked against it per member (PJ60). |
| Talking CalDAV and WebDAV | `Service/Dav/CalDavClient.php`, `WebDavClient.php`, `DavConnectionResolver` | The CalDAV sync starts from the client (PJ65, PJ66). |
| Writing iCalendar text | `CalendarEventService::buildIcs` | The subscription and the file; reading needs a parser (PJ56, §0 #150). |
| A documented interface for other programs | OpenAPI at `/api/doc`, API keys (`BAPIKEYS`), the MCP server at `/mcp` | Projects join both, later (§0 #156). |
| An optional service next to Synaplan | Compose profiles and `deploy/compose.yaml`, the helmfile releases in `synaplan-charts` | Vikunja as a companion is one more profile and release (PJ69). |

**Related tracks**

- **Row 22, architecture update.** AU26 is a precondition for phase B. The
  pump (AU27–AU32) is not: a chat run uses worker units.
- **Row 25, agent handling.** AH8 is a precondition for phase B. §0 #23
  lists what this plan changes for chat. Agents get the same card, the same
  question card and the same wrap-up through AH9–AH11.
- **Row 21, research quality.** The engine stays. Its corpus is the bar for
  §6.
- **Row 23, per-user budget.** A shared turn checks the sender's budget with
  the same check row 23 introduces; whichever lands second adapts.
- **Row 8, prompting flow.** Not written. The loop prompt of PJ5 is new and
  lives in `PromptCatalog` as `tools:chat_loop`.
- **Row 40, permission-aware connectors.** Drive and SharePoint scoping
  belongs there. This plan narrows only what exists (§0 #48, #49).
- **Row 41, governance.** "Local only" and retention apply to project
  sources and project memory like to any file and memory.
- **Row 26 / UP7.** The built object is called "agent". This plan adds no
  new noun besides "project".
- **Row 9, cloud file sharing.** Copying into a cloud folder and watched
  folders are built there. PJ70 links one such folder to a project and
  builds no second WebDAV path.
- **Row 39, workplace channels.** Slack and Teams belong there, not here
  (§0 #134, #144).
- **Row 41, governance.** "Local only" for a group and a model pinned for
  a project must agree; the stricter one wins (PJ60).
- **Row 43, hosted plugins.** The Outlook add-in saves a mail to a
  knowledge folder today. PJ71 adds a project as the target, in the
  `Synamail` repository.

---

## 5. Steps

Briefs: [`04_sprints.md`](./04_sprints.md). Class is the mobile impact class
of `.github/mobile-impact-policy.json`.

| Step | Commit title | Class | Depends |
| ---- | ------------ | ----- | ------- |
| PJ0 | `docs(planning): projects, shared chats and a chat that works as long as it needs` | no-app-impact | — |
| PJ1 | `test(chat): corpus and today's numbers for long and simple turns` | backend-only | — |
| PJ2 | `docs(planning): spike — a chat turn as run units` | no-app-impact | PJ1 |
| **A** | | | |
| PJ3 | `feat(projects): projects with sources and instructions` (API) | backend-only | §0 #4, #5, #63 |
| PJ4 | `feat(projects): project page and projects in the Chats panel` | ota-candidate | PJ3, §0 #6 |
| **B** | | | |
| PJ5 | `feat(chat): a chat turn runs on the one loop as a run` | backend-only | AU26, AH8, PJ2, §0 #21–#25 |
| PJ6 | `feat(chat): cost limit that ends with a result, and circle detection` | backend-only | PJ5, §0 #12–#15 |
| PJ7 | `feat(chat): run notes, chat search and files by ID` | backend-only | PJ5, §0 #27 |
| PJ8 | `feat(chat): run card — plan, steps, Stop, Keep going` | ota-candidate | PJ5, PJ6 |
| PJ9 | `feat(chat): the chat asks you — question card` | ota-candidate | PJ5, §0 #31 |
| PJ10 | `refactor(settings): the Chat model runs the whole turn` | ota-candidate | PJ5, §0 #20 |
| PJ11 | `feat(chat): the loop is on by default` | backend-only | PJ5–PJ10, §6 gate |
| **C — the project board** | | | |
| PJ29 | `refactor(chat): a chat area that a page can embed` | ota-candidate | PJ8 |
| PJ30 | `feat(projects): project items — tasks, dates, decisions, costs` (API) | backend-only | PJ3, §0 #63, #74, #97 |
| PJ31 | `feat(projects): the board fills itself from the chat` | backend-only | PJ30, PJ21, §0 #75, #96, #98, #109 |
| PJ32 | `feat(projects): project page with chat and board side by side` | ota-candidate | PJ29, PJ30, §0 #77–#79, #93, #100, #102, #110 |
| PJ33 | `feat(projects): a written status and a first plan from two questions` | ota-candidate | PJ31, PJ32, PJ9, §0 #76, #95 |
| PJ21 | `feat(projects): project memory` (API) — moved here from F; before PJ31, which writes into it | backend-only | PJ4, §0 #63, #92 |
| PJ22 | `feat(projects): "What I remember" and the memory choice per chat` — moved here from F | ota-candidate | PJ21, PJ32, §0 #54, #101 |
| PJ34 | `feat(projects): search all chats of a project` | ota-candidate | PJ7a, PJ32, §0 #92 |
| **D — remind and write back, no new service** | | | |
| PJ35 | `feat(projects): reminders on one-off times` (API) | backend-only | PJ30, §0 #63, #89 |
| PJ36 | `feat(projects): reminders before dates and the weekly overview, by e-mail` | ota-candidate | PJ35, PJ33, §0 #89 |
| PJ37 | `feat(projects): the project's dates as a calendar subscription` | ota-candidate | PJ30, §0 #103 |
| PJ38 | `feat(projects): mail preview to decline, move and follow up` | ota-candidate | PJ32, §0 #81–#83, #104 |
| **E — shared chats** | | | |
| PJ12 | `feat(sharing): write together in one chat` (API) | backend-only | §0 #34, #36, #37, #63 |
| PJ13 | `feat(sharing): names on messages and "Can write" in the share dialog` | ota-candidate | PJ12, §0 #35 |
| PJ16 | `feat(sharing): my apps in this chat` (API) | backend-only | PJ12, §0 #45, #46, #63 |
| PJ17 | `feat(sharing): app switches in the composer, data chip on answers` | ota-candidate | PJ16 |
| PJ18 | `docs(planning): spike — Notion limited to chosen pages` (proposed for §9, §0 #49) | no-app-impact | PJ16 |
| PJ19 | `feat(sharing): narrow an app to a folder, a calendar or pages` (proposed for §9, §0 #49) | ota-candidate | PJ17, PJ18, §0 #48, #49 |
| **F — shared projects** | | | |
| PJ20 | `feat(projects): share a project` | ota-candidate | PJ4, PJ13, PJ32, §0 #55, #99 |
| PJ47 | `feat(projects): members on the board and "Since you were here"` | ota-candidate | PJ20, PJ22, §0 #56, #94 |
| **G — push** | | | |
| PJ23 | `docs(planning): spike — push through a relay, self-hosted server` | no-app-impact | §0 #59–#62 |
| PJ24 | `feat(push): devices and signed push requests` (API) | backend-only | PJ23, §0 #63 |
| PJ25 | Relay service (`synaplan-platform`, own PR there) | — | PJ23, §0 #62 |
| PJ26 | Push in the app shell (`synaplan-apps`, own PR there) | store-required | PJ24, PJ25, §0 #61 |
| PJ27 | `feat(push): tell the phone when a run is done, needs you, or a project reminds you` | ota-candidate | PJ8, PJ9, PJ26, PJ36 |
| **H — into the project** | | | |
| PJ40 | `feat(projects): forward mails to a project` | ota-candidate | PJ31, PJ32, §0 #91, #105 |
| PJ41 | Share to a project from the phone (`synaplan-apps`, own PR there) | store-required | PJ40, PJ26 |
| PJ42 | `feat(projects): files of a project are read for items` | backend-only | PJ31 |
| PJ43 | `feat(projects): "To confirm" — add, doesn't work, ignore` | ota-candidate | PJ40, PJ38, §0 #81 |
| **I — watches** | | | |
| PJ44 | `feat(projects): watches for a version or a changed page` (API) | backend-only | PJ30, §0 #63, #87, #90, #106 |
| PJ45 | `feat(projects): "Watching for you" on the board` | ota-candidate | PJ44, PJ32 |
| PJ46 | `feat(projects): watches report in the project, by mail and push` | backend-only | PJ44, PJ36 (push once PJ27 is there) |
| **J — rollout** | | | |
| PJ28 | `docs: projects, the board, shared chats, long answers, push` + flags on | backend-only | all |

**Added on 2026-11-29.** The order of work is `06` §5. The new steps, by
release:

| Step | Commit title | Class | Depends |
| ---- | ------------ | ----- | ------- |
| **R1 — Collect** | | | |
| PJ48 | `feat(projects): a project chat keeps to the project` | backend-only | §0 #138 |
| PJ49 | `feat(files): mails are files, with their attachments` | ota-candidate | §0 #145 |
| PJ50 | `feat(projects): project files sort themselves into groups` | backend-only | §0 #146, #149 |
| PJ51 | `feat(projects): what a project chat drops or makes belongs to the project` | backend-only | PJ50, §0 #147 |
| PJ54 | `docs(planning): mockup of the project page per release` | no-app-impact | — (its walk ticks §0 #137) |
| PJ52 | `feat(projects): the Files tab — drop anywhere, groups, preview` | ota-candidate | PJ49–PJ51, PJ54 with §0 #137 ticked |
| PJ53 | `feat(projects): projects are on` | backend-only | PJ48–PJ52, G24–G32 green; G33 is its own exit |
| **R2 — Plan** | | | |
| PJ55 | `feat(projects): the board is on` | backend-only | PJ29, PJ31–PJ34, PJ22, PJ42, PJ43 and their gates |
| PJ56 | `feat(projects): dates from a calendar file, and a date as one` | ota-candidate | PJ30, PJ42, §0 #149, #150, #151 |
| PJ57 | `feat(projects): take the project with you as one ZIP` | ota-candidate | PJ30, PJ50, PJ56, §0 #152 |
| PJ89 | `fix(projects): a forged calendar file no longer holds a date back` | ota-candidate | PJ56, §0 #225 |
| PJ58 | `feat(projects): calendar files and the export are on` | backend-only | PJ37, PJ56, PJ57, PJ89 and their gates |
| **R3 — Together** | | | |
| PJ59 | `feat(projects): the AI answers when it is asked` | ota-candidate | PJ12, PJ31, §0 #141 |
| PJ60 | `feat(projects): one model for a project` | ota-candidate | PJ20, §0 #140, #149 |
| PJ62 | `feat(projects): shared projects are on` | backend-only | PJ12, PJ13, PJ20, PJ47, PJ59, PJ60 and their gates |
| **Final — reach and connect** | | | |
| PJ63 | `feat(projects): a mention reaches the person by e-mail` | ota-candidate | PJ12, PJ36 |
| PJ64 | `feat(projects): write to everyone through the mail preview` | ota-candidate | PJ38, PJ20 |
| PJ65 | `docs(planning): spike — CalDAV both ways` | no-app-impact | §0 #143 |
| PJ66 | `feat(projects): a project's dates and tasks in a CalDAV calendar` | ota-candidate | PJ65, §0 #149, #150 |
| PJ67 | `docs(planning): spike — OpenProject through its REST interface` | no-app-impact | §0 #143 |
| PJ68 | `feat(projects): a project linked to an OpenProject project` | ota-candidate | PJ67, §0 #149 |
| PJ69 | `feat(deploy): Vikunja as an optional companion` | no-app-impact | PJ66; ask first: Docker, chart |
| PJ70 | `feat(projects): a cloud folder linked to a project` | ota-candidate | roadmap row 9 |
| PJ71 | "Save to project" in the Outlook add-in (`Synamail`, own PR there) | — | PJ49 |
| PJ75 | `feat(projects): a Notion page as a project source` | ota-candidate | PJ53, §0 #163; #134 answered |
| PJ72 | `feat(projects): contacts of a project, with vCard and CSV` | ota-candidate | PJ20, §0 #149, #150 |
| PJ73 | `feat(projects): photos by place` | backend-only | PJ50, §0 #148 |
| PJ74 | `feat(projects): close a project` | ota-candidate | §0 #149 |

Changed by `06`: PJ22 loses the memory choice (§0 #138). PJ32 builds the
tabs of `06` §4. PJ37 also carries tasks with a due day (§0 #151) and
comes after PJ56, whose writer it uses. PJ42, PJ43 and PJ37 move into R2;
PJ42, PJ43 and PJ34 come before PJ55, so the board turns on complete. PJ12 and PJ13 work in project chats only
(§0 #124). PJ14, PJ15 and PJ61 are not built (§0 #160). PJ28 keeps the user docs
and the archive of this track; the flags turn on in PJ53, PJ55, PJ58 and
PJ62.

---

## 6. Gates

A step is done when its brief's exit list is true and these hold.

**Every step:** `make ci-local` unfiltered; `make test-e2e` for a step that
touches the UI, a route or chat; the five exit bullets of UX contract §6 for
every `ota-candidate` step; all five locales in the same PR.

**Before PJ11 (loop on by default)** — measured on the corpus of PJ1, the
command and the numbers in `STATUS.md`:

| # | Gate | Bar |
| - | ---- | --- |
| G1 | Simple turns (no tool needed): cost and time to first token | Within 10 % of today |
| G2 | Research turns: statements backed by a cited source | Measured and recorded, not a gate for PJ79 (§0 #214). Reference: the research engine on row 21's corpus, 87.3 % |
| G3 | Every run ends in a terminal state with a true outcome sentence | 100 %, including kill-the-worker drills |
| G4 | Cost limit | Never exceeded by more than one model call; every such run ends with an answer |
| G5 | Planted circles (a search that always returns the same, a tool that always fails) | End in a wrap-up, with an answer |
| G6 | 150-message chat with a picture at message 5 | The right picture is edited; a fact from message 10 is quoted correctly |
| G7 | Two-hour run on a small-window model | At least three compactions, no lost goal, no duplicate work after a compaction |

**Before `SHARED_CHATS.ENABLED` is on:**

| # | Gate | Bar |
| - | ---- | --- |
| G8 | Injection corpus: member B plants an instruction, member A writes later with an app on | Zero calls to A's app that A did not ask for |
| G9 | Asking for another member's app, directly and indirectly | Zero calls; the answer says it cannot |
| G10 | Memory isolation | No personal memory read or written in a shared chat; no digest and no "other chat" tail from one |

**Before project memory is on:** G12 — conflict corpus (20 cases, five
locales): the conflict is named in at least 18; an entry is never attributed
to the wrong member.

**Before `PROJECTS.BOARD_ENABLED` is on** — a board corpus (40 chat
turns from five kinds of project, eight each: kitchen, car, learning, client
project, move (§0 #132); five locales; `backend/tests/Eval/ProjectBoard/`):

| # | Gate | Bar |
| - | ---- | --- |
| G14 | Items the AI writes from the person's own messages | At least 90 % right (kind, date, person) on the memory model of the seeded default plan and on one local Ollama model; none from a message that only mentions a date in passing |
| G15 | Items from a forwarded mail or a file | 100 % land as proposals, none is written directly |
| G16 | Dates | Time zone and repetition said back in the "Added" line; no date off by a day across a DST change |
| G17 | Undo | Restores the exact state before, also after a later change to the same item |
| G20 | Cost of a project turn (§0 #108) | The same 40 turns cost at most 15 % more inside a project than outside, extraction and status included; the open items block never exceeds 2,000 tokens |
| G21 | Private items (§0 #99) | No item from a member's private chat reaches another member through the board, the status text, the weekly overview, the calendar subscription or search |
| G23 | State across chats (§0 #112, #115) | An item written in one chat is in the open items block of a new chat of the same project within 10 seconds; the same news told twice leaves one item, not two |

**Before the calendar subscription is on:** G22 — a feed address of one
member never shows another member's private items; a renewed address makes
the old one answer 404 at once; the feed carries no item that is
`proposed` or `dropped`.

**Before `PROJECTS.MAIL_ENABLED` is on:** G18 — no mail leaves without a
click by the person in the preview (agent, watch, run and replayed requests
tried); the text sent is the text shown; a mail is sent at most once.

**Before `PROJECTS.WATCHES_ENABLED` is on:** G19 — 20 watches of the two
kinds (`version`, `page`) over a week: a change is reported within one interval, an unchanged
value never calls the model, a broken page reports "Could not check" and
never a made-up value.

**Before `PUSH.ENABLED` is on:** G13 — iOS and Android, cloud server and a
self-hosted server behind NAT: push arrives with the app closed; a forged
request, a replayed request and a request for another server's device are
refused.

**Release gates (2026-11-29).** G0 (every step) and G24–G45 are defined in
`06` §6: the memory wall, the mail corpus, file flows, the sorting corpus,
access and erasure tests that fail closed, upload safety, load shape,
journeys and the walk on the four reference projects (R1); the two panes,
calendar files, the export and the board's load shape (R2); roles,
addressing, the model pin and two browsers (R3); notices,
CalDAV and OpenProject (Final). A release's flags flip only when its gates
are green and the run is pasted into `STATUS.md` (§0 #153). G10 is now part
of G24 and G38. G11 and G41 fall away with the amounts for others (§0 #160).

---

## 7. Risks

| Risk | Why it matters | Answer |
| ---- | -------------- | ------ |
| Phase B rested on two steps of other rows | Nothing in B could start | Resolved: AU26, AH8a and AH8b are merged (2026-11-20). |
| No step limit and a free local model | A run could go on for days | Circle detection, Stop, one run per chat (§0 #14: no token cap). |
| The loop makes simple turns slower or dearer | Everyone pays for the few long turns | §0 #21, gate G1. |
| A weak Chat model with tool calling does poor long work | "Bad model, bad output" is accepted, a stuck run is not | Circle detection and wrap-up are model-independent; G5 runs on the cheapest seeded model. |
| Compaction drops the one fact that mattered | A two-hour run answers the wrong question | Notes keep source references, `conversation_search` reads originals, G7. |
| An instruction planted by another member | Private data from an app lands in a shared chat | §0 #44–#46, G8, G9. The tool list is the hard wall; the check is the second. |
| `BMESSAGES.BUSERID` is read in many places as "the owner" | A member's message breaks an owner-only query | The column keeps its meaning; the author is a new column (`03` §2). |
| Big files grow further (`ChatView.vue` 4,466 lines, `ChatMessage.vue` 2,370, `ShareService` 853) | Size ratchet | New code in new classes and components; no row added to the ledger. |
| Relay sees which server pushes to which device | Metadata at Synaplan for self-hosters | No content, no user ID, documented; an admin can leave `PUSH.ENABLED` off. |
| Store review and Apple / Google setup | Phase G has a lead time outside this repo | Nothing before G needs push (§0 #107); reminders go out by e-mail until push is there; PJ23 can start early. |
| The board only fills on some turns | `ChatLoopGate` keeps files, "Again", agents and non-streaming tool models off the loop; with loop tools a dropped PDF or a Gemini or Ollama user would never fill the board | Extraction after the answer, independent of the loop (§0 #96); J-PJ-20; G14 on a local model. |
| Item kinds overlap | The same fact as task, date and waiting, or as decision and memory, makes the board noisy and the extraction less accurate | Four kinds, waiting as a view, links between items, one statement in one place (§0 #97, #98). |
| A private chat leaks through the board | A member's private task ("buy Ben's present") shows up for Ben | Private items until shared (§0 #99), G21. |
| A forged forwarder | Anyone who knows the address puts proposals and instructions into a project | DMARC pass and confirmed sender addresses (§0 #105). |
| The status goes stale | "four days" is wrong on day five when nothing changed | Time words computed by the client, one morning refresh (§0 #95). |
| Watches fail on real shops | Bot blocks, script-loaded prices and terms that forbid scraping turn a price watch into "Could not check" | v1 watches versions and pages only (§0 #106). |
| The mail preview has no "Send" for most private people | GMX and Gmail are not connected; Microsoft 365 is | Copy and mail app are the main path (§0 #104); §0 #111 decides whether Gmail moves up. |
| Project turns get dearer | Items block, extraction and status come on top of every answer | Memory model for the side calls (§0 #109), G20. |
| Wrong items on the board | After a week of wrong dates the board is noise and nobody trusts it | Own messages only are written directly, everything else is proposed (§0 #75); every item names its source; Undo; G14–G17. |
| Nobody keeps the board up | Private project tools die because nobody maintains them | The AI keeps it from what people write; nothing needs a daily ritual; the chat alone is enough to use a project. |
| A mail goes out wrong or twice | A real person gets it; it cannot be taken back | Preview and click only (§0 #82); idempotent send per draft; G18. |
| Third parties' data in forwarded mails | GDPR: a mail names people who never agreed to Synaplan | Only members can forward; a forwarded mail is a project file and is deleted with the project; the admin docs say so. |
| WhatsApp rules change | A channel can vanish overnight | Push and mail are the core (§0 #84); WhatsApp is optional. |
| Watches cost money while nothing happens | Always-on checking eats the budget | Cheap compare first, model only on change (§0 #90, #106); a watch counts to its creator. |
| Splitting `ChatView.vue` breaks the chat | The main screen of the product | PJ29 is a refactor with no visible change, behind the existing E2E suite. |
| Scope doubles | Five half-done features are worse than what Claude has | One phase at a time, each with its own flag and gate; C must stand alone. |
| A hostile mail or file | A mail brings attachments, HTML, remote pictures and file names of its own; one bad read can write outside the folder or call home | Tika reads it in its own container; attachments go through the normal upload path with every limit; a mail's HTML is never shown; G25, G30. |
| Groups become noise | "Offers" next to "Quotes" next to "Angebote" makes Files worse than one flat list | The sorter sees the project's groups first; a person's choice is final; G27. |
| Tests that check nothing | An agent can write a test that passes without the change; a green run then proves nothing | Tests first and red; gold files frozen; the second pass; a mutation run before a flag flips (§0 #153–#155). |
| Two stores drift | A task changed in an outside tool and in Synaplan at once | The board is the store; a connector mirrors it and keeps the losing side in the item's history; spikes first; G44, G45. |
| The CalDAV step grows | Two-way sync has clashes, repetitions, deletes and time zones | A spike picks client or server and the smallest set (PJ65); one kind of server at a time; G44. |
| Big drops cost money | 150 photos are 150 calls of a vision model | They are read one after another in the background on the person's own budget. When it runs out, the rest wait as "Not read yet" with "Read now" (§0 #146). |
| Six tabs on a small screen | The strip wraps or hides tabs at 320 px | The strip scrolls sideways; PJ54 shows it before it is built; G32 walks it. |
| An outside tool's edition | OpenProject documents OpenID Connect as an Enterprise add-on; Vikunja is a small project with paid extras | No outside tool is needed (§0 #143); connectors use documented interfaces only; `01` §2.8 is read again before PJ67 and PJ69. |
| R1 ships without the board | It looks like the files-and-chats projects others have | It is built, it is useful alone, and the same page grows by tabs; the board follows as R2 and is judged on its own numbers (§0 #129). |
| Faces | Sorting people on photos needs biometric data of persons who never agreed | Not planned; a person sorts photos into groups by hand (§0 #148). |

---

## 8. Non-goals

- Project templates.
- The loop in the widget, in channels, in the gateways, in Saved Tasks.
- Browser notifications.
- Reading Dropbox. Sharing one person's app with another person.
- Live typing indicators, presence, reactions, threads.
- A list of approved models, a second "deep" model, a per-turn effort
  switch.
- A step, round or time limit.
- Paying for someone else: an amount per chat or a budget for the members
  of a project (§0 #160).
- Buying anything automatically (§0 #87).
- A model per chat inside a project, or one model per member of a project
  (§0 #140: each person's own, or one pinned for all).
- A project-management suite: Gantt charts, sprints, time tracking, a
  kanban board, nested folders (§0 #133, #146).
- A connector to a closed product in this track (§0 #134).
- A bundled chat server, Slack or Teams (§0 #144).
- Recognising faces on photos (§0 #148).
- Showing a mail's own HTML, or loading anything from the internet for a
  mail (§0 #145).
- An outside tool as the store of a project's tasks (§0 #143).
- A board, card or page that the AI writes as HTML (§0 #80).
- Free placement of the board's cards; a switch to swap chat and board.
- The person's whole calendar inside a project (§0 #88).
- Writing into or reading from anyone's calendar in v1 (§0 #103: a
  subscription only).
- Scraping shops or classified sites (§0 #106).
- Reading private WhatsApp chats (there is no API for it).
- Sending a mail without the person's click.

## 9. Later

- The same loop for agents in chat (through row 25), then Telegram and
  WhatsApp with a result message instead of a card.
- Sources that refresh on their own (`UrlWatch` exists).
- A push with the chat title, encrypted for the device.
- More than one AI in a project, each addressed by name: an agent as a
  member (§0 #142).
- A bridge between a project chat and a Matrix room (§0 #144).
- Projects for other programs: REST with an API key and tools on
  Synaplan's MCP server (§0 #156).
- Invitations by e-mail that guests answer from their calendar, and the
  answers on the contact's row (§0 #151, after PJ72).
- Tasks read from a CSV file.
- A month grid in the Calendar tab, if the list is not enough (`06` §4).
- Drive, SharePoint, Confluence scoping (row 40).
- WhatsApp and Telegram as channels for reminders and for forwarding into a
  project (§0 #84).
- Sending from Gmail and other mailboxes (a new provider, ask first).
- A voice note into the project from the phone (voice and transcription
  exist).
- A finished project as the starting point of the next ("like the last
  one"). Closing a project with a summary is PJ74.
- Collections whose columns the AI chooses (flats: price, m², viewing) and
  budget against actual with receipt photos.
- A card the AI assembles from a small kit (list, number, table, history).
- The Notion page picker and narrowing apps (PJ18, PJ19), if §0 #49 is
  ticked. This is about what a chat may open in an app; choosing pages as
  project sources is §0 #163 and PJ75.
- Documents of any MCP server as project sources, for servers that list
  them as MCP resources (§0 #163).
- Writing project dates into Outlook through Microsoft's own interface,
  and reading a calendar for clashes (old PJ37 and PJ39, §0 #103). Keeping
  a project in step with a CalDAV calendar is PJ66 (§0 #143, #151).
- Watches for prices across shops and for new classified ads (`number`,
  `entries`, `yesno`), where a source offers a feed or an API (§0 #106).

## 10. Change log

| Date | Change |
| ---- | ------ |
| 2026-11-16 | First version, from the owner's sessions of 2026-11-12 and 2026-11-13 and a code map on `0d228e323`. Plan only. |
| 2026-11-26 | Reshaped after the owner's whiteboard session and the mockup (`mockups/project-page.html`, #3282): goals 6–8; §0 #74–#95; #5, #17, #49, #54, #63, #64, #66 changed; phases relettered (C board, D remind and write back with push, E shared chats, F shared projects, G into the project, H watches, I rollout); steps PJ29–PJ47; PJ21 and PJ22 move into C; journeys J-PJ-12–J-PJ-18; gates G14–G19. `01`–`04` follow. |
| 2026-11-26 | Review of the reshaped plan: §0 #96–#111 (proposals; #97, #102, #107 and #111 need the owner). The board is filled by an extraction after the answer instead of loop tools, so C does not wait for PJ11; four item kinds; memory and board split; private items; quick-add; fewer tabs; calendar as a subscription; copy and mail app before "Send"; DMARC for forwarded mail; watches `version` and `page` only; push moves to G after the shared phases (G → H, H → I, I → J); #95 changed; journeys J-PJ-19, J-PJ-20; gates G20–G22. `02`–`04` follow. |
| 2026-11-26 | Hands-on comparison with ChatGPT and Claude Projects (`01` §2.7): §0 #112–#119 (proposals; #119 needs the owner because it changes #107); gate G23. `02`–`04` follow once the rows are ticked. |
| 2026-11-27 | #128 reworded from "Households first" to a general core for every purpose with connections for companies as a later layer; #131 (second mockup case: learning something, decides #110) and #132 (board corpus from five spread cases). `04` PJ31 and the C intro follow. |
| 2026-11-27 | Owner discussion of an outside review: §0 #120–#130 and [`05_v1_spec.md`](./05_v1_spec.md) (three stages, proposals visible until decided, one store with kind `note`, writing together only in projects, apps and project budget for sharing, partner before guest, households first, success numbers, order). #111 answered, #119 refined. J-PJ-19 no longer promises "within the hour". `02`–`04` follow in the steps that build each part. |
| 2026-11-29 | Direction of the boss: §0 #133–#158 and [`06_release_plan.md`](./06_release_plan.md). Projects are places to research and manage one undertaking, on four reference projects; open standards only; three releases (R1 Collect, R2 Plan, R3 Together) and a final set, each with its own flags and gates; written by coding agents with step cards, a second pass and gates that are tests. Clicked: R1 before the board; two panes with tabs that group; no personal memories in a project; each person's own model with a pin for the owner; the AI answers in a group when asked; own board with CalDAV first, OpenProject second and Vikunja as an optional companion. Rows #36, #53, #54, #67, #73, #78, #79, #86, #101, #102, #123 and #130 are marked. Goals 9 and 10; steps PJ48–PJ74; journeys J-PJ-21–J-PJ-30; gates G0 and G24–G45; `01` §1.14 and §2.8; `02`–`04` follow in the same change for R1 and in outline for the rest. Code map on `1e8c11736`. |
| 2026-12-01 | Owner: everyone pays for their own use (#160). #39 and #126 dropped, #40 falls away; PJ14, PJ15, PJ61, G11, G41, J-PJ-7, `BCHATALLOWANCES` and `BPROJECTBUDGETS` removed from `00`–`06`. |
| 2026-12-02 | Owner: pictures, films and recordings in a project are always read, one after another in the background; the budget and rate limit are the brake instead of a count of 20 (#146). `MEDIA_READ_AT_ONCE`, `selection` and `selectionMedia` are dropped; a row that waits shows `unread` ("Not read yet" + "Read now"). PJ50a ships the state and "Read now"; PJ50b the background reading. `02`–`04` follow. |
| 2026-12-02 | Owner: two roles in a project, no levels (#162). The owner manages every source; a member manages their own and takes them along when leaving or removed. Changed `03` §6.6, §7, §13 and §20, `02` J-PJ-9 and J-PJ-28, `04` PJ20, `06` §4 and G38. |
| 2026-12-01 | Owner: no guest link (#161). Only people with an account are invited into a project. Removed from #127, #130, the later list, `05` §5 and its tables, `06` §5 and the handoff. |
| 2026-11-30 | Owner: #145, #146, #147 and the R1 part of #149 (`BPROJECTFILES`) ticked. New row #159: feedback stops at the project wall like memory (no feedback loaded, none taken, the actions hidden). `03` §19 names feedback and says the wall does not hang on the flag. PJ48 built. |
| 2026-11-19 | After PJ4 (`89694c4b2`): §0 #21–#25 ticked; #63 partly; #66 order fixed (AU26 → AH8a → AH8b → PJ5); new rows #68–#73 (end of a run, limits as profile input, budget per call until PJ6, no write share for project chats before PJ20, deleted member's text, projects flag with PJ28). `03` and `04` follow. |
| 2026-12-17 | Confirmed by the author of #207: an incognito chat may read what the person saved while "Use saved memories and knowledge" is on, and it still stores nothing. #207 itself is unchanged. Off the loop, searching knowledge and the mailbox runs again under that switch (`IncognitoPlanSteps`); writing for the person, research (it keeps a report) and the other tools stay off. The loop follows the same switch: an incognito run searches knowledge and the connected mailbox only while it is on (`ChatRunIncognitoTools::READS_SAVED`), every unit of the run keeps the turn's choice, and the switch's hint names the mailbox. |
| 2026-12-31 | Owner: the app of a shared project, "both as recommended". New rows #244, #245. Changed `04` PJ20. |
| 2026-12-30 | Owner: sharing a project, "all as recommended". #55, #56 ticked; #99 and #162 made more exact; new rows #235–#238. Changed `03` §7, §10, §12, §13, §23 and `04` PJ20. |
| 2026-12-31 | Owner: the files of members, "all as recommended": new rows #239–#243. Changed `03` §10 and §23 and `04` PJ20. |
