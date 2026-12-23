# Connect your storage — browse a cloud in Synaplan and add its files

Added on 2026-12-22 to [`00_master_plan.md`](./00_master_plan.md). It is
the way in for [`04_cloud_file_reads.md`](./04_cloud_file_reads.md): `04`
says what happens to a cloud file once Synaplan knows it, this part says
how a person chooses it. The facts are in
[`01_findings.md`](./01_findings.md) §10 (F26–F33). Class names, tables,
variables and routes here are drafts; each card in
[`03_steps.md`](./03_steps.md) settles its own. The screens here are the
walk U1 asks for: they are reviewed before the first `*.vue` is written.

## 1. What was asked, and the answer

Asked by the owner on 2026-12-22: each person can connect their own
storage on a page of its own. That page is reachable from the
preferences and from the Library's folders ("Connect your storage").
Synaplan lists the files of the cloud and adds chosen ones straight into
a knowledge folder. The UX is tricky and needs detailed descriptions and
well designed flows.

The answer in eight sentences:

1. There is **one page**, Preferences → Storage. It lists the clouds a
   person connected, what Synaplan may do in each, and the folders it
   keeps up to date. The Library and the Apps page lead to it.
2. Connecting asks one extra question in plain words: may Synaplan
   **read the files you choose**. Today a connection is only a place to
   save results, and the Apps page promises "Synaplan does not browse
   your other files", so a connection that exists is asked once and is
   never widened silently.
3. The Library gets a third way in beside "Select files": **Add from
   your storage**. It opens one dialog, the storage browser, on the
   folder the person is in.
4. The browser lists **one folder at a time, live** from the cloud. A
   person ticks files or whole folders, sees which ones are already in
   Synaplan and which ones it cannot read, picks the Synaplan folder and
   presses one button.
5. A whole folder or a large selection is **checked first**: how many
   files, how large, what is skipped and why, what it uses of the plan.
   Nothing starts before that summary is confirmed.
6. Adding is the read process of `04`. Each file is a row in the Library
   at once, in the state "Reading…", and turns searchable on its own.
   One line counts the whole add, and the dialog can be closed.
7. **Keep up to date** is one switch. A connection sends no events, so
   Synaplan compares the folder every hour and says so. New files
   appear, changed ones are read again, removed ones leave the answers.
8. Every source goes through the same browser: WebDAV first (Nextcloud,
   OpenCloud, ownCloud, any WebDAV server), then Dropbox, then OneDrive
   and Google Drive with row 40. A new cloud is a reader with
   capabilities, not a new dialog.

## 2. Words

