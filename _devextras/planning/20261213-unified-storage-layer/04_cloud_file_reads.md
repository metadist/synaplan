# Reading cloud files — one process, temporary copies, what people see

Added on 2026-12-22 to [`00_master_plan.md`](./00_master_plan.md). It
replaces the "read-through cache" the first draft gave linked files and
turns step SL16 into eight steps. The facts are in
[`01_findings.md`](./01_findings.md) §9 (F17–F25). Class names, tables,
variables and routes here are drafts; each card in
[`03_steps.md`](./03_steps.md) settles its own.

How a person chooses the files in the first place, from a storage they
connected themselves, is in
[`05_connect_and_browse.md`](./05_connect_and_browse.md).

## 1. What was asked, and the answer

Asked by the owner on 2026-12-22: a file that lives in a connected
Nextcloud or OpenCloud should not be kept twice. Synaplan needs a cache to
read it: the file is copied over when it is embedded and when it is
embedded again. That needs a good and solid process, clear and fast, with
the best UX.

The answer in seven sentences:

1. A cloud file is read by **one process**, whatever started it: the
   first time, after a change, or because someone asked. It runs on the
   worker, one read per file at a time.
2. The process fetches the file into a **temporary copy**, reads its
   text, makes the vectors and only then **switches** the file to the new
   text and vectors in one short step. Until that moment answers come
   from the version before. A read that fails changes nothing.
3. The temporary copy is the cache. It stays for 24 hours after its last
   use, so opening the file or asking about it right after is instant.
   Then it is deleted. It is in no backup and counts against no quota.
4. A copy is fetched only when the bytes are needed. A change that
   changed nothing costs nothing, and new vectors from the stored text (a
   new embedding model) need no copy at all.
5. Synaplan **follows the source** in three ways: the cloud tells it, it
   checks when someone opens a file, and it compares everything on a
   schedule. A file deleted in the cloud leaves the answers within a
   minute, and its temporary copy goes with it.
6. People see one state per file, in plain words and live: Reading,
   Searchable, Updating, Changed in Nextcloud, Waiting for Nextcloud,
   Couldn't be read. A cloud that is offline is one line, not a thousand
   errors.
7. The first five steps need nothing else from this plan and make today's
   cloud files better at once. Keeping no second copy comes last: it
   needs the file store of phase 1 and one addition to the cloud apps (a
   pickup by file id, row 9).

## 2. Words

| Word | Meaning |
| --- | --- |
| Cloud file | A file that came from a person's cloud and remembers it: `BSOURCE`, `BSOURCEINSTANCE`, `BSOURCEID` (row 9 #40). It is stored or linked |
| Linked file | A cloud file whose bytes Synaplan does not keep (`BSTORE = 'source'`) |
| Version | What the source calls the file's content: its etag, kept exactly as sent. `BSOURCEETAG` is the version Synaplan read last |
| Read | Fetch the bytes of one version, extract the text, make the vectors, switch. The first read and every later one are the same process |
| Landing | Bytes that arrived for a file and are not yet its content: pushed by the app or fetched by Synaplan |
| Switch | The one short step that replaces a file's text and vectors and records the version that was read |
| Re-embed | New vectors from the stored text, for a new embedding model or new chunking. It needs no bytes |
| Temporary copy | The bytes of one version of a linked file, held for a limited time. This is the cache |
| Node cache | The per-node cache of `02` §8 for objects of a remote store. A speed detail of a store; a temporary copy never lives only there |
| Full comparison | A scheduled check of every cloud file of one source against that source |

## 3. What is true today

Details and evidence: `01` §9.

- **A new version deletes the old one first** (F17). An overwrite removes
  the stored file, the vectors and the text before the new version is
  read; a re-vectorize removes the vectors before it embeds. While that
  runs the file is not in any answer, and when the read fails nothing is
  left.
- **A re-vectorize can hide a change** (F18). It embeds the stored text
  again and clears the "changed" mark, though the new version was never
  read.
- **A changed cloud file empties the Library** (F19). The list answers
  `vector_state: "stale"`, the page does not know that value, and no file
  is shown. Reproduced on the dev stack on 2026-12-22. This is a defect of
  today and gets its own fix, before this plan.
- **Reading happens inside the upload request** (F20). The app waits for
  extraction and embedding, nothing is retried, and nothing remembers a
  read that failed.
- **Nobody asks for "do not keep the file"** (F21). `retain_source`
  defaults to keeping, and none of the three apps sends it. Linking has
  to be decided in Synaplan.
