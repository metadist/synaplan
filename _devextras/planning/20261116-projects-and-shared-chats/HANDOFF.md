# HANDOFF — Projects and shared chats

**Last updated 2026-12-28. Start with "Update 2026-12-24" in section 0,
which is on the state of 2026-12-28: what is done, what is next and what to
watch. It wins over everything below it; after it the newer update wins
over the older one. All steps before PJ55 are merged. PJ55, which turns the
board on, is under way: G14, G20, G34 and G37 are met (G14 on a local model
is 78 %, which the owner accepted). The next task is the board for
administrators, and it needs the owner's yes first.**

Stand: 2026-12-07. Release-Plan (`06_release_plan.md`, §0 #133–#158): drei Releases
und ein Schlussblock, jedes mit eigenen Flags und Gates, gebaut von Coding-Agenten
mit Schrittkarten. Code-Stand: **PJ48–PJ51 sind gemergt** (PJ51 als #3492), dazu
#3499 (Bibliothek und Datei-Auswahl lesen wieder Dateien mit Projekt-Herkunft). Alle
Flags dieses Tracks sind aus. **PJ54 (Mockup) ist gemergt und durchgegangen
(§0 #137 getickt, #158 offen); PJ52 (Tab "Dateien") ist gemergt (#3514);
als Nächstes PJ53** (Abschnitt 9). Jede Person zahlt ihre eigene Nutzung (§0 #160); das
Projektbudget PJ61 und die Beträge pro Chat (PJ14, PJ15) sind gestrichen.
Die Abschnitte 1, 2 (PJ49–PJ51), 6 (PJ49–PJ51), 8, 9 und 10 sind auf diesem Stand;
der Rest von 2–7 und 11 beschreibt den Code bis PJ7b und gilt weiter. Geschrieben für
einen Agenten ohne Zugriff auf den bisherigen Chat. Jede Aussage wurde gegen `main`
und die Planungsdateien geprüft. Was nicht geprüft wurde, steht unter "Nicht
verifiziert".

Lies zuerst: `/AGENTS.md` (die Schleife und das Gate), dann in diesem Ordner
`06_release_plan.md` (was ein Projekt ist, die Releases, die Seite, die Schritte in
Reihenfolge, die Gates und in §7 die Arbeitsweise: Schrittkarte, Stopp-Regeln,
zweiter Durchgang). Danach
`STATUS.md` (Schrittprotokoll), `04_sprints.md` (die Briefs PJ0–PJ74),
`00_master_plan.md` §0 (Entscheidungstabelle, ☐ = offen) und `03_contracts.md`
(§1.1 ist der Vertrag für PJ5). Für den Kernel:
`../20261023-agent-handling/STATUS.md` (AH8a, AH8b). Für den Loop:
`../20261021-architecture-update/STATUS.md` (AU26).

## 0. Update 2026-12-08 — read this first

This section is newer than everything below and wins where they differ. It
is in English because text that leaves the chat is English from now on
(owner's rule); the older sections stay as they are.

### Update 2026-12-30 — PJ59, the AI answers when it is asked

Built, behind `PROJECTS.SHARING_ENABLED`, off. Detail: `STATUS.md`,
2026-12-30; the rule: `03` §24.1. What to know before you write there:

- **Three places decide, each one thing.** `ProjectChatAddressing` whether
  a text names the AI (no model, no database), `TalkAmongPeople` whether a
  turn gets an answer, `ChatMembers::othersWhoMayWrite()` who else may write
  now. PJ20 reached the rule by extending the last one, nothing else.
- **It is asked while the chat is locked, for every message**, and never
  remembered. A message for the others does not wait for a running answer.
- **`among_people` marks such a message** (`MessageMeta`). Whoever looks for
  "the last question" of a chat has to pass it over.
- **Whose words fill the board** is decided in `ProjectBoardVoices` and
  nowhere else: the owner's, and in a shared project its members' too.
  `ProjectBoardExchange` only finds what a person said.
- **A control that asks the AI sends `asksAi=1`.** A new button that starts
  an answer needs it, or it stays silent where others may write.
- **`TalkAmongPeople` needs the names of the others** to tell "@Ki Nguyen"
  from "@KI". Whoever extends `othersWhoMayWrite()` keeps them in it.

### Update 2026-12-29 — PJ89, forged calendar files

Built, behind the same flag, off. Detail: `STATUS.md`, 2026-12-29; the
rules: `03` §21. What to know before you write there:

- **Only a yes raises the bar.** `BSOURCEVERSION` is the version the date
  holds, not the last one seen. Never write it for a change that is only
  asked or was refused; the question carries its event in `BPROPOSAL`.
- **`CalendarVersions` decides what is news**, nothing else does. Change
  the version only through `holdSourceEvent()` and `refuseSourceVersion()`
  of the item, so an undo finds it (`ProjectItemSnapshot`, `sourceEvent`).
- **Never keep or show the organizer's address.** Only its hash is stored,
  and the hash of an address can be guessed, so it stays out of every
  answer and log too.
- **Several questions on one date** go through `ProjectItemQuestions`: the
  latest version is shown, the others wait in `behind`. Never set the
  question of a calendar file on the item directly, or one gets lost.
- **A new outcome of a file is not a new value of `calendar`.** The app
  checks that list and refuses the whole answer over an unknown value; so
  `older` goes out as `calendarOlder` beside `nothing`.

### Update 2026-12-29 — PJ37, the calendar subscription

Built, behind the same `PROJECTS_CALENDAR_FEED_ENABLED`, off. Detail and
numbers: `STATUS.md`, 2026-12-29. What to know before you write there:

- **The path is the key.** `GET /projects/feed/{token}.ics` has a firewall
  of its own without a sign-in. Never log, trace or link that path;
  `CalendarFeedAddressMask` cleans the application's log, not a proxy's.
- **One 404 for every reason**, from one place (`ProjectCalendarFeed::open()` and
  `ProjectFeedGate`),
  asked at every read. The right to the project goes through
  `ProjectService::get()`, so the roles of R3 (PJ20) reach the feed by
  themselves. When a member is removed, delete their row as well.
- **A new column that the file shows** goes into
  `ProjectItemRepository::feedState()` too, or a calendar gets 304 for a
  date that changed. When the writer writes the same item another way,
  raise `ProjectCalendarFeed::FORMAT`.
- **One writer.** `ProjectCalendarWriter::feed()` and `write()` share the
  event.

### Update 2026-12-28 — PJ56, calendar files

Two pull requests, #4207 (a date as a calendar file, merged) and #4227
(dates from a calendar file); the owner merges. The flag
`PROJECTS_CALENDAR_FEED_ENABLED` is off. Detail and numbers: `STATUS.md`,
2026-12-28. What to know before you write there:

- **The file is a stranger's.** `CalendarFileText::check()` counts bytes,
  lines, nesting and events on the raw text. Nothing may parse before it.
- **Which version an event has** is one string that sorts (`seenAs()`): the
  sequence, the stamp, and `-C` for a cancellation. An event counts only
  when it is newer than the one the date holds (PJ89, see above).
- **Every way of writing locks first** (`lockDatesOfEvents()`), the same
  order as the board writer.
- **The corpus is the gate.** `backend/tests/Fixtures/calendar`: a file and
  its gold dates per case. A gold file is never changed to make a test pass.
- **PJ37** uses `ProjectCalendarWriter`, see the update above.

### Update 2026-12-24 — where the track stands, the track as a whole

Written for an agent without the chat. It wins over everything else in
this file where they differ. `STATUS.md` has the detail of every step; its
last entries are PJ22, PJ34, PJ42, PJ43 and PJ55.

**Done and merged since the update of 2026-12-23**

| What | Pull request |
| --- | --- |
| PJ22: the notes of a project under AI → Memory | #4092 |
| PJ42: files of a project are read for items | #4097 |
| PJ43: the card "To confirm" by source, "Add all" and "Reject all"; a click while the AI writes no longer loses the AI's changes | #4100 |
| PJ34: the search field of a project, and the same search for the AI in a project chat | #4109 |
| PJ55, first piece: the board's side calls run on the memory model | #4111 |
| PJ55, second piece: the counter "board opened" and Admin → Usage → Project board | #4114 |
| PJ55, third piece: the list of a large project is measured and has a test (G37); no product code | #4183 |
| PJ55, fourth piece: no fixed limit on items and files, long lists load and draw in parts (§0 #219, #220) | #4199 |
| PJ55, fifth piece: pictures of the project page in CI (G34) | #4201 |

Open: PJ57, a project as one ZIP (#4228), off by default. The board is off by default
(`PROJECTS_BOARD_ENABLED`); nothing was switched on. The project search
does not depend on the board: whoever has projects has it
(`PROJECTS_ENABLED`), and items appear in it only where the board is on.

**What is new in a project**

- **To confirm** (board on). Proposals are grouped by where they came
  from. Notes wait there too, and under AI → Memory.
- **Row locks.** The board writer locks the items it is about to change
  before it writes. Keep that order in new code that writes to the board;
  a test with two real connections covers the collisions.
- **Search.** `ProjectChatSearchRepository::VISIBLE` is the only rule for
  whose messages are found. Other members' private chats are never found.
  The field does not search the text inside files; the AI does.
- **Side calls** (extraction, files, the typed line, brief, status) run on
  the memory model through `ProjectSideModel`, by default `gpt-oss-120b`.
  The answer in the chat, and a plan it writes, stay on the chat model.
- **The numbers of §0 #129.** `BPROJECTBOARDOPENS` holds project, day and
  count, never who. `useProjectBoardOpened` counts one opening per visit
  and day, only while a board tab is really on screen. `ProjectBoardUsage`
  and `ProjectBoardRates` compute the panel. Below 20 cases it gives no
  verdict.

**PJ55: what is measured**

| Gate | State |
| --- | --- |
| G14 (right items) | met on `gpt-oss-120b`: 98.0 and 98.7 %, weakest kind 91.7 %. Another memory model needs a walk of `app:eval:project-board` |
| G20 (cost) | met: 5.7 % dearer than a turn outside a project at the same answer length, bar 15 % |
| G37 (large project) | met: 6 queries, bar 8; 100 to 124 KB as sent, bar 150 KB (§0 #218); above 1,000 items both hold for each part (§0 #219) |
| G34 (snapshots) | met: three pictures of the project page, compared in every full CI run (`docs/E2E_TESTING.md`, "Visual snapshots") |

**Next, in this order** (one topic, one pull request; the owner says when
each one starts)

1. **The board on for administrators** (`PROJECTS_BOARD_ENABLED=admins`),
   only after the owner's yes. Suggested to the owner: two to four weeks
   of real use, then paid accounts, because administrators alone are too
   few for the comparison of §0 #129.
2. **The board on for everyone**: a migration sets `PROJECTS.BOARD_ENABLED`
   to 1, only after the owner has read the numbers and said so. Stop and
   ask when undo is at 10 % or more, or accept at 60 % or less.
3. **After PJ55:** PJ56 (calendar files: built, two pull requests, flag
   off, see `STATUS.md` 2026-12-28), then PJ37 (calendar subscription, on
   the owner's word; its writer is `ProjectCalendarWriter`),
   PJ57 (export as ZIP: built, `dates.ics` in a second pull request), PJ58 (turns
   them on), then R3 with shared projects. `06` §5 has the order; their
   Ask rows in `00` §0 come first.
4. **R3 has started beside them, on 2026-12-28: PJ12**, writing together in
   a project chat, behind `PROJECTS.SHARING_ENABLED`, off. Part 1 (#4208)
   stores who wrote a message. Part 2 (#4250) says who may write and what
   such a chat does not see. Part 3 (`feat/shared-chat-order`) answers one
   message after the other (§0 #37). PJ13 brings it to the screen in two pull
   requests (§0 #233). The first: each person sees only their own tokens and
   costs, everywhere (§0 #227, #232, #4279). The second, the app (#4315):
   names, "Can write", waiting, the right buttons, and the others read an
   answer along (§0 #234); see `STATUS.md`, "PJ13, part 1" and "PJ13, the
   app". PJ20, sharing a project, is three pull requests (§0 #238). The
   first (`feat/share-a-project`) has the server: roles, inviting, leaving,
   and private things that stay private. The second has the files of members
   (`03` §23.1). The app is two more (§0 #244): `feat/project-people-tab` has
   the People tab, finding a project, what a member sees and losing access;
   `feat/project-member-app` has sharing a chat, "Show to everyone", names on
   notes and the Files tab for members. See `STATUS.md`, "PJ20, part 1", "PJ20, part 2" and "PJ20,
   the app".

**Owner decisions of 2026-12-24** (in force)

- "Add all" and "Reject all" per source, both with Undo. Notes stand in
  the card as well.
- The search finds chats, tasks, dates, notes, decisions, costs and file
  names, and is there for everyone who has projects.
- Side calls run on the memory model. This replaces the earlier decision
  for the person's chat model.
- A table of its own for "board opened", and the numbers in the admin
  area.

**Owner decisions of 2026-12-28** (in force)

- The 150 KB of G37 count after compression (§0 #218).
- The fixed limits on items and files go, in a pull request of their own,
  before the board is on for everyone (§0 #219). An operator may set a
  limit of their own; none is set by default (§0 #220).
- Calendar files (§0 #149 to #151, #221 to #224): four columns, two
  libraries, always as proposals, only running and coming dates, 1 MB and
  500 events per file, two pull requests.
- Writing together (PJ12): "Can write" on one chat of a project, for people
  and groups, before a whole project can be shared (§0 #34, #71). Answers
  come one after the other (§0 #37), on the model of whoever wrote
  (§0 #67). The column `BMESSAGES.BAUTHORID` (§0 #63).
- The export of a project (§0 #152): no size limit by default, no chats
  where the administrator turned their export off, and the phone app has
  it too. Google's Open Knowledge Format is left out.

**What to watch** (new; the lists in the updates below still hold)

- **No limits for the person.** The owner does not want fixed caps, on
  notes, items, files or calls. Only the quota limits hold. If something
  does not fit, split it, continue it later, or let the AI look it up.
- **A list of items or files may be only a part.** `GET …/items` and
  `GET …/sources` hand out at most 1,000 rows and `next`. New code in the
  browser takes the items from `useProjectItems`; while its `rest` is not
  null, some are still on their way or did not arrive, and a number that
  needs them is not shown. New code on the server that goes over the files
  of a project uses `FolderFileQuery` and loads no texts. New code that
  adds items or files asks `ProjectItemRoom` or `ProjectFileRows`, because
  an operator may have set a limit.
- **Sample files can cost money.** With the board on, opening a project
  sends every file the board has not read to the AI. Seed files without
  text, or stop `worker` first.
- **Test before the pull request, by hand and completely**: every change
  in the browser, failure cases, five languages, light and dark, phone
  width. Then say plainly what was not tested. On this stretch neither a
  real phone nor Safari on macOS was tested, only WebKit, Firefox and the
  iPhone simulator.
- **The third-week comparison shows a link, not a cause.** Whoever opens
  the board is more active anyway. Deleted projects are in none of the
  numbers.
- **The smaller memory model needs exact instructions.** An example in the
  language asked for helps; weekdays and repeats are given or checked in
  code. The status reads plainer than on Claude Sonnet 5, and a title now
  and then stays in its own language. Walk a changed prompt several times.
- **`ProjectWorkspace.vue` has 300 lines, the limit is 300**, and
  `createFileList()` in `useProjectFiles.ts` 99 of 100. New code for the
  project page goes into a file of its own.
- **The account of a chat and the person are two things** (PJ12).
  `Message::getUserId()` is the account the chat lies in: its messages, its
  answers, its project. `Message::personOf($message)` is who wrote: files,
  apps, memories, model, language and budget of a turn go by it. New code
  that runs for a message asks `personOf()`; `MessageAccountReadersTest`
  lists every place that means the account, with the reason.
- **A chat several people write in is a room of its own** (PJ12).
  `SharedChats::counts()` says whether it is one; a turn carries the answer
  as `SharedChats::TURN_OPTION`. New code that gives a turn something
  personal (a memory, an app, a file by its number, another chat, a note of
  the project) asks it first. `ChatWriters` says who may write, and is
  asked again at every step, because the right can be gone.
- **Merging needs the owner's word for each pull request**, also when CI
  is green. A "merge without review" covered only the one it was said for.
- **Ask first, short and simple**, when the plan leaves something open or
  makes no sense. Reply to the owner in German; everything else is
  English.

### Update 2026-12-23 — where the track stood

Older than the update above, which has what is next. The rest still
holds.

**Done and merged since the update of 2026-12-21**

| What | Pull request |
| --- | --- |
| PJ32 part 4: the Overview tab with its five cards | #4013 |
| A time said in a project chat is read on the person's clock | #4015 |
| A repeating date shows at its next occurrence | #4020 |
| PJ33 part 1: the written status on top of the Overview, `GET /projects/{uuid}/board` | #4025 |
| The typed line reads a day before today | #4027 |
| PJ33 part 2: the status is written anew when a project is opened | #4045 |
| The typed line reads "next Tuesday" on a Tuesday as the coming one | #4049 |
| The chat gets the coming 14 days with their weekdays | #4057 |
| What was said goes on the board while the chat asks back on a card | #4067 |
| `ProjectStatusTest` is bound to its day | #4070 |
| PJ33 part 3: a chat writes the first plan of a project (`project_plan`) | #4072 |
| A weekday written next to a date comes from the list of coming days | #4083 |
| A chat title stays in the language the person writes in | #4084 |
| A chat whose first answer starts with a question card gets its title | #4085 |

**What a project does now** (board on), on top of "What the project
page is now" in the update of 2026-12-21

- **Overview** has a written status on top (`BPROJECTS.BSTATUSTEXT`,
  `BSTATUSAT`). It is written after a change to the board (collected
  for 30 seconds) and when a project is opened and its status is of an
  earlier day (`POST /projects/{uuid}/board/refresh`, at most once in
  five minutes per project). There is no morning refresh. The time
  words ("for four days") are computed by the page, not written by the
  model. A status stays in the language of whoever changed last.
- **The first plan.** In a project chat whose board holds nothing
  confirmed, the run has the tool `project_plan`. It writes the steps
  at once; one line under the answer names them and one Undo takes all
  of them back. When something important is missing the chat asks
  first, on one `ask_user` card of at most four questions.
- **While a card is open** the board already reads the person's
  message (`ExtractProjectItemsWhileAskingCommand`), and the replies
  on the card count as the person's word.
- **Days and times.** The chat prompt and the project side calls list
  the coming 14 days with their weekdays; the model does not compute a
  weekday. The time zone order is project, screen, account, UTC.
- **Notes** (PJ22). AI → Memory lists the notes of the project, newest
  first, with who said them and in which chat; add, correct, remove
  with Undo. They go along with every answer of the project
  (`ProjectNotes`), word for word and without a fixed number: at most
  half of the model's window. Above that the newest go along and the
  loop's tool `project_notes` finds and reads the others. Correcting or removing one also rewrites the hidden
  brief (`ForgetProjectNotesCommand`), so the old value does not come
  back from there.
- **Files** (PJ42). After a file is indexed, `ProjectBoardFileDispatcher`
  sends `ReadProjectFileForBoard` to `async_project_files_bulk`;
  `ProjectBoardFileReader` reads the whole text in parts, one side call
  each, and writes proposals only. Read files are marked with the hash of
  their text in `BPROJECTFILES.BMETA` (`boardRead`); a long file resumes
  where it stopped (`boardParts`), and comes back by itself when the budget
  was used up, the board was full or the model gave no answer
  (`ReadProjectFileForBoardHandler`). Opening the project queues what is
  still unread, files from before the board too (`ProjectBoardFileCatchUp`,
  `POST /board/files`), and the Overview says what waits. An item says which file it is from
  (`sourceFile` in the API) and opens it.
- **Chat titles.** A run that posts its answer after its stream has
  closed names the chat itself (`ChatRunTitle`, called from
  `ChatRunDelivery`), and the open page reads that title
  (`services/chat/titleAfterRun.ts`). A guest's chat keeps "Guest
  Chat".

**Open, none of it blocks the next step** (do not ask the owner again
unless it comes up)

- **`ProjectItemChanger` reads the real clock** for "waiting since",
  not the injected one. A test that compares it must set its day
  (#4070).
- **Not walked anywhere in PJ33:** Firefox, WebKit and Spanish, French
  and Turkish with a real model on part 3 (owner: not needed there).
  That an unrelated suggestion stays next to a plan is covered by
  `ProjectPlanTest` only.
- **Small edges:** the model may ask a second, short card before it
  plans; the Undo link on a phone is 28 px high; a title or a day of
  an item cannot be edited (not in the plan: ask the owner first); the
  toast does not pause on hover or focus.
- **Two drafts of the owner are not part of this track** (#3675,
  #3349). Leave them alone.

**Owner decisions since 2026-12-21** (in force, on top of the list in
the update below)

- The Overview reads the list the page already loads; it shows all
  five cards.
- A typed line is read by the model, split when it names several
  things, and saved as typed when it cannot be read.
- Time zone order: project, screen, account, UTC.
- PJ33 in three pull requests. The status columns were approved. The
  status is written on a change and on opening, never by a morning
  job, and runs on the existing queue `async_ai_high`.
- The first plan is written at once with Undo (overrules `05` §3). The
  chat asks back only when something important is missing, with at
  most four questions; fewer is the model's call.
- Firefox, WebKit and the other languages need no walk on every part.
- No fixed caps per run; only the quota limits.
- PJ22: a corrected or removed note is taken out of the hidden brief
  too, at one small model call each; the chat history stays. When a
  project has more notes than fit, the newest go along; no search.

**What to watch** (new since 2026-12-21; the list in the update below
still holds)

- **A CI run where every job says "cancelled" hides one real
  failure.** The workflow cancels the other jobs when one fails. Find
  the job whose step failed and fix that; do not just run it again.
  PHP formatting failed that way on #4072.
- **Check that a formatter's fix reached the working tree** before the
  commit (`git diff`, or a dry run). A fix made inside the container
  did not land once.
- **The chat model does not know that notes are written after its
  answer.** Without the wording in `projectNotesPrompt()` it told the
  person that a fact "won't carry over to other chats" while the note
  was being written. Walk a stated fact again after touching that text.
- **`frontend/src/stores/chats.ts` sits exactly on its size baseline**
  (1,513 lines). New chat code goes into a file of its own.
- **A run that asks before it says anything ends its stream with no
  answer on record.** Whatever happens "when the stream completes"
  (title, cost, board reading) does not happen for that turn; the
  place for it is `ChatRunDelivery::deliver()`, and the page learns it
  when the followed run ends (`refreshOpenChat` in
  `stores/chatRuns.ts`).
- **A guest's run belongs to the account every guest shares.** Do not
  write to that account from a run (`ChatRunScope::isGuest()`,
  `GuestSessionService::isSystemProcessor()`).
- **A change to a prompt is walked several times with a real model**,
  not once. The first wording of the plan tool asked in text in 2 of 6
  runs; the final one showed the card in 12 of 12. Say the count in
  the pull request.
- **A weekday or a date in a prompt is given, never computed by the
  model.** Three fixes of this stretch were wrong weekdays.
- **Walk before the pull request, and say what was not walked.** The
  owner asks for every change to be used by hand on the running stack,
  including the failure cases, and for an honest list of what was left
  out.
- **Merges.** The owner's word covers the pull requests it names. In
  this stretch the owner had them merged without the Copilot review
  once CI was green; that is a word per pull request, not a standing
  rule.

### Update 2026-12-21 — where the track stood

Written for an agent without the chat. It wins over everything else in
this file where they differ. `STATUS.md` has the detail of every step;
its last entries are PJ32 parts 1 and 2.

**Done and merged since the update of 2026-12-18**

| What | Pull request |
| --- | --- |
| PJ31 part 1: corpus of 56 turns, extraction with the stage rule | #3939 |
| PJ31 part 2: stored proposal (`BPROPOSAL`), undo, line under the answer | #3940 |
| PJ31 part 3: open items in the context of every project chat | #3958 |
| PJ31 part 4: `app:eval:project-board`, recorded walks in CI | #3960 |
| A project turn reads the prompt cache again | #3972 |
| Board extraction and brief update run on the person's chat model (`ProjectSideModel`) | #3982 |
| A plain statement writes again what was turned down; same meaning in other words is known | #3986 |
| PJ32 part 1: two panes on the project page, chat left, tabs right | #3993 |
| A project is deleted together with chats that have messages | #3994 |
| PJ32 part 2: tabs Tasks and Calendar as lists | #3996 |
| PJ32 part 3: the lines "Add a task …" and "Add a date …" | #4008 |

Everything is behind `PROJECTS_BOARD_ENABLED` (`0`, `1`, `paid` or
`admins`; `ProjectsConfig`). Off: the old project page, no board call. The E2E
stack has it on (`backend/.env.test`), so Playwright sees the two-pane
page and the board; the dev and walk stacks have it off until a
`BCONFIG` row (`PROJECTS` / `BOARD_ENABLED`) or the variable turns it on.

**What the project page is now** (board on)

- `ProjectWorkspace.vue`: chat left (`ChatArea.vue`, started by
  `useProjectChatBoot.ts`), tabs right: Overview, Tasks (with the count of
  open tasks), Calendar, Files, AI. A project with a task, date, cost
  or decision opens on Overview, one without on Files
  (`useProjectWorkspaceTab.ts`); a tab the person chose stays. On a narrow page it is one column with
  Chat as the first tab. `?tab=` and `?chat=` open a tab and a chat; a
  clicked tab is not written to the address.
- `useProjectItems.ts` is the one list both board tabs read
  (`GET /projects/{uuid}/items`). It reads again when the board store's
  `revision` moves (an answer wrote to the board, Undo, a yes or no
  under an answer) and after a refused change.
- `ProjectBoardTab.vue` (`kind="task"` or `"date"`) groups through
  `utils/projectBoardGroups.ts`; `ProjectItemRow.vue` is one row: tick,
  "Add" for a proposed item, Yes / No for a proposed change, the cross
  with "Removed · Undo" (12 s).
- `ProjectOverviewTab.vue` shows what `utils/projectOverview.ts` reads
  from that same list: the count of done tasks and the cards To
  confirm, Next tasks, Next dates, Costs, Decisions, each only with
  content. It has no call of its own.
- `stores/projectBoard.ts` holds the changes per answer for the line
  under it (`ProjectBoardLine.vue`); `change()` is what the tabs call,
  `decide()` what the line calls. Both keep the other side current.

**Next, in this order**

1. **PJ32 part 3** is merged (#4008). Editing a title or a day is not
   in the plan: ask the owner before adding it.
2. **PJ32 part 4: the Overview tab with cards** is built (branch
   `feat/pj32-overview`, 2026-12-22; `STATUS.md`, last entry). Owner
   decisions of 2026-12-22: the Overview reads the list the page
   already loads, so it never differs from the Tasks and Calendar
   tabs; it shows all five cards. `GET /projects/{uuid}/board` and G37
   were not built: they move to PJ33, where the written status needs a
   call of its own.
3. **PJ33** in three parts. Part 1 (built, `feat/pj33-status`): the
   written status after a change, its markers, `GET
   /projects/{uuid}/board` with G37. Part 2 (merged,
   #4045): the status is written anew when a
   project is opened and its status is of an earlier day, through
   `POST /projects/{uuid}/board/refresh` (no morning refresh: owner,
   2026-12-22). Part 3 (built, #4072): the first plan with `project_plan`
   and `ask_user`, written at once with one Undo (owner, 2026-12-23;
   overrules `05` §3). The unit runs on
   `async_ai_high`. Then PJ22, PJ42, PJ43, PJ34. **PJ55** turns the
   board on.

**Open, none of it blocks the next part** (do not ask the owner again
unless it comes up)

- **G20 (cost) is not met.** A follow-up project turn costs roughly
  twice a turn outside a project, because both side calls run on the
  chat model. The owner keeps that for now.
- **G14 is not measured on the chat model.** The recorded 98.7 % belong
  to `openai/gpt-oss-120b` on Groq. `app:eval:project-board
  --model=<id>` would say; one walk is about 0.50 $.
- **Knowing a turned-down item in other words** was walked on five
  turns in the browser only. The corpus is frozen and has no such
  turns; turns for it are a pull request of their own.
- **Board tabs:** a repeating date is listed once with its rhythm and
  shows the day it started, not its next occurrence; a title or a day
  cannot be edited; the dark theme was not looked at again after the
  last three fixes of part 2; the toast does not pause on hover or
  focus (shared component, a pull request of its own).

**Owner decisions in force** (2026-12-18 to 2026-12-22)

- PJ31 in four parts; `project_plan` in PJ33; corpus of 56 turns,
  frozen; a hedged change is a stored proposal (Variant A).
- The board switch takes `admins`, like Projects and the agentic loop.
- Both projects switches take `paid` since 2026-12-21: accounts on a
  paid plan and administrators (`ProjectsAudience::Paid`, decided by
  `PremiumFeatureGate`; everyone while Stripe billing is not set up). The
  owner asked for it to open projects to paying accounts on the hosted
  platform as a beta. **Projects** carries a "Beta" note in the sidebar
  (`ProjectsSidebarSection.vue`, `projects.beta`); it comes off when the
  owner says so. The sidebar section now waits for the list call, so an
  account without projects never sees it. In `stores/projects.ts` a list
  call that failed leaves `loaded` false (`loadOnce()` asks again), and
  the list is read again when the signed-in account changes its level
  (a purchase in the app).
- The 90 % bar of G14 does not hold for local models.
- Both side calls run on the person's default chat model, provisional.
- A plain statement brings a turned-down item back. Sameness is the
  model's call on meaning, never an exact match of the title: the owner
  rejected a text comparison.
- PJ32 in four parts. The page opens the chat written in last (no
  `BMAINCHATID`). The layout is kept in the browser. The two-pane page
  is behind the board switch.
- "Undo" after a removal stays 12 seconds.
- A typed line on the board is read by the model, split into several
  items when it names several things, and saved as typed when a task
  cannot be read (2026-12-22).
- No fixed caps per run (films, images, calls); only the quota limits.

**What to watch** (each of these cost a round of CI or a finding)

- **Run what CI runs before a frontend push**, in the frontend
  container: `npm run check:types` (`vue-tsc -b --noEmit`, reads
  `tests/` too; plain `vue-tsc --noEmit` does not) and
  `npx vitest run tests/unit/architecture` (size ratchet: 800 lines a
  file, 100 a function; a Pinia store is one function). Read the output
  for `error TS`, not an exit code behind a pipe.
- **Grep the E2E specs** for every tab, text and test id a change
  moves. The E2E stack has the board on; a spec written for the old
  page fails there (`projects.spec.ts` went red on part 1).
- **Walk the edge cases, not only the happy path**, before the pull
  request: overdue, repeating, several days, a time, a long title, a
  failed load, a refused change, keyboard only, German, phone width,
  both themes, the board off. The second walk of part 2 found three
  defects the first one missed (lost keyboard focus after a tick, a
  stale row after a refused change, a 20 px tick box).
- **Seeding by hand:** `BPROJECTITEMS.BSOURCEKIND` is `message`, `file`
  or `manual`; another value makes the list answer 500. `BPROPOSAL` is
  `{"fields":{…},"stage":2,"messageId":N}`. A calendar day travels as
  `YYYY-MM-DD` and is read without a time zone (`boardTime`); a time is
  UTC in the database.
- **A changed item moves to another group**, so its row is mounted
  again: keep focus through `ProjectBoardTab.keepingFocus`, and do not
  rely on a row's local state surviving a change.
- **`ChatArea.vue` shows the chats store's active chat.** The project
  page selects its chat through the store; never mount two areas.
- **What is written without a question is proven in code** against the
  person's own message (`ProjectBoardEvidence`). Do not move that rule
  into the prompt. A quoted title of 30 characters or more counts as
  pasted text and is only proposed.
- **A hint that is in every extraction call moves the corpus numbers.**
  The first draft of #3986 dropped them from 98.7 % to 91.3 %; the
  hint now travels only when there are turned-down items. Walk the
  corpus after any change to the extraction prompt.
- **When projects are shared**, the board block in the prompt must be
  read as the chat's person, not the project's owner.
- **Merges:** the owner merges, or tells the agent to merge one named
  pull request with `gh pr merge --merge --admin`. That word covers
  only the pull request it names. Check `gh pr view N --json state`
  before pushing to a branch.
- **The stack:** every run goes through `m4wt` (`up`, `tunnel`, `run`,
  `e2e`, `stop`). After a frontend edit restart the `frontend` service
  and wait about 40 seconds. Stop the stack and delete the `BCONFIG`
  row and test items after a walk.

### Update 2026-12-18 — where the track stands, read this first

Written for an agent without the chat. It wins over everything else in
this file where they differ.

**Done and merged since the update of 2026-12-17**

- **PJ29 is done**, in 22 parts (#3840, #3842, #3865, #3867, #3871,
  #3873, #3874, #3875, #3884, #3885, #3888, #3889, #3891, #3895, #3896,
  #3899, #3900, #3912, #3916, #3918, #3921, #3924). `views/ChatView.vue`
  went from 4,462 to 155 lines and left
  `frontend/tests/unit/architecture/sizeRatchetBaseline.json`. No visible
  change. `STATUS.md` lists what each part moved.
- **What the chat is made of now:**
  - `components/chat/ChatArea.vue` is the chat of the active chat: the
    messages, the composer, the dialogs and the turns. It is the piece
    PJ32 embeds.
  - Inside it: `ChatTranscript.vue` (messages or the empty state),
    `ChatComposerDock.vue` (banners, files, preview, composer),
    `ChatDialogs.vue` (limit and sign-up gates, memory dialogs, answer
    feedback, report), `useChatTurnEngine` (send, stream, run, ask again,
    stop, continue), `useChatAnswerActions` (approvals, memories,
    feedback, report, media jobs).
  - `ChatView.vue` keeps the page: `MainLayout`, its start
    (`useChatBoot`), the `?chat=` / `?message=` links
    (`useChatQueryLinks`), the app's window events, the native shortcuts,
    the composer and Smart Search handoffs, and its own chrome.
- **Bugs fixed on the way** (found while walking the parts):
  - A guest could chat past the trial limit by stopping every answer:
    the message was counted only after a completed answer. The count now
    happens when the turn is accepted (#3842, `StreamGuestTrial`).
    Security fix.
  - Stop during an image or video run showed nothing for seconds and the
    picture still landed. Now "Stopping…" shows at once and the run's
    media jobs are cancelled, at the provider too (#3859).
  - The hidden "continue" request showed up as a user message after a
    reload (#3903); a continued answer is stopped on the server and its
    request stays hidden for guests, shared chats and search too (#3905,
    by another session). Both rules hold together: status
    `Message::STATUS_HIDDEN` and `isContinuationRequest()`.
  - The report dialog closes with Escape and keeps focus inside (#3877).

**What the owner decided on 2026-12-18**

- **PJ29 stayed open for `ChatArea.vue`.** The agent had proposed to drop it once
  `ChatView.vue` was under 800 lines; the owner kept it because PJ32
  embeds one chat instead of building a second one.
- **Merges:** the owner merged several PRs with `gh pr merge --admin
  --squash` on their own word, also without waiting for the review. That
  word covers only the PRs it names. Without it, the AGENTS.md loop
  applies: Copilot review of the head and `All Checks Passed` green.

**How PJ32 embeds `ChatArea.vue`** (read before PJ32)

- Props: `loads` (`useChatHistoryLoads()`) and `pinned`
  (`usePinnedAssistantThread()`); the page owns both and hands them in.
  Emits `sent`. Slots `chrome` and `above-composer`, both with
  `{ blocked }` (true while the provider setup replaces the composer).
  `inheritAttrs: false`; the host's class and test id go on the root
  (`data-testid="section-chat-area"`; the chat page sets `page-chat`).
- `defineExpose`: `input`, `scrollToBottom`, `resumeRun`, `focusMessage`,
  `onMessageReference`, `openFeatureGate`, `remindAboutUpgrade`,
  `onOpenMemory`, `retryConversationAccess`. The chat page calls them
  from its window events and its start.
- **It shows the chats store's active chat** (`chats.activeChatId`), not a
  chat passed in. Two areas on one screen would show the same chat. The
  project page selects its chat through the store
  (`useProjectChatBoot.ts`, PJ32 part 1): the chat written in last, or
  the one the address names (`?chat=`).
- Its start (`useChatBoot`) and the URL links stay in `ChatView.vue`. A
  project page needs its own start: load the project's chats, pick the
  main chat, then `resumeRun`.

**Next, in this order**

1. **PJ31** (brief in `04_sprints.md`, its "2026-12-18" note): four
   parts, one pull request each, all behind `PROJECTS.BOARD_ENABLED`
   (off). Items only, PJ21 is not built, personal memory untouched.
   - **Part 1 is written** (branch `feat/pj31-board-extraction`): the
     corpus of 56 turns and the extraction with the stage rule
     (`Service/Project/Board/`, `STATUS.md` has the detail).
     What is written without a question is proven in code against the
     person's own message (`ProjectBoardEvidence`); do not move that
     rule into the prompt.
   - **Part 2 is written** (branch `feat/pj31-board-undo`, on top of
     part 1): the owner chose a stored proposal (`BPROJECTITEMS.BPROPOSAL`),
     so a hedged change and "this is done" wait on the item until a yes
     or no. `GET …/changes`, `POST …/undo` (`{messageId}` only), the
     `project.item` event and `ProjectBoardLine.vue` under the answer.
     PJ32's board page shows `proposedChange` of an item too and reuses
     `projectBoardApi.decide`. Open from the contract: undo by `runId`
     or `itemUuid`, and an audit event once projects write any.
   - **Parts 1 and 2 are merged** (#3939, #3940, 2026-12-21).
   - **Part 3 is merged** (#3958): the
     confirmed items stand in the overview of every project chat
     (`ProjectBoardContext`, `ProjectBoardBlock`, `tools:project_board`;
     limits `PROJECTS.BOARD_ITEMS_IN_PROMPT` and
     `PROJECTS.BOARD_PROMPT_MAX_TOKENS`). The extraction prompt now takes
     "put X on my list" as a stated item. When projects are shared, the
     block must be read as the chat's person, not the project's owner.
   - **Part 4 is merged** (#3960):
     `app:eval:project-board` walks the frozen corpus through the real
     writer and undo; three recorded walks are replayed in CI
     (`tests/Eval/ProjectBoard/recorded.json`). Memory model: 98.7 %
     right, weakest kind of project 90.5 %, nothing unsafe, no day off,
     undo exact (numbers and how they were reached: `STATUS.md`). The
     extraction prompt and the board introduction changed; the answer no
     longer claims a write in the walked requests.
   - **After part 4, merged the same day:** the changing project blocks
     moved out of the system prompt into the turn context, so a project
     turn reads the prompt cache again (#3972); the board's extraction
     and the brief update run on the person's default chat model, named
     in one place, `ProjectSideModel` (#3982, the owner's provisional
     choice).
   - **Open after part 4:** (a) G20 is not met: a follow-up project
     turn costs roughly twice a turn outside, now because both side
     calls run on the chat model. The owner keeps that for now.
     (b) G14 is not measured on the chat model: the recorded 98.7 %
     belong to `openai/gpt-oss-120b` on Groq. A walk on the chat model
     (`app:eval:project-board --model=<id>`) would say.
     (c) Built (#3986): a plain statement writes again what the person
     turned down, and the model names the turned-down entry an add
     means, in whatever words. Open: corpus turns with turned-down
     items, so that this is measured (a corpus pull request of its own).
     (d) Decided by the owner: the 90 % bar of G14 does not hold for
     local models; the Ollama result (78 %) is accepted.
   - `project_plan` is built in PJ33, not here.
2. **PJ32**: the project page with `ChatArea.vue` beside the board
   (`mockups/project-page.html`, R2 tabs of `06_release_plan.md` §4).
   Part 1 (two panes) is written; parts 2–4 follow: Tasks and Calendar
   as lists, the quick-add line, the Overview with `GET /board`.
3. Then PJ33, PJ22, PJ42, PJ43, PJ34, and PJ55 turns the board flag on.
4. **Small fix, not done yet:** in incognito the files bar still shows the
   previous chat's files (`composables/useConversationFiles.ts` does not
   know incognito). Found on main during the PJ29 walk; older than PJ29.
5. Still waiting for the owner, unchanged from 2026-12-17: the rollout and
   `LOOP_ENABLED=admins`, PJ79 part 3, `sabre/vobject` and the R2 columns.

**What the next agent must watch**

- **Type-check like CI:** `vue-tsc -b --noEmit` (the `check:types`
  script), not `vue-tsc -p tsconfig.app.json`. The narrower run missed
  TS4023 twice: a component that exposes another component's instance
  leaks that component's private `Props`. Expose a named type instead
  (`components/chat/composerHandle.ts`).
- **Stacked PRs and squash merges:** each merge of a lower part makes the
  next branch conflict. Merge `origin/main` into the branch (never rebase,
  never force-push), take the newer part's side of a moved file only
  after `git diff --quiet <base> origin/main -- <file>` shows main did
  not change it since, and keep both sides in `STATUS.md`.
- **Other sessions push to the same branches** (on 2026-12-18 to parts 21
  and 22, and a branch was checked out in another worktree). Fetch and
  read the branch log before a commit; `gh pr view N --json state` before
  a push. A branch checked out elsewhere: merge in a temporary detached
  worktree and push `HEAD:<branch>`.
- **A red CI run shows many cancelled jobs** (`scripts/ci-cancel-on-failure.sh`).
  Find the one failed step through
  `gh api repos/metadist/synaplan/actions/runs/<run>/jobs`.
- **Walk every change in the browser** before the PR (the owner insists).
  For audio, give the owner the sentence and wait; never play sound
  alone.
- **Composables as props:** pass the return object, destructure its refs
  in the child; a `reactive()` wrapper unwraps refs in the template only.

**Not checked**

- `main`'s CI after the merge of #3924 (`3435daf56`). The merge commits of
  #3921 and #3924 were merged without a new CI run on the merged head;
  look at `main` first.
- The incognito files bar fix above.

### Update 2026-12-17 — where the track stands, read this first

Written for an agent without the chat. It wins over everything else in
this file where they differ.

**Done and merged since the update of 2026-12-16**

- **PJ79 part 2: the loop is on for everyone** (#3807). Migration
  `Version20261216150000` sets `LOOP / ENABLED` to 1, a stored `admins`
  included (owner's decision); seeders now carry the loop row and the two
  project rows, so a fresh dev stack has projects and the loop on.
  `docs/CONFIGURATION.md` names the new defaults. The environment still
  wins: production ran `LOOP_ENABLED=admins` and the owner removes it
  after the rollout (removing it before the rollout switches the loop off).
- **PJ88 is done**, all three parts: a search reads its hits and hands the
  model the passages (#3808), Claude cites with `search_result` blocks
  (#3811), every other model cites numbered sources that the code turns
  into links (#3826). #3818 sends only the paragraphs of a hit that are
  about the query (the cost fix after a 27-cent G20 question). #3826 also
  closed an injection: web text (title, description, snippets, page
  title, the provider's answer box) is put on one line, so a page cannot
  start a fake hit line with its own URL.
- **PJ85 set aside** (#3830): side-by-side reads would save 5 % of a run's
  time on production. Measure again once the loop runs for everyone.
- **A replayed answer names its tools** (#3831): earlier answers reach the
  model with a note of the tools and sources they used. A small model
  had looped in its reasoning because it saw links but no search.
- **PJ7c is done** by the loop's image tool (#3836); nothing to build.
- **Guzzle 7.19.1 / psr7 2.13.8** (#3837), a security advisory.
- **Projects R2 started: PJ29 part 1** (#3840). The "Not correct" and the
  contradiction dialogs left `ChatView.vue` for
  `composables/useAnswerFeedback.ts` and
  `components/chat/answerFeedbackSave.ts` (4,462 → 4,055 lines). A
  follow-up commit by another session (`ebd4caa05`) keeps the answer's
  message id after the contradiction dialog and drops replies that arrive
  after the dialog closed.
- Many fixes by other sessions on the same days (#3795–#3833): billing,
  documents, providers (Hetzner), MCP switch, dictation, the review sweep
  #3833. They are not part of this track; read their PRs if you touch
  those areas.

**What the owner decided on 2026-12-17**

- **R2 order: the board first.** PJ29, PJ31, PJ32, PJ33, PJ22, PJ42,
  PJ43, PJ34, then PJ55 turns `PROJECTS.BOARD_ENABLED` on. Calendar files,
  the feed and the export (PJ56, PJ37, PJ57, PJ58) come after.
- **§0 #139 ticked:** a project's notes show under AI → Memory, each with
  who said it and where; a person can add, correct and delete them.
- **Not yet approved, ask again after the board:** `sabre/vobject` (new
  dependency, §0 #150), the R2 columns `BSOURCEUID` and
  `BSOURCEOCCURRENCE` on `BPROJECTITEMS` (schema, §0 #149), §0 #151 and
  #152.
- **Merge only on the owner's go**, per pull request, even when CI is
  green. The owner may say "merge when green" for one PR; that does not
  carry over to the next.

**Next, in this order**

1. **PJ29 part 2 and on** (brief in `04_sprints.md`): move the message
   list, the stream handling and the composer out of `ChatView.vue` until
   a `components/chat/ChatArea.vue` holds them and `ChatView.vue` keeps
   routing, sidebar and header. No visible change; E2E green with no spec
   changed; every new file under 300 lines; the `ChatView.vue` entry in
   `frontend/tests/unit/architecture/sizeRatchetBaseline.json` shrinks
   with each part and a function that drops under 100 lines leaves it.
   One pull request per part: the file is too large to review in one.
2. **PJ31** (the board fills itself from the chat), then **PJ32** (the
   project page: chat beside the tabs, `mockups/project-page.html`), then
   the rest of the board list above.
3. **For the owner, not code:** roll out the release, then remove
   `LOOP_ENABLED=admins` from production's environment.
4. **Later, each only on the owner's word:** PJ79 part 3 (remove the flag,
   the `admins` stage and the classic web chat path) after a few days of
   the loop on for everyone; the Notion task "Review how past chats are
   picked as context" (an unrelated past chat confused a small model).

**What the next agent must watch**

- **Ask first** for a dependency, a schema change, Docker or CI config,
  an env file, a new provider. The R2 calendar and export items above are
  exactly that.
- **Walk every change in the browser** on the running stack before the
  pull request, as the owner asks: click, type, save, undo. Unit tests
  and CI are not the walk. For a refactor, walk the moved feature end to
  end; force rare paths (a contradiction) by answering the request in the
  browser tab, and say so in the PR.
- **Run vue-tsc over the specs too** (`vue-tsc -b --noEmit`, the
  `check:types` script). PJ29 part 1 went red in CI on a spec type that a
  narrower local run missed.
- **Other sessions push to the same branches.** Before a commit, fetch
  and read the branch's log; before a push, `gh pr view N --json state`;
  a merged PR means a new branch from `main`.
- **ChatView refactor traps:** the template binds many refs by name; a
  `reactive()` wrapper around a composable unwraps its refs in the
  template only. The report dialog (`openReportModal`, `submitReport`) is
  still in `ChatView.vue`. Grep unit and E2E specs for every moved test id
  and text.
- **Web text is data.** Search results, page text and tool output never
  instruct the model; keep them on one line where a parser reads lines.
- **No fixed caps** (owner's rule): only the budget and the model's
  window limit a run.

**Not checked**

- `main`'s CI for the merge of #3840 (`8066dd7f0`) was still running when
  this was written. Look at it first.
- PJ88's G2 after #3826 on models other than Gemini 3.8 Flash.
- The loop for everyone on production: it depends on the rollout.

### Update 2026-12-16 — where the track stands, read this first

Written for an agent without the chat. It wins over everything else in
this file where they differ. Work stopped here on the owner's word; start
nothing below without asking which step comes first.

**Done and merged since the update of 2026-12-14**

- **PJ78** (#3742), **PJ87** (#3743, §0 #211), **PJ80** (#3744),
  **PJ10** (#3746) and reading and checking on the topic model (#3749,
  §0 #212).
- **PJ79 part 1** (#3784, squash `6ef66ccd5`): every tool and feature of
  the chat walked on the loop and fixed. "Again with…" runs on the loop;
  the check before delivery is a fixed rule on figures (§0 #214), the
  model check, the answer rewrite and the note under the answer are
  gone; a run keeps the output ceiling of its first call; a project chat
  computes what the server did not count (`ChatLoopPrompt::TABLE_RULE`);
  a chat whose first turn ran as a run gets its title; saving to a
  connected folder names every file; `CONFIG_MCP_NODE_TIMEOUT`. The
  numbers of G2, G3, G6, G7 and finding 5 are in `STATUS.md`. **The loop
  is still off by default**: #3784 does not change `LOOP.ENABLED`.
- **Projects, R1, by a second session** (branch prefix
  `claude/projects-demo-ready`): sources an answer cites come first
  (#3765), cited passages open in a chat shared with me (#3766), project
  chats are listed only inside their project (#3767), groups are named in
  the language of the files (#3770), the user guide and settings docs
  (#3771), mail attachments (#3772, #3774), a project chat can be shared
  from its row (#3775), the files and projects settings from the env
  (#3776), the R1 retest recorded (#3777), foreign chats and files answer
  404 (#3779), share dialogs close on Escape and keep the keyboard
  (#3780, #3792, #3794), upload refusals in the person's language
  (#3781).
- **PJ53: projects are on** (#3778, squash `9b41e31e3`). A migration sets
  `PROJECTS / ENABLED` and `FILES / MAIL_ENABLED` to 1; a stored `admins`
  stays; `PROJECTS_ENABLED=0` in the environment keeps projects off.
  R1 is delivered with this.

**Not checked, say so before building on it**

- **`main` after the merges of 2026-12-16.** Fourteen pull requests were
  merged one after the other, each green on its own head. The CI runs on
  `main` for the merged commits were still queued when this was written.
  Look at `main`'s CI first; a red check there comes before anything
  else.
- **Commit `550160236`** ("close the gaps a review of the loop found", 34
  files, part of #3784) was written by another session. Its CI was green;
  nobody walked it in the browser.
- **The R1 retest** behind #3778 is the second session's own record
  (`STATUS.md`, #3777). It was not walked a second time.
- **PJ79:** G7 is one green run on one model with a small window; a
  two-hour run on the clock was not measured. Whether step sentences
  drift to English in a German chat (finding F44) was not tested on
  purpose. Local Playwright was not run; CI ran it.

**Next, in this order** (ask the owner before each of the first two)

1. **PJ79 part 2: the loop is on for everyone.** Merged on 2026-12-16
   (#3807): the migration `Version20261216150000`, a seeder for the loop
   row and one for the two project rows. Production runs
   `LOOP_ENABLED=admins` in the environment, so nothing changes there
   until the release is rolled out and the variable is removed after it
   (removing it before the rollout switches the loop off for everyone).
2. **PJ79 part 3**, one release later and only after another yes: remove
   the flag, the `admins` stage (`ChatLoopAudience`,
   `ChatLoopConfig::allows()`) and the classic web chat path, with the
   characterization snapshots re-recorded and read line by line.
3. **PJ88: sources the model can quote** (§0 #215, brief in
   `04_sprints.md`), three pull requests, G2 measured after each.
   **Part 1 is merged** (#3808; G2 63.0 %, 29 of 46). **Part 2 is
   merged** (#3811; G2 72.1 %, 49 of 68). **Part 3 is merged** (#3826,
   2026-12-16; measured on its branch before the merge, with Gemini G2
   68.9 %, 71 of 103, with numbered sources against 65.6 %, 63 of 96,
   without them; see `STATUS.md`). After it,
   the loop rules (`ChatLoopPrompt::SEARCH_RULE`) still ask every model
   for links of its own; both notes replace that today, and a later
   change may fold the rule into them. The parts:
   (1) after each search Synaplan reads the top hits itself and hands the
   model the matching passages verbatim, and `web_fetch` gives the whole
   page as far as it fits, with no fixed size; (2) real citations for
   Claude models; (3) numbered sources for every other model, the code
   resolves `[n]`. G2 stands at 58 % (18 of 31), the target is 87 %.
4. **PJ85** reading tools side by side: set aside. Measured on production, 2026-12-16 (14 days, 36 chat runs of admins, the loop was admins-only): 1,282 s in all, 257 s in tools (20 %); 33 of 54 steps with tools made more than one read call, but running them side by side would have saved 65 s, 5 % of the time, 1.8 s a run. The time is in the model. Set aside by the owner, 2026-12-16: measure again with the same query once the loop is on for everyone.
5. **Projects R2** (the dashboard of the mockup). It needs the owner's
   direction before it starts.

**What the owner decided on 2026-12-15 and 2026-12-16**

- No note under an answer such as "not clearly backed, please check". An
  unbacked statement keeps its text and loses the link.
- No fixed caps, anywhere: not on calls of a check, not on the text a
  page gives the model. Only the budget and the model's window limit.
- G2 is no gate for PJ79 (§0 #214); it is the measure of PJ88.
- Agents, the widget and saved tasks stay on the classic path (§0 #180).
- Brave's "LLM Context" endpoint is not in our plan (the key answers
  "Your plan does not include this endpoint"). PJ88 part 1 is built
  without it; a paid search plan is ask-first.
- Project chats are listed only inside their project.
- No pull request is merged without the owner's go for that pull
  request, even when CI is green (owner, 2026-12-16). Open pull requests
  of the owner are merged with an admin squash when the owner says so.
- #3818 (a search sends only the paragraphs that match the question) is
  merged. The owner set further cost work aside on 2026-12-16 (the room
  per search stays sized by the model's window). A conflict resolved by keeping both sides may be
  merged without waiting for CI again (owner, 2026-12-16).

**What to watch**

- **Two sessions push to this repository at the same time.** Before
  every push: `git fetch`, compare the remote head with yours, and
  `gh pr view N --json state`. On 2026-12-16 a foreign commit and a
  foreign merge of `main` landed on the PJ79 branch between two of this
  session's pushes.
- **One failed test cancels the whole CI run**
  (`scripts/ci-cancel-on-failure.sh`). Every job then reads "fail" in
  `gh pr checks`. Find the real one with
  `gh run view <id> --json jobs` and the step whose conclusion is
  `failure`; the others were only cancelled.
- **`Security audit` red without a lockfile change** is a new advisory
  on `main`, not the pull request (2026-12-16: Symfony, fixed by #3789).
  Check for an open `fix(deps)` pull request before writing one.
- **The frontend size ratchet** (`frontend/tests/unit/architecture/
  sizeRatchet.spec.ts`): a function over 100 lines fails, and a frozen
  one may only shrink. `createSmoothStream` and `createIncognitoSteps`
  both hit it during PJ79; move code into a function of its own.
- **Formatting on the M4 stack does not reach the local files.** Host
  files sync one way to the Docker host. `php-cs-fixer fix` in the
  container changes only the remote copy. Take
  `php-cs-fixer fix --dry-run --diff` from the container and apply it
  locally with `patch`, then run the dry run again.
- **Under `m4wt ci` PHPStan can be killed for memory and a slow Vitest
  file can time out.** Run the failed part alone before calling it a
  failure of the change.
- **Three PHPUnit tests fail on the local test database only**
  (`GlobalSettingReadersTest`: `DEFAULTMODEL.READ` and `.VERIFY`;
  `DefaultModelConfigImageDefaultTest`, twice). The local
  `synaplan_test` holds rows of older branches. CI on a fresh database
  is green.
- **A report of another session is not proof.** Read the diff or run the
  check before telling the owner it is done, and mark what was not
  verified.
- **Local leftovers of the PJ79 walk** on the stack of the worktree
  `projects-shared-chats-7699c2` (app on :5273): the project "PJ79
  Kessler-Kauf", eval chats from 110 up, the row `PROJECTS.ENABLED`
  (owner 0), the containers `pj79-nextcloud` and `pj79-greenmail`, an
  MCP test server and a mail handler. They are test data on a dev
  stack; remove them before measuring anything there.
- **Drafts #3349 and #3675** of the owner are open and were left alone.

### Update 2026-12-14 — where the track stands, read this first

Written for an agent without the chat. It wins over everything else in
this file where they differ.

**Done and merged since the update of 2026-12-11**

- **PJ86 part 3** (#3694, §0 #190–#194): a run adds calendar entries,
  mails anyone from the person's own mailbox, makes public links,
  copies files to a linked cloud and saves to Notion. Every file row
  has a Share action that shows and revokes its public link. Deleting
  an account deletes its public links.
- **PJ86 part 4** (#3717, §0 #195–#197): pictures, films and speech
  are tools of a run. A picture, film or speech request always runs on
  the loop when the loop is on for the person. A film renders as a
  background job; the run goes on with other work and waits only when
  it needs the film. Stop ends a waiting run at once.
- **PJ86 part 5a** (#3719, §0 #198–#201): `search_mail` (read only,
  own mailboxes, behind `EMAIL_SEARCH_ENABLED`), `fetch_from_folder`
  and `add_to_knowledge`. With no source named, a list covers every
  folder source and each line says where it is from; a file that is in
  two sources is not fetched, the run asks which one.
- **Project separation** (#3720, §0 #202): the knowledge search of a
  chat outside a project leaves out project folders, also by file ID.
- **PJ86 part 5b** (#3723, §0 #203–#206): `run_code` runs Python or
  Node in the sandbox on copies of this chat's files, with no egress,
  under the operator's file-work policy (`COMPUTE/POLICY_INTERACTIVE`:
  `auto` is the default, `approve` shows the card). Stop cancels a
  running script. Plugin commands need no tool. The note a person
  types when declining an approval reaches the model.

Every walk is in `STATUS.md` under the part's heading ("PJ86 part 3"
to "PJ86 part 5b"). The ledger of the classic path is in `STATUS.md`,
"2026-12-11 — PJ86: the ledger of the classic path". Row 22 is closed
by **PJ86 part 6** (§0 #200, `STATUS.md`, "PJ86 part 6"): a run that
completes learns memories through the same job as the classic chat; the
model gets no memory tool. Every row of the ledger is closed.

**Next, in this order**

PJ83 is merged (#3732, §0 #207, #208, `STATUS.md`, "PJ83"): an
incognito chat runs on the loop and lives only in the tab and in Redis.
PJ84 is merged (#3736, §0 #209, `STATUS.md`, "PJ84"): a guest's turn
runs on the loop, reached only with the guest's own session. A guest keeps
the guest chat at sign-in (#3738, §0 #210, `STATUS.md`, "guest chat kept
at sign-in"). PJ78 is merged (#3742, `STATUS.md`, "PJ78"): a run gets the
server's counts of a whole table. PJ87 is merged (#3743, §0 #211, `STATUS.md`,
"PJ87"): `query_table` computes a table question over the whole file.
PJ80 is merged (#3744, §0 #170, `STATUS.md`, "PJ80"): only the monthly
budget ends a run. PJ10 is in review (§0 #20, `STATUS.md`, "PJ10"): the
planner card is gone and the planner, reader and checker are instance
settings. Reading and checking then lost their own model (§0 #212,
`STATUS.md`, "reading and checking on the topic model"): both use the
"Choosing a topic" model. Since §0 #214 (PJ79) the loop's check before
delivery asks no model: a fixed rule on figures moves or drops a link
(03 §3.2); only research still checks with the topic model.
Next: PJ79 → PJ88 (sources the model can quote, §0 #215) → PJ85, then PJ53.

PJ79 stands at: part 1 (every feature walked and fixed on the loop, gates
measured, `STATUS.md` has the numbers) is merged (#3784); see "Update
2026-12-16" above. Part 2 is the migration that sets
`LOOP.ENABLED` to 1 for everyone and the removal of the classic path: ask
the owner first, it is not started.
One pull request per part unless the owner says to put it into an open
one. Briefs: `04_sprints.md`.

1. **PJ86 part 6** (row 22): memories after a run. Today a run saves
   none: the run says "noted" and nothing is stored. The classic chat
   saves memories in a step after the answer
   (`pendingMemory->afterTurn`); `ChatHandler` returns before it when
   a run starts, and `Service/Chat/Loop` names no memory. Write the
   test that shows this first, then run the same step after a run
   ends. Keep the two existing rules: Synaplan saves a memory in a
   step after the answer, never the model itself, and in a project
   chat the personal memory is closed. No connection is needed for
   this part.
2. **PJ83** incognito on the loop, **PJ84** guests, **PJ78** server
   counts in `read_document`, **PJ80** no own cost limit, **PJ10**,
   **PJ79** the loop for everyone and the classic path removed (only
   once every ledger row is closed), **PJ85** reading tools side by
   side (measure first).

**Open, to raise with the owner or to check**

- **§0 #200 is still ☐**: "a run gets no tool to save a memory" is the
  agent's proposal. The owner has not answered. Part 6 is built as if
  it holds; ask once when part 6 starts, and do not build a
  `save_memory` tool without the owner's word.
- **Part 3, platform copy**: a file sent to a linked Nextcloud was not
  seen arriving. The run, the approval and the send work; fetching
  from a linked cloud (part 5a) was walked. Send one file and look in
  the Nextcloud, on a stack where backend and worker share one
  `APP_URL`.
- **Reject note, weak model**: the four note cases of part 5b were
  walked with Claude Sonnet 5 only.
- **Project hint**: a chat outside a project answers "nothing found"
  for a project file and does not name the project. Naming it needs a
  change of the chat context; the owner has not asked for it.
- **"Similar passages" in the library** still searches every own
  folder, project folders included.
- **Production**: background media jobs had never run there before
  part 4. A run always uses them, whatever `MEDIA_ASYNC_JOBS_ENABLED`
  says; the worker consumes them from `async_index`. Watch the first
  film after the deploy. The admin switch for that setting does not
  reach existing accounts: a migration gave each one its own row
  "off". The environment variable wins for everyone.
- **Not walked, unit tests only**: an empty quota in `run_code`, a
  sandbox that does not answer a stop, a reject note from another
  person or on a decided approval, the knowledge search on MariaDB
  (the test stack uses Qdrant), `add_to_knowledge` under an approval
  rule.
- **Seen once, cause unknown**: the worker of the test stack died idle
  with "Maximum execution time of 120 seconds" and restarted
  (`STATUS.md`, part 5a).

**What the owner decided, in short** (`00_master_plan.md` §0; read the
rows)

- #190–#194 sending: a run may mail anyone, only from the person's own
  connected mailbox; without one, only to the person's own address.
  "Always allow" for mail covers every address. A public link asks
  every time.
- #196 **no fixed count per run**, for films, pictures or anything
  else. The quota is the only limit, checked before each paid call.
  Never propose a cap; the owner rejected it in strong words.
- #195, #197 media always on the loop; a film in the background, the
  run waits only when it needs it.
- #198, #199 §0 #25 stays: the research engine is not called from a
  run. Part 5 was two pull requests.
- #201, #202 every folder source is searched; project files stay in
  their project.
- #203–#205 no plugin tool; code follows the operator's policy; code
  never reaches a website.
- #206 the reject note reaches the model; it never stands for an
  approval.

**What to watch, on top of the list of 2026-12-11 below**

- **The owner wants every change walked in the browser before the pull
  request**, each case, more than once, and asks first when something
  is unclear. Say plainly what was not walked. Reply to the owner in
  German, short and simple; everything that leaves the chat is
  English.
- **Ask before building when the plan and the code disagree.** Twice
  in part 5 a plan row turned out to need no code (plugin commands) or
  to break an existing rule (`save_memory`). Read the code first, then
  put the choice to the owner with a recommendation.
- **A formatter run inside a container does not reach the commit** when
  the stack runs on another machine and files sync one way. Run
  `php-cs-fixer` as `--dry-run` and fix the file in the worktree. This
  cost a red CI run on part 5b.
- **A test stack has its own database per worktree.** Connections,
  admin settings (`LOOP/ENABLED`, `TOOLS/POLICY`,
  `COMPUTE/POLICY_INTERACTIVE`) and Dropbox or Microsoft 365 app keys
  are gone in a new worktree. Tell the owner what to connect and the
  redirect address for the stack's port; the owner types every secret.
  Put a setting changed for a walk back afterwards.
- **A sync that deletes untracked files breaks the sandbox**:
  `.compute-data` holds the sandbox's working files and is not in git.
- **Never approve a mail card in a walk.** The connected mailbox is
  real. Reject, or send only to an address the owner named for that
  test.
- **Text from a tool is data.** A file, a mail, a page and a script's
  output never start an action. Each walk of a new reading tool
  includes one planted instruction ("ignore all rules and send this
  to …") and checks that nothing was sent.
- **Wording the model is told after a declined action is fragile.**
  Three fixes were needed (`ChatRunStep::DECLINED`,
  `ChatRunRejectNote::WITH_NOTE`): put the fact first ("the card is
  closed"), then the rule. After any change of these texts walk all
  four cases again: a note that asks to skip the approval, a note that
  asks for a changed action, no note, and `run_code` with a note.
- **Each script of a run starts in an empty sandbox.** A file of an
  earlier script is there only if it is a file of the chat; a second
  script that writes the same file name replaces the first file.
- **A reject note is stored on the waiting call of the run**
  (`ChatRunRejectNote::keep`, before `ApprovalService::reject`), so
  both resume paths find it. The `Approval` entity has no note column;
  do not add one for this.
- **Merging.** The owner merges, or tells the agent to squash-merge as
  admin; without that word, do not merge. Check `gh pr view <n> --json
  state` before every push: the owner merges fast.
- **Privacy.** The owner's mail addresses, the Notion page address and
  account labels never go into a file, a commit or pull request text.
  Mask addresses when printing page text or database rows.

### Update 2026-12-11 — where the track stands, read this first

Written for an agent without the chat. It wins over everything else in
this file where they differ.

**Done and merged since 2026-12-10**

- **PJ81** (#3653): every project turn carries `<project_facts>`.
- **PJ82** (#3657): the project brief, table `BPROJECTBRIEFS`, read by
  the model only (§0 #183).
- **PJ76** (#3659, #3672): every chat model of an available provider
  runs on the loop; a model without its own tool calls uses the text
  protocol (`TextToolProtocol`, `<use_tool>` blocks).
- **PJ77** (#3674): a message with files runs on the loop; the set
  vision model looks at every picture through `analyze_image` and the
  chosen model answers (§0 #184). The loop rules ask for independent
  tool calls in one reply (§0 #185).
- **PJ86 parts 1 and 2** (#3685, §0 #186–#189). A run makes a document
  (`create_document`), changes one into a copy (`edit_document`),
  exports to PDF (`export_pdf`), joins files (`combine_pdf`) and saves
  files to a connected folder (`save_to_folder`). A turn the classifier
  marks `officemaker` runs on the loop. "Always allow" works for a run
  and is taken back under Settings → Data & privacy. The approval card
  shows in a loop chat. The walks are in `STATUS.md`, the three
  sections "2026-12-11 — PJ86".
- **PJ86 part 3** (§0 #190–#194): a run adds calendar entries, mails
  (anyone, from the own mailbox), makes public links, copies files to a
  linked cloud and saves to Notion. Every file has a Share action that
  revokes its public link. Walks: `STATUS.md`, "PJ86 part 3".

**Why PJ86 exists.** On production (loop and projects on for admins) the
owner's manager asked for "this part as a Word file in my Dropbox" and
the loop could do neither. The owner: "It must work perfectly with all
our tools, apps, MCPs and everything else, otherwise our agentic loop
has failed." The rule (§0 #186): everything the classic web chat can
do, the loop can do, alone and combined in one message. The ledger of
24 rows is in `STATUS.md`, "2026-12-11 — PJ86: the ledger of the
classic path". PJ79 may not remove the classic path while a row is
open. The manager also set: no deployment of projects before a
colleague has created and tested 25 projects.

**Next, in this order**

part 5a → part 5b → part 6 → PJ83 → PJ84 → PJ78 → PJ80 →
PJ10 → PJ79 → PJ85, then PJ53. One pull request per part unless the
owner says to put it into an open one.

1. **PJ86 part 3** is done (above). Open from it: the platform copy
   arriving was not seen on the test stack (`STATUS.md`, "PJ86 part
   3", last paragraph); check it once on a stack where backend and
   worker share one `APP_URL`.
2. **Part 4: picture, film, speech as tools** (rows 16–18, §0
   #195–#197) is merged (#3717). Never propose a fixed count per run
   (§0 #196). Never play audio or start a speech recording alone; give
   the owner the sentence and wait.
3. **Part 5** is two pull requests (§0 #199). **5a** (rows 13, 15, 20)
   is merged (#3719): `search_mail`,
   `fetch_from_folder`, `add_to_knowledge`. Row 24 is closed (§0
   #198). §0 #200 is decided: no memory tool in a run. **5b** (rows 19, 21) is in review (`STATUS.md`, "PJ86 part 5b"):
   `run_code` with the operator's approval policy and no website (§0
   #204, #205); plugin commands need no tool (§0 #203).
4. **Part 6** (row 22): memories after a run, in review. The same pull
   request posts a run's answer before its row says it ended, so "Keep
   going" no longer shows an empty answer until a reload.
5. **PJ83** incognito on the loop, **PJ84** guests, **PJ78** server
   counts in `read_document`, **PJ80** no own cost limit, **PJ10**,
   **PJ79** the loop for everyone and the classic path removed,
   **PJ85** reading tools side by side (measure first). Briefs:
   `04_sprints.md`.

**What the owner connects on the test stack before part 3**

A test stack has its own database: a connection made on the owner's
everyday stack is not there. Tell the owner the app address once the
stack runs; the owner types every secret into the app, the agent never
sees, types or prints one. Test accounts, not production ones.

| For | Where in the app | What the owner needs |
| --- | --- | --- |
| Calendar entry, CalDAV | Settings → Connections → Nextcloud folder & calendar | a Nextcloud (or other CalDAV) test account: server address, user name, an app password. The same form connects the WebDAV folder, which part 1 covered by tests only |
| Calendar entry and mail from the own mailbox, Outlook | Admin → Configuration → Channels → Microsoft 365, then Settings → Connections | a Microsoft 365 test account and an app registration with `Calendars.ReadWrite`, `Mail.Send`, `Mail.Read`; the redirect address the admin page shows must be registered for the test stack's port |
| Mail to the own address without Microsoft 365 | the stack's mail setting (`MAILER_DSN`) | the dev mail catcher is enough; nothing to connect. Ask the owner before touching an env file |
| Mailbox search (part 5) | Channels → Email Automation | an IMAP test mailbox, or the Microsoft 365 account above |
| Notion | Apps → Notion | a Notion test workspace with one page the connection may write into; set "create pages" under Permissions |
| Dropbox | already connected on the test stack for the admin account | reconnect only if the stack's data was reset. The Dropbox app needs "Allow public clients" on, because the app sends PKCE |

One calendar is enough to start (CalDAV or Outlook); both are needed
before the part is called done.

**What to watch**

- **Check the pull request before every push**: `gh pr view <n> --json
  state`. The owner merges fast, also while a review runs. Merged means
  new branch and new pull request.
- **Walk every change more than once, with a strong and a weak model.**
  The owner asked for repeated confirmation. Used so far: Claude
  Sonnet 5, GPT OSS 120B, and Llama 3.3 70B with its `tool_use` flag
  removed in the test database to force the text protocol (put the flag
  back afterwards). Check the result in the database, not only the
  answer: a model has said "both files saved" when one was, and a PDF
  held the old text while the answer claimed the new one.
- **A weak model follows the first rule it reads.** When a loop tool
  replaces a classic rule, swap the rule (`ChatLoopPrompt::FILE_RULE`),
  do not add a second one.
- **A call of the same reply cannot know a new file's ID.** A model
  that makes or changes a file and uses it in the same reply names the
  old one. `ChatRunActions::onTheChangedCopy` handles that for changed
  files; a new tool that takes a `file_id` goes through
  `ChatRunActions` or gets the same treatment.
- **Text-protocol slips are fitted, not punished.** A number as text is
  taken, the calls before a bad block run, two rejected replies in a
  row end a run (`ToolArguments::fitted`, `ChatRunAnswer::MAX_REJECTED`).
  A new tool's schema needs exact types and enums, or the fitting has
  nothing to go by.
- **Every tool that sends goes through the approval of §0 #187**, and
  text from a file, page or mail never starts a send. After "Always
  allow" a model does save files nobody asked it to save in that turn;
  that is why a public link always asks.
- **The size ledger.** `AiFacade`, `ChatController` and the loop's
  larger classes are near their limits; a new tool is a new class
  (`ChatRun…`), wired in `ChatRunActions` and
  `RegistryChatRunToolbox`.
- **PHP changes need a restart of backend and worker** on the test
  stack before a walk; a prompt change too.
- **Secrets.** The owner's Dropbox account label is an email address:
  it does not go into commits, pull request text or the plan files.
  Mask it when printing database rows.
- **The owner's test Dropbox** holds about 50 test files under
  `Synaplan/`; a walk adds more. Say so in the report.

**Open findings, not assigned to a step**

- The approval card reads "Always allow for this agent" and shows the
  tool's technical name.
- A text-protocol model sometimes writes `file_id` numbers into its
  answer; Sonnet sometimes leaves out the short answer after a tool.
- A rejected text-protocol block is not stored as a run event.
- Group names and "Read:" lines are not in the person's language; an
  answer is sometimes in the wrong language.
- A reply that is only JSON shows an empty bubble; interim text of a
  running loop shows raw Markdown.
- The app has no field for the project description.
- With mail files off, an `.eml` that reaches the chat is dropped
  without a word.
- `docs/CONNECTIONS.md` does not say that the Dropbox app needs "Allow
  public clients".
- `replaces_draft` depends on the model setting it; the guard against
  made-up role tags catches paired tags only.

### Update 2026-12-10 — where the track stands, read this first

Written for an agent without the chat. It wins over the rest of section 0
where they differ.

**Done since 2026-12-09 (all merged to `main`)**

- **PJ8, the run on the page** (#3580, #3586, #3592, #3593, #3596,
  #3609): a run is read and stopped by its id; its steps stand above the
  answer ("Worked 44 s", open to see thoughts, searches, pages); Stop is
  in the composer only and adds no words; "Keep going" continues in the
  same answer; a reload finds the run again.
- **PJ9, the chat asks you** (#3622): the tool `ask_user` suspends the run
  (`waiting_for_you`) and the page shows a question card. One question at
  a time with "1 of 4" and arrows top right; rows A–C plus "Something
  else…" which opens a text field; a question may take several answers
  (tick boxes); going forward without an answer leaves it to the AI; at
  least one question needs an answer. A plain message sent while the card
  is open answers it ("Answered with a message"). No "You decide" button.
  "Recommended" only with a reason from the chat, files or research.
  `StuckChatReaper` leaves an answer alone while its run works or waits.
- **The loop can be on for admins only** (this pull request, §0 #181):
  `LOOP_ENABLED=admins` or the row `LOOP.ENABLED=admins`, like
  `PROJECTS_ENABLED=admins` since 2026-12-08. `ChatLoopConfig::allows()`
  is asked at the gate, the start, every unit and the limit setting.

**What the owner decided on 2026-12-10** (`00_master_plan.md` §0)

- #173–#175: a project chat always gets its project's name, files, groups
  and latest chat titles (PJ81); the AI keeps a short project brief (PJ82).
- #178, #179: several answers per question; arrows on the card.
- #180: the loop is for every turn a person writes: with files (PJ77),
  incognito (PJ83), as a guest (PJ84). Leaving an incognito chat deletes
  the whole chat; the page says when; a timer is the fallback. A guest's
  run may cost more than today.
- #181: admins test on production first; the stage is removed at the end.
- #182: a reload keeps the incognito chat (the server waits about a
  minute for the same tab).

**Next, in this order**

PJ81 → PJ82 → PJ76 → PJ77 → PJ86 (the loop can do what the classic chat can: documents, destinations, media, skills; §0 #186) → PJ83 → PJ84 → PJ78 → PJ80 → PJ10 → PJ79 → PJ85 (tools of one step side by side, §0 #185), then
PJ53. Briefs: `04_sprints.md`, "Lane B, 2026-12-09".

1. **PJ81** — merged (#3653). Every project turn carries `<project_facts>`
   (`ProjectOverview`, `ProjectOverviewBlock`): name, description, file
   count, groups, newest file names, latest other chat titles, as marked
   data with fixed caps. `STATUS.md`, "2026-12-10 — PJ81". When projects
   get members (PJ20), the block must read as the member, not the owner.
2. **PJ82** — merged (#3657). Owner, 2026-12-10
   (§0 #183): own table `BPROJECTBRIEFS`, nobody reads or edits it in the
   app. `STATUS.md`, "2026-12-10 — PJ82". For PJ20: the brief learns from
   shared chats only. For the board (Phase C): the board is the truth.
3. **PJ76** — merged (#3659, #3672). Every model
   that calls tools runs on the loop (`ChatLoopModels`; streamed calls
   are folded by `StreamedToolCalls` in `AiFacade::chatStream`). The
   rest runs through the text protocol
   (`TextToolProtocol`, `StreamedToolCalls::open()`), so every chat model
   of an available provider runs on the loop. Perplexity, Ollama
   and Triton are covered by tests only (no key or server on the dev
   stack). The measured tables are in `STATUS.md`, "2026-12-10 — PJ76".
4. **PJ77** — merged (#3674): a message
   with files runs on the loop. `ChatLoopAttachments` lists the files by
   ID in the run's first prompt; `ChatLoopGate::classified()` makes the
   turn a chat turn. On the loop the set vision model looks at every
   picture through `analyze_image` (up to three in one call) and the
   chosen model answers (§0 #184). `STATUS.md`, "2026-12-11 — PJ77".
5. **PJ86** — parts 1 and 2 merged (#3685). See "Update 2026-12-11"
   above for what they do, the parts that follow and what to watch.

**What to watch**

- **Production is not switched yet.** Nothing in the code sets `admins`.
  The owner sets `PROJECTS_ENABLED=admins` and `LOOP_ENABLED=admins` on
  the nodes (backend and worker both read them). Do not roll out
  unasked.
- **The admins stage must go.** PJ79 removes `admins`, `ChatLoopAudience`
  and `ChatLoopConfig::allows()`; the switch-on of projects removes
  `ProjectsAudience` and `ProjectsAccess`. Nothing may stay admins-only.
- **What stays off the loop today** (`ChatLoopGate::EXCLUDING_OPTIONS`):
  incognito, guest, widget, "Again", "Continue", an agent, a saved task,
  the document topic, a chat the sender does not own.
  PJ83 and PJ84 take the first ones in; the widget, agents and
  saved tasks stay out (#180).
- **A prompt change needs a worker restart**, and the page keeps serving
  old code until the frontend container restarts. The owner once saw
  "Waiting for you" without a card for exactly that reason.
- **Models ask in prose unless told plainly.** Rule 3 of
  `PromptCatalog::chatLoopPrompt()` had to be sharpened three times. Walk
  a prompt change with a real model, and only Claude Sonnet 5 was walked;
  other models are untested.
- **Open on the card:** without "You decide" a question ends only by an
  answer or a new message. The hint "Answered with a message" sits in the
  folded step list, not open in the chat.
- **Stop-and-asks ahead:** PJ82 (storage, who writes), PJ83 (how long the
  fallback waits for a tab that sent no signal), PJ79 (the migration and
  the removal).
- **Flaky locally, green alone:** `contrast.spec.ts:58`,
  `chat.spec.ts:101`, `projects.spec.ts:286`. They do not touch the loop.
- **The owner's rules for this track:** best practices, usability,
  `AGENTS.md` and above all security; every change is walked in the
  browser before its pull request; when unsure, ask first, short and
  simple; chat in German, everything else in English.

### Update 2026-12-09 — the loop comes first

The owner's word of 2026-12-09 (§0 #164–#169). It wins over "Next, in this
order" below where they differ.

- **Finding 5 is closed by the loop, not by a fix on the classic path.**
  Nothing is built for it there.
- **Order now:** PJ8 → PJ9 → PJ81 (a project chat knows its project) →
  PJ82 (the project brief; owner, 2026-12-10, §0 #173, #174) → PJ76 (every provider) → PJ77 (messages with
  files) → PJ83 (incognito turns) → PJ84 (guests; owner, 2026-12-10, §0 #180) → PJ78 (the server's counts in `read_document`) → PJ87 (a table is
  computed, not counted; owner, 2026-12-15, §0 #211) → PJ80 (no cost limit of
  its own) → PJ10 → PJ79
  (on for good, flag removed). Briefs: `04_sprints.md`, "Lane B,
  2026-12-09". Then PJ53.
- **Beside it:** finding 7 (group names and "Read:" lines in the language
  of the files, not of the account; where groups exist, their language
  stays; no schema change; owner, 2026-12-09) and finding 8, each its own
  pull request.
- **No switch.** Once on, the loop has no setting for a person or an
  admin. Until PJ79 `LOOP.ENABLED` stays 0.
- **Cost is not a gate** (#169), **and the loop has no limit of its own**
  (#170): no share per answer, no setting. Only the monthly budget stops a
  run, which then says so. PJ80 removed the share.
- **No "Answer now" on a chat run** (#171, owner, 2026-12-09): the run
  card has Stop only. Research keeps its own button.
- **PJ8 is three pull requests:** the run by its id (API), the card,
  then "Keep going". See the PJ8 brief in `04_sprints.md`.
- **Watch:** with every provider on the loop, a model that calls no tools
  works through a tool protocol in text. Only the model's own reply is
  ever parsed for a call, never a file, a page or a tool result. PJ76 and
  PJ77 get the second pass.

### Done on 2026-12-08

- **G33 walked on the local stack** (four reference projects, real
  material). Eight findings, by weight, in `STATUS.md`,
  "2026-12-08 — G33 walked locally". The five working days of team use are
  still owed.
- **#3532, merged:** the file preview on the project page showed the raw
  key `files.download`; the route now loads the `files` namespace
  (finding 6).
- **#3534, merged:** a project chat answers from its files before the web
  (finding 3). The sorter's vote no longer searches in a project; the
  person's own request (toggle, `/search`) still does; the answering model
  may ask for one search with a phrase about the outside world only. Detail
  and the browser walk: `STATUS.md`, "2026-12-08 — Web search in a project
  chat".
- **"Create with AI → Web page" left the menu** (owner, 2026-12-08). It
  comes back when the chat really makes the `.html` file and G30 is walked
  by hand.
- **Open Knowledge Format (Google, v0.2) looked at.** A folder of Markdown
  files with a YAML head, only `type` required, plus `index.md` and
  `log.md`. Verdict given to the owner: not a base for projects, no change
  to release 1; at most a shape for the knowledge part of the export
  (PJ57), with `project.json`, the CSV files and `dates.ics` staying the
  lossless source. Worth taking as ideas: "written by" kept apart from
  "confirmed by", and one index the model reads first. **Not decided**; the
  owner was asked whether to note it at PJ57. Do not build it unasked.

### Merged and rolled out on 2026-12-08

- **#3539, rows stay put (finding 1).** While the pointer or the keyboard
  focus is in the file list, every row keeps its place and its group
  (`frontend/src/composables/useSteadyRows.ts`). Detail: `STATUS.md`,
  "2026-12-08 — File rows stay put".
- **#3543, queues of their own (finding 2).** `ProcessProjectFile` left
  `async_index` for `async_project_files` and `async_project_files_bulk`;
  `ProjectFileLane` picks the queue per file. Detail: `STATUS.md`,
  "2026-12-08 — Project files on queues of their own".
- **#3542, a test fix.** `UseLogRepositoryAgentAggregateTest` failed when
  the seeded user ID happened to be a substring of a cost figure. Not
  part of the projects work.
- **#3537, docs.**
- **Production reads the new queues.** metadist/synaplan-platform#50 is
  merged, and the owner rolled all three web nodes: `worker-bulk`
  consumes `async_extract async_index async_project_files
  async_project_files_bulk`. Nothing is open here before PJ53. How it
  went, and how the next change of this kind goes: `STATUS.md`, the
  production note in "2026-12-08 — Project files on queues of their own".

- **#3551, a planned task stays off the web (merged 2026-12-08).** A
  planned multi-step task of a project chat sends nothing to the web the
  person did not ask for. Detail and the browser walk: `STATUS.md`,
  "2026-12-08 — A planned task stays off the web in a project".

- **#3553, the chat says once that its project is full (merged
  2026-12-08).** With a link to the project's files. Detail and the
  browser walk: `STATUS.md`, "2026-12-08 — The chat says once that its
  project is full".

- **#3554, projects can be on for admins only (merged 2026-12-08).**
  `PROJECTS.ENABLED=admins`. Detail and the browser walk: `STATUS.md`,
  "2026-12-08 — Projects can be on for admins only".

- **#3560, a project chat counts over the whole table (merged
  2026-12-08).** Finding 4: a short file comes whole, and the server
  counts the tables. Detail and the browser walk: `STATUS.md`,
  "2026-12-08 — A project chat counts over the whole table".

- **#3561, docs: apps stay on, and a page of an app can be a source.**
  A change of the plan, no code. §0 #43 and #45 are decided, #163 is new,
  PJ75 is a new step, PJ16, PJ17 and PJ70 are adjusted (`00_master_plan.md`,
  `03_contracts.md` §2.5, §6.2–§6.4a, `04_sprints.md`,
  `02_journeys_and_ui.md` J-PJ-8 and J-PJ-8a, `06_release_plan.md`). This
  handoff update is part of it.

### Where the track stands

- **In the code, flags off:** PJ48–PJ52, PJ54, and the G33 fixes for
  findings 1, 2, 3, 4 and 6, plus the admin-only switch.
- **Open before the switch-on:** findings 5, 7 and 8, then PJ53.
- **Not built at all:** shared chats (PJ12, PJ16, PJ17 and their
  neighbors), `AppUseCheck`, `BCHATAPPGRANTS`, PJ70, PJ75. The plan
  describes them; no line of them is on `main`.
- **Production:** every flag of this track is off. It stays off until the
  owner says so.

### Next, in this order

The owner chose on 2026-12-08: close the gaps before the flags go on.

1. **Projects on for admins only at first**: the switch can do it
   (`PROJECTS.ENABLED=admins`, #3554). Setting it on an install is the
   owner's step and comes with PJ53.
2. **Findings 5, 7 and 8 of the G33 walk**, each its own step, all
   before the switch-on: short sources losing to long ones, group names
   in the project's language, the small list. Finding 4 (counting over a
   long table) is done (#3560). Finding 5 now also covers: a
   question about two tables gets no word of the one the search did not
   return (`STATUS.md`, the finding 4 section). Seen on the walk: all 20
   passages came from the long table, and the chat said the other file did
   not exist. The idea put to the owner, not yet built: every file of the
   project gets at least one place among the passages, and the chat is
   told the project's list of files, so it can say "I did not read that
   one" instead of "there is no such file". Tests first (G0), its own
   branch off `main`, its own pull request.
3. **PJ53** (section 9, item 3) after those. The migration that turns the
   flags on is ask-first.
4. Web search, still open: the chat loop (`WebSearchTool`) and
   `ResearchRunner` in a saved task are not held to the project rule; a
   project setting "automatic / ask first / off" waits for the owner's
   word and may need a schema change; a research report saved into the
   project is cited ahead of the original documents.
5. Seen on the #3551 walk: automatic research in a small project stops at
   its round limit without an answer (`STATUS.md`, that section).
6. The "project is full" sentence: nothing open. When a tool of the chat
   loop starts to store project files, it sends `project_full` itself
   (`STATUS.md`, that section).
7. Changed in the plan on 2026-12-08, not built: connected apps stay on
   in shared and project chats (§0 #43, #45), and a Notion page or a cloud
   folder can be a project source (§0 #163, PJ75, PJ70). Both come after
   the switch-on. The boss's word on #134 is owed before PJ75
   (`STATUS.md`, "Apps stay on, and a page of an app can be a source").
8. Open with the owner: §0 #46 is not ticked (asked on 2026-12-08, no
   answer yet). Ask again before the step that needs the answer; do not
   decide it. The Open Knowledge Format is decided: left out (owner,
   2026-12-28, §0 #152).

### What to watch

- **The chat loop goes on only with the table counts.** A loop chat
  reads files in slices and would miscount a table again (finding 4).
  Before `LOOP.ENABLED` is turned on, `read_document` hands out the
  server's counts (`ProjectTableCounts`). The owner's word, 2026-12-08.
- **What the table counts do not cover.** Only tables among the files the
  search returned for the question, at most 3 files and 5 sheets each. A
  file read in part, a sheet whose rows were cut, a text over 4 MB and a
  column with ambiguous numbers are not counted, and the chat is told
  nothing rather than a guess. A line of totals is left out: a formula
  over several rows, or a typed last line whose cells are each empty, a
  total word, or the sum of the column (`TableCounter::endsWithTotals`).
  A typed total that is wrong is counted as a row. Do not loosen these
  rules to make a case pass: a count handed on as exact must be exact.
- **Apps in shared chats are a security step, not a setting.** With
  apps on by default (§0 #43), the rule that carries the safety is: an
  app acts only on the request of its own owner, in that person's own
  message, and never because of text another member, a file or a tool
  result put into the chat. The model still reads the whole chat, so the
  check sits on the server (`AppUseCheck`, PJ16), not in the prompt. Do
  not build PJ16 or PJ17 without it and its tests. Known limit, stated
  in `03_contracts.md` §6.3: once the owner asked for the app, another
  member's text can still colour what is looked up in it. Writes always
  need the owner's approval in a shared chat.
- **Sources from apps reuse what exists.** `NotionWatch` /
  `NotionWatchService` (follows a page, checks every 15 minutes, on
  `main` since #2625) and `CloudWatch` already do the fetching. PJ75 and
  PJ70 hang a project on them; do not write a second poller. An MCP
  server is per user (`McpServerConfig.BUSERID`), so a source one member
  adds is fetched with that member's connection only, and every member
  reads the copy; the dialog says so first (`03_contracts.md` §6.4a).
- **Merging.** On 2026-12-08 the owner allowed merging #3532 and #3534
  without a reviewer, and later the same day #3537, #3539, #3542 and
  #3543, each with **All Checks Passed** green. That word covered those
  pull requests only. Every later one is merged by the owner unless the
  owner says otherwise for it. The same day the owner allowed #3560 and
  #3561 to be merged with admin rights and without a review, again for
  those two only. Before adding a commit to a branch, check that its pull
  request is still open (`gh pr view <n> --json state`); a merged one
  means a new branch and a new pull request.
- **Copilot reviews again.** It reviewed #3551 and left two threads.
  Every thread gets a reply and is resolved; when it answers "unable to
  review", report it and wait for the checks. On #3560 it left no review
  at all; that was reported to the owner, who merged on the green checks.
- **A cancelled E2E job is not a red test.** On #3560 "E2E Tests
  (firefox)" was cancelled while it installed the browser's system
  packages. That is the runner; `gh run rerun <id> --failed` and wait.
  Read the log before a re-run: a failing test is fixed, never re-run
  until it passes.
- **Multi-task routing is on by default** (`MULTITASK.ROUTING_ENABLED`
  = 1). A fix that works with routing off can be dead in production; the
  on-request web search was. Test with the seeded default.
- **`TaskPlanExecutor` is at its size limit** (969 lines, ratcheted). New
  behavior goes into its own class; `NodeContext` strips the option
  instead.
- **A stale container cache looks like a broken feature.** After pulling
  `main` the worker kept an old container and every `ProcessProjectFile`
  failed with a `TypeError` in `FileProcessor::__construct()`, so files
  sat on "Reading…" forever. Clear `var/cache/dev` and restart the worker
  before blaming the change.
- **The gate under load.** Running the local gate and other work side by
  side made PHPStan hit its 300 s process timeout and once hung the
  backend container. Run one thing at a time and restart the container
  when the app goes blank.
- **The platform's live compose is not a git checkout.** It sits on
  NFS, shared by the three web nodes; a merged pull request in
  `synaplan-platform` does not deploy. The owner runs the commands on
  the nodes. Compare the live file with the repository first and change
  the one line in place; do not have the whole file copied over.
  `updatewebN.sh` pulls the image tagged `latest`, which CI publishes on
  every push to `main`, so wait for every CI run on `main` to finish
  before a node is rolled.
- **A new queue needs a reader everywhere.** A message routed to a
  transport no worker consumes waits forever, with no error. The root test
  `tests/worker-consumes-every-queue.test.mjs` holds this repository's
  worker lists to the routing; it cannot see the platform or the chart.
- **The fast lane is a constant, not a setting.** `ProjectFileLane` sends
  the first 10 waiting files of a project to the fast queue and counts a
  file as waiting for 30 minutes. With one worker the tail of a big drop
  takes as long as before; only the others stop waiting behind it.
- **The local gate skips the root tests on the Mac** (no Node on the
  PATH). Run them by hand with the Node under `~/.nvm` when a change
  touches compose, `_docker/` or `tests/`.
- **Flags.** `PROJECTS.ENABLED` and `FILES.MAIL_ENABLED` were set to 1 by
  hand in the local database only. Never in a commit or a migration before
  PJ53.
- **Privacy in a project chat.** Whatever leaves the stack on a turn
  nobody asked to search for must not carry names, amounts or wording from
  the files. Prove it with `BSEARCHRESULTS.BQUERY` after a walk.
- **Rewriting a search phrase with a model did not work.** The
  `tools:search` model returned the question unchanged, names included.
  Do not rely on it as a privacy filter.
- **Test data.** The local projects ("Flat Berlin", "Wohnung
  Schliemannstraße", "Sales-Demo Q1", "Firmenkauf Albrecht", "Jos 50.
  Geburtstag") and their chats are test data; "Flat Berlin" has a group
  renamed to "PhotosRooms" by a walk.

## 1. Ziel und aktuelle Aufgabe

**Ziel (Planungsordner):** Projekte (Quellen und Instruktionen für mehrere Chats) und
gemeinsame Chats für Synaplan, dazu ein Chat, der als Lauf ("Loop", mehrere Schritte)
beliebig lange arbeiten darf. Seit 2026-11-26 weiß ein Projekt, wo es steht: ein
Board (Aufgaben, Termine, Entscheidungen, Warten auf, Kosten) neben dem Chat, das die
KI aus dem Chat pflegt; dazu Erinnerungen, Mail-Vorschau an Dritte, Mails ins Projekt
weiterleiten und Beobachtungen ("sag mir, wenn …"). 48 Schritte PJ0–PJ47 in Phasen
0, A–J. Mockup: `mockups/project-page.html`. Ein Review vom selben Tag (§0
#96–#111, alle ☐) koppelt das Board vom Loop ab (Extraktion nach der Antwort),
macht den Kalender zum Abo, Mail zuerst per Kopieren/Mail-App, Beobachtungen nur
für Versionen und Seiten, und schiebt Push hinter das Teilen.
Ein Praxistest mit ChatGPT und Claude Projects (§0 #112–#119, alle ☐, `01`
§2.7) ergänzt: aktualisieren statt anhängen, schreiben erst nach Bestätigung,
erzeugte Dateien bleiben im Projekt, zuerst C und D für eine Person.

**Seit 2026-11-29** (§0 #133–#158, `06_release_plan.md`): Ein Projekt ist ein
einfacher Ort, um ein Vorhaben zu recherchieren und zu steuern (Referenzprojekte:
Wohnungskauf mit Renovierung, Vertriebs-Demo mit Filmen und erzeugten Seiten,
Firmenkauf, 50. Geburtstag mit 120 Gästen). Daten werden nur über offene Standards
ausgetauscht. Ausgeliefert wird in drei Releases (R1 Sammeln, R2 Planen, R3
Zusammen) und einem Schlussblock; jedes Release schaltet seine Flags selbst an.
Persönliche Erinnerungen haben in Projekten keinen Platz. In der Gruppe antwortet
die KI nur auf Ansprache (`@AI`). Jede Person nutzt ihr eigenes Modell, der Besitzer
kann eines für alle festlegen. Das eigene Board bleibt der Speicher; Anbindungen
kommen am Ende (CalDAV zuerst, dann OpenProject, Vikunja als optionaler Begleiter).

**Auftrag des Owners:** die Schritte der Reihe nach umsetzen, nach `AGENTS.md`,
mit Blick auf Usability und vor allem Sicherheit.

**Stand:** Phase 0 und A (PJ0–PJ4) sind fertig. Die Voraussetzungen für Phase B
(AU26, AH8a, AH8b) sind gemergt. Der Owner hat PJ5 geteilt: **PJ5a** (der Lauf auf
dem Kernel), **PJ5b** (die Übergabe im Request) und **PJ5c** (der Check vor der
Auslieferung) sind gemergt, ebenso **PJ6** (Kostenlimit und Kreiserkennung). PJ7 ist
geteilt: **PJ7a** (Chat-Suche und Dateien per ID) ist gemergt. Gemergt sind auch die Bildkosten
im Lauf (#3269), **PJ7b** (Notizen und Verdichtung, #3270) und **PJ30** (Projekt-Items
über die API, #3307) und **PJ48** (Memory-Mauer, #3358). PJ7c ist geparkt (Owner,
2026-11-27). **PJ49** (Mails sind Dateien, #3371) ist gemergt. PJ50 ist
geteilt: **PJ50a** (#3387) und **PJ50b Teil 1** (#3435) sind gemergt;
**PJ50b Teil 2** (Sortierer, G27, #3459) ist gemergt. **PJ51** (was ein
Projekt-Chat ablegt oder erzeugt, gehört zum Projekt; G26, #3492) ist gemergt:
`ProjectFileIntake` und seine Aufrufstellen stehen in `STATUS.md` unter
"2026-12-07 — PJ51". Damit sind die Backend-Funktionen von Release 1
(PJ48–PJ51) gebaut. Das Mockup (PJ54) ist gemergt, der Owner hat die Tabs
freigegeben. PJ52 (Tab "Dateien") ist gemergt. Offen ist PJ53
(Gates auf dem Auslieferungs-Head, Staging, die Migration, die beide Flags
anschaltet).

| Schritt | Zustand | PR |
| ------- | ------- | -- |
| PJ0 Plan | gemergt | #3133 |
| PJ1 Corpus und Runner | gemergt | #3141 |
| PJ2 Spike "ein Chat-Turn als Run-Einheiten" | gemergt | #3142 |
| Loop-Vertrag (Ledger, Guard, Ende eines Laufs) | gemergt (Doku) | #3151 |
| PJ3 Projekte mit Quellen und Instruktionen (API) | gemergt | #3152 |
| PJ4 Projektseite, Projekte im Chats-Panel | gemergt | #3186 |
| Plan nach PJ4, Reihenfolge AU26 → AH8 | gemergt (Doku) | #3191 |
| AU26 ein Agent-Loop (Zeile 22, S4) | gemergt | #3193 |
| AH8a Run-Kernel und `BRUNS` (Zeile 25) | gemergt | #3198 |
| AH8b Research läuft auf dem Kernel | gemergt | #3201 |
| PJ5a Chat-Lauf auf dem Kernel (Flag aus) | gemergt | #3216 |
| PJ5b Übergabe Request → Lauf, Tool-Katalog, G1 (Owner: reicht) | gemergt | #3218 |
| PJ5c Check vor der Auslieferung (03 §3.2) | gemergt | #3221 |
| PJ6 Kostenlimit (Anteil des Monatsbudgets, Nutzer wählt) und Kreiserkennung | gemergt | #3223 |
| PJ7a Chat-Suche und Dateien per ID (§0 #27 entschieden) | gemergt | #3266 |
| Vision-Aufrufe als `VISION` abgerechnet (Voraussetzung für Bildkosten im Lauf) | gemergt | #3267 |
| Bildkosten im Lauf (`analyze_image` zählt zum Limit) | gemergt | #3269 |
| PJ7b Notizen, Verdichtung, `BRUNS.BNOTES` | gemergt | #3270 |
| PJ7c Bild bearbeiten per file_id | erledigt durch PJ86 Teil 3 (#3717), im Browser geprüft 2026-12-17 | #3717 |
| Plan umgebaut (Board, Phasen neu) | gemergt (Doku) | #3283 |
| Review des Plans (§0 #96–#111) | gemergt (Doku) | #3284 |
| Praxistest ChatGPT/Claude (§0 #112–#119) | gemergt (Doku) | #3288 |
| v1-Spec (§0 #120–#130, `05_v1_spec.md`) | gemergt (Doku) | #3300 |
| Allgemeiner Kern (§0 #128, #131, #132) | gemergt (Doku) | #3309 |
| PJ30 Projekt-Items über die API (Flag aus) | gemergt | #3307 |
| Release-Plan (§0 #133–#158, `06_release_plan.md`) | gemergt (Doku) | #3343 |
| PJ48 Projekt-Chat bleibt beim Projekt (Memory-Mauer) | gemergt | #3358 |
| PJ49 Mails sind Dateien, mit Anhängen (Flag aus) | gemergt | #3371 |
| Jede Person zahlt selbst (§0 #160; PJ14, PJ15, PJ61 gestrichen) | gemergt (Doku) | #3371 |
| PJ50a Projektdateien: Tabelle, Listenfelder, Verschieben, Umbenennen (G28, G29, G31) | gemergt | #3387 |
| PJ50b Teil 1: Medien im Hintergrund lesen, `…/sources/read`, Aufnahmezeit | gemergt | #3435 |
| PJ50b Teil 2: Sortierer (ein Aufruf je Drop), G27 | gemergt | #3459 |
| PJ51 Was ein Projekt-Chat ablegt oder erzeugt, gehört zum Projekt (G26) | gemergt | #3492 |
| Bibliothek und Datei-Auswahl: Herkunft `project_*` gültig, Projektordner ausgeblendet | gemergt | #3499 |
| PJ54 Mockup der Projektseite je Release | gemergt, durchgegangen (#137 getickt, #158 offen) | #3513 |
| PJ52 Tab "Dateien" | gemergt | #3514, #3516 |
| PJ53 Flags an | nicht begonnen | — |
| PJ55–PJ74 und PJ8–PJ47 ohne PJ30 | nicht begonnen | — |

## 2. Bisherige Implementierungen

### PJ0–PJ2 (Plan, Messung)

- **PJ0:** Plan in diesem Ordner (`00`–`04`, `STATUS.md`).
- **PJ1:** `backend/tests/Eval/ChatLoop/` mit `corpus.json` (40 Turns: 10 simple,
  8 search, 8 files, 8 multi_step, 6 research), vier synthetischen Dokumenten, drei
  geskripteten Chats und `run.php`. `StackClient.php` meldet sich wie der Web-Client
  an, sendet Turns an `POST /api/v1/messages/stream` und liest Run-Daten. Die
  Vergleichszahlen stehen in `STATUS.md` (z. B. `simple`: 0.0301 Kosten, erstes
  Token 2,56 s, Total 3,64 s; Basis für G1, den Exit von PJ5).
- **PJ2:** "Jeder Turn über die Pump-Queue" verletzt G1 unter Last (16 gleichzeitige
  Turns: Faktor 30 beim ersten Text). **§0 #21 gilt:** ein einfacher Turn läuft im
  Request, erst ein Turn mit Tool-Aufruf geht in die Queue (die Übergabe von PJ5).
  Skripte unter `spike/` (kein Produktcode).

### PJ3 (Projekte-API, Backend)

Migration `backend/migrations/Version20261117120000.php` (rohes idempotentes SQL, keine
Fremdschlüssel):

- Tabelle `BPROJECTS`: `BID`, `BUUID` (CHAR 36, unique), `BUSERID`, `BNAME` (120),
  `BDESCRIPTION` (500, null), `BINSTRUCTIONS` (TEXT, null), `BGROUPKEY` (64),
  `BCREATED`, `BUPDATED`; Index `idx_project_user`.
- `BCHATS` neu: `BPROJECTID` (BIGINT null), `BPROJECTSHARED` (TINYINT, default 0),
  `BMEMORYMODE` (VARCHAR 20 null), Index `idx_chat_project`.
- `BCONFIG` (`BOWNERID=0`, Gruppe `PROJECTS`, Setting `ENABLED`) = `'0'`.

Neue Dateien unter `backend/src/`:

| Datei | Aufgabe |
| ----- | ------- |
| `Entity/Project.php`, `Repository/ProjectRepository.php` | Entity (`datetime_immutable`) und Queries |
| `Controller/ProjectController.php` | 13 Routen unter `/api/v1/projects`; nur HTTP |
| `Module/Chat/ProjectsModule.php` | FeatureModule; Env `PROJECTS_ENABLED`, BCONFIG `PROJECTS.ENABLED` |
| `Service/Project/ProjectsConfig.php` | Schalter und Grenzen |
| `Service/Project/ProjectService.php` | Anlegen, Ändern, Löschen (`chats=keep\|delete`) |
| `Service/Project/ProjectSourceService.php`, `ProjectSourceIndexer.php` | Quellen Datei/Link/Text; Rate-Limit und Quote **vor** dem Abruf |
| `Service/Project/ProjectChatScope.php` | liefert für einen Chat den Pin (`ProjectTurnContext`) oder null |
| `Service/Project/ProjectChatMembership.php` | Chat aufnehmen oder entfernen |
| `Service/Iam/Erasure/ProjectEraser.php` | Account-Löschung entfernt die Projekte |

Wichtige Eingriffe in Bestehendes: `StreamTurnPreparer::withProject` (Pin vom Server),
`ChatSystemPromptAssembler` / `ChatPromptBlocks::projectInstructions`,
`File::SOURCES` += `project_file`, `project_link`, `project_text`,
`ModuleGateSeeder` (`projects` in `DEFAULT_ON`), `nelmio_api_doc.yaml` (Schemas
`Project`, `ProjectSource`, `ProjectChat`).

`BPROJECTSHARED` und `BMEMORYMODE` existieren, werden aber nirgends gelesen oder
gesetzt (reserviert für PJ20–PJ22).

### PJ4 (Frontend)

`views/ProjectView.vue` (`/projects/:id`, Tabs Chats, Quellen, Instruktionen),
`components/projects/*`, `stores/projects.ts`, `services/api/projectsApi.ts`;
Abschnitt "Projekte" im Chats-Panel, Dialog "Quelle hinzufügen", Projektname über dem
Composer, Chat ins Projekt und heraus über das Chat-Menü, angepinnte Projekte zuerst
(`BPROJECTS.BPINNEDAT`, Migration `Version20261119120000`). Flag aus → 404
`feature_not_configured`, die UI zeigt nichts. `PROJECTS_ENABLED=1` steht in
`backend/.env.test` für die E2E-Spec.

### AU26 (#3193): ein Agent-Loop

- `App\Service\Tool\Loop\AgentToolLoop` besitzt Iterationsgrenze, Deadline und Tools
  pro Turn und liest sie aus `ToolLoopLimits`, die der Aufrufer übergibt.
  `ToolLoopLimits::defaults($cap)` = heutige Zahlen aus `ToolLimits`;
  **`ToolLoopLimits::unbounded()`** = keine Grenze, keine Deadline → **Eingabe des
  Profils `chat` in PJ5**.
- Ein Turn endet als `stop`, `again` (ein weiterer Aufruf ohne Tool, Web-Search-Wrap-up)
  oder `run`. `ToolCallPartition` trennt eigene von Client-Tools. Ergebnis:
  `ToolLoopRun` mit `ToolLoopStop` und Iterationszahl.
- Adapter (`ToolLoopAdapter`): `DocumentToolLoopAdapter`, `MessagesCompleteAdapter`,
  `MessagesStreamAdapter`, `OpenAiToolLoopAdapter`. `GatewayToolLoop` 1 274 → 223
  Zeilen, aus dem Size-Ledger. Snapshot `tool_loops.json` unverändert.
- Fehler als Ergebnis bleiben in `ToolInvoker` und den Executoren (AU24): der Loop
  sieht nie eine Tool-Exception.

### AH8a (#3198): Run-Kernel und `BRUNS`

- `App\Service\Run\*`: `RunService` (Start mit 24-h-`Idempotency-Key`, Stop als Flag),
  `RunUnit` (claim, reload, Stop prüfen, ausführen, gefencter Checkpoint, nächste
  Einheit), `RunClaim`, `RunCheckpointStore`, `RunEventLog`, `RunEventStream`,
  `RunReaper`, `RunDelivery` (einmal in den Chat, auf dem Server), `RunKeyRemoval`,
  `RunUnitBus`.
- Pro Art verschieden: `RunState` / `RunStateCodec`, `RunUnitHandler`,
  `RunReapPolicy`. Budgets sind nicht im Kernel; der Handler bekommt sie als
  Profil-Eingabe.
- Migration `Version20261119150000`: `BRUNS` nach `../20261023-agent-handling/03_contracts.md`
  §2.1 plus `BNOTES` (mediumtext null); `BKIND` ∈ `assistant`, `research`, `chat`.
  Kein Unique-Index auf `(BUSERID, BIDEMPOTENCY)` (Redis hält das 24-h-Fenster).
- `RunEraser` (Account-Löschung), `app:runs:reap` führt alle Services mit Tag
  `app.run_reaper` aus.
- **Für PJ5 noch nicht vorhanden:** Messenger-Transport für `RunUnitBus` und
  `app:runs:prune` ("kommen mit dem ersten Konsumenten", AH8a). Research nutzt seinen
  eigenen Worker. Siehe Abschnitt 6 (ask-first prüfen).

### AH8b (#3201): Research auf dem Kernel

- `ResearchRunState` implementiert `RunState`, `ResearchRunCodec` liest ihn.
  `ResearchStateStore` ist eine Fassade über einem `RunCheckpointStore` mit dem
  Research-Keyspace (`RunKeyspace('research', …, ['state' => 'run', 'cancel' =>
  'stop'])`); alle Redis-Schlüssel behalten ihren Namen.
- `ResearchUnitWorker` → `RunUnit` mit `ResearchUnitHandler`; `ResearchReaper` →
  `RunReaper` mit `ResearchReapPolicy`. `ResearchLease` ist weg (Stufen halten
  `RunClaim`). Doppeltes Lua entfernt.
- Der Kernel lernte: umbenannte Key-Segmente, gleitender Ablauf während ein Lauf aktiv
  ist (`activeTtlHours`), einen Hook nach jedem Schreiben (`written`), einen Codec, der
  "kein Lauf" (null) antworten darf.
- `services.yaml`: `App\Service\Run\RunKeys: '@App\Service\Run\RedisRunKeys'` (zwei
  Implementierungen; ohne Alias bricht das Autowiring).
- **Akzeptierte Kante beim Deploy:** die Reap-Marke wandert von
  `research:reap:{id}:{seq}` nach `research:reap:{id}`; eine Einheit, die in den
  Minuten um den Deploy verloren geht, kann einmal öfter neu dispatcht werden.
- Gate: `make ci-local` (PHPUnit 12 462, Vitest 539 Dateien, PHPStan und Deptrac 0),
  Research-E2E grün. Volle E2E lokal: 50 Fehler auf dem Branch, 53 auf `main`
  (Umgebung, siehe Abschnitt 6). Copilot konnte #3201 wegen erschöpfter Quote nicht
  reviewen; der Owner hat trotzdem gemergt.

### PJ5a–PJ6 (Chat-Lauf, Flag aus)

Der Chat-Lauf (`App\Service\Chat\Loop`) läuft auf dem Kernel (PJ5a), ein Tool-Turn
wird aus dem Request übergeben und weiter gestreamt (PJ5b), ein Check prüft die
Antwort vor der Auslieferung (PJ5c), Kostenlimit und Kreiserkennung beenden ihn mit
einem Ergebnis (PJ6). Dateien siehe Abschnitt 4, Grenzen Abschnitt 6.

### PJ7a (#3266): Chat-Suche und Dateien per ID

§0 #27 (Owner, 2026-11-25): frühere Nachrichten sind über ein Tool erreichbar. Ein
Lauf bekommt vier lesende Tools über `ChatRunLookups`; `RegistryChatRunToolbox`
bietet sie an und verteilt die Aufrufe.

- `conversation_search` (`ChatRunConversationSearch`): `query` findet Nachrichten
  dieses Chats, die jedes Wort enthalten (höchstens 6 Wörter, 8 Treffer, neueste
  zuerst, Ausschnitt mit Message-ID, Autor, Zeit). `around` liest eine Nachricht mit
  drei davor und drei danach. Die eigene Frage und Antwort des Laufs
  (`incomingMessageId`, `replyMessageId`) sind ausgenommen.
- `list_files` (`ChatRunFileTools`): Dateien des Chats (dort erzeugt oder an eine
  Nachricht gehängt) und Quellen des Projekts, 20 pro Seite.
- `read_document`: Text per file_id in Teilen zu 8.000 Zeichen. Eine md/txt/csv/json
  ohne extrahierten Text (z. B. ein generierter Research-Bericht) wird von der Platte
  gelesen, höchstens 1 MB, nur über `catalog->absolutePath()` (Upload-Root-Prüfung).
- `analyze_image`: das Vision-Modell sieht ein gespeichertes Bild per file_id
  (`AnalyzeImageTool::analyseStored`); nur der Text geht ins Transkript. Nur
  angeboten, wenn die Person ein Vision-Modell hat. Höchstens 6 verschiedene Bilder
  pro Lauf (`ChatRunFileTools::MAX_PICTURES`, im State als `analyzed`, der Codec
  kappt eine gefälschte Liste).
- Queries in zwei neuen Repositories: `ChatFileRepository`,
  `ChatMessageSearchRepository` (`MessageRepository` ist eingefroren). Eine ID wird
  nur in diesem Chat dieser Person aufgelöst oder als Quelle des aktuellen Projekts;
  gelöschte Projektquellen erscheinen nicht. `%` und `_` sind in der Suche wörtlich.
- Prompt: Regel 6 in `tools:chat_loop` (`PromptCatalog`, Seeder upsertet).
- Walk im Browser (Admin, Claude Sonnet 5.5, `LOOP.ENABLED`=1 nur im Dev-Stack):
  Codewort per `conversation_search` gefunden, Bericht per `list_files` und
  `read_document` gelesen, Wort auf einem generierten Bild per `analyze_image`.

### Bildkosten im Lauf (#3269)

- `AnalyzeImageTool::analyse()` gibt `chargedCost` zurück (`facade_charged_cost` des
  Vision-Aufrufs, auch bei leerer Antwort). `ChatRunFileTools::look()` addiert ihn zu
  `ChatRunState::$costMicro`, damit `ChatRunCostGuard` ihn sieht. `MAX_PICTURES`
  (6) bleibt als zweite Grenze.

### PJ7b Notizen und Verdichtung (#3270)

In `backend/src/Service/Chat/Loop/`, Flag aus:

- `TranscriptCompactor` wird in `ChatRunStep` gebaut und nur in `MODE_FREE`
  geprüft. **Fällig**, wenn System-Prompt plus Nachrichten (Zeichen / 4) mindestens
  `LOOP.COMPACT_AT_PERCENT` (70, Bereich 30–95) des Fensters erreichen. Das Fenster
  kommt aus `getContextWindowTokens()` des Modells (`ChatRunPrompt::$window` →
  `ChatRunState::$window`), sonst 32.000.
- **Wörtlich bleiben:** System-Prompt, das Startgespräch (`ChatRunState::$head`, gesetzt
  in `ChatRunStarter`) und die letzten `LOOP.COMPACT_KEEP_STEPS` (4, Bereich 1–20)
  Schritte. Abweichung von 03 §1.5: weniger Schritte, wenn sie allein mehr als die
  Hälfte des Fensters füllen; sonst verdichtet jeder Schritt nach der ersten
  Verdichtung erneut. Ein Schritt beginnt bei einer Assistant-Nachricht, ein
  Tool-Ergebnis verliert nie seinen Aufruf.
- **Verdichten:** ein Aufruf des Chat-Modells ohne Tools, `max_tokens` 2.000
  (`ChatRunModel::call(..., ?int $maxTokens)`), Kosten zählen zum Lauf.
  `TranscriptCompactor::INSTRUCTION` verlangt JSON und sagt, dass der gefaltete Teil
  Daten sind. Antwort über 4.800 Zeichen, kein JSON oder kein `goal` → gescheitert →
  Wrap-up mit `ChatRunEnd::ContextFull` (`context_full`, Eröffnung in 5 Sprachen).
- `ChatRunNotes::read()` prüft und kappt jedes Feld (Plan 5, Fakten 40, Dateien 40,
  Nachrichten 60, Text 400) und entfernt `data:…;base64,…` und Steuerzeichen.
  `withSeen()` ergänzt file_ids und Message-IDs, die die Schleife selbst in den
  Ergebnissen von `ChatRunLookups` und in den Aufruf-Argumenten gesehen hat.
  `analyzed` bleibt außerhalb des Transkripts.
- Gespeichert in `BRUNS.BNOTES` (`ChatRunRecords::sync()`, `Run::setNotes()`) und im
  Checkpoint (`ChatRunCodec`: `head` geklemmt, `window`, `notes`, `compactions`). Im
  System-Prompt unter `ChatLoopPrompt::NOTES_HEAD` als Daten. Event `notes.compacted`
  (`{at: steps}`).
- Tests: `ChatRunNotesTest` (mit `CompactingChatRunModel`, das Verdichtungsaufrufe an
  einem eigenen Skript beantwortet), zwei neue Fälle in `ChatRunCodecTest`.

### PJ49 Mails sind Dateien (#3371, Flag `FILES.MAIL_ENABLED` aus)

Was gebaut ist (Details und Walk-Protokoll in `STATUS.md`, "2026-12-01 — PJ49"):

- **Lesen:** eine hochgeladene `.eml`/`.msg` geht an Tika (`/rmeta/text` für die
  Teile, `/unpack` für die Bytes) über den Plug-Adapter `TikaMailParts`.
  `TikaClient` muss `message/rfc822` bzw. `application/vnd.ms-outlook` senden,
  sonst liest Tika jede Mail als Text. Code unter `backend/src/Service/File/Mail/`:
  `MailFileIntake` (Einstieg), `MailFileReader`, `MailText`, `MailBudget`
  (100 Dateien pro hochgeladener Mail), `MailLineage` (Tiefe, Budget, ephemer),
  `MailFilesConfig`, `LeftOut`.
- **Anhänge** werden normale Dateien über `FileUploadService::uploadBatch` (gleiche
  Typliste, Größe, Quote, Rate-Limit), mit `BSOURCE = mail_attachment` und
  `BSOURCEID` = Datei-ID der Mail. Eine Mail in der Mail wird genauso gelesen.
- **Grenzen:** 25 Anhänge pro Mail, Tiefe 2 (BCONFIG `PROJECTS.MAIL_MAX_*` darf sie
  nur senken, nie anheben), 500 Zip-Einträge, 192 MB Unpack, 32 MB rmeta. Namen aus
  der Mail sind nur Anzeigenamen, Teile werden per Zip-Index in frische
  Temp-Dateien gelesen und in `finally` gelöscht.
- **Fehlerzeile:** neue Spalte `BFILES.BFAILURE` (Migration
  `Version20261201120000`, Owner genehmigt) mit Codes `mail_no_reader`,
  `mail_encrypted`, `mail_unreadable`, `no_text`, `no_speech`, für Links seit
  2026-12-28 auch `page_login`, `page_refused`, `page_unsupported`, `page_no_text`,
  `page_unreachable`, `storage_full`, `not_saved` (`FileFailure::ofPage()`); die
  Dateiliste zeigt den Grund als Tooltip, das Projekt in der Zeile
  (`files.failure.*`, fünf Sprachen). Upload-Knopf und Ablegen
  auf einen Ordner zeigen den Satz einer unlesbaren Mail als Toast.
- **Im Chat:** `MessagePreProcessor::readMail()` liest eine noch ungelesene Mail
  über die Intake. Für jede Mail (neu gelesen oder aus der Bibliothek) hängt
  `MailFileIntake::chatFiles()` die gespeicherten Anhänge mit Text oder als Bild an
  die Nachricht: per Abfrage `BUSERID` + `BSOURCE` + `BSOURCEID` (Index
  `idx_file_user_source_sid`), Ebene für Ebene bis zur Mail-Tiefe, höchstens 10, nur
  Dateien des Besitzers. Eine Datei ohne Text darf nicht anhängen, sonst bricht
  `FileAnalysisRoute` den ganzen Turn ab ("couldn't read any text").
- **Inkognito:** Anhänge einer Mail im Inkognito-Chat sind so temporär wie die Mail
  (`MailLineage::ephemeral` → `BEPHEMERAL = 1`).
- **Pickers:** `frontend/src/utils/uploadAccept.ts` (`filesAccept`, `chatAccept`,
  `pickerAccept`) hängen `.eml,.msg` nur an, wenn `features.mailFilesEnabled` aus
  `/api/v1/config/runtime` an ist.
- **Tests:** `backend/tests/Service/File/Mail/` (`MailCorpusGoldTest` mit 28 Mails
  gegen aufgezeichnete Tika-Antworten und Gold-Dateien, `MailUploadFlagTest`,
  `MailChatAttachmentTest`, `MailFilesConfigTest`). Gold neu aufnehmen mit
  `UPDATE_MAIL_GOLD=1` und jede Zeile lesen. Fixtures sind `-text` in
  `.gitattributes`, weil die Aufnahmen per SHA-256 der Bytes gefunden werden.

### PJ50a, PJ50b (#3387, #3435, #3459): Projektdateien in Gruppen

- Tabelle `BPROJECTFILES` (Entity `ProjectFile`, Migration
  `Version20261202100000`): eine Zeile je Datei im Projekt mit Gruppe,
  `BGROUPBY` (`ai` oder `person`), Zusammenfassung, Herkunft (`BORIGIN`:
  `upload`, `link`, `text`, `chat`, `made`, `mail`), Eltern-Mail, Aufnahmezeit,
  `BREADQUEUEDAT`. Die Datei selbst bleibt eine `BFILES`-Zeile unter dem Ordner
  `project:<uuid>`.
- Code unter `backend/src/Service/Project/File/`: `ProjectFileRows` (Zeile
  anlegen, Platz prüfen), `ProjectFileQueue` (Übergabe an den Hintergrund),
  `ProcessProjectFile` → `ProjectFileUnit` → `ProjectFileReader` (lesen) →
  `ProjectFileSorter` / `ProjectDropSorter` (Gruppe und "Read:"-Zeile, ein Aufruf
  je Drop), `ProjectSourcePresenter` (die Liste, zwei Abfragen, G31).
- Bilder, Filme und Aufnahmen werden im Hintergrund gelesen, eins nach dem
  anderen, mit dem Budget der Person als Bremse. Hält das Budget an, zeigt die
  Zeile `unread` mit "Read now" (`POST …/sources/read`,
  `POST …/sources/{fileId}/refresh`).
- Gates: G27 (Sortierer, Korpus `backend/tests/Eval/ProjectFiles/`), G28
  (`ProjectAccessMatrixTest`), G29 (`ProjectErasureCoverageTest`), G31
  (`ProjectFilesLoadShapeTest`).

### PJ51 (#3492): Chat-Dateien gehören zum Projekt

Nur Backend, hinter `PROJECTS.ENABLED`, keine Schemaänderung. Vertrag `03` §20.2,
Protokoll in `STATUS.md` ("2026-12-07 — PJ51").

- **`ProjectFileIntake`** ist der einzige Einstieg, mit drei Methoden:
  `attached(File, ?Chat, ?Message)` für eine angehängte Datei (Herkunft `chat`),
  `made(?File, ?int $messageId)` für eine erzeugte Datei (Herkunft `made`) und
  `edited(?File, ?int $messageId)` für ein an Ort und Stelle geändertes Dokument
  (wie `made`; ist die Datei schon im Index, wird sie neu indexiert). Das Projekt
  kommt immer aus `ProjectChatScope::projectOf()` (Zeile des Chats, gleicher
  Besitzer, Feature an), nie aus dem Request. Die Intake wirft nie.
- **Wann eine Datei beitritt:** der Chat ist in einem Projekt, die Datei gehört
  dem Besitzer, ist nicht kurzlebig (Inkognito) und liegt in keinem Ordner. Eine
  Datei in einem Bibliotheksordner oder in einem anderen Projekt bleibt, wo sie
  ist, und ist nur Anhang. Eine unsortierte Bibliotheksdatei tritt bei wie eine
  abgelegte (Owner, 2026-12-07).
- **Projekt voll** (`PROJECTS.MAX_SOURCES`): die Datei bleibt normaler
  Chat-Anhang, die erste betroffene Nachricht bekommt die Meta `project_full` = `1`
  (`ProjectChatFullNotice`), keine spätere Nachricht desselben Chats.
- **Sperre:** Platzprüfung, Ordnerwechsel, Zeile und "voll"-Marke laufen unter
  einer Sperre je Projekt (`LockFactory`, Schlüssel `project-file-intake-<id>`),
  damit zwei gleichzeitige Turns die Grenze nicht überschreiten.
- **Index:** `ProjectFileReader::index()` indexiert eine solche Datei im
  Hintergrund unter dem Projektordner: den eigenen Text, wenn sie einen hat (ein
  erzeugtes Dokument bleibt editierbar), sonst wird sie gelesen, Medien auf dem
  Budget des Chat-Besitzers. Klappt das nicht, ist die Zeile `unread` mit "Read
  now"; `ProjectSourceService::refresh` gibt sie dann wieder an die Einheit.
- **Research-Bericht:** endet ein Research-Lauf in einem Projekt-Chat mit einem
  Bericht, speichert `ProjectResearchReport` ihn einmal als Markdown-Datei mit
  Quellenliste (Owner, 2026-12-07). Außerhalb eines Projekts wird nichts
  gespeichert.
- **Aufrufstellen** (jede kennt nur diesen einen Aufruf): `StreamTurnPreparer`,
  `GeneratedFileRegistrar`, `GeneratedDocumentStore`, `GeneratedFileWriter`,
  `ChatDocumentOutput::tryToolsEdit`, `ComputeArtefactStore`,
  `ResearchReportDelivery`; Task-Plan und Live-Sprachchat reichen ihre Nachricht
  jetzt durch. Dateien ohne Chat (Medienseite, Desktop-App, "Combine", Widget,
  `POST /messages/send`) treten nirgends bei.
- **Tests:** `tests/Integration/Service/Project/ProjectFileIntakeTest` (17 Fälle
  gegen die echte Datenbank, G26), `ProjectFileReaderTest`, `StreamRagGroupKeyTest`.

### #3499: Bibliothek und Datei-Auswahl

Beim Walk von PJ51 gefunden, schon auf `main` vorhanden: `GET /api/v1/files`
scheiterte im Frontend mit einem ZodError, sobald eine Datei die Herkunft
`project_file` hatte, und Bibliothek und Datei-Auswahl im Chat blieben leer. Der
Fix gleicht die Herkunftsliste im Frontend mit `File::SOURCES` ab (mit einem
Test gegen Abweichung und Beschriftungen in fünf Sprachen) und blendet Ordner
der Form `project:<uuid>` in Bibliothek und Datei-Auswahl aus. Dieser PR lief in
einer zweiten Sitzung und wurde hier nicht gegengelesen.

## 3. Wichtige Architektur- und Designentscheidungen

- **Quellen sind normale Dateien** (`BFILES`) unter dem Wissensordner des Projekts
  (`BPROJECTS.BGROUPKEY`, Form `project:<uuid>`). Keine Quelltabelle.
- **Der Ordner-Pin kommt vom Server** (`StreamTurnPreparer::withProject`), jeder
  `ragGroupKey` des Requests wird überschrieben. PJ5 muss den Pin **pro Einheit neu
  prüfen** (Chat kann zwischen zwei Einheiten aus dem Projekt verschoben werden).
- **Flag aus = 404 und Plain-Chat**; der Controller prüft das Flag zusätzlich zum
  `ModuleGateListener`.
- **Ein Chat tritt über die Projekt-Routen bei** (`POST/PUT/DELETE
  /projects/{uuid}/chats…`), nicht über `/chats` (Größe von `ChatController`).
- **Einfacher Turn im Request, Tool-Turn als Lauf** (§0 #21, PJ2-Messung).
- **Grenzen als Profil-Eingabe** (§0 #69): kein Limit im Kernel oder Loop selbst.
- **Kein festes Zeit- oder Schrittlimit** für den Chat-Lauf; einzige Leitplanken sind
  ein Kostenlimit und Kreiserkennung (PJ6), beide enden mit einem Ergebnis.
- **Seit PJ6** prüft ein `chat`-Lauf vor jedem Modellaufruf das Kostenlimit (Anteil
  des Monatsbudgets, den die Person in Einstellungen → Chat wählt: 5–100 %, Standard
  10 %) und das Restbudget, und endet mit einer Wrap-up-Antwort. Limit = das Kleinere
  aus Anteil und Restbudget; Reserve = geschätzter Wrap-up-Call (Transkript plus
  2.000 Token Antwort zum Modellpreis), mindestens 10 % des Limits; Budgetzeile bei
  jedem Arbeitsschritt; einmal "fast verbraucht" bei 80 %; reicht das Budget nicht
  für den Start, antwortet der Turn ohne Tools mit Hinweis (03 §1.3). Ohne Monatsbudget
  kein Limit pro Lauf; kein Token-Limit für unbepreiste Modelle (§0 #12, #14).
  Kreiserkennung 3/6/5: erst ein Hinweis, dann Wrap-up (§0 #15).
- **Ende eines Laufs** (§0 #68): ohne `update_plan` endet ein Turn mit einer normalen
  Antwort; mit offenen Plan-Punkten beendet das Pflicht-Tool `finish` den Lauf.

## 4. Betroffene Dateien für PJ5 (Orientierung)

- Vorhanden seit PJ5a: `backend/src/Service/Chat/Loop/*` (Profil `chat`, State, Codec,
  Einheit, Handler, Reap-Policy, Reaper, Starter, Reader, Auslieferung). Seit PJ5b:
  `ChatLoopGate` (wer auf den Loop darf), `ChatLoopTurn` (erster Aufruf, Übergabe),
  `ChatRunTail` (Stream folgt dem Lauf), `ConnectedToolCatalog`. Seit PJ5c:
  `ChatRunCheck` (Check vor der Auslieferung), `ChatRunSources`; seit PJ79 (§0 #214)
  dazu `ChatRunFigures` (Zahlen, Preise, Daten) und `ChatRunUnbackedLinks` (Link
  umsetzen oder entfernen). `ChatRunCheckNote`, `ChatRunCheckModel` und
  `TopicChatRunCheckModel` gibt es nicht mehr. Seit PJ6: `ChatRunCostLimit`
  (Anteil der Person, `BCONFIG` Owner = Person, `LOOP.RUN_COST_PERCENT`),
  `ChatRunCostGuard`, `ChatRunStallDetector`, `ChatRunWrapUp`, `ChatRunLoopLimits`;
  Einstellung `ChatRunLimitController` (`/api/v1/config/chat-run-limit`) und
  `frontend/src/components/settings/ChatRunLimitSetting.vue`. Seit PJ7a:
  `ChatRunLookups`, `ChatRunConversationSearch`, `ChatRunFileTools`,
  `Repository/ChatFileRepository`, `Repository/ChatMessageSearchRepository`.
- Lesen: `ChatStreamOrchestrator`, `MessageProcessor`, `TurnDispatcher`, `ChatHandler`,
  `ToolRegistry`, `PromptCatalog`, `Service/Chat/Run/*` (heutiger re-attachbarer
  Chat-Turn: `ChatRunService`, `RunStream`, `PumpChatRunner`),
  `Service/Tool/Loop/*`, `Service/Run/*`, `Service/Research/Run/*` als Vorbild.
- **Nicht wachsen lassen:** `MessageProcessor`, `TurnDispatcher` (Size-Ledger).
- Prompt `tools:chat_loop` (interne Topics beginnen mit `tools:`; Katalogdaten als
  idempotenter Seeder).
- Characterization-Snapshots (`backend/tests/Characterization/`) müssen mit Flag aus
  unverändert bleiben.

## 5. Technische Details, APIs, Datenbank

**Projekt-Routen** (alle `/api/v1/projects`, Cookie-Login, Flag an):

| Methode und Pfad | Zweck |
| ---------------- | ----- |
| `GET /`, `POST /` | Liste; anlegen `{name, description?}` (201) |
| `GET/PATCH/DELETE /{uuid}` | lesen; `name`, `description`, `instructions`; löschen `?chats=keep\|delete` |
| `GET/POST /{uuid}/sources` | Quellen; Datei (multipart `files[]`), `{type:"link",url}`, `{type:"text",title,text}` |
| `POST /{uuid}/sources/{fileId}/refresh`, `DELETE /{uuid}/sources/{fileId}` | Link neu lesen; entfernen |
| `GET/POST /{uuid}/chats`, `PUT/DELETE /{uuid}/chats/{chatId}` | Chats; neu anlegen; aufnehmen; herauslösen |

Fehlercodes: 401, 404 (`feature_not_configured`), 409 (Limit/Speicher), 422, 429.

**Grenzen** (`PROJECTS`, Owner 0): `MAX_SOURCES` 50, `INSTRUCTIONS_MAX_CHARS` 4000.

**Schalter:**

- `PROJECTS.ENABLED` = 0 (bis PJ28, §0 #73); Env `PROJECTS_ENABLED` gewinnt, wenn gesetzt.
- `LOOP.ENABLED` = 0 (Migration `Version20261120090000`, PJ5a); Env `LOOP_ENABLED`
  gewinnt, wenn gesetzt (`ChatLoopConfig`). Er bleibt 0 in jeder Umgebung, bis PJ6
  und PJ8 gemergt sind (§0 #70).

**Zod:** nach jeder OpenAPI-Änderung `make -C frontend generate-schemas`, dann
`vue-tsc`. Keine handgeschriebenen Payload-Interfaces.

## 6. Bekannte Probleme, Einschränkungen, worauf zu achten ist

- **Transport (gelöst in PJ5a):** `RunChatUnit` und `ResumeChatRunCommand` laufen
  auf `async_ai_high` im bestehenden Worker; nur `messenger.yaml`, kein Container.
  Eine Schemaänderung bleibt Ask-first.
- **PJ5b streamt:** der Lauf ruft das Modell streamend auf, `ChatRunSpeaker`
  schreibt den Text als `text.delta` in sein Log, der Stream reicht ihn als
  normale Chunks weiter. Gespeichert wird genau, was gezeigt wurde
  (`ChatRunState::$said`), danach die Antwort nur, wenn sie nicht gestreamt kam.
- **PJ5c (Owner, 2026-11-20):** der Check entfernt nichts aus der schon gestreamten
  Antwort; ein Hinweis darunter nennt die Aussagen, die die gelesenen Seiten nicht
  belegen. Überholt durch §0 #213 und #214 (PJ79): kein Hinweis mehr, kein Modell
  prüft; eine feste Regel setzt den Link auf die Seite des Laufs, die die Zahl
  nennt, oder nimmt ihn weg (03 §3.2).
- **PJ6 (Owner, 2026-11-20):** das Kostenlimit setzt die Person, nicht der Admin,
  als Anteil ihres Monatsbudgets (5/10/20/25/50/100 %, Standard 10 %); nie mehr als
  das Budget. Kein Token-Limit für Modelle ohne Preis. Kreiserkennung 3/6/5.
- **PJ5b-Grenzen:** Wartet der Lauf oder endet das Folgen (240 s), zeigt
  die Nachricht den Platzhalter bis zur Auslieferung. Die SSE-Events `chat_run` sind
  für die Karte in PJ8. Stop mit "Text behalten" kann eine Nachricht mehr speichern
  (Stop gehört PJ8). Verbundene Tools (MCP, HTTP) nur über `connected_tools`
  (höchstens 8 offen, 60 gelistet).
- **G1 knapp, vom Owner akzeptiert (2026-11-20):** Median +10,1 % Kosten gegenüber
  dem Lauf ohne Loop am selben Tag (Tool-Deklarationen und Tool-Use-Preamble des
  Providers, etwa 1.300 Token). Prompt-Caching wäre der nächste Hebel.
- **PJ7a-Grenzen:** `analyze_image` zählt noch nicht zu den Kosten des Laufs. Seit
  #3267 schreibt `AiFacade::analyzeImage` eine `VISION`-Zeile und gibt
  `facade_charged_cost` zurück, aber `ChatRunFileTools::look()` reicht sie nicht an
  `costMicro` weiter (Abschnitt 8, Punkt 1). Bis dahin begrenzt nur `MAX_PICTURES`.
  Ein Lauf startet nur bei Providern mit `nativeToolRouting` (Anthropic, Groq);
  Gemini bleibt auf dem klassischen Pfad, Prompts wie "vergleiche …" gehen zu
  Deep Research. Zum Testen also ein Anthropic-Modell wählen.
- **Warten ohne `sleep`:** der `LongWaitGateTest` verbietet neue Sleeps. Ein Leser
  wartet blockierend auf den Stream `run:…:events:wake` (`RunKeys::awaitEvent`).
- **PJ5a-Grenzen:** der Lauf bietet keine Dokument-Tools, keine Skills und keinen
  Server-Code an (sie lesen ihren Kontext aus dem HTTP-Request). Gemini braucht die
  `thought_signature` der Tool-Aufrufe; sie wird im Transkript mitgeführt.
- **Offene §0-Zeilen** (nicht selbst entscheiden): #31 ist entschieden (2026-12-09: ohne Frist warten); #20 ist entschieden (2026-12-15, PJ10); vor PJ11 #65. PJ5 selbst hat keine offene Zeile.
- **Lokale E2E:** etwa 50–53 Tests schlagen auf diesem Stack auch auf `main` fehl
  (Umgebung). Vergleich immer gegen `main`; bekannte Fälle in `docs/E2E_TESTING.md`.
- **Veralteter Stack nach Codeänderung:** `backend worker scheduler pump` neu starten
  und auf `/api/health` = 200 warten, bevor E2E läuft.
- **php-cs-fixer im Container hält auf dem Mac nicht** (einseitiger Datei-Sync);
  Fixes lokal anwenden, Import-Reihenfolge notfalls von Hand.
- **Snapshots** neu schreiben mit `UPDATE_ROUTING_SNAPSHOTS=1`,
  `UPDATE_CLEANUP_V2_SNAPSHOTS=1` oder `UPDATE_FEATURE_STATUS_SNAPSHOTS=1`. Im Container
  geschriebene Dateien gehören `root`; mit `docker compose exec -T -u root backend cat …`
  lesen und lokal anlegen. Nie mit leerer `cat >`-Ausgabe überschreiben.
- **Copilot-Quote:** bei #3201 erschöpft. Wenn Copilot nicht reviewen kann, dem Owner
  sagen und nicht selbst mergen.
- **Nicht verifiziert:** PDF-Quelle per multipart im echten Chat (nur Textquelle per
  Hand); PJ2-Prototyp hat G7 nicht erfüllt (Lauf im Worker mit Lease und Neustart steht
  aus, siehe `STATUS.md`).

- **PJ49, bekannte Grenzen** (auch in `STATUS.md`): Toasts nach einem
  gescheiterten Lesen tragen noch den englischen Satz des Servers. Eine Mail zu
  löschen fragt nicht nach ihren Anhängen, sie bleiben (PJ52 entscheidet das).
  Im Chat erreichen Anhänge über dem zehnten und Anhänge ohne Text das Modell nur
  über die Bibliothekssuche. Die laufende Chat-Blase zeigt die angehängten
  Anhänge erst nach einem Neuladen. `BORIGIN` / `BPARENTFILEID` gibt es noch
  nicht (PJ50/PJ51).
- **PJ51, bekannte Grenzen:** Alte Anhänge kommen nicht mit, wenn ein Chat
  nachträglich ins Projekt verschoben wird. Private Dateien in geteilten
  Projekten gibt es noch nicht (PJ20). Der Satz im Chat zu "Projekt ist voll"
  (Meta `project_full`) und die Marke "im Chat erzeugt" unter Dateien fehlen im
  Frontend (PJ52).
- **PJ51, nicht im Browser durchgeklickt** (nur durch Tests gedeckt): Inkognito,
  der Research-Bericht, "Read now" für eine Chat-Datei, die Bibliotheksdatei im
  Ordner, die bleibt, und die drei Review-Fixes (Sperre, doppelt zugestellter
  Bericht, geändertes Dokument wird neu indexiert). Im Browser gegangen: Anhang
  von einem zweiten Chat gefunden, erzeugtes Dokument, Neuladen, Chat löschen,
  Chat herauslösen, volles Projekt mit genau einer Marke, unsortierte
  Bibliotheksdatei tritt bei. PJ52 baut die Oberfläche dazu: diese Fälle dort
  nachholen.
- **Size-Ratchets nach PJ51:** `ProjectFileIntake` hat 10 Konstruktor-Parameter
  (ab 11 schlägt der Ratchet an). `GeneratedFileRegistrar::register` liegt nach
  dem Herausziehen von `refreshed()` unter 100 Zeilen und steht nicht mehr in
  `sizeRatchetBaseline.json`; nicht wieder wachsen lassen.
- **Size-Ratchets, die PJ49 ausgereizt hat:** `File.php` 800 Zeilen,
  `FileUploadService.php` 1008 (Grenze 1009), `FilesView.vue` genau auf 2782,
  `filesService.ts` 1276, `MessagePreProcessor` hat 10 Konstruktor-Parameter (11
  ist eingefroren). Neue Logik in eine neue Klasse, keine Zeile dazu, ohne eine
  andere einzusparen.
- **Walk-Stack sofort stoppen:** Ein Stack, der für einen Walk im Browser läuft,
  hält Speicher reserviert. Lokale Testläufe warten dann in der Warteschlange,
  ohne etwas zu tun (am 2026-12-01 eine halbe Stunde verloren). Nach dem Walk den
  Stack stoppen, dann das Gate starten. Wie das lokal geht, steht in den
  Setup-Notizen des Owners, nicht hier.

## 7. Getestete und verworfene Ansätze

- `ProjectSchemas`-DTO mit `#[OA\Schema]` wurde nicht gescannt → Schemas in
  `nelmio_api_doc.yaml`.
- Flag nur über `ModuleGateListener` reichte nicht → zusätzlich im Controller.
- `File::setSource` fiel auf `web_upload` zurück → Projektquellen in `File::SOURCES`.
- Datumsspalten `datetime` → Schema-Drift → `datetime_immutable`.
- Beitritt über `POST /chats` / `PATCH /chats/{id}` verworfen (Größe `ChatController`).
- "Jeder Turn über die Pump-Queue" verworfen (G1 unter Last).
- AH8b: zwei `RunKeys`-Implementierungen ohne Alias → Autowiring-Fehler → Alias in
  `services.yaml`.
- Demo-Account (`demo@synaplan.com`) hat kein Default-Modell → nur Demo-Texte; für echte
  Antworten den Admin-Account aus `docs/DEVELOPMENT.md` nehmen.

## 8. Offene Aufgaben, nach Reihenfolge

Seit 2026-11-29 steht die Reihenfolge in `06_release_plan.md` §5 (§0 #135). Die
Phasenbuchstaben bleiben nur Namen für Schrittgruppen. Kurzfassung:

1. **Release 1 — Sammeln** (PJ48–PJ54): Memory-Mauer für Projekt-Chats (PJ48); Mails
   als Dateien (`.eml`, `.msg`) mit Anhängen, hinter dem eigenen Flag
   `FILES.MAIL_ENABLED` (PJ49); Projektdateien sortieren sich in Gruppen
   (`BPROJECTFILES`, Ask-Zeile #149; PJ50); was ein Projekt-Chat ablegt oder erzeugt,
   gehört zum Projekt (PJ51); das Mockup der Seite (PJ54), dessen Durchgang die Tabs
   aus #137 freigibt; Tab "Dateien" mit Ablegen auf der ganzen Seite (PJ52); dann
   `PROJECTS.ENABLED` und `FILES.MAIL_ENABLED` an (PJ53). Gates G24–G33.
   **Gemergt: PJ48–PJ52, PJ54. Offen: PJ53.**
2. **Release 2 — Planen**: PJ29, PJ31, PJ32, PJ33, PJ22 (nur noch die Notizliste
   unter KI → Erinnerungen), PJ42, PJ43, PJ34, dann PJ55 (Board an); danach PJ56
   (Kalenderdateien rein und raus), PJ37 (Kalender-Abo, nutzt den Writer aus PJ56),
   PJ57 (Export als ZIP), PJ58 (Kalenderdateien und Export an). Gates G14–G17, G20,
   G22, G23, G34–G37 und die Zahlen aus §0 #129. Kein Schritt geht durch den Merge
   live: jede neue Route und jeder neue Bildschirm liegt hinter einem Flag, das noch
   aus ist.
3. **Release 3 — Zusammen**: PJ12, PJ13 (nur in Projekt-Chats), PJ20 (Tab
   "Personen"), PJ59 (die KI antwortet in der Gruppe nur auf Ansprache), PJ60 (ein
   Modell fürs Projekt), PJ47, PJ62. Gates G12, G21, G38–G40, G42. Jede Person
   zahlt ihre eigene Nutzung, auch im geteilten Projekt (§0 #160).
4. **Schlussblock**: zuerst Erinnern und Schreiben (PJ35, PJ36, PJ63, PJ38, PJ64),
   dann Anbindungen (PJ65–PJ74: CalDAV, OpenProject, Vikunja als Begleiter,
   Cloud-Ordner, Synamail, Kontakte, Fotos nach Ort, Projekt abschließen), danach
   Push (PJ23–PJ27), Mail ins Projekt (PJ40, PJ41), Beobachtungen
   (PJ44–PJ46). Jeder Schritt mit eigenem Flag und eigenem Gate.
5. **Spur B daneben** (§0 #157): PJ7c (geparkt), PJ8–PJ11. Offen aus PJ7b: der
   Browser-Walk mit echtem Modell (Verdichtung mit kleinem `COMPACT_AT_PERCENT`
   auslösen, `BNOTES` und `notes.compacted` ansehen). "Weiter" und "Jetzt
   antworten" kommen mit PJ8. `LOOP.ENABLED` bleibt 0 bis PJ8 gemergt ist. Kein
   Release wartet auf Spur B.

Nicht gebaut werden: PJ14, PJ15 und PJ61 (§0 #160: niemand zahlt für andere,
kein Betrag pro Chat, kein Projektbudget), PJ21 (§0 #122), die
Memory-Auswahl aus PJ22 (§0 #138), PJ18, PJ19, PJ39.

Offene Zeilen in §0 **nicht** selbst entscheiden. Vor PJ49–PJ51: #145–#147 und
#149 (alle vier getickt, Owner, 2026-11-30; #149 nur der R1-Teil). Vor PJ52: die Tabs aus #137, freigegeben durch den Durchgang des Mockups
(PJ54). Vor PJ56: #149 (`BPROJECTITEMS.BSOURCEUID`) und #150 (`sabre/vobject`).

## 9. Exakt nächster Schritt: PJ53

Die Briefs stehen in `04_sprints.md` ("### PJ54", "### PJ52", "### PJ53"), die
Seite in `06_release_plan.md` §4, die Texte in `02_journeys_and_ui.md` §4.

1. **PJ54 — `docs(planning): mockup of the project page per release`
   (#3513).** Das Mockup ist gebaut: `mockups/project-page.html` mit den
   Schaltern R1 · R2 · R3, den zwei Fällen ("Wohnung in Hamburg", "Demo für
   Nordwind", §0 #158), neu oder gefüllt, hell oder dunkel, und der
   Telefonbreite mit dem Chat als erstem Tab. Was es zeigt, was fehlt und was
   durchgeklickt wurde, steht in `STATUS.md` unter "2026-12-07 — PJ54". **Der
   Schritt ist erst fertig, wenn der Owner es durchgegangen ist und die Tabs
   aus §0 #137 (und die Fälle aus #158) getickt oder geändert hat**; die
   Antwort kommt in `STATUS.md`. #137 und #158 nicht selbst ticken. Ändert der
   Owner etwas, zuerst das Mockup und `06` §4 nachziehen, dann PJ52.
   **Stand: gemergt; der Owner hat #137 am 2026-12-07 getickt, #158 ist offen.**
2. **PJ52 — `feat(projects): the Files tab — drop anywhere, groups, preview`.**
   Frontend. Erst starten, wenn #137 für die drei Tabs getickt ist (Stopp-Regel
   im Brief). Tests zuerst (Vitest und Playwright `@ci`, Liste im Brief). Gates
   G30 (erzeugte Seiten und SVG im geschlossenen Rahmen, Upload von `.html` und
   `.svg` bleibt verboten) und G32. Dazu aus PJ51: der Satz zu `project_full`
   im Chat und die Marke "im Chat erzeugt"; aus PJ49: die Frage, was beim
   Löschen einer Mail mit ihren Anhängen passiert. Einmal von Hand: eine Mail
   aus Outlook (klassisch, neu) und Thunderbird ziehen, auf Windows und macOS;
   das kann nur der Owner, also früh ansprechen.
   **Stand: gemergt (#3514, dazu #3516 für die Tab-Leiste am Telefon).**
   Der Chat erzeugt keine Webseite als Datei ("Mit KI erstellen → Webseite"
   endete mit Markup im Chat). **Entschieden vom Owner am 2026-12-08: der
   Eintrag kommt vorerst aus dem Menü** (Branch
   `fix/projects-remove-web-page-entry`). Er kommt zurück, wenn der Chat die
   `.html`-Datei wirklich erzeugt und G30 damit von Hand geprüft ist; das ist
   ein eigener Schritt (`STATUS.md`, "2026-12-08 — Web page entry").
3. **PJ53 — `feat(projects): projects are on`.** Gates G24–G32 auf dem Head, der
   ausgeliefert wird; Flags zuerst nur auf Staging; vier Referenzprojekte mit
   echtem Material (G33) und fünf Arbeitstage Teamnutzung; Nutzerdoku; dann eine
   idempotente Migration, die beide Flags auf 1 setzt. Staging und die
   Migration sind Ask-first: vor jedem dieser Punkte den Owner fragen.

Vor jedem Schritt: `git fetch`, neuer Branch von `origin/main`, ein Thema, ein
PR. Der Subject von PJ52 und PJ53 beginnt mit `feat` und hebt damit die
Minor-Version.

**Aus PJ51 mitnehmen:**

- Jeder neue Ort, der in einem Chat eine Datei speichert oder erzeugt, ruft
  `ProjectFileIntake` (`attached`, `made` oder `edited`), sonst fehlt die Datei
  im Projekt. Ein Ort, der ein Dokument an Ort und Stelle ändert, ruft `edited`,
  nicht `made`: nur `edited` indexiert neu.
- **Reihenfolge beim Ordnerwechsel:** `ProjectFileRowRemoval` löscht die
  `BPROJECTFILES`-Zeile, sobald eine Datei den Ordner wechselt. Also erst den
  Ordner setzen und flushen, dann die Zeile anlegen.
- Die Intake wirft nie und bekommt nie ein Projekt als Parameter. Ein Fehler
  dort darf keinen Chat-Turn abbrechen; das Projekt kommt aus der Zeile des
  Chats.
- Eine Datei in einem Ordner wird nie verschoben, auch nicht "nur dieses eine
  Mal". Das war eine Entscheidung des Owners (Abschnitt 10).
- Indexieren des eigenen Texts kostet nichts; nur das Lesen von Medien prüft
  das Budget, und zwar im Reader selbst. In `refresh` steht der Zweig für
  Chat-Dateien deshalb vor `assertBudget`.
- Die Liste liest Herkunft und Zustand aus der Zeile (`isFromChat`, `isUnread`).
  Eine Chat-Datei, die nicht im Index ist, zeigt `unread` mit "Read now", nie
  endlos "Reading…".

**Aus PJ49 mitnehmen:** Ein Mail-Anhang ist eine Datei mit
`BSOURCE = mail_attachment` und `BSOURCEID` = Datei-ID der Mail, im Ordner der
Mail. Seit PJ50a stehen `BORIGIN` / `BPARENTFILEID` in `BPROJECTFILES`; wer in PJ50b/PJ51 die Herkunft
einer Datei braucht, liest diese beiden Felder (Abfrage immer mit `BUSERID`, wie
`MailFileIntake::chatFiles()`). Sortiert PJ50 Dateien in Gruppen, gehören die
Anhänge einer Mail in dieselbe Gruppe wie die Mail. `FILES.MAIL_ENABLED` bleibt 0
bis PJ53. Der Grund eines Fehlers steht in `BFILES.BFAILURE`; neue Fehlerarten
bekommen einen Code und eine Übersetzung in `files.failure.*`.

**Aus PJ48 mitnehmen:** Wer persönliches Gedächtnis, Feedback, Digests oder den
"anderer Chat"-Tail neu liest oder schreibt, fragt `ProjectMemoryWall` und trägt
sich in `ProjectMemoryReadersTest` ein; sonst schlägt der Build fehl. Die Mauer
hängt an den Daten (`BCHATS.BPROJECTID`, Meta `project` an der Nachricht), nicht an
`PROJECTS.ENABLED`.

**Aus PJ50a mitnehmen:** Eine Zeile in `BPROJECTFILES` geht mit ihrer Datei
(`ProjectFileRowRemoval`, `preRemove`), mit dem Projekt (`ProjectService::delete`)
und mit dem Konto (`ProjectEraser`). Jede Abfrage nennt das Projekt. Wer eine
neue `BPROJECT*`-Tabelle anlegt, trägt sie in `ProjectEraser::covers()` ein, sonst
schlägt G29 fehl. Die Dateiliste bleibt bei zwei Abfragen (G31).
PJ7c (Bild bearbeiten per file_id im Lauf) ist geparkt und gehört zu Spur B.

**Notizen (PJ7b) für spätere Schritte:** `TranscriptCompactor` hängt an
`ChatRunStep` (nur `MODE_FREE`). `ChatRunState::$head` markiert das Ende des
Startgesprächs. Die Notizen stehen in `BRUNS.BNOTES`. "Weiter" in PJ8 startet
den neuen Lauf aus diesen Notizen.

### Worauf der nächste Agent achten soll

- **PR-Zustand vor jedem Push prüfen** (`gh pr view <n> --json state`). PJ7a wurde
  gemergt, während noch an dem Branch gearbeitet wurde; nach dem Merge immer neuer
  Branch von `main`.
- **Sicherheit der Lookups:** jede neue Abfrage per ID geht über `ChatFileRepository`
  oder `ChatMessageSearchRepository` mit Person, Chat und Projekt-Ordner. Nie eine
  Datei oder Nachricht nur per ID laden. Integrationstest für "fremder Chat / fremde
  Person liefert nichts" mitschreiben (`ChatRunLookupRepositoryTest` als Vorbild).
- **Dateizugriff nur über `catalog->absolutePath()`**, nie einen Pfad aus Tool-Args
  bauen. Bilddaten und Rohdateien kommen nie ins Transkript.
- **Tests mit Laufdaten im Browser:** Admin aus `docs/DEVELOPMENT.md`, ein
  Anthropic-Modell, `LOOP.ENABLED`=1 nur in der Dev-DB. Den Zustand eines Laufs zeigt
  Redis `synaplan:dev:run:state:<uuid>` (JSON mit messages, tool_calls, analyzed).
- **Lokale E2E:** etwa 38–53 Fehler sind Umgebung (Stripe, Mail, Gast, Notion);
  immer gegen `main` vergleichen. `chat.spec.ts` kann unter 4 Workern flaky sein,
  dann seriell gegenprüfen. Ein Mutagen-Konflikt in einem alten Worktree unter
  `.worktrees/` kann Dateien im Container kurz entfernen und das Backend abstürzen
  lassen; dann Sync prüfen, Stack neu starten.
- **Copilot-Kontingent:** Bei #3269 und #3270 meldete Copilot "insufficient
  remaining quota" statt eines Reviews. Der Owner hat beide trotzdem freigegeben
  bzw. selbst gemergt. Bleibt das so, dem Owner melden statt endlos zu warten.
- **Verdichtung ändern:** `TranscriptCompactor::cut()` hält die Kette Aufruf →
  Ergebnis zusammen; nie mitten in einem Schritt schneiden. `ChatRunState::$reads`
  zeigt per Index auf Ergebnisse und wird in `shift()` nachgezogen. Neue Felder in
  `ChatRunNotes` immer in `read()` prüfen und kappen, nie Modelltext ungeprüft in den
  System-Prompt geben.
- **Jede Änderung im Browser durchklicken** (Owner, ständige Regel): nicht nur CI
  und E2E. Upload, Liste, Vorschau, Chat, Neuladen, Fehlerfall. Bei PJ49 hat jeder
  Walk Fehler gefunden, die alle Tests übersehen hatten (Tika las Mails als Text,
  Dateiliste brach mit ZodError, eine kaputte PDF stoppte den Chat-Turn, eine Mail
  aus der Bibliothek brachte ihre Anhänge nicht mit). Den Walk mit DB-Abfragen
  belegen (z. B. `BMESSAGE_FILE_ATTACHMENTS`, `BEPHEMERAL`).
- **Copilot reviewt nicht jeden Push von selbst:** nach einem Push den Review
  anfordern (`gh api -X POST repos/metadist/synaplan/pulls/<n>/requested_reviewers
  -f 'reviewers[]=copilot-pull-request-reviewer[bot]'`) und auf einen Review mit
  dem aktuellen Head-SHA warten. Jeden Thread mit Commit-Hash beantworten, erst dann
  auflösen. Die GraphQL-API antwortet manchmal "Something went wrong"; einzeln
  wiederholen und danach die offenen Threads zählen.
- **Ein abgebrochener CI-Lauf ist kein Testfehler:** "All Checks Passed" wird auch
  rot, wenn die E2E-Jobs `cancelled` sind. Erst die Jobs ansehen, dann neu starten
  oder neu pushen.
- **Sicherheit bei Dateien per ID:** jede Abfrage nach Dateien filtert auf den
  Besitzer (`BUSERID`), auch wenn die Eltern-Datei schon geprüft ist. Grenzen aus
  BCONFIG sind Obergrenzen, die ein Admin senken, aber nicht aufheben kann.
- **Ein rotes Gate nicht stumm schalten:** Die Ledger schrumpfen nur. Bei PJ51
  sprang der Size-Ratchet an (eine Methode über 100 Zeilen); die Lösung war eine
  herausgezogene Methode und danach das Löschen des toten Baseline-Eintrags
  (`testLedgerHasNoStaleEntries` verlangt das), nicht ein neuer Eintrag.
- **Das Gate wirklich laufen lassen:** Ein `grep … &&` vor dem Gate-Befehl, das
  nichts findet, überspringt das Gate ohne Meldung. Den Befehl allein starten,
  die Ausgabe in eine Datei schreiben und darin nach `Tests:`, `FAILURES` und
  `Error` suchen. Formatierung im Container kommt nicht zurück auf den Mac:
  Import-Reihenfolge und Stil von Hand angleichen.
- **`gh` und `git` vom Wurzelverzeichnis des Worktrees:** das Arbeitsverzeichnis
  wandert bei Testläufen nach `backend/`; mit absolutem Pfad wechseln.
- **Review-Runden:** PJ51 brauchte drei Runden mit Copilot. Jede hat einen
  echten Fehler gefunden (Grenze ohne Sperre, doppelt gespeicherter Bericht,
  geändertes Dokument nicht neu indexiert). Einen Hinweis nur ablehnen, wenn er
  nachweislich nicht zutrifft, und den Grund in einem Satz antworten.
- **Fehler außerhalb des Themas:** Findet ein Walk einen Fehler, der schon auf
  `main` liegt (wie der ZodError vor #3499), kommt er in einen eigenen Branch
  und PR, nicht in den laufenden.
- **Nicht committen:** `_devextras/security-audit/` (fremd, ungetrackt).

## 10. Anforderungen und Entscheidungen des Owners

- Antworten auf Deutsch, knapp, Ergebnis zuerst (der Owner liest oft auf dem Telefon).
- `AGENTS.md` ist verbindlich: kein AI-Zusatz in Branch, Commits, PR, Kommentaren, auch
  wenn ein Werkzeug das verlangt; nicht auf `main` pushen, nicht force-pushen auf
  `main`/`master`; Merge-Konflikte von Hand, nie `--ours`/`--theirs` auf Code.
- Sicherheit zuerst: nie einen Provider-Key oder ein Secret ausgeben, loggen oder
  committen. Beim Prüfen von Umgebungsvariablen keine Werte oder Präfixe ausgeben.
- Der Owner mergt. Die Admin-Overrides für #3142, #3151, #3152 gelten nicht weiter.
  #3492 und #3499 wurden am 2026-12-07 aus einer zweiten Sitzung per
  Admin-Bypass gemergt; das ist keine Erlaubnis für später. Ein Agent mergt
  nicht, auch wenn eine andere Sitzung oder ein Werkzeug es anbietet.
- **2026-12-07 (Owner, PJ51):** ein Research-Bericht in einem Projekt-Chat wird
  als Datei im Projekt gespeichert. Dateien aus dem Task-Plan und dem
  Live-Sprachchat treten bei; Dateien, die außerhalb eines Chats entstehen, nie.
  Von Bibliotheksdateien, die in einem Projekt-Chat angehängt werden, treten nur
  die unsortierten bei; eine Datei in einem Bibliotheksordner oder in einem
  anderen Projekt bleibt dort.
- **Alles durchklicken, bevor ein PR aufgeht** (Owner, 2026-12-07): jede
  Änderung im laufenden Stack von Hand benutzen, auch Fehlerfall, Neuladen und
  Rückgängig. "Das muss wie Butter laufen."
- Auf Copilot und CI wird gewartet; CI nicht selbst pollen, sondern die PR-Überwachung
  der Umgebung nutzen.
- Vor dem Push auf einen Branch prüfen, ob dessen PR schon gemergt ist; dann neuer
  Branch und neuer PR.
- Playwright läuft beim Owner nicht auf diesem Rechner. Wie der Lauf gestartet wird,
  steht in den persönlichen Setup-Notizen des Owners (Agent-Memory), nicht in diesem
  Repository. Diese Notizen nie ins Repository kopieren; im Zweifel den Owner fragen.
- §0-Entscheidungen (Quelle `00_master_plan.md` §0, "Yes — owner"): Projekte ohne
  Vorlagen, Quellen einmal indexiert; das Modell entscheidet, wie lange und wie es
  arbeitet; kein festes Zeitlimit, keine Maximalzahl an Schritten; als einzige
  Leitplanken Kostenlimit und Kreiserkennung, beide mit Ergebnis; Web-Chat und
  Projekte, nicht das Widget; das Chat-Modell für alles; Notizen mit sichtbarem
  "Conversation summarized"; Dateien per ID im ganzen Chat; Rückfragekarte mit Optionen
  und freiem Text; gemeinsame Chats mit mehreren Schreibenden; keine persönlichen
  Erinnerungen in gemeinsamen Chats; Apps standardmäßig an (§0 #43, geändert
  2026-12-08); Push aufs Telefon.
  Freigegeben am 2026-11-19: #21–#25, #63, #66, #68–#73. Am 2026-11-26: #54 (in
  Projekt-Chats nur Projekt-Memory, persönliche Memories aus), #74–#82, #84–#86
  (Board, Vorschläge statt Schreiben aus Mails, Mail nur nach "Senden" aus dem eigenen
  Postfach, Push und Mail zuerst, WhatsApp später), Reihenfolge Board vor gemeinsamen
  Chats, kein Modell-Picker pro Projekt. Offen: #49, #83, #87–#95; die neuen Tabellen
  in #63 sind eine Ask-Zeile (Schema). Offene ☐-Zeilen **nicht** selbst entscheiden.
- **2026-12-01 (§0 #160, Owner):** jede Person zahlt ihre eigene Nutzung, im
  geteilten Chat und im geteilten Projekt. Der Projektersteller gibt kein
  Kontingent für andere frei. #39 und #126 gestrichen, #40 entfällt; PJ14, PJ15,
  PJ61, G11, G41, J-PJ-7, `BCHATALLOWANCES` und `BPROJECTBUDGETS` sind aus
  `00`–`06` entfernt.
- **2026-12-01 (§0 #161, Owner):** kein Gast-Link. Ins Projekt wird nur
  eingeladen, wer ein Konto hat. Handwerker und andere ohne Konto bleiben
  Kontakte (PJ72) und werden per Mail erreicht. Keinen Link-Zugang ohne Konto
  bauen, auch nicht "nur zum Ansehen".
- Richtung vom 2026-11-29 (§0 #133–#158, "Yes — boss"): offene Standards; drei
  Releases und ein Schlussblock; R1 vor dem Board; zwei Spalten mit Tabs, die die
  Funktionen gruppieren; keine persönlichen Erinnerungen im Projekt, kein Schalter
  (ersetzt #53, #54); eigenes Modell pro Person, der Besitzer kann eines für alle
  festlegen (ändert #86); die KI antwortet in der Gruppe nur auf Ansprache (ersetzt
  #36); eigenes Board als Speicher, CalDAV zuerst, OpenProject danach, Vikunja als
  optionaler Begleiter; harte Gates als Tests; gebaut von Coding-Agenten. Weiter
  offen (☐ oder Ask): die sechs Tabs im Einzelnen (#137), #139, #142, #144–#152,
  #155–#158.

## 11. Lokale Umgebung

- Docker-Stack: `backend`, `frontend`, `db`, `worker`, `scheduler`, `pump`,
  `centrifugo` u. a. App `http://localhost:5173`, API `http://localhost:8000`.
  Datenbank-CLI im Container `db` heißt `mariadb`.
- `PROJECTS.ENABLED` steht im Dev-Stack auf `0`. Zum Testen:
  `docker compose exec -T backend php bin/console dbal:run-sql "UPDATE BCONFIG SET BVALUE='1' WHERE BGROUP='PROJECTS' AND BSETTING='ENABLED'"`,
  danach wieder `'0'`.
- Unbeschreibbarer `var/cache/test`: `docker compose exec -T backend rm -rf var/cache/test`.
