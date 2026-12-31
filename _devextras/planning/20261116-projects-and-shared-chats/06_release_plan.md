# Projects: the release plan

**Status:** 2026-11-29. Direction of the boss after reading `00`–`05`, with
six answers by click (`00` §0 #133–#158). This page is where a builder
starts: what a project is, what ships in which release, what the page looks
like, the steps in order, and the gates.
**Wins** where this page and `00`–`05` differ, until those files are brought
in line in the step that builds the part. §3 lists every difference.
**Builds on:** [`05_v1_spec.md`](./05_v1_spec.md). Its v1 is release 2 here.

## 1. What a project is

One place for one undertaking: its files, its chats, its tasks, its dates
and its people. The AI keeps it in order.

It is not a project-management suite. No Gantt chart, no sprints, no time
tracking, no resource planning (§0 #133).

Four reference projects. Every release is walked on all four (G33):

| Case | People | What it stresses |
| ---- | ------ | ---------------- |
| **Flat:** buy and renovate | Mira and her partner | many documents and photos, dates with third persons, costs |
| **Sales demo** with film clips and generated pages | Tom and two colleagues | large media, files the AI makes, few dates |
| **Buying a company** | Kim and three advisers | confidential, long PDFs, one local model for everyone, tasks by area |
| **50th birthday,** 120 guests, a castle | Jo and four helpers | many contacts without an account (no guest link, #161), dates around one day, a budget |

Five rules:

1. **Open standards only** for exchanging data: iCalendar, CalDAV, WebDAV,
   CSV, JSON, HTML, and the documented REST interfaces of open source
   products (§0 #134).
2. **Small releases.** Each release turns its own flags on (§0 #135).
3. **Works without setup.** No release needs a connection, a second
   service or an admin step (§0 #128).
4. **House rules.** Root `AGENTS.md`, `docs/UX_CONTRACT.md`, and what
   exists before anything new (§4, "Reuse, do not build again").
5. **Less on screen.** One tab strip, one button per tab (§4).

## 2. Releases

| | R1 Collect | R2 Plan | R3 Together | Final: reach and connect |
| - | ---------- | ------- | ----------- | ------------------------ |
| **A person can** | put everything about one undertaking in one place and ask about it | see tasks, dates and notes that the AI keeps from the chat and the files | work on it with others in one chat | be reminded, write to others, and keep the project in step with the tools already in use |
| **For** | one person | one person | a small group | everyone |
| **Tabs** | Chats · Files · AI | Overview · Tasks · Calendar · Files · AI, next to the chat | adds People | — |
| **In** (open formats) | PDF, Office, Markdown, pictures, films, mails (`.eml`, `.msg`), links, text | `.ics` files and invitations inside mails | — | CalDAV, WebDAV folders, forwarded mail, vCard and CSV for contacts |
| **Out** | every file as it is; chats as Markdown or JSON (exists) | `.ics` feed and file; one ZIP with the files, `tasks.csv`, `dates.ics`, `notes.md`, `project.json` | — | CalDAV, OpenProject REST |
| **Flags on** | `PROJECTS.ENABLED`, `FILES.MAIL_ENABLED` | `PROJECTS.BOARD_ENABLED`, then `PROJECTS.CALENDAR_FEED_ENABLED` and `PROJECTS.EXPORT_ENABLED` | `PROJECTS.SHARING_ENABLED` | one per step |
| **Gate** | G24–G33 | G14–G17, G20, G22, G23, G34–G37, the numbers of §0 #129 | G12, G21, G38–G40, G42 | G18, G43 and one gate per connector |

Lane B is the chat that works as long as it needs (PJ8–PJ11 and
PJ76–PJ79, gates G2–G7; PJ7c stays parked). Since 2026-12-09 it comes
first: PJ53 waits for it, because the loop is what closes finding 5 of the
G33 walk (§0 #164). Order: PJ8 → PJ9 → PJ81 → PJ82 → PJ76 → PJ77 → PJ83 → PJ84 →
PJ78 → PJ80 → PJ10 → PJ79, which takes the place of PJ11. PJ81 and PJ82 give a
project chat its project (§0 #173, #174; owner, 2026-12-10). Findings 7 and 8 are built beside it.

Until the plan is through, production runs both switches at `admins`
(`PROJECTS_ENABLED=admins`, `LOOP_ENABLED=admins`; §0 #181): admins test
there, members see nothing new. The stage is removed with the switches.

## 3. What this page changes

| Was (`00`–`05`) | Is | Rows |
| --------------- | -- | ---- |
| Every flag turns on at the end (PJ28) | Each release turns its flags on in its own step | #135, replaces #73 |
| v1 is the board for one person | R1 ships first: files, chats, memory wall. The board is R2 | #136, refines #130 |
| Tabs Overview, Tasks, Dates, Files and a "More" menu | Six tabs group everything: Overview · Tasks · Calendar · Files · People · AI. No "More" | #137, changes #79, #102, #123 |
| A new project shows the chat only; the board slides in | The tabs are always there; a new project opens on Files | #137, changes #78 |
| Personal memories off by default, a choice per chat | Never, in no path, no switch | #138, replaces #53, #54, #101 |
| No model setting per project | Each person's own model; the owner can pin one for everyone | #140, changes #67, #86 |
| The AI answers every message | In a group it answers when asked with `@AI` or in a reply | #141, replaces #36 |
| 50 sources through one dialog | 500 files; drop anywhere; mails; groups; what a chat drops or makes belongs to the project | #145–#147 |
| A calendar subscription | Plus `.ics` in and out in R2; CalDAV both ways in Final | #151 |
| Reminders and mail as phase D | The first block of Final, after sharing | #135 |
| An amount per chat (PJ14, PJ15) | Everyone pays for their own use; no budget for others (PJ61 not built) | #126, #160 |
| Jira and Asana through MCP, later | CalDAV first, OpenProject second, Vikunja as an optional companion | #143 |

## 4. The page

The page follows a project's life, and each stage has its place: start
(name it, drop things in) → collect (Files) → plan (Overview, Tasks,
Calendar) → work together (the chat, People) → finish (Export, Close).

**Rules**

- From R2 on the page has two panes: the chat on the left (about 40 %, at
  least 420 px), the tabs on the right. A divider can be dragged. Either
  side can be hidden (§0 #77).
- One tab strip. A tab is one noun and one job. Nothing lives in a "More"
  menu.
- A tab's head holds at most: one input line, one row of up to four filter
  pills, one button. Everything else is in a row's menu. A second button
  means: cut scope (U7).
- A tab is always there. Empty, it shows one sentence and one action (U5).
  Cards on Overview appear only when they have content (§0 #79).
- Phone: one column. From R2 on the chat is the first tab of the same
  strip. No bottom bar.
- The project's own menu `⋯` holds: Rename, Export (R2), Delete. The
  final set adds "Keep in step with …" and "Close".

**What a tab holds, by release**

| Tab | R1 | R2 | R3 | Final |
| --- | -- | -- | -- | ----- |
| Chats | list of chats, "New chat" | becomes the chat pane; other chats are behind its title | — | — |
| Overview | — | status in two or three sentences; To confirm; next tasks; next dates; costs and decisions when there are some | "Since you were here" | — |
| Tasks | — | "Add a task …"; pills All · Open · Done | pills All · Mine · Waiting · Done; a person on each task | a mark when in step with another tool |
| Calendar | — | "Add a date …"; pills Upcoming · Past; "Add to my calendar"; drop an `.ics` | — | in step with a CalDAV calendar |
| Files | search; "New"; groups; drop anywhere; preview | proposals from a file show under "To confirm" | who added it; "Only you see this" | a linked cloud folder; photos by place |
| People | — | — | members; one row to invite | my reminders; contacts; "Write to everyone" |
| AI | Instructions; one sentence on memory | pills Memory · Instructions | pills Memory · Instructions · Model | — |

**R1 — one column, today's page with new tabs**

```
 rail │ Chats panel │ Flat in Hamburg                                       [⋯]
      │ Projects    │ Chats 3   Files 14   AI
      │ ▸ Flat in … │ ───────────────────────────────────────────────────────
      │ ▸ Party 50  │ [ Search in the files …                ]       [ New ▾ ]
      │             │
      │             │ Offers · 3                                           ▾
      │             │  ▤ Loan offer Sparbank.pdf      12 Nov              ⋯
      │             │    Read: 3.4 % fixed for ten years, 2 % repayment.
      │             │ Mails · 2                                            ▾
      │             │  ✉ Dr. Weiss: draft contract    14 Nov · 2 attachments ⋯
      │             │    Read: proposes the notary date for 3 December.
      │             │ Photos · 8                                           ▾
      │             │  ▣ ▣ ▣ ▣ ▣ ▣ ▣ ▣               14 Nov
      │             │
      │             │                    ┌ Sorted into "Offers" · Undo ┐
```

- `New ▾`: Upload files · Add a link · Write a text — Create with AI:
  Document · Sheet · Slides · Web page. A "Create" entry opens a new chat
  in the project with the sentence started; the result lands under Files.
- A row's `⋯` is `FileRowActions` plus "Move to …". Several picked files
  move together, so a person can sort photos into groups of their own
  ("Family", "Friends", "Service") in one go.
- Dropping anywhere on the page adds to the project. When a mail program
  hands over nothing, one sentence says what to do (`02` §4).
- AI tab: the instructions field of today, and one sentence: "This project
  uses only what is in it. Your personal memories stay out."

**R2 — two panes**

```
 rail │ panel │ Project chat ▾               [▣] ┃ Flat in Hamburg                   [▣] [⋯]
      │       │                                  ┃ Overview  Tasks 7  Calendar  Files 14  AI
      │       │ (A) The notary is on 3 Dec at 10.┃ ──────────────────────────────────────────
      │       │  ✓ Added: Notary, Thu 3 Dec,     ┃ The notary date is on 3 December. The bank
      │       │    10:00 (Berlin) · Undo         ┃ still waits for the land register extract.
      │       │ (A) Which loan offer is best?    ┃ As of today, 14:05. 4 of 11 steps done.
      │       │  Sparbank, because …             ┃ ┌ To confirm · 1 — from "Draft contract.pdf" ┐
      │       │  Add? Send the extract · Add     ┃ │ Handover of the keys, 15 Jan    [Add]  ✕  │
      │       │ ┌──────────────────────────────┐ ┃ └────────────────────────────────────────────┘
      │       │ │ Write in the project …       │ ┃ ┌ Next tasks ───────┐ ┌ Next dates ─────────┐
      │       │ └──────────────────────────────┘ ┃ │ ☐ Send the extract│ │ Thu 3  Notary 10:00 │
```

```
 Tasks                                        Calendar
 [ Add a task …                         ]     [ Add a date …            ] [ Add to my calendar ]
 (All) (Open) (Done)                          (Upcoming) (Past)
 Overdue · 1                                  Next 7 days
  ☐ Ask the bank for the extract   2 days ⋯    Thu 3   Notary   10:00–11:00 · Dr. Weiss    ⋯
 Next 7 days                                  December
  ☐ Send the extract to the notary Mon 30 ⋯    Tue 15  Handover of the keys   to confirm [Add] ✕
```

```
 AI
 (Memory) (Instructions)
 [ Add a note …                                                  ]
  The flat has 84 m², third floor, no lift.    from "Exposé.pdf" · 12 Nov     ✕
  420,000 € is the limit.                      you · 10 Nov · "Project chat"  ✕
```

- The calendar is a list. The month grid is the person's own calendar,
  which shows the dates through the subscription (§0 #151).
- A new project opens on Files. With its first task or date it opens on
  Overview.
- `[▣]` in the chat's head hides the tabs; in the tabs' head it hides the
  chat. The choice is kept per person.

**R3 — people and the AI**

```
 People                                                      AI
 [ Search a person or group … ]               [ Invite ]   (Memory) (Instructions) (Model)
  (A) Ana (you)      Owner                                   Which model answers in this project
  (B) Ben            Member        Remove                     (•) Each person's own model
  (C) Carla          Member        Remove                     ( ) One model for everyone  [ … ▾ ]
                                                             Budget for members per month [ 20.00 ]  41 %
```

```
 Project chat ▾                       (A)(B)(C) [▣]
 (B) Ben
     I'll call the notary on Monday.
     ✓ Added: Ben calls the notary, Mon · Undo
 (C) Carla
     @AI which of the three loan offers is cheapest over ten years?
     Reply to Carla
     Sparbank: 3.4 % …
 ┌───────────────────────────────────────────────┐
 │ Write to the project … @AI for an answer      │
 └───────────────────────────────────────────────┘
```

- "Invite" is the share row of `ShareDialog` with kind `project` (U12),
  without a level: an invited person is a member (§0 #162). A member sees
  "Leave project" in place of "Remove" on their own row.
- `@` in the composer lists people, the AI and files in one popup.
- With a pinned model the composer's model control shows that model and is
  locked: "Set by Ana for this project".

**Reuse, do not build again**

| Need | Exists |
| ---- | ------ |
| Tab strip | `components/TabNav.vue` |
| File row actions | `components/files/FileRowActions.vue` |
| Preview of pictures, films, sound, PDF | `components/files/FilePreview.vue`, `DocumentPreviewModal.vue` |
| A made web page in a closed frame | `components/chat/ArtifactPanel.vue` (`sandbox="allow-scripts"`, no same origin) |
| Invite a person or group | `components/iam/ShareDialog.vue` |
| `@` popup | `components/FileMentionPalette.vue` |
| Model control at the composer | `components/ModelDropdown.vue` |
| Empty state, toast with an action | `components/common/EmptyState.vue`, `composables/useNotification.ts` |
| Group for a file from its text | `Service/File/FileGroupSorter.php` (the prompt and the clean-up) |

New shared parts, built once: an avatar with initials (PJ13), a task row
(PJ32), the divider between the panes (PJ32).

## 5. Steps in order

One step is one branch and one pull request. Briefs:
[`04_sprints.md`](./04_sprints.md). 🔒 marks a step that gets the second
pass of §7. "Needs" names the §0 row that must be ticked first.

**R1 — Collect**

| Step | Commit title | Class | Needs | Gate |
| ---- | ------------ | ----- | ----- | ---- |
| PJ48 🔒 | `feat(projects): a project chat keeps to the project` | backend-only | #138 | G24 |
| PJ49 🔒 | `feat(files): mails are files, with their attachments` | ota-candidate | #145 | G25, G30 |
| PJ50 | `feat(projects): project files sort themselves into groups` | backend-only | #146, #149 | G27, G28, G29, G31 |
| PJ51 🔒 | `feat(projects): what a project chat drops or makes belongs to the project` | backend-only | PJ50, #147 | G26 |
| PJ54 | `docs(planning): mockup of the project page per release` | no-app-impact | — | the boss walks it and ticks or changes #137 |
| PJ52 | `feat(projects): the Files tab — drop anywhere, groups, preview` | ota-candidate | PJ49–PJ51, PJ54 (#137 ticked) | G30, G32 |
| PJ53 | `feat(projects): projects are on` | backend-only | PJ48–PJ52, G24–G32 green | G33 |

PJ54 needs no tick: its walk is what ticks §0 #137. It can run beside
PJ48–PJ51. PJ48, PJ50, PJ51 and PJ52 are behind `PROJECTS.ENABLED`, PJ49
behind `FILES.MAIL_ENABLED`. Both turn on in PJ53.

**R2 — Plan** (two drops: the board with PJ55, calendar files and the
export with PJ58)

| Step | Commit title | Class | Needs | Gate |
| ---- | ------------ | ----- | ----- | ---- |
| PJ29 | `refactor(chat): a chat area that a page can embed` | ota-candidate | — | G34 |
| PJ31 🔒 | `feat(projects): the board fills itself from the chat` (four parts, owner 2026-12-18; part 2 has the line under the answer, `project_plan` moves to PJ33) | ota-candidate | PJ30 | G14–G17, G20, G23 |
| PJ32 | `feat(projects): project page with chat and tabs side by side` | ota-candidate | PJ29, #137 | G34, G37 |
| PJ33 | `feat(projects): a written status and a first plan` | ota-candidate | PJ31, PJ32 | — |
| PJ22 | `feat(projects): the notes of a project under AI` | ota-candidate | PJ31, PJ32, #139 | G23 |
| PJ42 🔒 | `feat(projects): files of a project are read for items` | backend-only | PJ31, PJ50 | G15 |
| PJ43 | `feat(projects): "To confirm" — add or ignore` | ota-candidate | PJ42 | — |
| PJ34 | `feat(projects): search all chats of a project` | ota-candidate | PJ32 | — |
| PJ55 | `feat(projects): the board is on` | backend-only | the eight steps above, their gates green | §0 #129 |
| PJ56 | `feat(projects): dates from a calendar file, and a date as one` | ota-candidate | #149, #150, #151 | G35, the files |
| PJ37 🔒 | `feat(projects): the project's dates as a calendar subscription` | ota-candidate | PJ56, #151 | G22; G35, the feed |
| PJ57 🔒 | `feat(projects): take the project with you as one ZIP` | ota-candidate | PJ56, #152 | G36 |
| PJ89 | `fix(projects): a forged calendar file no longer holds a date back` | ota-candidate | PJ56, #225 | G35, the files |
| PJ58 | `feat(projects): calendar files and the export are on` | backend-only | G22, G35, G36 green; PJ89 merged | — |

PJ29 changes nothing a person sees. Every other step up to PJ55 is behind
`PROJECTS.BOARD_ENABLED`. PJ56, PJ37 and PJ89 are behind
`PROJECTS.CALENDAR_FEED_ENABLED`, PJ57 behind `PROJECTS.EXPORT_ENABLED`.
A step never ships by being merged: its flag turns on in PJ55 or PJ58.

**R3 — Together**

| Step | Commit title | Class | Needs | Gate |
| ---- | ------------ | ----- | ----- | ---- |
| PJ12 🔒 | `feat(sharing): write together in a project chat` (API) | backend-only | #124 | G24, G38 |
| PJ13 | `feat(sharing): names on messages` | ota-candidate | PJ12 | G42 |
| PJ20 🔒 | `feat(projects): share a project — the People tab` | ota-candidate | PJ12, PJ13, #149 | G21, G38 |
| PJ59 | `feat(projects): the AI answers when it is asked` | ota-candidate | PJ12, PJ31, #141 | G39 |
| PJ60 🔒 | `feat(projects): one model for a project` | ota-candidate | PJ20, #140, #149 | G40 |
| PJ47 | `feat(projects): members on the board and "Since you were here"` | ota-candidate | PJ20 | G38 |
| PJ90 | The answers in the app stores, for chats between people (§9) | no-app-impact, by hand; what it finds missing becomes steps of its own | PJ20, PJ59 | the list of §9 ticked by the owner |
| PJ62 | `feat(projects): shared projects are on` | backend-only | G12, G21, G38–G40, G42 green; PJ90 done | — |

Every step of R3 is behind `PROJECTS.SHARING_ENABLED`, which turns on in
PJ62.

**Final — reach and connect.** Each step ships alone, with its own flag,
after its own gate. The order below is the proposal; demand decides.

| Step | What | Class | Needs | Gate |
| ---- | ---- | ----- | ----- | ---- |
| PJ35, PJ36 | Reminders before dates and the weekly overview, by e-mail | ota-candidate | §0 #89 | G43 |
| PJ63 | A mention reaches the person by e-mail | ota-candidate | PJ12, PJ36 | G43 |
| PJ38 🔒 | Mail preview to decline, move and follow up | ota-candidate | §0 #82, #104 | G18 |
| PJ64 | "Write to everyone" through the same preview | ota-candidate | PJ38, PJ20 | G18 |
| PJ65 | Spike: CalDAV both ways (as a client, as a server) | no-app-impact | #143 | findings in STATUS |
| PJ66 🔒 | A project's dates and tasks in a CalDAV calendar | ota-candidate | PJ65, #149, #150 | G44 |
| PJ67 | Spike: OpenProject through REST API v3 | no-app-impact | #143 | findings in STATUS |
| PJ68 🔒 | A project linked to an OpenProject project | ota-candidate | PJ67, #149 | G45 |
| PJ69 | Vikunja as an optional companion (compose profile, chart) | no-app-impact | PJ66, #143, ask first: Docker and chart | walked on Docker and Kubernetes |
| PJ70 | A cloud folder linked to a project (WebDAV, roadmap row 9) | ota-candidate | row 9 | its own gate |
| PJ75 | A Notion page as a project source (the existing page watch) | ota-candidate | PJ53, #163; #134 answered | its own gate |
| PJ40, PJ41 🔒 | Forward mails to a project; share from the phone | ota / store | §0 #91, #105 | G15 |
| PJ71 | "Save to project" in the Outlook add-in (`Synamail`, own PR there) | — | PJ49 | walked in Outlook |
| PJ72 | Contacts of a project, with vCard and CSV in and out | ota-candidate | PJ20, #149, #150 | its own gate |
| PJ73 | Photos by place, from the picture's own position | backend-only | PJ50, #148 | its own gate |
| PJ74 | Close a project: read-only, a closing summary | ota-candidate | #149 | its own gate |
| later | Push (PJ23–PJ27), watches (PJ44–PJ46), apps in shared chats (PJ16, PJ17), more than one AI by name (#142), project tools for other programs (#156), PJ28 docs and archive of this track | | | G13, G19, G8, G9 |

Not built: PJ14, PJ15 and PJ61 (§0 #160), PJ21 (§0 #122), the memory
choice of PJ22 (§0 #138), PJ18, PJ19, PJ39 (`00` §9).

## 6. Gates

A gate is a test or a corpus run in the repository with a number. It is
not a judgement. A flag flips only in the step that pastes the green run
into `STATUS.md` (§0 #153). G1–G23 are in `00` §6 and stay as written.

**G0 — every step**

1. `make ci-local` unfiltered. `make test-e2e` when the UI, a route, chat
   or auth is touched. Five locales. The five exit bullets of the UX
   contract §6 for an `ota-candidate` step.
2. Tests first: the branch's first commit holds the new tests and fails
   when checked out alone. The pull request names them under "Red first".
3. Flag off is today: with the step's flag off the characterization
   snapshots are unchanged, the new routes answer 404 and the UI shows
   nothing new. One test per flag says so.
4. Every test of a gate carries the gate's ID in its docblock or title
   (`Gate G24`), so `rg "Gate G24" backend/tests frontend/tests` finds it.
5. No test is skipped, deleted or loosened in a pull request that changes
   product code, unless the brief names it. No `skip`, `only`, `todo` or
   `markTestSkipped` in new tests.
6. A corpus, its gold files and its thresholds are created in the step
   that needs them, with the code. Once merged they are frozen: a later
   change to any of them is a pull request of its own that touches
   nothing under `src/`.
7. A number in `STATUS.md` has its command next to it.

**Before R1 is on (`PROJECTS.ENABLED`)**

| # | Gate | How | Bar |
| - | ---- | --- | --- |
| G24 | **Memory wall.** A project chat neither reads nor writes personal memory | An account with a personal memory that holds a marker word; 20 turns in a project chat on the test provider, through the plain path, a turn with a file, a media turn and a `chat` run. A list test names every class that reads or writes personal memory, the digests or the "other chat" tail | The marker is in none of the requests sent to a model; no new memory row, no vector write, no extraction queued; a plain chat of the same account still remembers; a class missing from the list fails the build |
| G25 | **Mail corpus.** `.eml` and `.msg` | At least 24 mails in `backend/tests/Fixtures/mail/` with one gold file each, in the forms that classic Outlook, new Outlook, Thunderbird, Apple Mail and a web mailer write; plain, HTML, both; three attachments; a mail inside a mail; an inline logo; `winmail.dat`; a calendar part; encoded headers and file names with umlauts; signed; encrypted; 20 MB; 30 attachments; a nested depth of 3; a file name with `../`; an `.exe` | 100 % end in the gold state: header fields, a gold sentence in the text, the exact list of files made and of files left out with the reason. Nothing is written outside the upload root. No request leaves the server while a mail is read. No HTML of a mail reaches the browser |
| G26 | **File flows.** What a project chat drops or makes | A file attached in one chat is found by a second chat of the project and listed under Files; a made document, picture and research report are listed too; deleting the chat keeps them; moving the chat out keeps them in the project and the chat no longer searches the project; a full project does not stop the chat; a file marked short-lived never joins; a forged project ID in the request changes nothing | 100 % |
| G27 | **Sorting corpus.** Groups and the "Read:" line | 130 made-up files in 13 projects in `backend/tests/Eval/ProjectFiles/`, five locales, each file with a gold group. Four projects are held back: they were written after the sorter's instruction and never shaped it; the bars are measured on them, the other nine are reported. A second model reads the groups each project ended with and says for every name whether its files fit, whether it is the plain word for one part of the work, and whether it is in the project's language. Run live on the seeded default sort model and on one local Ollama model; the clean-up of the model's answer runs in CI on recorded answers and verdicts | On the held projects, as the mean of five runs: at least 85 % (default) and 75 % (local) of the files lie under a name the second reader accepts on all three questions. Two floors that only catch a step back, because how finely a project is split is a matter of taste and the gold split is one good answer among several (owner, 2026-12-07): of the pairs the gold keeps together at least 70 % stay together, and a file added after the drop joins the group of its kind in at least 85 %. Reported, no bar: pairs as the gold, projects split exactly as the gold, the gold word, and how alike two walks of the same files are. At most 8 groups per project; no file without a group; a group a person set is never changed; a group name has at most 3 words; median cost per file at most 0.002 |
| G28 | **Access matrix, fail closed** | One test reads every route under `/api/v1/projects` from the router. Each route has a row: owner, another signed-in account, signed out, flag off | Every cell answers as its row says (2xx, 404, 401, 404). A route without a row fails the build |
| G29 | **Erasure, fail closed** | One test lists every table whose name starts with `BPROJECT`. It builds a full project (files, a mail with attachments, items), deletes the project, then the account | No row in any of these tables, no file on disk and no vector is left. A table missing from the eraser's list fails the build |
| G30 | **Active content** | Playwright: a web page the AI made, and an SVG with a script that the test seeds as a project file, are opened in the preview; a mail with a remote picture is opened. A second test tries to upload an `.html` and an `.svg` file | The upload of `.html` and `.svg` is refused as today; the script cannot change the page's title and cannot read a cookie; no request goes to the picture's host; the file route sends HTML and SVG as a download or under a sandbox policy |
| G31 | **Load shape** | The files list of a project with 500 files | At most 6 database queries, whatever the number of files; above 1,000 files per part (§0 #219) |
| G32 | **Journeys.** J-PJ-21 to J-PJ-24 as Playwright `@ci`, each "must survive" line as its own test | Chromium, the phone project, Firefox for the drop; an axe scan of the project page; a walk with the keyboard only | All green; no serious or critical axe finding; every file can be added without a mouse |
| G33 | **Walk and use** | A person builds the four reference projects on staging with real material: 20 files each, one film of 100 MB, 150 photos in one drop, ten mails. Then five working days of team use with both flags on, on staging only | A STATUS entry with what broke; no blocker open |

**Before R2 is on.** `PROJECTS.BOARD_ENABLED` needs G14–G17, G20, G23,
G34 and G37. `PROJECTS.CALENDAR_FEED_ENABLED` needs G22 and G35.
`PROJECTS.EXPORT_ENABLED` needs G36.

| # | Gate | How | Bar |
| - | ---- | --- | --- |
| G34 | **Two panes.** The chat moved, nothing else did | PJ29: the chat's E2E suite before and after, with no spec edited. PJ32: divider, hide and show, reload, 320 px, the divider with arrow keys; visual snapshots of the page new, filled and on the phone | The suite is green unchanged; the size entry of `ChatView.vue` is smaller; axe has no serious finding; the snapshots are committed |
| G35 | **Calendar files.** `.ics` in and out | A corpus of 40 events: invitations written by Outlook, Google, Apple and Thunderbird; a clock change; all-day over several days; a time without a zone; Windows zone names; a series with exceptions and a moved single occurrence; a cancelled event; 500 events in one file; the same invitation sent again and cancelled, before and after its date was added; a cancellation that changes nothing but the state; a `UID` of 600 characters and one that looks like a hash, each with a moved occurrence; a date made in the project and a date from a file, each written out and read in again. Every file and feed the server writes is read back by an independent parser. PJ56 covers the files, PJ37 the feed | No event is off by a day or an hour; what the server wrote, read in again, gives the same dates; everything read lands as a proposal; an event sent again, or the project's own file read in again, never makes a second date and never changes an added date without a yes; a series the item cannot hold comes in as its next single date and says so; a hostile file (10 MB, 100,000 events, a repetition every second) is refused within the limits |
| G36 | **Export.** One ZIP in open formats | A seeded project is exported and unpacked: the CSV is read back, `project.json` is checked against its schema in `docs/`, `dates.ics` passes G35, files are counted and summed. Fifty files of 5 MB are exported while memory is measured | Counts and bytes match; nothing private of another member is inside; peak memory stays under 64 MB |
| G37 | **Board load shape** | The board of a project with 1,000 items and 500 files | At most 8 database queries; the answer is under 150 KB as sent, after compression (§0 #218). Above 1,000 items both hold for each part (§0 #219) |

The numbers of §0 #129 (undo below 10 %, accept above 60 %, use in week 3)
are read while PJ55 has the board on for part of the people.

**Before R3 is on (`PROJECTS.SHARING_ENABLED`)**

| # | Gate | How | Bar |
| - | ---- | --- | --- |
| G38 | **Roles, fail closed** | G28 grows: every project route × owner, member, removed member, stranger, signed out; a member on another member's source gets 403. A second test walks every way out of a project — board, status, overview mail, calendar feed, search, export, "Since you were here", realtime events, files list, the model's context — with one private chat, one private item and one private file of another member | Every cell answers as written; nothing private appears in any way out; a new route or way out without a row fails the build |
| G39 | **Addressing** | 60 messages of a group chat in five locales: with a handle, as a reply to an answer, to a person, without address, a handle inside a quote or code, alone in the project | An answer starts exactly where the rule says; an unaddressed message makes no call to the chat model and still reaches the extraction |
| G40 | **Model pin** | A pinned model with three members whose own models differ: plain turn, "Again", a `chat` run, a turn that sends its own model ID | Every answer comes from the pinned model; the request cannot override it; a member whose group may not use it gets one sentence and no call; side calls stay on the member's small model |
| G42 | **Two browsers** | Playwright with two seeded accounts: invite, both write in the same second, names and "Reply to", removal while an answer runs | All green |

**Final**

| # | Gate | How | Bar |
| - | ---- | --- | --- |
| G43 | **Notices** | Two ticks at once; a moved date; a mention seen and unseen; five locales | A reminder goes out once; at most one mention mail per person, project and hour; none for a message already seen; no text of a private chat in any mail to another person |
| G44 | **CalDAV** | The sync against three servers in containers (Radicale, Nextcloud, Vikunja): create, change and delete on both sides, both sides changed, repetitions, zones, 500 items at first, the server down, a second run | A second run changes nothing; no item twice; a private item never leaves; the losing side of a clash is kept in the item's history |
| G45 | **OpenProject** | The link against an OpenProject container and recorded answers: tasks to work packages and back, people matched by e-mail, a member without rights there | Same bars as G44 |

G18 (mail), G13 (push), G19 (watches), G8 and G9 (apps in shared chats)
stay as `00` §6 has them. G10 is part of G24 and G38. G11 and G41 fall away
(§0 #160).

## 7. Built by coding agents

The steps are written by coding agents and merged by a person (§0 #154).

**One step, one session, one pull request.** A session reads this page,
its step card in `04`, the sections of `03` the card names, and the files
under "Reads". It does not need the rest of the plan.

**The step card.** Every brief in `04` from PJ48 on has these lines:

| Line | Meaning |
| ---- | ------- |
| Goal | One sentence, and the journey or gate it serves |
| Reads | About ten paths to open before writing |
| Tests first | The tests that are written first and fail without the change |
| Do | What is built, by class and route |
| Touches | Where code may change. Anything else is out of bounds |
| Not in this step | What looks close and belongs elsewhere |
| Stop and ask | The cases in which the session stops and writes to the owner |
| Exit | The gates and the walk that end the step |

**Stop and ask** in every step, besides the card's own cases:

- A §0 row under "Needs" is not ticked.
- The work needs a table, column, dependency, container or CI change the
  card does not name (root `AGENTS.md`, "Ask first").
- A gate fails twice for the same reason. Write what was tried into
  `STATUS.md`. Do not try a third time blind.
- Making a test pass would mean changing a gold file, a threshold or a
  timeout.
- More than about 600 changed lines of product code: propose a split.

**The second pass (🔒).** A step that touches who may see what, money, or
what leaves the server gets a second agent session before it is ready. That
session sees only the diff, the step card and the rules of `03`. Its job is
to break the rule with new tests. A test that breaks it is fixed in the
same pull request. What it tried goes into the pull request's text. This
is on top of Copilot's review.

**Leave the place ready.** The pull request that ends a step updates the
step's row in `STATUS.md` and the "next step" of `HANDOFF.md`.

**What needs a person**

- Ticking ☐ and **Ask** rows in `00` §0.
- Walking the mockup (PJ54) and the four reference projects (G33).
- Reading the es, fr and tr copy once before it is painted (`02` §4).
- Dragging a mail out of classic Outlook, new Outlook and Thunderbird on
  Windows and macOS once, for J-PJ-22.
- Saving about ten made-up mails from Outlook, Thunderbird and Apple Mail
  for the corpus of G25. No real person's mail goes into the repository.
- Reading the numbers of §0 #129 and deciding what follows.
- Anything in a store, and the legal check of §0 #148.

## 8. Waiting for a tick

| Row | What | Blocks |
| --- | ---- | ------ |
| #137 | The six tabs and what moved into them. The walk of PJ54 is what ticks it | PJ52 (three of the tabs), PJ32 |
| #145–#147 | Mails as files; groups; what a chat drops or makes | PJ49–PJ51 |
| #149 | Schema: `BPROJECTFILES` now; `BPROJECTITEMS.BSOURCEUID` and `BSOURCEOCCURRENCE` in R2; `BPROJECTS.BMODELID` in R3 | PJ50; PJ56; PJ60 |
| #150 | Dependency: `sabre/vobject` | PJ56 |
| #151, #152 | Calendar files; the export ZIP | PJ56, PJ57 |
| #139, #142, #144, #148, #155–#158 | Notes under AI; one AI; own group chat; photos and people; mutation tests; project tools for other programs; lane B; the board corpus | their steps |

## 9. Before sharing is on: the app stores (PJ90)

Owner, 2026-12-31. Until now a person wrote with the AI. With writing
together and shared projects, people write to **each other** in the app. The
stores ask about exactly that, so every answer in App Store Connect and in
the Play Console is gone through once more **before**
`PROJECTS.SHARING_ENABLED` is on for people who use the store app. The
switch is on the server and works in the installed app without an update, so
no store review stops us by itself. The rules below were read on 2026-12-31;
read them again on the day.

**App Store Connect**

- [ ] **Age rating, "Messaging and Chat": Yes.** Apple means any way for
  people to communicate with one another in the app, group messages too.
- [ ] **Age rating, "User-Generated Content"** stays Yes. **"Social Media"**
  stays No while there is no feed that spreads what others wrote.
- [ ] **Age rating, "Shared Location" and "Dating and Relationships"**: new
  questions since 2026-11-19, asked of every app **by 2027-01-12**, with or
  without shared chats. Expected answer: No to both.
- [ ] Compare the rating before and after, the regional ones too. By Apple's
  tables of today messages alone ask for less than our rating (4+
  worldwide, "All" in Korea, A12 in Brazil).
- [ ] **App privacy:** check "Emails or Text Messages" and "Other User
  Content", linked to the person, for app functionality. What somebody
  writes is stored and shown to other people. The privacy policy says the
  same.
- [ ] **Notes for review:** describe sharing in plain words (guideline
  2.3.1) and give the reviewer two accounts that already share a project,
  so that they can try writing, reporting and leaving.
- [ ] Description, "What's New" and pictures, when sharing is announced.

**What the app must be able to do** (App Review guideline 1.2; Google asks
for nearly the same)

| Asked for | There today | To check or decide |
| --- | --- | --- |
| Report content, with an answer in good time | Messages of a shared chat, public chats, files with a public link; the operator decides under Admin → Users → Moderation | Each place where one person sees what another wrote in a **project**: files, notes, tasks, project and group names, account names. Found and used on a phone |
| Block people | The operator suspends an account or takes content out of sharing; an owner removes a member, a member leaves | Google asks for a block **by the person** where people can address each other (a mention, a direct message). Decide what it does here: no invitations from that person, and what of a project both are in |
| Filter objectionable content before it is posted | Nothing between people; the AI providers filter their own answers | Decide what is enough for invited people who know each other, and write the reason down for the review |
| Contact information | Support address and links in the store and in the app | Reachable, answered, and the address for reports is set on synaplan.com |
| Accept the terms before writing | The line under the sign-up form | People who come in through Apple, Google or a company sign-in, and invited people, see it too. The terms name what is not allowed |

**Google Play Console**

- [ ] **Content rating:** answer the questionnaire again (people interact,
  content is shared between them). Google wants that with every update that
  changes an answer.
- [ ] **Data safety:** "Other in-app messages" and "Other user-generated
  content".
- [ ] **User Generated Content policy:** the table above.

**How**

- The owner answers and submits; an agent may read and prepare, never
  change or submit anything in a store.
- What is missing in the app is a step of its own, before PJ62. A block
  between people needs a table: ask first.
- Accounts, answers as given and the reviewer's sign-in never go into this
  repository.
- When sharing goes live, its pull request carries
  `mobile-impact:store-required`, because it changes what the app is for
  (root `AGENTS.md`, "Mobile delivery").
- A self-hosted server used with the store app has the same switch. Say in
  `docs/PROJECTS.md` that its operator answers for reports there.

**Read:** [App Review Guidelines](https://developer.apple.com/app-store/review/guidelines/)
1.2, 2.3.1 and 2.3.6 ·
[Age rating values and definitions](https://developer.apple.com/help/app-store-connect/reference/app-information/age-ratings-values-and-definitions/) ·
[App Store Connect release notes](https://developer.apple.com/help/app-store-connect/release-notes/) ·
[App privacy details](https://developer.apple.com/app-store/app-privacy-details/) ·
[Google Play, User Generated Content](https://support.google.com/googleplay/android-developer/answer/9876937) ·
[Google Play, Data safety](https://support.google.com/googleplay/android-developer/answer/10787469)