| Word | Meaning |
| --- | --- |
| Storage (a person's) | A cloud a person connected with their own sign-in. In code a row in `BCONNECTIONS` (type `webdav`, `dropbox`, later `m365`, `gdrive`) or a linked cloud app (`BEXTERNALIDENTITIES`). In `02` it is a source, never a store |
| Storage location | Where Synaplan keeps its own files (`02` §1). An administrator's word. It never appears on a person's page |
| Storage page | Preferences → Storage, the one place to connect, see and remove a person's storage |
| Storage browser | The dialog that lists a connected storage and adds from it |
| Entry | One line in the browser: a folder or a file of the cloud |
| Add | One confirmed selection: files and folders from one storage into one Synaplan folder. It has a row of its own and a progress line |
| Check | The summary before a large add. It reads names and sizes, never file contents |
| Keep up to date | Synaplan follows a folder or a file of a connected storage (row 9's Keep-searchable watch, on a connection) |
| Read permission | The person's yes to "Synaplan may read the files you choose", stored with the connection |
| Synaplan folder | A knowledge folder of the Library (`group_key`). The Library says "folder"; this part says "Synaplan folder" wherever a cloud folder is on the same screen |

"Storage" already has a second meaning on the Library page: the card
"Storage quota" counts what a person keeps in Synaplan. The two never
share a sentence. People's copy says "your storage" only together with
"connect", "from" or the cloud's name (§0 #40).

## 3. What is true today

Read on `main` @ `5a439778f`; the Library and the Apps page were opened
on the dev stack as the seeded demo account ([`STATUS.md`](./STATUS.md)).

- **Connecting exists, for another purpose.** Apps → "Cloud folders &
  calendar" (`/apps/webdav`) adds a WebDAV connection with an app
  password: Nextcloud or ownCloud, OpenCloud, or any WebDAV address. It
  is described as a place where "Tasks can save results". Dropbox and
  Microsoft 365 connect with a sign-in on their own Apps pages, after an
  administrator enabled the provider.
- **Nothing lists a storage for a person.** No route answers the content
  of a connection, and the frontend has no such call (F26). The only
  user of `WebDavClient::list()` is the chat's `fetch_from_folder`, which
  reads one folder into a run as hidden working copies that are deleted
  after a day.
- **The listing is too thin to browse with.** It leaves folders out,
  returns name, path and size only, has no pages, and reads an answer it
  cannot parse as an empty folder (F27).
- **No sign-in may read files.** Dropbox asks for
  `account_info.read files.content.write`, Microsoft 365 for mail and
  calendar. A WebDAV app password can read everything the account can,
  but the person was told it is for saving results (F28).
- **A file from a connection has no name for where it came from.**
  `File::SOURCES` has no `webdav` and no `dropbox`, and no version of the
  file is kept (F29).
- **The way in is far from the Library.** Preferences has no storage
  section. The Library's only hint is a strip at the bottom whose buttons
  open the cloud apps on GitHub (F30).
- **Everything that makes a file searchable expects an upload.**
  `FileUploadService` takes files from a request (F31). `04` moves cloud
  files to the worker (SL16.2); adding from a storage is built on that
  and not as a third path.
- **Following a connection is prepared and unused.** A watch row can
  name a connection (`BCLOUDWATCHES.BCONNECTIONID`), nothing reads the
  column, and row 9 planned the scan as CF6.1 (F32).
- **Small defects on the way.** A connection whose first test fails is
  kept anyway, and the WebDAV address is put together in the browser
  (F33).
- **Already there and reused:** the connection row and form, the vault
  for the secret, the SSRF guard, HTTPS only and no redirects in
  `WebDavClient`, the folder picker of the upload bar, the file row
  actions, and the demo account's connection "nextcloud folder (ada)"
  for every walk.

## 4. The model

```text
 Preferences → Storage            Library                         Apps
 (the storage page)               upload bar · empty folder       "Cloud folders & calendar",
        ▲                               │                         Dropbox, later OneDrive
        │  Connect your storage         │  Add from your storage        │
        └───────────────┬───────────────┘                               │  the same connections,
                        ▼                                               │  the same rows
               storage browser (one dialog)  ◄──────────────────────────┘
               one folder at a time, live
                        │  tick files and folders · Synaplan folder · keep up to date
                        ▼
               check (folders, or more than 50 files)
                        │  confirm
                        ▼
               an add: one row, one progress line
                        │  one file row per file, state "Reading…"
                        ▼
               the read process of 04: fetch ─► read ─► embed ─► switch
                        │
                        ▼
               Library: searchable files in the Synaplan folder
               stored or linked by the instance's setting (§0 #25)

 keep up to date: a watch on the connection, compared every hour (04 §8.3)
```

Three parts, each replaceable on its own:

1. **`StorageBrowser`**, one class per kind of storage. It lists and
   names, and says what the storage can do (§9).
2. **`SourceReader`** of `02` §4, the same kinds. It fetches one file
   and names its version. `04` uses it for every later read.
3. **Adds**, the ledger between a selection and the reads (§8). It is
   what survives a closed browser tab.

## 5. The storage page

Route `/settings/storage`, the section "Storage" in Preferences between
"Chat & AI" and "Data & privacy" (`useSettingsSections.ts`). The Apps
pages keep working: they show the same connections with the same row
component, and each has the line "Manage what Synaplan reads: Storage"
(§0 #39).

### 5.1 Nothing connected

```text
Preferences › Storage

  Storage
  Connect the place where your files already are. You choose which
  files Synaplan reads. They stay where they are.

  ┌ Nextcloud ──────┐ ┌ OpenCloud ──────┐ ┌ ownCloud ───────┐
  │ (glyph)         │ │ (glyph)         │ │ (glyph)         │
  │ [ Connect ]     │ │ [ Connect ]     │ │ [ Connect ]     │
  └─────────────────┘ └─────────────────┘ └─────────────────┘
  ┌ Dropbox ────────┐ ┌ Other storage ──┐
  │ (glyph)         │ │ any WebDAV      │
  │ [ Connect ]     │ │ [ Connect ]     │
  └─────────────────┘ └─────────────────┘
```

- One sentence and one action per tile (U5). A tile is there only when
  its kind can be connected on this instance: no Dropbox tile while the
  provider is off, no "coming soon" (U11).
- A person who is not an administrator never sees "ask your
  administrator" for a kind that is off. The tile is absent.

### 5.2 Connecting (WebDAV kinds)

The existing form, in a dialog, with the kind already chosen by the
tile. One card, one confirm (U4).

```text
┌ Connect Nextcloud ───────────────────────────────────── [×] ┐
│ Server address    [ https://cloud.example.com            ]  │
│ Username          [ ada                                  ]  │
│ App password      [ ••••••••••••                         ]  │
│                   How to make an app password in Nextcloud  │
│                                                             │
│ Synaplan may                                                │
│  [x] read the files you choose                              │
│      It lists a folder only while you browse it and reads   │
│      only what you add.                                     │
│  [x] save results into the folder  [ Synaplan            ]  │
│  [ ] put meetings into your calendar                        │
│                                                             │
│ Only you see this connection.                               │
│                              [ Cancel ]  [ Connect ]        │
└─────────────────────────────────────────────────────────────┘
```

- **Connect** tests first and saves only when the test passed. Today a
  failed test leaves a connection behind (F33).
- The address is built on the server from the kind, the server address
  and the username. The form sends the three fields.
- A failed test says what was wrong, under the field it belongs to:
  "cloud.example.com did not answer.", "The username or app password was
  not accepted.", "This address is not a file folder. Check the address
  your cloud shows under WebDAV."
- At least one of the three boxes is ticked, or **Connect** is off with
  the line "Choose what Synaplan may do."
- After **Connect** the page shows the new row and one line with one
  action: "Connected. **Add files**" opens the browser (§6). Coming from
  the Library, the browser opens at once and the Library is still behind
  it.

### 5.3 Connecting with a sign-in (Dropbox, later OneDrive, Google Drive)

The tile leaves to the provider's sign-in and comes back to the storage
page with one confirm card (`docs/UX_CONTRACT.md` §4.6):

```text
┌ Connect Dropbox ─────────────────────────────────────────┐
│ ada@example.com                       Not you? Sign out  │
│ Synaplan may                                             │
│  · read the files you choose                             │
│  · save results into its own folder in your Dropbox      │
│                         [ Cancel ]  [ Connect ]          │
└──────────────────────────────────────────────────────────┘
```

The card lists exactly what the sign-in granted. Cancel removes the
grant again.

### 5.4 Connected

```text
Preferences › Storage                              [ Connect another ]

  Nextcloud · cloud.example.com · ada                      Connected
  Reads the files you choose · saves results into "Synaplan"
  214 files in Synaplan · 2 folders kept up to date · checked 14:00
  [ Add files ]   [ ⋯ ]  Test · Edit · Disconnect

  Dropbox · ada@example.com                         Sign in again
  Synaplan can no longer reach this Dropbox. Your 31 files stay
  searchable as they are.
  [ Sign in again ]   [ ⋯ ]  Disconnect

  Nextcloud · cloud.example.com · ada            Through the Synaplan app
  Files are added from inside Nextcloud: right-click a file there.
  [ Open Nextcloud ]

  Kept up to date
  ┌──────────────────────────────────────────────────────────────────┐
  │ Nextcloud › Projects/Specs      → Specs      checked 14:00  [ ⋯ ]│
  │ with subfolders · 38 files · 1 changed today                     │
  │ Nextcloud › Contracts           → Contracts  checked 14:00  [ ⋯ ]│
  │ 12 files                                                         │
  └──────────────────────────────────────────────────────────────────┘
  [ ⋯ ]  Open folder in Synaplan · Check now · Stop keeping up to date
```

- A row answers the five questions (U7): whose it is (the account
  name), who else sees it ("Only you" in the row's details), what
  Synaplan may do, how to stop it, what it touches (the counts, which
  link to the Library filtered to this storage).
- The status is one of: Connected, Sign in again, Not answering since
  14:02, Not tested yet. "Not answering" is the paused source of `04`
  §5.5: the same sentence, the same next try.
- A linked cloud app is in the same list, so a person sees every cloud
  Synaplan knows in one place. Browsing it from Synaplan comes later
  (§12); until then its row says where adding starts.
- **Check now** runs the comparison of one kept folder at once, at most
  once a minute per folder.

### 5.5 A connection made before this page

It has no read permission. Its row says so and asks once:

```text
  Nextcloud · cloud.example.com · ada                      Connected
  Saves results into "Synaplan". It does not read your files yet.
  [ Let Synaplan read the files you choose ]
```

The button opens one confirm with the two sentences of §5.2 and
**Allow**. The same confirm appears when "Add from your storage" is
pressed for such a connection. Nothing is listed before the yes. A
Dropbox connection needs a new sign-in for it, because the old one
cannot read (§10).

### 5.6 Disconnecting

```text
┌ Disconnect Nextcloud (cloud.example.com)? ───────────────────┐
│ Synaplan stops reading this storage now.                     │
│ 214 files from it are in Synaplan.                           │
│                                                              │
│  (•) Keep them searchable                                    │
│      Synaplan keeps their text. They are no longer updated,  │
│      and files that were only linked cannot be opened here.  │
│  ( ) Remove them from Synaplan                               │
│      The files stay in your Nextcloud.                       │
│                                                              │
│                        [ Cancel ]  [ Disconnect ]            │
└──────────────────────────────────────────────────────────────┘
```

- This is the dialog of §0 #33, shared with the cloud apps' unlink.
- Both choices end every kept folder of the connection and delete its
  temporary copies at once (`04` §7).
- "Keep them searchable" turns a linked file into a text-only file
  (`BSTORE = 'none'`, §0 #37); a stored copy stays a stored copy.
- Disconnecting is undone by connecting again: files added before are
  recognised (§6.4).

## 6. The storage browser

One dialog, `StorageBrowser.vue`, opened from the Library and from the
storage page. It is not a route: closing it returns to where the person
was. On a phone it is a full-screen sheet.

### 6.1 Ways in from the Library

```text
 [ Select files ]  [ Add from your storage ]  [ New folder ]   Target: Specs  Change
```

- With nothing connected the second button reads **Connect your
  storage** and goes to the storage page (§5.1). After connecting, the
  person is back in the browser, in front of the Library.
- An empty Synaplan folder shows both: "This folder is empty. **Select
  files** or **Add from your storage**."
- The strip at the bottom of the Library that links to GitHub goes. The
  button is the way in (§0 #52).
- With the switch off (§11) none of this is rendered and the routes
  answer 404 (U11).

### 6.2 The dialog

```text
┌ Add from your storage ───────────────────────────────────────────────── [×] ┐
│ [ Nextcloud · ada ▾ ]   Files › Projects › Specs      [ Filter this folder ]│
│─────────────────────────────────────────────────────────────────────────────│
│ [ ]  NAME                           SIZE      CHANGED        IN SYNAPLAN    │
│ [ ]  ▸ Drafts                       —         3 Dec          —              │
│ [x]  ▸ Final                        —         today 09:12    —              │
│ [x]  offer.pdf                      1.2 MB    today 14:02    —              │
│ [ ]  plan.docx                      340 KB    21 Dec         —              │
│  ✓   spec.txt                       77 B      27 Oct         Searchable     │
│  !   notes.md                       4 KB      today 13:40    Changed        │
│  –   backup.zip                     2.1 GB    1 Nov          Cannot be read │
│                                                         [ Show 200 more ]   │
│─────────────────────────────────────────────────────────────────────────────│
│ 1 file and 1 folder chosen  ▾                                               │
│ Add to   [ Specs ▾ ]        [x] Keep up to date · checked every hour        │
│ The files stay in your Nextcloud. Synaplan keeps their text to answer       │
│ from them.                                                                  │
│                                             [ Cancel ]  [ Check and add ]   │
└─────────────────────────────────────────────────────────────────────────────┘
```

**Top.** The storage switch lists every connected storage with read
permission, and **Connect another** as the last entry. The breadcrumb is
the path; every part is a link; on a narrow screen it collapses to
"… › Specs" with the parts in a menu.

**List.**

- One folder per request. Folders first, then files, by name. The first
  200 entries, then **Show 200 more**.
- A click on a folder's name opens it. Its checkbox chooses the folder
  as a whole. These are two targets with a gap between them, 44 px each
  on touch.
- A file that is already in Synaplan has its state where the checkbox
  would be, in the words of the Library (`04` §11.1): Searchable,
  Reading…, Updating…, Changed, Couldn't be read. Its name opens it in
  the Library. "Changed" has one action, **Read again**.
- A file Synaplan cannot read is shown, greyed, with the reason in the
  last column and as its tooltip: "Synaplan cannot read .zip files." /
  "Larger than 128 MB." It cannot be ticked. Hiding it would make people
  search for it.
- The header checkbox ticks every file on the pages that are loaded, not
  the folders, and says so: "7 files on this page chosen."
- **Filter this folder** filters the loaded entries by name as the
  person types. Searching the whole storage is offered only where the
  storage can search (§9), in the same field, with the line "Search all
  of Dropbox".

**Tray.**

- "1 file and 1 folder chosen" opens the list of what is chosen, with a
  remove button per item. The choice survives moving between folders and
  between pages. It does not survive switching to another storage: the
  dialog asks first ("Your choice in Nextcloud is dropped.").
- **Add to** is the Synaplan folder. It starts with the folder the
  person came from. From "All files" or the storage page it offers a new
  folder named like the cloud folder ("Specs"), and "No folder". The
  picker is the upload bar's folder picker.
- **Keep up to date** is on when a folder is chosen and off when only
  files are (§7). The words after it are the honest interval of the
  storage: "checked every hour" for a connection.
- The sentence under it says what happens to the bytes, by the
  instance's setting (§0 #25):
  - `link`: "The files stay in your Nextcloud. Synaplan keeps their text
    to answer from them."
  - `copy`: "Synaplan keeps a copy of each file. It counts against your
    space in Synaplan: 1.2 GB of 5 GB used."
- The button is **Add 3 files** for up to 50 files and no folder. It is
  **Check and add** as soon as a folder is chosen or more than 50 files
  are (§6.3).

**Keyboard and screen reader.** The list is a grid: arrow keys move,
Space ticks, Enter opens a folder, Backspace goes up. Focus stays on the
same row after a page loads. Each row's label reads name, kind, size and
state. The dialog traps focus and Escape asks before a choice is dropped.

### 6.3 Check first

```text
┌ Check before adding ─────────────────────────────────────────── [×] ┐
│ Looking through Final and its subfolders…  412 files found so far   │
│                                                        [ Stop ]     │
└─────────────────────────────────────────────────────────────────────┘

┌ Add 431 files to "Specs"? ──────────────────────────────────── [×] ┐
│ From Nextcloud › Projects › Specs                                   │
│                                                                     │
│  431 files will be added                              1.8 GB        │
│   38 are already in Synaplan and stay as they are                   │
│   12 cannot be read (9 × .zip, 3 larger than 128 MB)   Show them    │
│                                                                     │
│ Reading takes about 15 minutes. You can ask about a file as soon    │
│ as it is searchable, and you can close this window.                 │
│                                                                     │
│ [x] Keep "Final" up to date · with subfolders · checked every hour  │
│     New files are added, changed files are read again, files        │
│     removed in Nextcloud leave Synaplan.                            │
│                                                                     │
│                                [ Back ]  [ Add 431 files ]          │
└─────────────────────────────────────────────────────────────────────┘
```

- The check lists names, sizes and versions. It reads no file.
- It runs on the worker and reports as it goes. **Stop** ends it and
  nothing is added. A check that is not confirmed within an hour is
  dropped.
- Every line that is not zero is there; a line with zero is left out.
- "About 15 minutes" comes from the measured rate of the last reads on
  this instance. Without a measurement the sentence is left out. A guess
  is never shown.
- What stops an add is said here, with the way out, and **Add** is off:

| Case | The summary says |
| --- | --- |
| More files than one add takes (2,000) | "This folder has 6,300 files. Synaplan adds up to 2,000 at once. Choose subfolders, or add the first 2,000 by name." with **Add the first 2,000** |
| Not enough space (copies) | "These files need 1.8 GB. You have 0.4 GB left in Synaplan." with **Choose fewer** and, where plans are sold, **See plans** |
| The plan's reading limit (`FILE_ANALYSIS`) | "Your plan reads 200 more files now. The other 231 are read from 15:00 on." **Add** stays on: the add waits, nothing fails. SL20.3 settles the sentence from the limit's real window |
| Deeper than 10 levels | "Folders below the tenth level are left out: 3 folders." |
| The storage stopped answering | "cloud.example.com stopped answering after 412 files. Nothing was added." with **Try again** |
| Nothing to add | "Everything in Final is already in Synaplan." with **Back** |

### 6.4 After "Add"

- The dialog closes. The Library shows the Synaplan folder with one row
  per file, state "Reading…", and the line of `04` §11.4 above the list:
  "Reading 431 files from Nextcloud: 37 are searchable, 2 need a look."
  with **Stop adding**.
- **Stop adding** ends what is not read yet. Files that are searchable
  stay. The line then says: "Stopped. 37 of 431 files were added."
- A toast is shown once, at the start, with an undo: "Adding 431
  files to Specs. **Undo**" removes the add's files and its kept folder
  while the toast is there.
- Small files go first (`04` §5.3), so the folder fills within the
  first minutes. Nobody waits for the last file.
- A file added before is recognised by its storage and its id there. It
  is not added twice, in the same folder or in another one: the check
  counts it under "already in Synaplan".
- A file's row shows where it came from with the storage's glyph and
  name ("Nextcloud"), like files from the cloud apps today. Its details
  carry the line of `04` §11.6 and **Open in Nextcloud**.

### 6.5 What can go wrong in the browser

Each is one sentence in the list area, with one way out (U8). Nothing
here is a toast, because the person is looking at the list.

| Case | People see |
| --- | --- |
| The folder is being loaded | Six grey rows of the list's height, no spinner over the dialog |
| The folder is empty | "This folder is empty." |
| The storage does not answer in 8 seconds | "cloud.example.com is not answering. Nothing was changed." **Try again** |
| The sign-in is no longer valid | "Synaplan can no longer sign in to this Nextcloud." **Sign in again** opens the form of §5.2 with the fields filled; afterwards the browser is where it was, with the choice kept |
| The folder was removed meanwhile | "This folder is no longer there." **Go up** |
| An answer Synaplan cannot read | "Synaplan could not read this folder's list." **Try again** · never an empty folder (F27) |
| Too many requests | "Give it a moment." The list keeps what it shows; the next page loads when allowed |
| A name Synaplan cannot take (longer than 255 bytes, a control character) | The row is greyed: "This name cannot be used in Synaplan." |

### 6.6 Small screens

At 320 px the dialog is a sheet over the whole screen. The list shows
name and state; size and date move under the name. The tray is fixed at
the bottom with the count, the Synaplan folder and the button; "Keep up
to date" and the sentence open with the tray. No row action needs a
hover.

## 7. Keep up to date

- **A folder.** One watch on the connection: the cloud folder, with or
  without subfolders, into one Synaplan folder. This is row 9's
  Keep-searchable watch with a connection in place of a linked app
  (CF6.1), on the row and the limits that exist (`BCLOUDWATCHES`, 20 per
  person). Every comparison adds new files, starts a read for changed
  ones and treats missing ones as deleted (`04` §8.4, with the same care:
  one "not found" deletes nothing).
- **Single files.** No watch. The file is marked to be kept up to date
  (`BKEEPSYNCED`), and the hourly comparison of its connection (`04`
  §8.3) starts a read when it changed. Without the mark the file turns
  "Changed in Nextcloud" and waits for **Read again**.
- **How often** is said wherever the switch is: "checked every hour"
  (`STORAGE.POLL_MINUTES`). A storage that can tell Synaplan about
  changes (Dropbox, later) says "updated within minutes".
- **Where it is seen.** On the storage page (§5.4), and in the Library:
  the Synaplan folder's card has the line "Kept up to date with
  Nextcloud › Projects/Specs", and the folder view has **Check now**.
- **Stopping** leaves the files as they are and says so: "Synaplan stops
  following Projects/Specs. The 38 files stay searchable and are no
  longer updated." Deleting the Synaplan folder ends its watch and says
  so in the delete confirmation.
- **A folder that was moved or renamed** in the cloud is found again by
  its id where the storage has stable ids. Where it has none, the watch
  says "Projects/Specs is no longer there" on the storage page, keeps the
  files and waits for the person: **Choose the folder again** or **Stop**.
  Nothing is deleted because a folder was renamed.
- **Limits.** A kept folder takes at most 2,000 files. Above that the
  comparison adds none and says so on the storage page; it never drops
  files it already has.

## 8. Adding: from a selection to reads

```text
 selection ─► check ─► add ─► one file row + one read per file ─► 04
              (worker)  │
                        └─ BSTORAGE_ADDS: the row behind the progress line
```

- `POST …/adds/check` stores the selection and starts the check on the
  worker (lane `async_extract`). The check walks the chosen folders one
  listing at a time, within the per-source limit of `04` §5.4, and
  writes its counts as it goes.
- `POST …/adds` confirms a check, or carries a selection of up to 50
  files with no folder. It creates one file row per file (source,
  connection, the id and version in the storage, the Synaplan folder,
  state "adding") and asks for a read with `CloudFileReads::request()`,
  trigger `added`, priority 1 for the first 20 files and 2 for the rest.
- From there nothing is special. Stages, limits, retries, a storage
  that is away, the switch and the states are `04`.
- The add row counts: found, added, already there, skipped, searchable,
  failed. The progress line and the toast read it. It is `done` when no
  read of it is open.
- Stored or linked is not the add's decision (§0 #25, `04` §10). A
  connection that can read by id can be linked; one that has only paths
  can too, and a rename there is seen as "removed" plus "new" (§9).
- A file row is created before its bytes arrive. So the Library shows it
  at once, and a failed read is a row that says why and offers **Read
  again**, never a file that silently did not arrive.

Routes, all for the signed-in person only, all behind the switch (§11),
with complete OpenAPI and generated Zod:

| Method | Path | Does |
| --- | --- | --- |
| `GET` | `/api/v1/storage` | The connected storages: kind, account, status, permissions, capabilities, counts |
| `POST` | `/api/v1/storage/{connection}/read-permission` | The yes of §5.5; `DELETE` takes it back |
| `GET` | `/api/v1/storage/{connection}/entries?folder=&page=` | One folder: entries with id, name, kind, size, changed, version, readable or the reason, and the Library file and its state when added |
| `GET` | `/api/v1/storage/{connection}/search?q=` | Where the storage can search |
| `POST` | `/api/v1/storage/{connection}/adds/check` | Starts a check |
| `GET` | `/api/v1/storage/adds/{add}` | A check's or an add's counts and state |
| `POST` | `/api/v1/storage/{connection}/adds` | Confirms a check, or adds up to 50 files |
| `DELETE` | `/api/v1/storage/adds/{add}` | Stops a check or an add |
| `GET` | `/api/v1/storage/kept` | The kept folders; `DELETE …/kept/{watch}` stops one, `POST …/kept/{watch}/check` is "Check now" |

Each route with a path variable is called as another account in a
`RouteAccessProbe` test: a connection, an add or a watch of someone else
answers 404.

## 9. Capabilities per storage

A browser and a reader say what they can do. The dialog and the reads
ask for a capability, never for a product (`02` §11).

| Capability | WebDAV: Nextcloud, ownCloud | WebDAV: OpenCloud, other | Dropbox | Linked cloud app |
| --- | --- | --- | --- | --- |
| List a folder | yes | yes | yes | later, by pickup (§12) |
| Pages | no: one answer, cut at 2,000 entries with a sentence | the same | yes | — |
| Stable id of a file | yes (`oc:fileid`) | where the server gives one, else the path | yes | yes |
| Version | etag | etag | `rev` | etag |
| Search the storage | later | no | yes | no |
| Read one file again | yes | yes | yes | by pickup (§0 #18) |
| Tells Synaplan about changes | no: compared every hour | no | later | yes |
| Open at the source | yes | where the address is known | yes | yes |

- "Path as id" means a rename in the cloud is a file that left and a
  file that came: the old row is treated as deleted, with `04`'s 7-day
  restore window, and the new one is read. The browser says nothing
  about it; the storage page's details do: "This storage has no fixed
  file numbers, so a renamed file is read again."
- `WebDavClient::list()` learns folders, etag, the change date, the
  content type and the file id, and fails loudly on an answer it cannot
  parse. `get()` learns to write to a stream, because a 128 MB file does
  not belong in memory. Both are also what `04` needs for WebDAV (F24).
- A folder listing is kept for 60 seconds per person and folder, so
  going back is instant. The dialog's refresh button asks again.
- Browsing counts against a limit of its own: 120 listings per person
  and minute, and the per-source limit of `04` §5.4 for what the worker
  does. A storage that is paused (`04` §5.5) is not asked by the
  browser either; it shows the sentence and the next try.

## 10. Permissions and security

- **Whose.** A connection belongs to one person. Nobody else sees it,
  browses it or adds from it, an administrator included. A file added
  from it is the person's file and is shared like any Library file;
  sharing a Synaplan folder shares what was read, not the connection.
- **Read permission** is kept with the connection (`BCONNECTIONS.BSCOPES`,
  the value `files.read`). No listing and no fetch runs without it,
  checked in the one place every browser and reader goes through. It can
  be taken back on the storage page; kept folders stop, files stay.
- **Dropbox** asks for `files.metadata.read` and `files.content.read`
  as well. The operator enables both in the Dropbox app once
  (`docs/CONFIGURATION.md` says how), and a person signs in again to
  grant them. Until then the row is as in §5.5. The Apps page's sentence
  "Synaplan does not browse your other files" changes to what is true:
  "Synaplan lists a folder only while you browse it and reads only the
  files you add."
- **What is never kept:** the list of a folder beyond its 60 seconds,
  names of files a person did not add, and anything of a check that was
  not confirmed. Logs carry counts and ids, not names.
- **Where requests go.** `WebDavClient` as it is: HTTPS only, the SSRF
  guard with pinned DNS, no redirects, 20 seconds. Row 22's egress
  policy applies. The connection's address is built on the server.
- **Paths.** An entry is addressed by the id the browser returned or by
  a path inside the connection's root. A path is normalised and checked
  to stay inside the root before any request.
- **The secret** stays in the vault. No route returns it; the form
  shows dots and replaces it only when a new one is typed.
- **Erasure.** Deleting an account removes its connections, watches,
  adds and temporary copies (`02` §13). A test covers the new rows.

## 11. Configuration

Every setting is in the `BCONFIG` group `STORAGE` and can be set from
the environment, which wins. The admin field shows as locked and names
the variable.

| Setting | Variable | Default | Does |
| --- | --- | --- | --- |
| `STORAGE.BROWSE` | `FEATURE_STORAGE_BROWSE` | off until SL20.4's walk | The storage page, the Library's button, the browser and the routes. Off: all absent |
| `STORAGE.ADD_MAX_FILES` | `CONFIG_STORAGE_ADD_MAX_FILES` | 2000 | Files in one add and in one kept folder |
| `STORAGE.ADD_CHECK_FROM` | `CONFIG_STORAGE_ADD_CHECK_FROM` | 50 | From this many files an add is checked first |
| `STORAGE.ADD_MAX_DEPTH` | `CONFIG_STORAGE_ADD_MAX_DEPTH` | 10 | Levels of subfolders a check walks |
| `STORAGE.BROWSE_PER_MINUTE` | `CONFIG_STORAGE_BROWSE_PER_MINUTE` | 120 | Listings per person and minute |

- Which kinds can be connected follows what exists: WebDAV always,
  Dropbox when `DROPBOX.ENABLED`. No second list to keep in step.
- The interval of the comparison, the per-source limit and stored or
  linked are the settings of `04` §12.
- The switch gets a member probe in `AdminSwitchReachesMembersTest`, and
  `docs/CONFIGURATION.md` gets every row in the pull request that adds
  it. The group `STORAGE` is the one `04` §12 introduces, so the chart
  learns it once.

## 12. Order, and what comes later

Cards: [`03_steps.md`](./03_steps.md), phase 5.

1. **SL20.1** — the listing and the routes to browse (backend). Needs no
   other step.
2. **SL20.2** — the storage page and the read permission (UI). Needs
   SL20.1 for the counts only.
3. **SL20.3** — adds (backend). Needs the worker reads of SL16.2 and
   with them SL16.1.
4. **SL20.4** — the storage browser in the Library (UI). Needs SL20.1,
   SL20.3 and the states of SL16.4. The switch goes on after its walk.
5. **SL20.5** — keep up to date. Needs SL16.3 and the comparison of
   SL16.5.
6. **SL20.6** — Dropbox as the second kind. It proves that a new cloud
   is a reader and no new dialog.

Until SL16.7 lands, an added file is a stored copy; afterwards the
instance's setting decides, and nothing in this part changes.

Later, each on the same browser:

- **OneDrive and SharePoint, Google Drive:** row 40's phase A (KC2,
  KC6a). They bring a sign-in that may read, and a reader. Their folder
  picker is this dialog.
- **Linked cloud apps:** browsing through a pickup in listing mode. It
  needs folders and ids in the listing and a quick answer from the app
  (asked of row 9 with §0 #18). Until then adding starts inside the
  cloud, as today.
- **Search across a WebDAV storage**, where the server offers it.
- **Adding from the chat:** "add the Specs folder from my Nextcloud"
  opens the check as a card in the chat.
- **A connection shared with a group.**

## 13. Data

Draft for the schema ask (§0 #45). Raw, idempotent SQL, as in `04` §14.

```sql
-- SL20.3: one confirmed selection, and the check before it
CREATE TABLE IF NOT EXISTS BSTORAGE_ADDS (
    BID BIGINT NOT NULL AUTO_INCREMENT,
    BOWNERID BIGINT NOT NULL,
    BCONNECTIONID BIGINT NOT NULL,
    BGROUPKEY VARCHAR(128) NOT NULL,     -- the Synaplan folder
    BSELECTION LONGTEXT NOT NULL,        -- JSON: chosen ids or paths, with subfolders or not
    BKEEP TINYINT NOT NULL DEFAULT 0,    -- keep up to date was asked
    BSTATE VARCHAR(16) NOT NULL,         -- checking | checked | adding | done | stopped | failed
    BREASON VARCHAR(32) NULL,            -- source_away | access_gone | too_many | no_space | nothing
    BFOUND INT NOT NULL DEFAULT 0,
    BBYTES BIGINT NOT NULL DEFAULT 0,
    BKNOWN INT NOT NULL DEFAULT 0,       -- already in Synaplan
    BSKIPPED INT NOT NULL DEFAULT 0,     -- cannot be read
    BADDED INT NOT NULL DEFAULT 0,
    BCREATED BIGINT NOT NULL,
    BUPDATED BIGINT NOT NULL,
    PRIMARY KEY (BID),
    KEY idx_storage_add_owner (BOWNERID, BSTATE),
    KEY idx_storage_add_connection (BCONNECTIONID)
);
```

- A file of an add carries the add's id in its read (`BSTORAGE_READS`
  gets `BADDID BIGINT NULL` with an index, in the same migration).
  "Searchable" and "failed" of an add are counted from the reads, not
  stored twice.
- The entries a check found wait in Redis for an hour, keyed by the
  add. A check that was lost is run again; nothing depends on it.
- A file from a connection is `BSOURCE = 'webdav'` or `'dropbox'` (new
  values, also in `frontend/src/services/fileSources.ts`, and
  `tests/file-sources-in-sync.test.mjs` keeps both lists in step),
  `BSOURCEINSTANCE = 'connection:{id}'`, `BSOURCEID` the id or the path
  in the storage, `BSOURCEETAG` the version read. No new column on
  `BFILES`.
- A kept folder is a row in `BCLOUDWATCHES` with `BCONNECTIONID` set.
  The column exists; the entity gets its accessor.
- The read permission is a value in `BCONNECTIONS.BSCOPES`, which
  exists.

## 14. What this does not do

- It does not mirror a cloud's folder tree as Synaplan folders. One add
  goes into one Synaplan folder, and a file's name carries its path
  inside the chosen folder ("Final/offer.pdf").
- It does not write to a person's storage. Saving results there stays
  the destination it is.
- It does not keep a list of a storage. What is not added is forgotten
  after a minute.
- It does not browse for someone else, and an administrator cannot
  connect a storage for a person from this page. Company sources with
  permissions are row 40's phase B.
- It does not add a provider. WebDAV and Dropbox are connected today;
  each further kind is its own decision.
- It does not show a kind that cannot be used.