- **Synaplan cannot ask a cloud app for one file** (F22). A pickup
  selects by folder, inside the person's read scope, at most 20 times an
  hour per person.
- **A "changed" event does not record the new version** (F23), so nothing
  can tell later which version is wanted.
- **The WebDAV client cannot follow a file** (F24). Its listing has no
  etag and no file id, and it reads a file into memory in one piece.
- What works and stays: the events `changed`, `moved`, `deleted` and
  `restored`, the 7-day restore window, the lock per file
  (`cloud-file-index:{id}`), the apps' states and the queue lane
  `async_extract`, which the worker reads by default and nothing uses.

## 4. What Synaplan keeps of a linked file

| Kept | Why |
| --- | --- |
| The row, name, size, type, owner, folder | The Library and every reference by file id |
| The text (`BFILETEXT`) | Answers, the text preview, citations, re-embedding without a fetch |
| The vectors | Search |
| The thumbnail | Lists and previews without a fetch |
| Where it lives: source, instance, remote id, path, the version read, when the source last confirmed it | Opening it there, following it, reading it again |

Not kept: the file. Its bytes are in Synaplan only as a temporary copy
while they are needed (§7).

What is kept is derived from the file and goes with it. When the source
says the file is deleted, the vectors and the temporary copy go at once;
the text and the thumbnail go after the 7-day restore window, as today.

## 5. The read

```text
 what starts a read                       one row per file in the ledger (BSTORAGE_READS)
 ──────────────────                       ───────────────────────────────────────────────
 added from the cloud (bytes pushed)  ─┐
 the cloud says "changed"             ─┤   queued ─► fetching ─► reading ─► embedding ─► switching ─► done
 a person opens it or asks again      ─┼─►   ▲          │           │           │             │
 the full comparison found a change   ─┤     │          ▼           ▼           ▼             ▼
 a better reader (read again)         ─┘     └── waiting: the source is away, next try at …   text and vectors
                                                 failed:  says why; the version before stays  replaced in one step

 short cuts, tried in this order
   1  the bytes came with the request              skip fetching
   2  a temporary copy of that version is ready    skip fetching
   3  the source answers "not changed"             done, nothing read
   4  same SHA-256 as the version read             done, nothing read
   5  same text as stored                          done, nothing embedded
   6  same chunk text, same model                  that chunk keeps its vector
```

### 5.1 Stages

| Stage | What happens | Fails with |
| --- | --- | --- |
| queued | The row waits for its turn. A change waits out the settle time first (§5.3) | — |
| fetching | The wanted version becomes a landing: pushed bytes are taken as they are; otherwise a pickup by id (cloud apps) or a GET (WebDAV). SHA-256 is computed on the way | the source is away, access is gone, not found, too large |
| reading | The text is extracted from the landing, the thumbnail and the media facts are made. The landing is pinned meanwhile | cannot be read (protected, broken, no text) |
| embedding | Every chunk gets its vector. Nothing is written to the vector storage yet | the model failed, the account's limit is reached |
| switching | Under the file's lock: vectors, text, version, checksum and size are replaced and the "changed" mark is cleared (§6) | — (it is repeated until it is through) |
| done | The landing becomes the stored file (a stored cloud file) or stays as the temporary copy (a linked file) | — |

Each stage can be repeated safely. A worker that dies leaves a row whose
lease runs out; the next one starts that stage again.

### 5.2 Rules

- **One read per file.** The ledger has one row per file. A second
  trigger does not start a second read: it raises the priority, names the
  newer version and, when a read is running, makes it run once more
  afterwards.
- **The ledger is the truth, the queue only wakes the worker.** A message
  on `async_extract` says "work is due". The worker then takes the best
  due row itself. A lost message delays a read by at most a minute (the
  tick, §5.5), and nothing is lost when Redis is emptied. An install that
  names its own queue lanes has to keep this one; `app:storage:check`
  says so.
- **Old stays until new is ready.** Nothing of the version before is
  touched before the switch.
- **All or nothing.** After a read, the file's bytes (where they are
  kept), text, vectors and version all belong to the same version: the
  new one, or the one before.
- **A local tool gets a local file** (`02` §2). The landing is a real
  file for the tools that need a path.

### 5.3 What starts a read, and how soon

