# Unified storage layer: keep, link and move files in one way

**Status:** 2026-12-13, revised 2026-12-22 for cloud files
([`04_cloud_file_reads.md`](./04_cloud_file_reads.md)) and for
connecting and browsing a person's storage
([`05_connect_and_browse.md`](./05_connect_and_browse.md)). Plan only. §0 is
open. Nothing is built.
**Owner:** product owner.
**Roadmap:** row 57. Steps `SL0`–`SL20` (SL16 in eight parts,
`SL16.1`–`SL16.8`; SL20 in six, `SL20.1`–`SL20.6`), journeys
`J-SL-1`–`J-SL-16`, gates `SG1`–`SG25`.
**Binding:** root [`AGENTS.md`](../../../AGENTS.md) ("Configured from the
environment", "Do not silence a red check", "Ask first"),
[`docs/UX_CONTRACT.md`](../../../docs/UX_CONTRACT.md), and row 9
[`20261013-cloud-file-sharing`](../2026-archive/20261013-cloud-file-sharing/00_master_plan.md),
whose §3 rows 27, 29, 30, 40 and 44 (files not paths, pickups, read
scope, files that remember their cloud, contract v1) bind every step that
reads from a linked cloud.
**Code map taken on:** `main` @ `9df0c351b` (2026-12-13) and
`metadist/synaplan-charts` @ `c195f09eb` (2026-12-10); the cloud file
reads on `main` @ `6c67d0cc3` (2026-12-22); connections, the Library
and Preferences on `main` @ `5a439778f` (2026-12-22).

## Goal

Asked on 2026-12-13 by the owner, in short:

1. Synaplan hosts the files. When it vectorizes them, the vectors refer
   to where the file is stored.
2. Files come in from OpenCloud and Nextcloud, and today each cloud needs
   its own decision about what Synaplan can support.
3. Wanted: one storage layer that can be local or a cloud somewhere, with
   references to files kept in that layer. An abstraction over where
   files are, to manage all files in one way.
4. Above all for files hosted locally: move them somewhere else and have
   the vector references follow on their own.

What the code says about point 4 ([`01_findings.md`](./01_findings.md)
§2): the vectors do not refer to a place. Every chunk, Qdrant point and
search document refers to the file id. The place is the relative path in
`BFILES.BFILEPATH`, and that path is also the file's public address,
stored in messages, widget pages and links already sent. So the plan
keeps both the id and the path for life and records separately which
storage location holds the bytes. Moving a file then changes that one
record after a verified copy, and no vector is written.

Asked on 2026-12-22 by the owner, after the question how a file in a
connected Nextcloud or OpenCloud can stay there without a second copy:

5. Synaplan needs a cache to read such a file. The file is copied over
   when it is embedded and when it is embedded again.
6. That needs a good and solid process: clear, fast, with the best UX.
   And Synaplan has to notice when the file changes or is deleted in the
   cloud.

Asked on 2026-12-22 by the owner, the same day:

7. Each person can connect their own storage on a page of its own,
   reachable from the preferences and from the Library's folders:
   "Connect your storage".
8. Synaplan lists the files of the cloud and adds chosen ones straight
   into a knowledge folder. The UX is tricky and needs detailed
   descriptions and well designed flows.

**The concept in five sentences.** Every byte Synaplan keeps goes
through one file store and lives in a storage location the administrator
declares: a local directory, an S3-compatible bucket or, later, a WebDAV
folder. A file keeps its key and its id for life, so moving it to another
location changes one column after a verified copy and nothing else: no
link, chat, share or vector notices. A file from a person's cloud is read
by one process that fetches it into a temporary copy, reads it, and
switches the file to its new text and vectors in one step, so answers
never have a gap and a failed read changes nothing. Such a file can be
kept as a link only: its text and vectors stay in Synaplan, the temporary
copy is deleted a day after its last use, and Synaplan follows the file
in its cloud. A person connects their own storage on one page, browses
it in one dialog from the Library, and what they choose there is read by
that same process.

## Start here

1. [`01_findings.md`](./01_findings.md) — where the bytes are, how a file
   is referenced, every way in and out, who touches the directory, how
   a cloud file is read again, how a storage is connected, the findings
   F1–F33.
2. [`02_design.md`](./02_design.md) — words, interfaces, schema, writing,
   reading, moves, linked files, capabilities, configuration, security.
3. [`04_cloud_file_reads.md`](./04_cloud_file_reads.md) — how a cloud
   file is read and read again: one process, the switch, temporary
   copies, following the source, what people and administrators see.
4. [`05_connect_and_browse.md`](./05_connect_and_browse.md) — how a
   person connects a storage, browses it and adds files: the storage
   page, the storage browser, the check before a large add, keeping a
   folder up to date. Every screen is drawn there.
5. [`03_steps.md`](./03_steps.md) — one card per step.
6. [`STATUS.md`](./STATUS.md) — the step log and the commands behind every
   number.

## Rules for implementation

- **Keys never change.** A move changes where the bytes are, never the
  key, the file id or a URL (SG2).
- **Storage work writes no vector.** No step writes `BRAG` or Qdrant to
  follow bytes (SG3).
- **Phase 1 changes no behaviour.** The local adapter does what the code
  does today; SL2–SL7 are refactors with the suite green and unchanged,
  and SL8 changes where a plugin install is recorded, not what it does
  (SG1).
- **One door.** After SL9 no class outside `App\Service\Storage\` builds a
  path under the upload directory. The ledger only shrinks.
- **Replace, do not add.** A class frozen by the size ratchet swaps its
  `string $uploadDir` for the store (F14).
- **Sources are read only.** The storage layer never writes, moves or
  deletes a file in a person's cloud.
- **Old stays until new is ready.** A file's text and vectors are
  replaced in one step, after the new version is read completely. A read
  that fails changes nothing (SG12, SG13).
- **One read per file, and the ledger is the truth.** The queue only
  wakes the worker; a lost message or an emptied Redis loses no read.
- **A temporary copy has an end.** It is deleted after its keep time and
  at once when the source says the file is gone. It is in no backup, no
  quota and no URL (SG15).
- **Listing never calls a source.** The Library, search and the pickers
  of Synaplan's own files are built from the database. The one
  exception is the storage browser, which asks the cloud for the one
  folder a person is looking at (`05` §6).
- **Nothing is read that was not chosen.** A storage is listed only
  while its owner browses it and only with their read permission. What
  is not added is forgotten (SG20).
- **One dialog for every cloud.** A new kind of storage is a browser
  and a reader with capabilities, never a second dialog (U12).
- **No half-working link.** A file is linked only when its source can be
  read again by id.
- **Environment first.** Every store and setting can be set from the
  environment; secrets come only from there and never reach `BCONFIG`, a
  log, a fixture or an answer.
- **Ask first** for the schema (SL10, SL13, SL16.2, SL16.3, SL16.6,
  SL20.3), the
  S3 client (SL12), the MinIO job in CI (SL12), the scheduler line
  (SL16.3) and the rule in `AGENTS.md` (SL9).
- **The cloud apps' protocols** came from row 9, which was archived on
  2026-12-30. This plan decides changes to them and freezes contract v1
  (row 9's step CF5.10) once its own additions are in.
- **One step, one branch, one pull request**, per the loop in `AGENTS.md`.

## 0. Decisions

`Yes — owner, date` is decided. `☐` waits for the owner. `☐ Ask` is one of
the "Ask first" classes of `AGENTS.md`.

| # | Decision | Default | Agree? |
| --- | --- | --- | --- |
| 1 | **Place in the order.** | SL0–SL1 now (read only). SL2–SL9 beside row 22's soak: both make web and worker processes interchangeable. Phase 2 when an install needs a second location. Phase 3 with row 9 (#18) | ☐ |
| 2 | **The key stays the address.** Today's relative path (`{last2}/{prev3}/{account}/{yyyy}/{mm}/{name}_{time}_{random}.{ext}`, plus `og/…` and `widget-icons/…`) is the key of every object for its life | Yes. URLs, ownership by prefix and the anonymous-media rule keep working unchanged | ☐ |
| 3 | **Vectors keep the file id as their only reference.** No location in a chunk, a point id or a search document | Yes. `Version20261207180000` shows why: Qdrant point ids embed the file id and cannot be re-keyed in place | ☐ |
| 4 | **Our own adapter interface**, kinds `local` (any mounted directory), `s3` (S3-compatible API) and later `webdav` | Yes. The interface is ours, so the SSRF guard, the egress policy and the file lock stay ours | ☐ |
| 5 | **S3 client.** | `async-aws/s3`: small, on Symfony's HTTP client, streaming and multipart. Alternatives: `league/flysystem` v3 with its async-aws adapter; `aws/aws-sdk-php` (63 MB; it came in with `league/flysystem-aws-s3-v3`, which nothing used and [#1815](https://github.com/metadist/synaplan/pull/1815) removed) | ☐ Ask |
| 6 | **Schema:** `BFILES.BSTORE`, `BFILES.BSHA256`, an index on `BFILEPATH`, tables `BSTORAGE_OBJECTS`, `BSTORAGE_MOVES`, `BSTORAGE_MOVE_ITEMS` (`02` §5) | Raw, idempotent SQL; `BSTORE` defaults to `local`, so no backfill | ☐ Ask |
| 7 | **Stores are declared in the environment** (`STORAGE_<SLUG>_*`); `local` always exists and is today's directory. The admin page shows and tests them and edits only the choices without secrets (default, read-only, grace, concurrency), each pinnable with `CONFIG_STORAGE_*` | Yes. Secrets only from the environment | ☐ |
| 8 | **Serving from object storage** | Through Synaplan: the same URL, access check and headers, Range passed through. A redirect to a 5-minute signed URL is a per-store opt-in for media (`STORAGE_<SLUG>_SIGNED_MEDIA`) | ☐ |
| 9 | **What travels with a file** | Thumbnails move with their file; export caches are dropped and made again when opened; chat previews are made again when missing | ☐ |
| 10 | **Objects without a file row** | Widget icons and chat previews get a `BSTORAGE_OBJECTS` row. Message media named only by `BMESSAGES.BFILEPATH` get a file row from `app:files:backfill-media`, extended to every such path. Alternative: file rows for widget icons too | ☐ |
| 11 | **Grace before the old copy is deleted** | 7 days (`CONFIG_STORAGE_MOVE_GRACE_DAYS`), the span of row 9's restore window. Within it "Move back" switches without copying | ☐ |
| 12 | **Who moves files** | Administrators: a whole location, one account, one knowledge folder, or files created before a date. People never pick a location in v1 | ☐ |
| 13 | **Verification before the switch** | Size and SHA-256. A store without a checksum of its own is read back once | ☐ |
| 14 | **Checksums** | Every new object gets its SHA-256 while it is written; old rows get theirs from the audit or a move. No deduplication | ☐ |
| 15 | **Plugin installs leave the upload directory** (F8, F9) | An install is a row in the plugin's `BCONFIG` group beside its `enabled` row (no schema change); code is served from the central plugin directory; no per-account links. Read rows 43 and 18 first | ☐ |
| 16 | **Meeting transcripts** (`var/meeting-notes`, F10) | Become objects in the store under the account's prefix, with a one-time import | ☐ |
| 17 | **Linked files.** A cloud file can be kept as a link (`BSTORE = 'source'`): Synaplan keeps text, vectors, thumbnail and reference, fetches the bytes into a temporary copy when it needs them and deletes that copy after its keep time (`04` §4, §7). Revised 2026-12-22: the temporary copy in the default store replaces the read-through cache per node, and #25 says which files are linked | Yes | ☐ |
| 18 | **A pickup by file ids** for reading a cloud file again and for comparing, its own hourly limit, a capability the app reports, and the address of a file in its cloud (`04` §16) | Ask row 9 to add them before CF5.10 freezes contract v1; after the freeze they are additive changes with a dated decision in row 9's STATUS. The three apps implement the id selector | ☐ row 9 |
| 19 | **Quota of a linked file** | 0 bytes: Synaplan keeps no copy. Today such a file counts its full size | ☐ |
| 20 | **"Only keep a link" as a person's choice** (the cloud apps' dialog, Keep-searchable watches) | Later (SL19). v1 links by the instance's setting (#25) | ☐ |
| 21 | **WebDAV as a storage location** (Synaplan's own files in an organisation's Nextcloud or OpenCloud folder) | Phase 4, after S3 | ☐ |
| 22 | **CI for the S3 adapter** | Unit tests against an in-process fake; one integration job against MinIO in the test compose | ☐ Ask |
| 23 | **A rule in `AGENTS.md`** after SL9: "Bytes go through `FileStore`; no class outside `App\Service\Storage\` builds a path under the upload directory" | Yes | ☐ |
| 24 | **Encryption at rest** | The location's own (disk encryption, S3 server-side encryption). No encryption by Synaplan in v1 | ☐ |
| 25 | **Which cloud files are linked** (F21: no app asks for it today) | One instance setting, `STORAGE.CLOUD_FILES`: `copy` (today) or `link`, pinnable with `CONFIG_STORAGE_CLOUD_FILES`. `link` applies only to a source that can be read again by id (a cloud app that reports pickups by id, a WebDAV connection, a mail attachment); every other file stays stored. The code default is `copy`; `web.synaplan.com` gets `link` after SL16.7's walk, and the default changes by a dated decision. Alternative: link at once for apps that cannot fetch by id yet, with "Open in Nextcloud" as the only way to the file | ☐ |
| 26 | **Old stays until new is ready** (F17, F18), for every file, stored or linked | Yes. Text and vectors are replaced in one step after the new version is read. An overwrite whose new version cannot be read keeps the version before and says so, instead of leaving the file without text and vectors | ☐ |
| 27 | **Cloud files are read by the worker** (F20) | Yes, behind `FEATURE_STORAGE_WORKER_READS` (off until SL16.2's walk). The upload answers when the bytes are safe, with the state "adding" or "updating". An app that waits for the final answer keeps getting it until it reports that it follows the state (#18) | ☐ |
| 28 | **Keep time of a temporary copy** | 24 hours after its last use (`CONFIG_STORAGE_COPY_KEEP_HOURS`). `0` deletes it as soon as nothing uses it, for installs that want no copy at rest | ☐ |
| 29 | **Room for temporary copies** | 10 GB for all together (`CONFIG_STORAGE_COPY_MAX_GB`); the copies used longest ago go first; a read waits instead of going over | ☐ |
| 30 | **Where temporary copies live** | In the default store under the prefix `linked-copies/`, shared by web and worker, excluded from the backup, counted in no quota, named in no URL. Not per node | ☐ |
| 31 | **Defaults of the read** | A change settles for 60 s before it is read; 2 fetches at once per source; a source is paused after 3 reads in a row that it did not answer; a cloud app is compared every 24 hours, a source without events every hour. Each is a `CONFIG_STORAGE_*` setting (`04` §12) | ☐ |
| 32 | **A source that stays away** | Its files stay searchable from what was read, and the Library says since when. Nothing is deleted for that reason. After 30 days the person and the administrator are told once. Alternative: such files leave the answers after N days | ☐ |
| 33 | **A person unlinks a cloud** | The dialog asks: keep the files searchable (their text stays, the files are not kept) or remove them from Synaplan. Temporary copies go at once in both cases. Row 9 owns the dialog | ☐ row 9 |
| 34 | **Schema for reads:** tables `BSTORAGE_READS`, `BSTORAGE_COPIES`, `BSTORAGE_SOURCES` (`04` §14); `BFILES.BSTORE` brought forward when SL10 has not landed | Raw, idempotent SQL; no backfill | ☐ Ask |
| 35 | **A scheduler line:** `app:storage:tick` every minute in `_docker/backend/lib/container-runtime.sh` | Yes. It is the safety net of the reads, the sweep of temporary copies and the start of comparisons. The queue lane `async_extract` exists and the worker reads it by default (`SYNAPLAN_WORKER_TRANSPORTS`), so the worker needs no change. An install that names its own lanes (`worker.transports` in the chart) has to keep this one, and `app:storage:check` says so | ☐ Ask |
| 36 | **Order of the cloud file steps** | F19's fix first, as its own pull request. Then SL16.1–SL16.5 now: they need no step of phases 1 and 2 and make today's stored cloud files better. SL16.6 and SL16.7 (no second copy) after the readers of bytes are behind the file store and row 9 answered #18 | ☐ |
| 37 | **A file kept as text only.** `retain_source=0` from a source that cannot be read again drops the bytes, as today (F5) | It gets its own placement, `BSTORE = 'none'`, and one honest sentence instead of "File not found on disk" | ☐ |
| 38 | **Existing stored cloud files** | Become links by a command with a dry run, per instance, after #25 is `link`: bytes are dropped only when the stored version is the source's current version; a file that differs is read first | ☐ |
| 39 | **Where a person connects a storage** | One page, Preferences → Storage (`/settings/storage`). The Library's button and the Apps pages lead to it; the Apps pages show the same connections with the same row (`05` §5). Alternative: keep it under Apps only and link there from the Library | ☐ |
| 40 | **The words.** "Connect your storage" and "Add from your storage" in the Library, "Storage" as the section in Preferences. The Library's card "Storage quota" keeps meaning the space in Synaplan, and the two never share a sentence (`05` §2) | Yes. Alternative: "cloud" in place of "storage" in people's copy, which leaves "storage" to the quota | ☐ |
| 41 | **Reading is asked for.** A connection gets a read permission of its own ("read the files you choose"). A connection that exists is asked once, on the storage page or at the first "Add from your storage", and is never widened silently (F28) | Yes | ☐ |
| 42 | **Which storages, in which order** | WebDAV first (Nextcloud, OpenCloud, ownCloud, any WebDAV server), then Dropbox. OneDrive, SharePoint and Google Drive come with row 40's phase A (KC2, KC6a) on the same browser. A linked cloud app is listed on the page and browsed later, through a pickup | ☐ |
| 43 | **Dropbox may read.** The sign-in also asks for `files.metadata.read` and `files.content.read`; the operator enables both in the Dropbox app, each person signs in again, and the Apps page's sentence "Synaplan does not browse your other files" changes to what is true (`05` §10) | Yes, with SL20.6 | ☐ |
| 44 | **A file from a connection names it.** New source values `webdav` and `dropbox`; the connection in `BSOURCEINSTANCE`; the id or path and the version as cloud files keep them today. No new column on `BFILES` | Yes | ☐ |
| 45 | **Schema for adds:** the table `BSTORAGE_ADDS` and `BSTORAGE_READS.BADDID` (`05` §13) | Raw, idempotent SQL; no backfill | ☐ Ask |
| 46 | **Keep up to date on a connection** is row 9's Keep-searchable watch with a connection in place of a linked app (CF6.1), on `BCLOUDWATCHES.BCONNECTIONID` and within the 20 watches a person has. It is built here, on the comparison of SL16.5, once | Yes. Row 9's STATUS gets the dated line | ☐ row 9 |
| 47 | **Limits of an add** | 2,000 files in one add and in one kept folder, 10 levels of subfolders, a check first for any folder or more than 50 files, 120 listings per person and minute. Each is a `CONFIG_STORAGE_*` setting (`05` §11) | ☐ |
| 48 | **No mirror of the folder tree.** One add goes into one Synaplan folder; a file's name carries its path inside the chosen folder | Yes. Alternative: one Synaplan folder per cloud subfolder | ☐ |
| 49 | **The default of "Keep up to date"** | On when a folder is chosen, off when only files are. Always said with its interval ("checked every hour") | ☐ |
| 50 | **The switch** `STORAGE.BROWSE` (`FEATURE_STORAGE_BROWSE`), off until SL20.4's walk, with a member probe | Yes. Off hides the page, the button, the dialog and the routes | ☐ |
| 51 | **A failed first test saves nothing** (F33), and the WebDAV address is built on the server | Yes, with SL20.2 | ☐ |
| 52 | **The Library's strip** that links to the cloud apps on GitHub goes when the button "Add from your storage" is there (F30). The apps stay on the Apps page | Yes | ☐ |
| 53 | **Order.** SL20.1 and SL20.2 can start now. SL20.3 and SL20.4 follow SL16.1, SL16.2 and SL16.4; SL20.5 follows SL16.5. Until SL16.7 an added file is a stored copy | Yes. Alternative: a first version on today's upload path, which would be a third way in and is thrown away afterwards | ☐ |

## 1. What is true today

Details, numbers and file references: [`01_findings.md`](./01_findings.md).

- One directory, `backend/var/uploads`, holds every byte. Web, worker and
  scheduler share it; three web nodes share it over NFS; the Helm chart
  asks for a `ReadWriteMany` volume.
- Every reference to a file is its id: vectors (`BRAG.BMID`, Qdrant point
  ids), the Ctrl+K index, attachments, links, projects, revisions and row
  9's ledgers. Nothing refers to a location.
- The location is the relative path in `BFILEPATH`, which is also the
  public address `/api/v1/files/uploads/{path}`, an ownership check and
  a capability. It is stored in messages and on other websites.
- There is no storage layer. 74 classes hold the directory as a string
  and build paths themselves; 8 controllers stream from disk; providers
  write into it.
- Every import from a cloud ends as a local copy. `retain_source=0` drops
  the bytes and leaves a path to nothing, so a download answers "File not
  found on disk". No cloud app sends it.
- A cloud file is read inside the upload request. A new version removes
  the old text and vectors before it is read, so the file drops out of
  the answers meanwhile and has nothing left when the read fails. Nothing
  is retried, and a cloud app cannot be asked for one file.
- A cloud file that changed at its source empties the Library list for
  its owner (F19, reproduced on 2026-12-22). It is fixed on its own,
  before this plan.
- No checksums and no audit. Plugin links in the tree block the self-host
  backup (by reading); meeting transcripts are kept in a directory that no
  compose file mounts.
- A person can connect a WebDAV folder, a Dropbox or a Microsoft 365
  account, as a place to save results. Nothing lists a connected
  storage, no sign-in may read files, and the way to connect is under
  Apps, far from the Library (F26–F33).
- Vector storage already has the shape files lack: interface, facade,
  provider from the environment, a copy per file, an admin page.

## 2. Target shape

```text
               people and tools: Library · chat · file work · WOPI · widgets · apps
                                          │
                        ┌─────────────────┴───────────────────┐
                        │ FileStore · ObjectStore             │   one door to bytes
                        │ put · open · materialize · respond  │
                        └──────┬───────────────────────┬──────┘
                    placement: BSTORE + key        BSTORE = 'source'
                               │                       │
         ┌─────────────────────┼──────────────┐        ▼
         ▼                     ▼              ▼    SourceReader ─► temporary copy (kept 24 h)
  local directory        S3-compatible     WebDAV   linked Nextcloud, OpenCloud,
  (disk, NAS, NFS, EFS)  bucket            folder   ownCloud.online (pickup by id),
  "local", "disk2"       "archive"         (later)  WebDAV folder, mail attachment
         ▲                     ▲
         └─────── move ────────┘   copy → verify → switch one column → 7-day grace → delete old

  a move never touches: BID · BFILEPATH · URLs · BRAG · Qdrant · search index · messages · shares

  a cloud file, stored or linked, is read by one process:
  added · changed · asked ─► fetch ─► read ─► embed ─► switch text and vectors in one step
  the cloud tells Synaplan · Synaplan checks on open · Synaplan compares everything on a schedule

  a person's own storage:
  Preferences → Storage ─► connect ─► storage browser (one folder, live) ─► check ─► add ─► the read above
```

What changes, in words:

1. **One door to bytes.** Upload, generation, extraction, serving,
   attachments, file work, WOPI, copies out and erasure all go through
   the file store. The directory string disappears from 74 classes.
2. **A file knows its location.** `BFILES.BSTORE` names the location;
   `BFILES.BSHA256` proves the bytes. The key stays the path it is today.
3. **Locations come from the environment.** A second local directory or an
   S3-compatible bucket is a few variables; the admin page tests them and
   picks where new files go.
4. **Moves are verified and reversible.** Copy, check size and checksum,
   switch one column, keep the old copy for 7 days, then delete it. "Move
   back" within the grace copies nothing. Vectors are never written.
5. **Linked files are first-class.** A cloud file can be kept as text,
   vectors and a reference. When its bytes are needed they are fetched
   into a temporary copy that is deleted a day after its last use:
   download, chat, file work and reading again all work.
6. **One read for every cloud file.** The first read, a read after a
   change and a read someone asked for are one process on the worker. It
   keeps the version before until the new one is complete, tries again
   when a source is away, and tells the Library what it is doing
   ([`04_cloud_file_reads.md`](./04_cloud_file_reads.md)).
7. **A person's storage is connected in one place and browsed in one
   dialog.** Preferences → Storage lists what is connected and what is
   kept up to date. "Add from your storage" in the Library lists one
   folder at a time, checks a large choice first and hands every file
   to the read process
   ([`05_connect_and_browse.md`](./05_connect_and_browse.md)).
8. **Capabilities, not product names.** Each location and each source says
   what it can do (read, write, range, version, checksum, signed URLs). A
   feature asks for a capability, so a new cloud gets every feature its
   capabilities allow, without a decision per product.

## 3. Journeys

Walked in the browser on the running stack with a seeded account when the
step that touches them lands, and logged in `STATUS.md`.

| # | Journey | Expected |
| --- | --- | --- |
| J-SL-1 | An administrator declares an S3 location "Archive" in the environment, opens Admin → Storage and presses Test | "Synaplan wrote, read and deleted a test file in Archive in 0.4 s." Archive shows Ready, 0 files |
| J-SL-2 | The administrator makes Archive the place for new files; a person uploads a PDF and asks about it | The answer cites the PDF; its details say "Stored in Synaplan"; the Storage page counts 1 file in Archive |
| J-SL-3 | The administrator moves everything from Local disk to Archive: check first, start, pause, resume | The check names files and size and says thumbnails move with them. During the move a person keeps chatting about her files, a shared chat's image and a widget icon on a website keep loading, and a knowledge question gets the same sources as before. The end: "1,204 moved, 0 failed. The copies on Local disk are deleted on 20 December." |
| J-SL-4 | Within the grace the administrator presses Move back | Files are served from Local disk again at once; nothing is copied; the result names the count |
| J-SL-5 | A person opens a file linked from Nextcloud whose temporary copy is gone, downloads it and uses it in file work; then Nextcloud is offline and she opens it again, first within the keep time, then a day later | "Getting the file from Nextcloud…", then the download starts and the run reads it. Offline with a copy: "Synaplan could not reach cloud.example.com. This is the copy from today, 12:04." Offline without one: "Synaplan could not reach cloud.example.com, so the file could not be opened. Its text is still searchable." with Try again and Open in Nextcloud |
| J-SL-6 | An administrator deletes an account whose files are in two locations | The files are gone from both; the audit finds none of the account's keys, and none under `linked-copies/` |
| J-SL-7 | A person makes a Nextcloud folder with 200 files searchable while the instance links cloud files | One line counts up: "Reading 200 files from Nextcloud: 37 are searchable". Files turn Searchable one by one without a reload, small ones first, and she can ask about the first while the rest are read. Her storage use does not grow. A day later Admin → Storage shows no temporary copy of hers |
| J-SL-8 | She edits one of the files in Nextcloud and saves five times in a minute, asking the same question before, during and after | The file says Updating…. The answer during the read cites the version before; a minute after the last save it cites the new one. No answer is without the file, and the file was read once, not five times |
| J-SL-9 | She deletes a file in Nextcloud, then restores it from the Nextcloud trash the next day | Within a minute the file is gone from the Library and from answers, and its temporary copy is deleted. After the restore it is searchable again |
| J-SL-10 | Nextcloud is offline for an hour while 50 of her files changed | One line: "cloud.example.com is not answering. Your files stay searchable as they are. Synaplan tries again at 14:20." No toast per file. When it answers again the 50 files are read without anyone doing anything, and the line goes |
| J-SL-11 | A person with no storage opens the Library, presses **Connect your storage**, connects her Nextcloud with an app password and leaves "read the files you choose" ticked | The storage page shows one tile per kind she can connect, the form tests before it saves, and she is back in the Library with the storage browser open on her Nextcloud. Preferences → Storage shows the same connection; so does Apps |
| J-SL-12 | In the browser she opens Projects › Specs, ticks three files and presses **Add 3 files** into the Synaplan folder Specs | The dialog closes; three rows say "Reading…" and turn "Searchable by AI" without a reload; a question cites one of them. Opening the browser again shows the three with their state where the checkbox was |
| J-SL-13 | She ticks the folder Final with 431 files in subfolders and presses **Check and add** | The check counts as it goes and can be stopped. The summary names 431 files and 1.8 GB, 38 already in Synaplan, 12 that cannot be read with the reason, and the time it takes. After **Add** one line counts up, she closes the tab, and the add goes on |
| J-SL-14 | She leaves "Keep up to date" on for Final. In Nextcloud she adds a file, changes one and deletes one | Within the hour, or at once with **Check now**: the new file is in Specs, the changed one says "Updating…" and answers from the new version afterwards, the deleted one is gone from the Library and the answers. The storage page lists the kept folder with its last check |
| J-SL-15 | A person whose connection was made to save results presses **Add from your storage** | One confirm asks for the read permission in two sentences. Nothing of her storage is listed before she says yes. Cancel changes nothing |
| J-SL-16 | Her app password is revoked in Nextcloud, then she opens the browser; later she disconnects the storage and chooses "Keep them searchable" | "Synaplan can no longer sign in to this Nextcloud." with **Sign in again**; her files stay searchable meanwhile, and after signing in the browser is where it was. After the disconnect the kept folder has ended, the files answer as before, and nothing was deleted in Nextcloud |

J-SL-3 and J-SL-4 are also walked from the command line
(`app:storage:move`), the way an install configured only from the
environment runs them.

## 4. What we do not rebuild

- **The key scheme, the routes and the access checks.** They stay; the
  store sits behind them.
- **The vector layer.** MariaDB `VECTOR`, Qdrant, the facade and the
  re-vectorize runs stay as they are.
- **Row 9's protocols.** Pickups, copies, watches and source events stay
  the way the apps talk to Synaplan; reads use a pickup, and the apps'
  six file states stay as they are.
- **The lock per cloud file** (`cloud-file-index:{id}`) and the 7-day
  restore window. The switch takes that lock.
- **The queue lane `async_extract`.** It exists, the worker reads it by
  default and nothing uses it. Reads use it.
- **Copies out.** `DestinationProvider` stays the way files are sent to a
  cloud, a mail or a link. A store is Synaplan's own place, not a
  destination.
- **The quota model**, apart from §0 #19.

### Related tracks

| Row | Track | Relation |
| --- | --- | --- |
| 9 (archived 2026-12-30) | Cloud file sharing | Built the apps' protocols; freezing contract v1 is this plan's now. Reading a cloud file again needs a pickup by file ids, a limit of its own, two capabilities and the file's address in the cloud (§0 #18, `04` §16), best added before CF5.10 freezes v1, and built in the three apps. Its watches keep storing copies until the instance links (§0 #25) |
| 22 | Architecture update | Makes web and worker processes interchangeable but leaves the uploads volume shared. An object store as the default location lifts the chart's `ReadWriteMany` volume (AU34 in `synaplan-charts`). SL5 touches the providers its S3 turns into units |
| 40 | Permission-aware connectors | Its sources (OneDrive, SharePoint, Google Drive, Confluence) become source readers; "Open in OneDrive" is a linked file. Its personal sources (KC2, KC6a) use the storage page and the storage browser of `05` and bring only their sign-in and their reader |
| 9 (CF6.1) | Cloud file sharing, the WebDAV feeder | "Keep up to date" on a connection is that feeder: the same watch row and limits, built once in SL20.5 on the comparison of SL16.5 (§0 #46). Browsing a linked cloud app needs folders and ids in a pickup's listing, asked together with §0 #18 |
| 10 | Backend integrations | Owns the connection row, the vault and the Apps catalog. This plan adds a read permission and a second place that shows the same connections |
| 13 | Collabora | WOPI reads and saves go through the file store (SL6). The WOPI lock and the file lock are different things |
| 46 | Projects and shared chats | Project files are file rows; the loop's file tools read through the file store. Read its `HANDOFF.md` before SL4–SL6 |
| 43, 18 | Hosted plugins, out-of-process plugins | Plugin installs leave the upload directory (SL8) |
| 49 | Meeting notes | Transcripts become stored objects (SL7) |
| 5 | Secure Compute | The sandbox gets its inputs pushed and never needed a shared volume; a local copy is enough |
| 54 | Public API hardening | `/api/v1/files/*` keeps its shape; the new routes are admin only, apart from `/api/v1/storage/*` of `05` §8, which are a person's own and probed for isolation |

## 5. Steps

Cards are in [`03_steps.md`](./03_steps.md).

| Step | Commit title | Class | Depends |
| --- | --- | --- | --- |
| **Phase 0 — know what is there** | | | |
| SL0 | `feat(storage): count and check stored files` | backend-only | — |
| SL1 | `docs(planning): storage numbers, the object storage spike and the open facts` | no-app-impact | SL0, §0 #1 |
| **Phase 1 — one door to bytes, no behaviour change** | | | |
| SL2 | `refactor(storage): one file store with a local adapter` | backend-only | SL0 |
| SL3 | `refactor(storage): every file response comes from the file store` | backend-only | SL2 |
| SL4 | `refactor(storage): uploads, documents and generated files are written through the file store` | backend-only | SL2 |
| SL5 | `refactor(ai): providers hand back bytes and never touch the upload directory` | backend-only | SL4 |
| SL6 | `refactor(storage): readers, channels and tools take bytes or a local copy from the file store` | backend-only | SL2 |
| SL7 | `refactor(storage): deletion, erasure, reapers and meeting transcripts go through the file store` | backend-only | SL2, §0 #16 |
| SL8 | `refactor(plugins): plugin installs leave the upload directory` | backend-only | §0 #15 |
| SL9 | `test(architecture): only the storage layer touches the upload directory` | no-app-impact | SL3–SL8, §0 #23 |
| **Phase 2 — placement, a second location, moves** | | | |
| SL10 | `feat(storage): every stored object knows its store and checksum` | backend-only | SL9, §0 #6, #10, #14 |
| SL11 | `feat(storage): storage locations from the environment` | backend-only | SL10, §0 #7 |
| SL12 | `feat(storage): S3-compatible object storage` | backend-only | SL11, §0 #5, #8, #22 |
| SL13 | `feat(storage): move files between storage locations` | backend-only | SL12, §0 #6, #9, #11–#13 |
| SL14 | `feat(admin): a storage page with locations, a test and moves` | ota-candidate | SL13 |
| SL15 | `feat(files): a file says where it is kept` | ota-candidate | SL10 |
| **Phase 3 — cloud files: one read, then no second copy** | | | |
| SL16.1 | `fix(files): a file stays searchable while its new version is read` | backend-only | §0 #26 |
| SL16.2 | `feat(files): cloud files are read by the worker, one read per file` | backend-only | SL16.1, §0 #27, #34 |
| SL16.3 | `feat(files): reads wait, try again and pause when a source is away` | backend-only | SL16.2, §0 #31, #34, #35 |
| SL16.4 | `feat(files): the Library shows what happens to a cloud file` | ota-candidate | SL16.2 |
| SL16.5 | `feat(files): changes nobody announced are found` | backend-only | SL16.3, §0 #18 (row 9), #31 |
| SL16.6 | `feat(storage): temporary copies with a keep time and a room` | backend-only | SL16.2, SL2, §0 #28–#30, #34 |
| SL16.7 | `feat(storage): linked files are read from their source` | backend-only | SL16.6, SL3, SL5, SL6, §0 #17–#19, #25, #37, #38 |
| SL16.8 | `feat(admin): cloud files on the storage page` | ota-candidate | SL16.3; SL16.6 for the copies |
| SL17 | `docs: storage locations, moving files and linked files` | no-app-impact | SL13, SL16.7 |
| **Phase 4 — optional** | | | |
| SL18 | `feat(storage): a WebDAV folder as a storage location` | backend-only | SL13, §0 #21 |
| SL19 | `feat(files): keep only a link for cloud files` | ota-candidate | SL16.7, §0 #20 |
| **Phase 5 — a person connects and browses their own storage** | | | |
| SL20.1 | `feat(storage): list the folders and files of a connected storage` | backend-only | §0 #41, #50 |
| SL20.2 | `feat(settings): a storage page to connect your own storage` | ota-candidate | SL20.1, §0 #39–#41, #51 |
| SL20.3 | `feat(files): add files from a connected storage` | backend-only | SL20.1, SL16.2, §0 #44, #45, #47, #48 |
| SL20.4 | `feat(files): browse your storage and add files from the Library` | ota-candidate | SL20.2, SL20.3, SL16.4, §0 #52 |
| SL20.5 | `feat(files): a folder of a connected storage is kept up to date` | ota-candidate | SL20.4, SL16.3, SL16.5, §0 #46, #49 |
| SL20.6 | `feat(storage): browse and add files from Dropbox` | ota-candidate | SL20.4, §0 #43 |

A commit title that starts with `feat` bumps the minor version
(`AGENTS.md`). SL0, SL10–SL15, SL16.2–SL16.8, SL18, SL19 and
SL20.1–SL20.6 do; SL16.1 and the refactors of phase 1 bump the patch.

**Phase 3 does not wait for phases 1 and 2** (§0 #36). SL16.1–SL16.5
change how every cloud file is read, stored or linked, and touch no
storage location: they can start now, after the fix of F19. SL16.6 needs
the file store of SL2. SL16.7, the step that stops keeping a second copy,
needs every reader of bytes behind the file store (SL3, SL5, SL6) and row
9's answer to §0 #18. Phase 2 (a second location, moves) is independent
of phase 3.

**Phase 5 is numbered last and is not built last** (§0 #53). SL20.1 and
SL20.2 need no other step. SL20.3 and SL20.4 need the worker reads and
the Library's states (SL16.1, SL16.2, SL16.4), SL20.5 the comparison
(SL16.5). None of them waits for phases 1 and 2 or for linking: until
SL16.7 an added file is a stored copy.

## 6. Gates

| # | Gate | How | Bar |
| --- | --- | --- | --- |
| SG1 | Phase 1 changes nothing | The full suite on every SL2–SL8 pull request with no assertion changed beyond wiring; SL3's characterization of served responses (status, headers, body hash) | identical |
| SG2 | Keys and ids survive a move | A fixture set (upload, generated image, video with thumbnail, widget icon, shared chat media, public link, project file, mail attachment) moved, then fetched through every route that served it before | same bytes and headers; `BID`, `BFILEPATH`, `BTHUMBPATH` unchanged |
| SG3 | Vectors untouched | A counting decorator around `VectorStorageFacade` during a move; `BRAG` checksum before and after on the stack; a fixed set of knowledge questions on MariaDB and on Qdrant | 0 vector writes; the same chunk ids |
| SG4 | Verified before switched | Fault injection: stop after the copy; one byte changed on the target; target unreachable | never switched; still served from the old location; the item failed or retried with a reason |
| SG5 | Resumable and repeatable | A move killed at a random item and started again; the same move run twice | the same end state; the second run moves 0 |
| SG6 | Nothing lost | `app:storage:audit` after the move and after the clean; a rollback within the grace | 0 missing, 0 mismatched, 0 orphans; the rollback copies nothing |
| SG7 | Concurrent change is safe | Overwrite in place, a revision write, a WOPI save and a delete during a move of the same file | row, bytes and checksum agree afterwards |
| SG8 | Erasure reaches every location | An account with objects in two locations erased | none of its keys left; other accounts untouched |
| SG9 | Local tools read local files | No adapter hands a URL to ffmpeg, ffprobe, Whisper, `pdftoppm` or the sandbox; a soak of 1,000 extractions from S3 | every local copy released; temporary space under its cap |
| SG10 | Linked files work and fail honestly | Download, chat attachment, file work and reading again of a linked file from a WebDAV connection and a linked Nextcloud, with and without a temporary copy; then the source offline | it works; offline, the sentence names the source and says what is still true (the time of the copy, or that the text is searchable); nothing half-written |
| SG11 | The environment wins | A test per variable; the admin field locked with its name; the API answer, logs and fixtures searched for the fake secret | the variable wins; the secret appears nowhere |
| SG12 | A failed read changes nothing | Fault injection at every stage, on MariaDB and on Qdrant: the fetch cut off, the reader throws, the model fails at the third window, the worker killed during the switch | bytes (where kept), text, vectors and version all belong to one version, the one before or the new one; the row says why; the next try gets through |
| SG13 | Answers never lose a file | A fixed knowledge question asked in a loop while its file is read again 100 times, on MariaDB and on Qdrant | every search finds chunks of the file; 0 find none |
| SG14 | One read per file, one fetch for many | 20 opens and a read of one file without a copy at the same moment; 20 "changed" events for one file in a minute; two workers | the source is asked once; everyone gets the same bytes; 1 read |
| SG15 | A temporary copy has an end | The keep time passed; a "deleted" event; access ended; the file removed; the account erased; three times the room asked for; a worker killed while it holds a copy; bytes without a row | no copy after the keep time; gone within one tick in the other cases; a copy in use survives the sweep and its hold ends by itself; the room is never exceeded; orphans are deleted; `pre-backup.sh` archives none; the quota does not move |
| SG16 | Unchanged costs nothing | A "changed" event with the version already read; new bytes with the same SHA-256; new bytes with the same text; one paragraph changed in a long document | 0 embedding calls and 0 vector writes in the first three (a counting decorator); in the fourth only the changed chunks are embedded |
| SG17 | A source that is away is one line | The source's fixture stops answering while 5,000 files wait, then answers again | reads wait; the source is paused after 3 failures; at most 1 request per probe interval reaches it; every file stays searchable; the Library shows one line; after the return all are read without a click, inside the per-source limit |
| SG18 | Nothing is missed | The fixture drops a "changed", a "deleted" and a "moved" event | the next comparison finds all three; a single "not found" deletes nothing |
| SG19 | Fast | The targets of `04` §13, measured on the dev stack and against CI's fixture | each met, or a finding in STATUS |
| SG20 | Nothing is read that was not chosen | A connection without the read permission; a browse, a check and an add counted at the storage's fixture; the database and the logs searched afterwards for names that were listed and not added | no request without the permission; a browse fetches no file; a check fetches no file; no such name is stored or logged |
| SG21 | Nobody else's storage | Every `/api/v1/storage/*` route with a path variable called as another account and as an administrator (`RouteAccessProbe`); a path with `..`, an absolute path and an encoded one | 404 each; no request leaves for a path outside the connection's root |
| SG22 | An add survives | 431 files added, then: the tab closed, the worker killed during the check and during the add, Redis emptied, the same selection added twice, the add stopped halfway | every file is added exactly once; the counts of the add agree with the Library; a stopped add leaves what was searchable and nothing half |
| SG23 | The check tells the truth | Fixture folders: 6,300 files, 12 levels, unreadable types, files over the size limit, files already added from this storage, not enough space, the storage going away during the check | the summary's numbers equal the fixture's; **Add** is off exactly in the cases of `05` §6.3; nothing was added before the confirm |
| SG24 | A kept folder follows | In the fixture: a file added, changed, renamed, deleted; the folder renamed; 2,100 files in it; the storage away for a day | each change is in the Library after one comparison; a renamed folder deletes nothing; above the limit nothing is dropped; a day away deletes nothing |
| SG25 | One dialog, usable | The storage browser walked with the keyboard only and with a screen reader, at 320 px, in dark and V2, for WebDAV and for Dropbox; an axe run on each state of `05` §6 | every action reachable; no state without a sentence and a way out; the same component for both kinds |

## 7. Risks

| Risk | Answer |
| --- | --- |
| A refactor across 74 classes breaks something quietly | Phase 1 is split by area, one pull request each; SG1 and SL3's characterization; the ledger shows what is left |
| A move loses a file | Copy, verify, switch, grace, then delete; the audit before the clean; rollback within the grace (SG4–SG6) |
| Object storage is slower for many small reads (thumbnails, vision) | The node cache (`02` §8); thumbnails stay small; SL1 measures before SL12 is built |
| Streaming media through PHP holds a stream worker per viewer | FrankenPHP's stream pool serves it; signed media URLs are the per-store opt-in (§0 #8) |
| A remote location is unreachable | Reads fail with the sentence of `02` §16; writes stay on the default location; a location can be made read-only while it is fixed |
| Credentials leak | Environment only, never in `BCONFIG`, answers or logs; least-privilege bucket policy; SG11 |
| Backups miss the bucket | `docs/STORAGE.md` and `deploy/README.md` say what the operator backs up; the audit manifest checks a restore |
| Linked reads widen access | They run as the owner within the cloud's read scope; a shared file reads exactly what the owner's copy would have given (`02` §10) |
| Row 9 freezes contract v1 without an id selector | §0 #18 asks before CF5.10; afterwards the change is additive and dated. SL16.1–SL16.5 do not need it, and an instance without it keeps storing copies (§0 #25), so nothing half-works |
| A switch with thousands of chunks is one large transaction (Galera) | SL16.1 measures it; above a size it adds the new rows first and removes the old ones after. The contract holds either way: a search never finds the file without chunks |
| Reads leave the upload request and an app still waits for the final answer | The capability of §0 #27: without it the app keeps today's answer. Row 9's fixtures test both |
| Temporary copies fill the disk | The room, the copies used longest ago go first, a read waits instead of going over, the sweep and the orphan sweep (SG15) |
| A linked file cannot be opened because its cloud is away | The copy within its keep time, the text always, "Open in Nextcloud", one honest sentence. The file stays searchable |
| Many reads overload a customer's cloud | 2 fetches at once per source, up to 50 files per pickup, a pause after 3 failures, one probe per interval (SG17) |
| A missed event leaves a deleted file in the answers | Three layers: events, the check on open, the full comparison. A miss lasts at most one comparison interval (SG18) |
| Every change costs embedding again | The settle time, three "unchanged" short cuts before a model is asked, and unchanged chunks keep their vectors (SG16) |
| A person adds a folder that is far too large | The check first, the limit per add, small files first, **Stop adding**, and the plan's reading limit makes the add wait, not fail (SG23) |
| Browsing feels slow because every folder is a request to someone's cloud | One folder per request, the first 200 entries, 60 seconds of memory per folder, grey rows while it loads, 8 seconds to answer or an honest sentence. SL20.1 measures against row 9's Nextcloud |
| A connection made to save results is used to read | The read permission is asked once and checked in one place; SG20 |
| Two words "storage" confuse people | §0 #40: the quota card and the connection never share a sentence; the translator review of SL20.2 reads both screens side by side |
| A storage without stable ids loses a renamed file's history | It is read again as a new file and the old one leaves after the restore window; the storage page says so (`05` §9) |
| The same Nextcloud is linked by its app and by an app password | Both are listed on the storage page. A file is recognised per way in; the same file added both ways is two rows. `05` leaves it so in v1 and SL20.3 logs how often it happens |
| Galera and long migrations | Raw idempotent SQL; the object scan of SL10 runs as a batched command, not in the migration |

## 8. Non-goals

- No new key scheme, no renaming of existing files.
- No deduplication of identical files.
- No encryption by Synaplan (§0 #24).
- No two-way sync of the Library with a cloud (row 9's non-goal too).
- No copy of a linked file that outlives its keep time, in a store, a
  cache or a backup.
- No reading of a version nobody needs: a file that is not kept up to
  date is read again only when a person asks.
- No new cloud app features; row 9 owns them.
- No change to the vector backends.
- No files in the database.
- No location chosen by a person in v1.
- No mirror of a cloud's folder tree, no writing into a person's
  storage from the browser, and no list of a storage kept in Synaplan
  (`05` §14).
- No connection shared with a group, and none made by an administrator
  for someone else.
- No Azure Blob or Google Cloud Storage adapter in v1; their S3
  interfaces (where they have one) work through `s3`.

## 9. Later

- Placement rules: a group's files in its own bucket (data residency),
  generated media in object storage and documents on disk, files not
  opened for a year in a cheaper location.
- "Keep a copy" and "Only keep a link" for people (SL19).
- A keep time per account or per group.
- Reading only a part of a very large file (a Range for what a tool
  needs) instead of the whole temporary copy.
- Reads for files that are not cloud files (a Library upload read by the
  worker in the same process).
- A person's own cloud as the place for what Synaplan makes for them.
- Browsing a linked cloud app from Synaplan, search across a WebDAV
  storage, adding from the chat, a connection for a group (`05` §12).
- Deduplication by checksum.
- Bucket lifecycle rules and object lock for retention.

## 10. Words

One term per concept in all five locales. Drafts for translator review in
the first pull request that shows them.

| Concept | en | de | es | fr | tr |
| --- | --- | --- | --- | --- | --- |
| Storage location (admin) | Storage location | Speicherort | Ubicación de almacenamiento | Emplacement de stockage | Depolama konumu |
| Kept in a location | Stored in Synaplan | In Synaplan gespeichert | Guardado en Synaplan | Enregistré dans Synaplan | Synaplan'da saklanıyor |
| Linked file | Linked from {source} | Verknüpft mit {source} | Vinculado desde {source} | Lié depuis {source} | {source} kaynağına bağlı |
| Default location | New files go here | Neue Dateien kommen hierher | Los archivos nuevos van aquí | Les nouveaux fichiers vont ici | Yeni dosyalar buraya kaydedilir |
| Read-only location | Takes no new files | Nimmt keine neuen Dateien an | No acepta archivos nuevos | N'accepte plus de nouveaux fichiers | Yeni dosya kabul etmiyor |
| Move action | Move files | Dateien verschieben | Mover archivos | Déplacer les fichiers | Dosyaları taşı |
| Roll back | Move back | Zurückverschieben | Devolver | Remettre en place | Geri taşı |
| Dry run | Check first | Erst prüfen | Comprobar primero | Vérifier d'abord | Önce kontrol et |
| A newer version is being read | Updating… | Wird aktualisiert… | Actualizando… | Mise à jour… | Güncelleniyor… |
| A newer version exists, not read | Changed in {source} | In {source} geändert | Cambiado en {source} | Modifié dans {source} | {source} üzerinde değişti |
| The source is away | Waiting for {source} | Wartet auf {source} | Esperando a {source} | En attente de {source} | {source} bekleniyor |
| Open at the source | Open in {source} | In {source} öffnen | Abrir en {source} | Ouvrir dans {source} | {source} içinde aç |
| Start a read | Read again | Neu einlesen | Leer de nuevo | Relire | Yeniden oku |
| A fetch runs | Getting the file from {source}… | Datei wird aus {source} geholt… | Obteniendo el archivo de {source}… | Récupération du fichier depuis {source}… | Dosya {source} kaynağından alınıyor… |
| Temporary copy (admin) | Temporary copy | Temporäre Kopie | Copia temporal | Copie temporaire | Geçici kopya |
| The way in, nothing connected | Connect your storage | Speicher verbinden | Conectar tu almacenamiento | Connecter votre stockage | Depolamanı bağla |
| The way in, connected | Add from your storage | Aus deinem Speicher hinzufügen | Añadir desde tu almacenamiento | Ajouter depuis votre stockage | Depolamandan ekle |
| The section in Preferences | Storage | Speicher | Almacenamiento | Stockage | Depolama |
| Read permission | read the files you choose | die Dateien lesen, die du auswählst | leer los archivos que elijas | lire les fichiers que vous choisissez | seçtiğin dosyaları okuma |
| Follow a folder or file | Keep up to date | Aktuell halten | Mantener al día | Garder à jour | Güncel tut |
| Its honest interval | checked every hour | stündlich geprüft | se comprueba cada hora | vérifié toutes les heures | saatte bir kontrol edilir |
| The summary before a large add | Check and add | Prüfen und hinzufügen | Comprobar y añadir | Vérifier et ajouter | Kontrol et ve ekle |
| Already there | Already in Synaplan | Schon in Synaplan | Ya está en Synaplan | Déjà dans Synaplan | Zaten Synaplan'da |
| Not readable | Cannot be read | Kann nicht gelesen werden | No se puede leer | Ne peut pas être lu | Okunamıyor |
| End a connection | Disconnect | Trennen | Desconectar | Déconnecter | Bağlantıyı kes |
| The sign-in is no longer valid | Sign in again | Erneut anmelden | Iniciar sesión de nuevo | Se reconnecter | Yeniden oturum aç |

The states "Reading…", "Searchable by AI", "Couldn't be read" and "Not
searchable" keep the words the Library has today.

**Banned in people's copy:** bucket, object, key, store, S3, checksum,
placement, vector, chunk, path, cache, embedding, queue, ledger, sync,
WebDAV (outside the tile "Other storage" and its form), connector,
scope, import, index.
The admin page may say "S3-compatible", "bucket" and "checksum" under
**Advanced**, and "temporary copy" on its Cloud files tab.

## 11. Change log

| Date | Change |
| --- | --- |
| 2026-12-13 | Plan written after a read of the storage, vector, import and serving code on `main` (`9df0c351b`) and of the Helm chart (`c195f09eb`). §0 open. |
| 2026-12-22 | Revised for cloud files after the owner asked for a cache and a solid process for reading and reading again ([`04_cloud_file_reads.md`](./04_cloud_file_reads.md)). Read on `main` @ `6c67d0cc3`: F17–F25. New: one read process with a ledger, the switch that keeps the version before until the new one is ready, temporary copies in the default store with a keep time and a room (they replace the read-through cache per node for linked files), three ways of following the source, the Library's states and sentences, an admin tab. SL16 became SL16.1–SL16.8, of which the first five need no other step of this plan. §0 #17, #18 and #20 revised, #25–#38 new; J-SL-5 revised, J-SL-7–J-SL-10 new; SG10 revised, SG12–SG19 new. F19 (a changed cloud file empties the Library list) was reproduced on the dev stack and is fixed outside this plan. |
| 2026-12-22 | Added how a person connects and browses their own storage, after the owner asked for a config page reachable from the preferences and the Library and for listing a cloud's files and adding them to knowledge folders ([`05_connect_and_browse.md`](./05_connect_and_browse.md)). Read on `main` @ `5a439778f`, the Library and Apps opened on the dev stack: F26–F33. New: Preferences → Storage, a read permission per connection, the storage browser with a check before a large add, adds as a ledger in front of the read process, "Keep up to date" as row 9's watch on a connection. §0 #39–#53, J-SL-11–J-SL-16, SG20–SG25, steps SL20.1–SL20.6. |