| Trigger | Priority | Starts |
| --- | --- | --- |
| A person opens a file whose bytes are needed and not there (§9) | 0, a person waits | at once |
| A person adds up to 20 files, or presses **Read again** | 1, a person asked | at once |
| The cloud says "changed" and the file is kept up to date | 2, background | after the settle time: 60 s without a newer change (`STORAGE.READ_SETTLE_SECONDS`) |
| A person adds more than 20 files at once | 1 for the first 20, then 2 | at once, smallest file first |
| The full comparison found a change (§8) | 2 | at once |
| A better reader is installed (`app:storage:reads:again`) | 2 | at once, a few per source at a time |

The settle time exists because an editor saves many times in a minute.
Twenty change events for one file within a minute are one read of the
last version. A landing that is overtaken by a newer one is deleted
unread.

Between accounts the worker takes turns: among the due rows of the best
priority it takes the row of the account with the fewest reads running.
One account that adds 50,000 files does not hold up anyone else's.

### 5.4 Limits that protect the source

- At most 2 fetches at once per source (`STORAGE.READ_PER_SOURCE`).
- Pickups by id carry up to 50 files and 200 MB each (today's limits of a
  pickup), so many small files travel in one request.
- A file over the instance's upload limit, or over 100 MB from a cloud
  app, is not read. It says so (§11.3).

### 5.5 When a read cannot go on

| Why | State | Next try | After that |
| --- | --- | --- | --- |
| The source did not answer (timeout, 5xx, no answer to a pickup) | waiting | 1 min, 5 min, 30 min, 2 h, 6 h, then every 24 h | failed after 7 days |
| The model failed or is rate limited | waiting | 30 s, 2 min, 10 min, 1 h | failed |
| The account's limit is reached | waiting | when the limit allows again | — |
| Access is gone (401, 403, the person's link to the cloud ended) | failed | when the person reconnects or presses Read again | — |
| The file is not found at the source | waiting | the comparison of that file | two "not there" answers in a row are handled as "deleted" (§8.4) |
| The file cannot be read (protected, broken, no text, too large) | failed | when the source has a newer version, or on Read again | — |

**A source that is away is paused.** Three reads in a row that fail
because the source did not answer pause every read of that source. One
probe goes out every 5 minutes (15 and 60 minutes after an hour and a
day). When it is answered, the waiting reads start again, in order,
within the limits of §5.4. So 5,000 waiting files cost the source one
request every few minutes, and people see one line (§11.4).

The tick, `app:storage:tick`, runs every minute on the scheduler. It
wakes reads whose time has come, frees rows whose lease ran out, probes
paused sources, starts due comparisons and sweeps temporary copies. It is
the safety net, not the normal path.

## 6. The switch

Today a new version removes the old text and vectors first and writes the
new vectors window by window. The switch turns that around.

1. **Prepare.** All chunks and all vectors of the new version are made
   and held outside the vector storage: in memory up to a few thousand
   chunks, in a spool file beside the landing above that.
2. **Take the file's lock** (`cloud-file-index:{id}`, the lock a
   "deleted" event takes) and read the row again. Deleted at the source
   in the meantime: everything prepared is thrown away.
3. **Replace the vectors** with one call, `replaceFile()`:
   - MariaDB: delete and insert in one transaction, so a search sees the
     old rows until the commit;
   - Qdrant: write the new points over the old ones (the point id is
     `doc_{user}_{file}_{chunk}`), then delete the points beyond the new
     count. For a moment a search may meet chunks of both versions. It
     never meets none.
4. **Update the row** in one flush: text, version read, checksum, size,
   name, the "changed" mark cleared, state searchable.
5. **Tell the page** (§11.5) and release the lock.

The contract of `replaceFile()` is one sentence: a search finds the file
with the chunks of the version before, of the new version, or for a
moment of both, and never without chunks. The lock is held for the
replacement only, never for a fetch or an embedding, so a "deleted" event
never waits for a slow read.

Both vector backends get the call. A transaction that would be too large
for a Galera cluster is split by the step into windows that add the new
rows first and remove the old ones after (SL16.1).

## 7. Temporary copies

### 7.1 Life of a copy

| When | What happens |
| --- | --- |
| A read fetches a version, or the app pushes one | The bytes land in the default store under `linked-copies/{account shard}/{file id}-{random}.{extension}` with a row in `BSTORAGE_COPIES` |
| While a read or a download uses it | It is pinned: a hold on the row that the read or the download renews and that ends by itself |
| After its last use | It stays for the keep time: 24 hours (`STORAGE.COPY_KEEP_HOURS`; `0` deletes it as soon as nothing uses it) |
| A newer version was read | The copy of the version before goes as soon as it is not pinned |
| The source says deleted, access ended, the person removed the file or unlinked the cloud, the account is erased | Deleted at once, on every node |
| The room is full | The copies used longest ago go first (§7.2) |

### 7.2 Room

- All temporary copies together take at most 10 GB
  (`STORAGE.COPY_MAX_GB`). The check `app:storage:check` refuses a value
  under twice the largest file Synaplan reads.
- A new copy that does not fit removes the copies used longest ago that
  are not pinned. When everything is pinned, the read waits. It never
  fails for that reason and never goes over the room.
- A copy is in the default store, not on one node, so the worker that
  read the file and the web process that serves it see the same copy. A
  remote default store is read through the node cache like every object.

### 7.3 What a temporary copy never does

- **It never counts against a quota.** A linked file counts 0 bytes
  (§0 #19).
- **It is in no backup.** `linked-copies/` is excluded in
  `pre-backup.sh` and named in the docs for object stores, where a
  lifecycle rule on that prefix is the second net.
- **It is never the address of anything.** No URL, message or share names
  its key. The file's own key (`BFILEPATH`) stays the address, and a
  request for it is answered from the copy or from the source.
- **It is never the only thing between a person and their file.** The
  source has the file. Losing every temporary copy costs time, not data.

### 7.4 Keeping the ledger honest

- A row is removed only after the store confirmed the delete.
- The sweep also lists `linked-copies/` and deletes bytes older than a
  day that have no row.
- Erasure lists the account's shard under `linked-copies/` too (`02`
  §13).

## 8. Following the source

The owner's question was: the file can be deleted in Nextcloud and we do
not know. Three layers answer it, so that one missed signal is caught by
the next.

### 8.1 The cloud tells Synaplan (exists)

The Nextcloud and ownCloud.online apps send `changed`, `moved`,
`deleted` and `restored` from their listeners. The OpenCloud app finds
changes by comparing etags and sends `changed` and `deleted`. New: a
"changed" event records the announced version in the ledger (F23), a
"deleted" event also removes the temporary copy and ends a running read.

Events are the fast path and not the only one: an app that polls, a
listener that missed a change or a request that never arrived are caught
by §8.2 and §8.3.

### 8.2 Synaplan checks when someone opens a file

- A source Synaplan can ask (WebDAV): before a copy is served that was
  confirmed more than 5 minutes ago (`STORAGE.FRESH_SECONDS`), one cheap
  question for the version, with 2 seconds to answer. Same version: serve.
  Newer: fetch it, serve it, start a read. No answer: serve the copy and
  say from when it is (§11.3).
- A cloud app cannot be asked that way. There, a file that is marked
  changed is fetched new before it is served.

### 8.3 Synaplan compares everything

| Source | How | How often |
| --- | --- | --- |
| Cloud apps | Pickups by id in listing mode: the app answers id and version for each file, and "not there" for the rest. No bytes travel for what is unchanged | every 24 hours per person (`STORAGE.FULL_CHECK_HOURS`); the reconcile of watched folders stays as it is |
| WebDAV folders | A listing with etag and file id per folder | every hour (`STORAGE.POLL_MINUTES`), because there are no events |

A change found this way starts a read. A file that is gone is handled as
deleted. The source's row (`BSTORAGE_SOURCES`) records when the last
comparison ran and what it found: "Checked today 14:00: 12,431 files, 3
changed, 1 removed."

### 8.4 Deleted and restored

As today, with the copy included: vectors and temporary copy go at once
under the file's lock, the file leaves the Library, and the text and the
thumbnail stay for 7 days. Restored within that time, the file is
searchable again from its text, and the next comparison checks its
version.

A read that finds a file "not found" does not delete anything by itself.
It asks for a comparison of that file, and two "not there" answers in a
row count as deleted. A share that is briefly unreachable must not delete
a person's answers.

### 8.5 A source that stays away

Files stay searchable from what was read, and the Library says since when
the source is away. Nothing is deleted for that reason alone. After 30
days (`STORAGE.SOURCE_AWAY_DAYS`, §0 #32) the person and the
administrator are told once.

When a person unlinks a cloud, the question is asked there (§0 #33):
keep the files searchable (their text stays, the files themselves are
not kept) or remove them from Synaplan. Temporary copies go at once in
both cases.

## 9. Opening a linked file

```text
 Open or download
   │
   ├─ a temporary copy of the current version is ready ──► served at once (Range from the copy)
   │
   └─ no copy ──► one fetch, however many people ask (the ledger row is the single flight)
                    │
                    ├─ a source Synaplan can ask:  the stream goes to the person and into the copy together
                    └─ a cloud app:                "Getting the file from Nextcloud…", then the download starts
```

- **The text preview never waits.** It shows the stored text.
- **The page asks first.** The Library calls `POST
  /api/v1/files/{id}/open`. The answer is `ready` with the download
  address, or `fetching`; the page then shows the sentence and starts the
  download when the "ready" signal arrives (§11.5). No tab hangs.
- **A plain GET waits a little.** A direct request (an API client, an
  image in a message) waits up to 15 seconds (`STORAGE.OPEN_WAIT_SECONDS`)
  for the fetch that is running, then answers `503` with `Retry-After`
  and the sentence. The fetch goes on, so the next try is served.
- **A chat or a run that needs the file itself** (an image for a vision
  model, file work, a whole document) goes the same way with priority 0
  and shows the same sentence in the answer while it waits.
- **Open in Nextcloud** is always offered beside the download. It opens
  the file where it lives, in its current version, and needs nothing from
  Synaplan.
- **Listing never calls a source.** The Library, search results and
  pickers are built from the database only.

## 10. Which files are linked

- A cloud file is linked when its source can be read again by id (a cloud
  app that reports pickups by id; a WebDAV connection; a mail attachment
  whose mail Synaplan holds) **and** the instance says so:
  `STORAGE.CLOUD_FILES = link` (`CONFIG_STORAGE_CLOUD_FILES`). The code
  default is `copy`, today's behaviour (§0 #25).
- An upload that asks for it (`retain_source=0`) is linked under the same
  condition, whatever the setting.
- A source that cannot be read again is never linked. Its files stay
  stored. So there is no half-working mode: a linked file can always be
  opened, read again and used in a run.
- `retain_source=0` from a source without a reader keeps its meaning (the
  bytes are dropped after reading) and becomes honest: the file is "text
  only" (`BSTORE = 'none'`, §0 #37), and a download says so instead of
  "File not found on disk" (§11.3).
- A person's own choice per file ("Keep a copy", "Only keep a link")
  stays later (SL19).
- Existing stored cloud files become links by a command with a dry run
  (§0 #38), `app:storage:link-cloud-files`: a file whose stored version
  is the source's current version drops its bytes; one that differs is
  read first.

## 11. What people see

### 11.1 One state per file

The Library speaks the states the cloud apps already show (row 9's
`CloudFileState`), plus one for a source that is away.

| State | When | The pill says | Answers come from |
| --- | --- | --- | --- |
| adding | The first read runs or waits | Reading… | nothing yet |
| searchable | The version read is the current one | Searchable by AI | this version |
| updating | A newer version is being read or will be | Updating… | the version before |
| changed | A newer version exists and the file is not kept up to date | Changed in Nextcloud | the version before |
| waiting | The source is away; Synaplan tries again | Waiting for Nextcloud | the version before, when there is one |
| failed | The read was given up | Couldn't be read | the version before, when there is one |
| none | Not searchable (switched off, or never read) | Not searchable | — |

The apps keep their six states: `waiting` reaches them as `updating`.
The line under the pill says what the answers use, for example "Synaplan
answers from the version of 21 December, 14:02, until the new one is
read."

### 11.2 Actions on a cloud file

In `FileRowActions.vue` (U12), shown when the source can do them:

| Action | Does |
| --- | --- |
| Open in Nextcloud | Opens the file where it lives |
| Download | §9 |
| Read again | Starts a read of the current version with priority 1 |
| Remove from Synaplan | Removes text, vectors and copy. The confirmation says: "The file stays in your Nextcloud." |

### 11.3 Sentences (U8)

Drafts in English. The step that shows a sentence ships all five locales.
Each says what did not happen, what is still true and what comes next.

| Where | People see |
| --- | --- |
| Opening, the fetch runs | "Getting the file from Nextcloud…" |
| Opening, the source is away, a copy is there | "Synaplan could not reach cloud.example.com. This is the copy from today, 12:04." |
| Opening, the source is away, no copy | "Synaplan could not reach cloud.example.com, so the file could not be opened. Its text is still searchable." with **Try again** and **Open in Nextcloud** |
| A read waits for the source | "Synaplan could not reach cloud.example.com, so the new version was not read. It answers from the version of 21 December and tries again at 14:20." |
| Access is gone | "Synaplan may no longer read this file in Nextcloud. It still answers from the version of 21 December. Connect Nextcloud again, or remove the file from Synaplan." |
| The new version cannot be read | "Synaplan could not read the new version of offer.pdf because it is password-protected. It still answers from the version of 21 December." |
| Too large | "clip.mp4 is larger than 100 MB, so Synaplan did not read it. Nothing was changed." |
| A text-only file is downloaded | "Synaplan kept only the text of this file, as asked when it was added, so there is nothing to download." |
| Removed in the cloud, still named in a chat | "This file is no longer in your Nextcloud, so Synaplan stopped using it." |

### 11.4 Many files at once

- One line above the list while reads run: "Reading 2,000 files from
  Nextcloud: 340 are searchable, 2 need a look." "Need a look" filters
  the list to them.
- A file is searchable the moment its own read is through. Nobody waits
  for the last one. Small files go first, so most of a folder is ready in
  the first minutes.
- A paused source is one line, once: "cloud.example.com is not
  answering. Your files stay searchable as they are. Synaplan tries
  again at 14:20." No toast per file.

### 11.5 Live

- The backend publishes `file.state` on the person's channel
  (`user:{id}`, the pattern of `Realtime/Notifier/`) at every change of
  state and when a fetch is ready.
- The Library updates the row in place. Without the channel it asks the
  list again every 5 seconds while a visible row is adding, updating or
  waiting, and stops when none is.
- Each row keeps its place and its height while its state changes.

### 11.6 Where it came from, where it is kept

The details of a file answer both in one line (SL15): "Linked from
Nextcloud · not kept in Synaplan · Open in Nextcloud", "From Nextcloud ·
a copy is kept in Synaplan", or "Stored in Synaplan".

## 12. What administrators see

Admin → Storage → **Cloud files** (SL16.8; pattern `docs/UX_CONTRACT.md`
§4.5):

```text
Cloud files                                        [ Files | Cloud files | Vectors ]

  New cloud files are   ( ) copied to Synaplan   (•) linked     locked: CONFIG_STORAGE_CLOUD_FILES

  Sources
  cloud.example.com (Nextcloud)   Answering · 12,431 files · compared today 14:00 · 3 changed, 1 removed
  files.example.org (OpenCloud)   Not answering since 13:52 · 214 reads wait · next try 14:20   [ Try now ]

  Reads           12 running · 214 waiting · 3 failed          [ Show ] [ Read the failed ones again ]

  Temporary copies   1.8 GB of 10 GB · 412 files · kept 24 hours after their last use
```

Every setting is a `BCONFIG` row of the group `STORAGE` with its
variable, shown locked when pinned:

| Setting | Variable | Default |
| --- | --- | --- |
| New cloud files are copied or linked | `CONFIG_STORAGE_CLOUD_FILES` | `copy` |
| Cloud files are read by the worker | `FEATURE_STORAGE_WORKER_READS` | off until SL16.2's walk, then on |
| Keep time of a temporary copy, hours | `CONFIG_STORAGE_COPY_KEEP_HOURS` | `24` |
| Room for temporary copies, GB | `CONFIG_STORAGE_COPY_MAX_GB` | `10` |
| Settle time of a change, seconds | `CONFIG_STORAGE_READ_SETTLE_SECONDS` | `60` |
| Fetches at once per source | `CONFIG_STORAGE_READ_PER_SOURCE` | `2` |
| A confirmed version counts as current for, seconds | `CONFIG_STORAGE_FRESH_SECONDS` | `300` |
| Full comparison of a cloud app, hours | `CONFIG_STORAGE_FULL_CHECK_HOURS` | `24` |
| Comparison of a source without events, minutes | `CONFIG_STORAGE_POLL_MINUTES` | `60` |
| A direct request waits for a fetch, seconds | `CONFIG_STORAGE_OPEN_WAIT_SECONDS` | `15` |
| Tell people when a source is away for, days | `CONFIG_STORAGE_SOURCE_AWAY_DAYS` | `30` |

For an install that is configured only from the environment, every
number and every action is a command too: `app:storage:reads`
(`--waiting`, `--failed`, `--source=`), `app:storage:reads:again`,
`app:storage:sources` (`--probe=`), `app:storage:compare --source=`,
`app:storage:copies` (`--sweep`, `--purge --source=|--owner=`),
`app:storage:link-cloud-files [--dry-run]`.

## 13. Speed

Targets, measured in the step that builds the path and logged in STATUS
with the command. A target that is missed is a finding, not a number to
change.

| Path | Target |
| --- | --- |
| The app's upload request, worker reads on | answered within 1 s after the last byte arrived |
| Added from the cloud → searchable, a text or PDF of 1 MB | half of the files within 10 s, 95 of 100 within 30 s |
| "Changed" → answers use the new version, up to 10 MB | settle time + 60 s for 95 of 100 |
| A change that changed nothing | 0 embedding calls, 0 vector writes |
| The switch | no moment without chunks; under 2 s for 2,000 chunks |
| Open with a ready copy | first byte within 300 ms |
| Open without a copy, a source Synaplan can ask | first byte within 1.5 s |
| Open without a copy, a cloud app | the sentence within 400 ms, the file within 10 s for 95 of 100 files up to 10 MB |
| The Library list | no slower than today; no request to any source |
| 5,000 reads waiting for a source that is away | at most 1 request to it every 5 minutes |

What makes it fast: the upload request stops at "the bytes are safe"; a
person who waits goes first; small files go first; unchanged content is
recognised three times before a model is asked (version, checksum, text);
unchanged chunks keep their vectors; and a file that was just read opens
from its copy.

## 14. Data

Drafts for the schema ask (§0 #34). Raw, idempotent SQL, a primary key on
every table, no foreign keys, as in `02` §5.

```sql
-- SL16.2: what is being read
CREATE TABLE IF NOT EXISTS BSTORAGE_READS (
    BID BIGINT NOT NULL AUTO_INCREMENT,
    BFILEID BIGINT NOT NULL,
    BOWNERID BIGINT NOT NULL,
    BSOURCEKEY VARCHAR(96) NOT NULL,     -- platform:{instance} | connection:{id} | mail
    BTRIGGER VARCHAR(16) NOT NULL,       -- added | changed | open | person | compare | reader
    BPRIORITY TINYINT NOT NULL,          -- 0 a person waits · 1 a person asked · 2 background
    BWANTED VARCHAR(255) NULL,           -- the version to read; NULL: what the source has now
    BSTATE VARCHAR(16) NOT NULL,         -- queued | fetching | reading | embedding | switching | done | waiting | failed
    BREASON VARCHAR(32) NULL,            -- source_away | access_gone | not_found | too_large | unreadable | no_text | model | limit
    BATTEMPTS SMALLINT NOT NULL DEFAULT 0,
    BNOTBEFORE BIGINT NOT NULL,          -- settle time and next try
    BLEASEUNTIL BIGINT NULL,             -- the worker that runs it holds it until then
    BREADAT BIGINT NULL,                 -- when the version in BFILES.BSOURCEETAG was read
    BCREATED BIGINT NOT NULL,
    BUPDATED BIGINT NOT NULL,
    PRIMARY KEY (BID),
    UNIQUE KEY uniq_storage_read_file (BFILEID),
    KEY idx_storage_read_due (BSTATE, BPRIORITY, BNOTBEFORE),
    KEY idx_storage_read_source (BSOURCEKEY, BSTATE),
    KEY idx_storage_read_owner (BOWNERID, BSTATE)
);

-- SL16.2: bytes that landed; SL16.6 adds the keep time, the room and the sweep
CREATE TABLE IF NOT EXISTS BSTORAGE_COPIES (
    BID BIGINT NOT NULL AUTO_INCREMENT,
    BFILEID BIGINT NOT NULL,
    BOWNERID BIGINT NOT NULL,
    BVERSION VARCHAR(255) NOT NULL,      -- the source's version these bytes are
    BSTORE VARCHAR(32) NOT NULL,
    BKEY VARCHAR(255) NOT NULL,
    BSTATE VARCHAR(16) NOT NULL,         -- fetching | ready | gone
    BBYTES BIGINT NOT NULL DEFAULT 0,
    BSHA256 CHAR(64) NULL,
    BFETCHED BIGINT NULL,
    BCHECKED BIGINT NULL,                -- when the source last confirmed this version
    BUSED BIGINT NOT NULL,               -- last read or open: the clock of the keep time
    BPINNEDUNTIL BIGINT NULL,            -- a read or a download holds it until then
    BCREATED BIGINT NOT NULL,
    PRIMARY KEY (BID),
    UNIQUE KEY uniq_storage_copy (BFILEID, BVERSION),
    KEY idx_storage_copy_sweep (BSTATE, BUSED),
    KEY idx_storage_copy_owner (BOWNERID)
);

-- SL16.3: who Synaplan is talking to
CREATE TABLE IF NOT EXISTS BSTORAGE_SOURCES (
    BID BIGINT NOT NULL AUTO_INCREMENT,
    BSOURCEKEY VARCHAR(96) NOT NULL,     -- platform:{instance} | connection:{id}
    BOWNERID BIGINT NOT NULL,            -- whose files and whose access
    BSTATE VARCHAR(16) NOT NULL,         -- answering | paused | access_gone
    BFAILURES SMALLINT NOT NULL DEFAULT 0,
    BPAUSEDUNTIL BIGINT NULL,            -- the next probe
    BAWAYSINCE BIGINT NULL,
    BLASTANSWER BIGINT NULL,
    BCOMPARED BIGINT NULL,               -- the last full comparison
    BCOMPAREDFILES INT NOT NULL DEFAULT 0,
    BCOMPAREDCHANGED INT NOT NULL DEFAULT 0,
    BCOMPAREDREMOVED INT NOT NULL DEFAULT 0,
    BCREATED BIGINT NOT NULL,
    BUPDATED BIGINT NOT NULL,
    PRIMARY KEY (BID),
    UNIQUE KEY uniq_storage_source (BSOURCEKEY, BOWNERID),
    KEY idx_storage_source_state (BSTATE, BPAUSEDUNTIL)
);
```

- One row per file in `BSTORAGE_READS`: the read that is running, or the
  last one. Each finished or failed read also writes one audit line.
- A landing is a row in `BSTORAGE_COPIES` from SL16.2 on. For a stored
  cloud file the switch adopts it as the file's stored object
  (its key becomes `BFILEPATH`, the row goes, the object of the version
  before is deleted). For a linked file it stays as the temporary copy.
- A pause of a whole cloud is one update of every row with its
  `BSOURCEKEY`. "Access gone" is the one row of that person.
- `BSTORE` on `BFILES` (SL10's column) is brought forward by SL16.6's
  migration when SL10 has not landed. Both use the same `ADD COLUMN IF
  NOT EXISTS`.

## 15. Build order

Cards: [`03_steps.md`](./03_steps.md), phase 3.

| Step | What | Needs |
| --- | --- | --- |
| — | Fix F19 (the Library and a changed file) | nothing; its own pull request before this plan |
| SL16.1 | The switch: a file stays searchable while its new version is read | nothing |
| SL16.2 | Cloud files are read by the worker, one read per file | schema (Ask) |
| SL16.3 | Reads wait, try again and pause when a source is away | SL16.2; schema, a scheduler line (Ask) |
| SL16.4 | The Library shows what happens to a cloud file | SL16.2 |
| SL16.5 | Changes nobody announced are found | SL16.3; row 9 for pickups by id |
| SL16.6 | Temporary copies with a keep time and a room | SL16.2, SL2; schema (Ask) |
| SL16.7 | Linked files are read from their source | SL16.6; every reader of bytes behind the file store (SL3, SL5, SL6); row 9 (§0 #18) |
| SL16.8 | Cloud files on the storage page | SL16.3; SL16.6 for the copies block |

SL16.1 to SL16.5 change how every cloud file is read, stored or linked,
and need no step of phases 1 and 2. They can start now. SL16.6 and SL16.7
are what removes the second copy.

## 16. Asked of row 9

Row 9 owns the apps' protocol (`00` rule "Row 9 has the right of way").
These are additive and best decided before CF5.10 freezes contract v1.

1. **A pickup by file ids** (`file_ids`, up to 50), allowed for ids the
   person already made searchable from that instance; the app still
   checks that the person may read each one. In listing mode it answers
   id and version per file and "not there" for the rest (§8.3).
2. **Its own hourly limit** for these pickups. Today's 20 per person and
   hour are for folder reads in runs.
3. **A capability** the app reports when it can do 1, so Synaplan links
   only where it can read again (§10), and one when it follows the
   file's state after an upload instead of waiting for the final answer
   (SL16.2).
4. **The address of a file in the cloud** for "Open in Nextcloud": sent
   with the upload, or a pattern per instance.
5. The three apps implement 1. Each has the folder pickup (`PickupJob`
   in the Nextcloud and ownCloud.online apps, `pickup.go` in the
   OpenCloud app); the id selector reuses its upload path.

## 17. What this does not do

- No two-way sync. Synaplan never writes to a source (`02` §2).
- No copy of a linked file that outlives its keep time, in any store,
  cache or backup.
- No reading of a version nobody needs: a file that is not kept up to
  date is read again only when a person asks.
- No per-file choice between copy and link in v1 (SL19).
- No new state in the apps' contract.
