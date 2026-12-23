# Steps — one card per pull request

Each card is one branch, one pull request and one green `All Checks
Passed`, per the loop in the root [`AGENTS.md`](../../../AGENTS.md). The
class is the release class of `.github/mobile-impact-policy.json`; every
path below falls under an existing class (`backend/**`, `frontend/src/**`,
`docs/**`, `deploy/**`, `_devextras/**`). "§0 #n" is a row of the
decision table in [`00_master_plan.md`](./00_master_plan.md); "F n" a
finding in [`01_findings.md`](./01_findings.md); "§n" without a file is
[`02_design.md`](./02_design.md); "`04` §n" is
[`04_cloud_file_reads.md`](./04_cloud_file_reads.md); "`05` §n" is
[`05_connect_and_browse.md`](./05_connect_and_browse.md).

## Phase 0 — know what is there

### SL0 — Count and check stored files

- **Commit:** `feat(storage): count and check stored files`
- **Class:** backend-only. **Depends:** —
- **Why:** F7. Every later choice needs numbers, and no command tells
  today which rows point at nothing.
- **What:**
  - `app:storage:audit`, read only, in batches with a cursor:
    - rows per `BSOURCE` with bytes, count and size;
    - rows whose file is missing (`retain_source=0` rows counted apart);
    - files under the directory with no row and no known kind (orphans);
    - message paths without a file row;
    - thumbnails and export caches without their file;
    - plugin links in the tree (F8);
    - `--checksums` hashes every present file and reports what it would
      write, without writing (SL10 adds the column).
  - `--json` output for STATUS and the admin page later; exit code 1 when
    anything is missing.
- **Tests:** a fixture tree with a present file, a missing one, an orphan,
  an unnamed thumbnail and a plugin link; the counts match.
- **Done when:** the command runs on the dev stack and its JSON is in
  STATUS.

### SL1 — Numbers, the object storage spike and the open facts

- **Commit:** `docs(planning): storage numbers, the object storage spike and the open facts`
- **Class:** no-app-impact. **Depends:** SL0, §0 #1.
- **What:**
  - SL0's output from a copy of production, run by the owner (no account
    data in the repository: counts and sizes only).
  - Spike, no merged code: a MinIO container outside the compose files and
    one hosted S3 bucket; write, read, Range, multipart and signed URLs
    from PHP with the client of §0 #5; numbers for a Range seek in a 1 GB
    video, 10,000 small reads and a 500 MB upload; time per GB for a move.
  - F8 on a `deploy/` install: install a plugin for one person, run
    `pre-backup.sh`.
  - F10 on a `deploy/` install: save a meeting transcript, recreate the
    backend container, look for it.
  - Answers to §0 #5, #8 and #22 proposed with these numbers.
- **Done when:** STATUS holds the numbers with the commands that produced
  them.

## Phase 1 — one door to bytes (no behaviour change)

Every pull request in this phase is a refactor. Responses, files on disk,
paths and rows stay exactly as they are (SG1). A class frozen by the size
ratchet swaps its `string $uploadDir` for the store, so its parameter
count does not grow (F14).

### SL2 — One file store with a local adapter

- **Commit:** `refactor(storage): one file store with a local adapter`
- **Class:** backend-only. **Depends:** SL0.
- **What:**
  - `App\Service\Storage\`: `StorageAdapter`, `LocalStorageAdapter`
    (today's semantics, including the NFS checks), `FileStore`,
    `ObjectStore`, `StoredObject`, `StoreCapabilities`, `ByteRange`,
    `LocalCopy`, `StoreRegistry` with the one store `local` (§3, §4).
  - `FileStorageService` writes through `FileStore`; its public methods
    stay, so its 30 callers do not change in this step.
  - A file lock service for the file's bytes (§9 step 1), first used by
    overwrite in place.
  - `UploadDirectoryLedgerTest`: the classes that still hold the upload
    directory, baseline 74, may only shrink (the ratchet pattern of
    `AGENTS.md`).
- **Tests:** the local adapter against a temporary directory (write,
  atomic rename, open with a range, stat, delete, list, local path);
  `FileStorageService`'s existing tests unchanged.
- **Done when:** the full suite is green unchanged and the ledger exists.

### SL3 — Every file response comes from the file store

- **Commit:** `refactor(storage): every file response comes from the file store`
- **Class:** backend-only. **Depends:** SL2.
- **What:** `FileStore::respond()` and `ObjectStore::respond()` in the 8
  controllers that stream from disk (`01` §4).
  `StaticUploadController` keeps its access rules byte for byte; only
  `serveFile()` changes. Plugin assets stay with `PluginAssetResponder`
  (they are code).
- **Tests:** a characterization test recorded on `main` first: status,
  headers and a body hash for a fixed set (image inline, PDF attachment,
  video with and without a Range header, widget icon, chat preview,
  public link, guest chat media, WOPI GetFile); the same after the change.
- **Done when:** the characterization test and the media E2E specs pass
  unchanged; every controller that only served files leaves the ledger
  (`WidgetController` stays until SL4 moves its icon upload).

### SL4 — Uploads, documents and generated files are written through the file store

- **Commit:** `refactor(storage): uploads, documents and generated files are written through the file store`
- **Class:** backend-only. **Depends:** SL2.
- **What:** the writers move to `put()` or `rewrite()`: `GeneratedFileWriter`,
  `GeneratedDocumentStore`, `MediaUploadStore`, `GeneratedMediaStore`,
  `MediaGenerationService`, `SyncMediaJobGenerator`,
  `AdvanceMediaJobCommandHandler`, `ComputeArtefactStore`,
  `DesktopGeneratedMediaService`, `ThumbnailService`,
  `DocumentThumbnailGenerator`, `DocumentExportService`, `OgImageService`,
  `WidgetController::uploadIcon()`, `DocumentRevisionService`,
  `ContentCredentialsMark`. May be split into two pull requests (media;
  documents and caches) if the diff passes 40 files.
- **Tests:** existing tests; one per writer that the object exists under
  the same key as before.
- **Done when:** green unchanged; the ledger shrinks accordingly.

### SL5 — Providers hand back bytes and never touch the upload directory

- **Commit:** `refactor(ai): providers hand back bytes and never touch the upload directory`
- **Class:** backend-only. **Depends:** SL4; read row 22's S3 ("providers
  as units") first.
- **What:** the 20 classes of `App\AI` (`01` §5): inputs through
  `contents()` or `materialize()`, generated audio, images and video
  returned as bytes or a temporary file and stored by the media pipeline.
  `TestProvider` keeps its fixtures.
- **Tests:** provider unit tests with an in-memory store; the media E2E
  specs.
- **Done when:** no class under `App\AI` holds the directory.

### SL6 — Readers, channels and tools take bytes or a local copy

- **Commit:** `refactor(storage): readers, channels and tools take bytes or a local copy from the file store`
- **Class:** backend-only. **Depends:** SL2.
- **What:** extraction (`FileProcessor`, `TikaClient` callers, PDF raster
  and text layer, HEIC), vision (`VisionAttachmentEncoder`,
  `ImageAnalysis`, `AnalyzeImageTool` callers), speech
  (`WhisperService`, `SttAudioAssembler`), video analysis, the sandbox
  mounts (`CodeRunRunner`, `UploadedNodeFiles`), WOPI
  (`WopiDocumentService`, `WopiFileUpdate`), mail and WhatsApp and
  Telegram senders, `EmailReplyAttachments`, destinations
  (`FileSendService`, `CloudDeliveryService`), pickups, `FolderFetchRunner`,
  `NotionFilePush`, `PdfVisionDocumentReader`, `MediaMarkerReader`,
  `DataUrlFixer`. ffmpeg callers keep `FfmpegLocalInput::OPTIONS` and get
  a `LocalCopy`. Split by area when a diff passes 40 files.
- **Tests:** existing tests; a test that every `LocalCopy` is released
  (SG9).
- **Done when:** green unchanged; the ledger shrinks accordingly.

### SL7 — Deletion, erasure, reapers and meeting transcripts

- **Commit:** `refactor(storage): deletion, erasure, reapers and meeting transcripts go through the file store`
- **Class:** backend-only. **Depends:** SL2, §0 #16.
- **What:** `FileEraser` deletes per row and object, then lists the
  account's prefix (§13); `ReapEphemeralFilesCommand`,
  `ReapSourceDeletedFilesCommand`, `FileGroupDeletionService`,
  `ChatDeletionService`, `AgentCascadeCleanup` call `delete()`.
  `MeetingNoteStore` keeps its transcripts as objects under
  `{account}/meeting-notes/` in the store instead of `var/meeting-notes`,
  with a one-time import of what exists (F10).
- **Tests:** the erasure tests with files, thumbnails, export caches and
  transcripts; a second account untouched (SG8 on one store).
- **Done when:** green; a recreated container keeps transcripts (walked on
  the dev stack, logged in STATUS).

### SL8 — Plugin installs leave the upload directory

- **Commit:** `refactor(plugins): plugin installs leave the upload directory`
- **Class:** backend-only. **Depends:** §0 #15; read rows 43 and 18 first.
- **What:** an install becomes a row in the plugin's own `BCONFIG` group
  (`PluginManager::configGroup()`, `P_<slug>`, owned by the person) beside
  the `enabled` row that exists, so no schema change;
  `PluginAssetController` serves from the central plugin directory after
  checking the row; no links under `{account}/plugins/`; the `up` link
  goes (F9). A command converts existing installs and removes their links.
  `pre-backup.sh` then passes on an install with plugins (F8).
- **Tests:** install, list, serve an asset, uninstall; the conversion on a
  tree with old links; the backup script's symlink check on the converted
  tree.
- **Done when:** green; the backup runs on the dev stack after a plugin
  install (STATUS).

### SL9 — Only the storage layer touches the upload directory

- **Commit:** `test(architecture): only the storage layer touches the upload directory`
- **Class:** no-app-impact. **Depends:** SL3–SL8, §0 #23.
- **What:** the ledger reaches 0 and becomes a rule: no `$uploadDir`
  parameter, no `%app.upload_dir%` or `var/uploads` binding outside
  `App\Service\Storage\`. The rule line in `AGENTS.md` (§0 #23).
- **Done when:** the test fails on a new class that takes the directory.

## Phase 2 — placement, a second store and moves

### SL10 — Every stored object knows its store and checksum

- **Commit:** `feat(storage): every stored object knows its store and checksum`
- **Class:** backend-only. **Depends:** SL9, §0 #6 (Ask), #10, #14.
- **What:** the SL10 migration of §5 (`BSTORE`, `BSHA256`, the two
  indexes, `BSTORAGE_OBJECTS`); entity fields; `put()` and `rewrite()`
  write the checksum; widget icons and chat previews get object rows (a
  migration-time scan of `og/` and `widget-icons/` is too slow on NFS, so
  a command does it in batches); `app:files:backfill-media` covers every
  message path; the audit fills `BSHA256` with `--checksums --write`;
  placement is resolved by `BSTORE` (always `local` until SL11).
- **Tests:** the migration twice (idempotent); a row without `BSTORE`
  reads as `local`; the key lookup order of §8.
- **Done when:** green; the migration's dry-run counts are in the pull
  request body.

### SL11 — Storage locations from the environment

- **Commit:** `feat(storage): storage locations from the environment`
- **Class:** backend-only. **Depends:** SL10, §0 #7.
- **What:** `StoreRegistry` reads `STORAGE_STORES` and
  `STORAGE_<SLUG>_*` (§12); a second local store works end to end; the
  `STORAGE` group in `ConfigEnvOverride::OVERRIDABLE_GROUPS` with
  `STORAGE.DEFAULT`, `STORAGE.READ_ONLY`, `STORAGE.MOVE_GRACE_DAYS`,
  `STORAGE.MOVE_CONCURRENCY`; a health test per store (write, read and
  delete a probe object); `GET /api/v1/admin/storage` (admin only, full
  OpenAPI, schemas regenerated); `docs/CONFIGURATION.md` rows.
- **Tests:** each variable wins over `BCONFIG` (`AGENTS.md`); an unknown
  kind or a missing secret leaves the store "not ready" with a sentence,
  never a 500; secrets never appear in the API answer.
- **Done when:** a second local store takes new files when it is the
  default; the chart note is in the pull request body.

### SL12 — S3-compatible object storage

- **Commit:** `feat(storage): S3-compatible object storage`
- **Class:** backend-only. **Depends:** SL11, §0 #5 (Ask), #8, #22 (Ask).
- **What:** `S3StorageAdapter`: streaming PUT and multipart, Range reads,
  `stat` with the checksum where the endpoint gives one, listing,
  delete, optional signed media URLs, server-side encryption options,
  requests through the egress policy; the streamed response of §8.
- **Tests:** unit tests against an in-process fake; one integration job
  against MinIO in the test compose (§0 #22); the SL3 characterization
  set served from S3 (same bodies, Range works).
- **Done when:** a dev stack with `CONFIG_STORAGE_DEFAULT=archive` on
  MinIO uploads, chats about, previews and plays files (walk in STATUS).

### SL13 — Move files between storage locations

- **Commit:** `feat(storage): move files between storage locations`
- **Class:** backend-only. **Depends:** SL12, §0 #6 (Ask), #9, #11–#13.
- **What:** the move ledger of §5, the service, the Messenger handler and
  the commands of §9 (plan, dry run, run, pause, resume, cancel, status,
  move back, clean after the grace); the file lock in overwrite, revision
  writes, WOPI saves and delete; the cleaner on the scheduler lane.
- **Tests:** SG2–SG7 as PHPUnit tests on two local stores and on MinIO:
  keys and URLs unchanged, zero writes to `BRAG` and Qdrant (a counting
  decorator around `VectorStorageFacade`), fault injection, resume after a
  kill, a second run moves nothing, rollback, concurrent overwrite,
  revision write, WOPI save and delete.
- **Done when:** J-SL-3 and J-SL-4 pass from the command line on the dev
  stack (STATUS).

### SL14 — A storage page with locations, a test and moves

- **Commit:** `feat(admin): a storage page with locations, a test and moves`
- **Class:** ota-candidate. **Depends:** SL13.
- **User flow:** J-SL-1, J-SL-2, J-SL-3, J-SL-4. Admin → Storage, one
  page with two tabs: **Files** (new) and **Vectors** (today's
  `/admin/vectors`). Pattern: `docs/UX_CONTRACT.md` §4.5.

```text
Storage                                     [ Files | Vectors ]

  Local disk        Ready · 1,204 files · 3.2 GB          New files go here
  Archive (S3)      Ready · 0 files                        [ Test ] [ ⋯ ]

  [ Move files… ]

Move files
  From [ Local disk ▾ ]  To [ Archive ▾ ]
  Which files [ Everything ▾ ]   (one person · one knowledge folder · created before …)
  [ Check first ]  →  "1,204 files, 3.2 GB. Thumbnails move with them;
                       document previews are made again when opened."
  [ Start ]

  Moving 640 of 1,204 · 1.7 GB          [ Pause ] [ Cancel ]
  Done: 1,204 moved, 0 failed. The copies on Local disk are deleted on 20 December.  [ Move back ]
```

- **Exit bullets** (`docs/UX_CONTRACT.md` §6):
  1. J-SL-1 to J-SL-4 walked in the browser (U10).
  2. Findable in ten seconds: Admin → Storage, where Vector storage is
     today. A running move shows its progress there after a reload or a
     closed browser, because the ledger holds it, not the session (U2).
  3. Consequence copy in five locales: what moves, what is rebuilt, when
     the old copies go, what "Move back" does (U3).
  4. Empty state (one location: "Add a storage location in the
     environment" with a link to the docs), error states (a location not
     ready, a failed item named with its file), flag-free (the page is
     admin-only and always present) (U5, U8, U11).
  5. Dark, V2 and 320 px (U9). Pinned fields are locked and name their
     variable.
- **Done when:** the walks are in STATUS with the numbers they showed.

### SL15 — A file says where it is kept

- **Commit:** `feat(files): a file says where it is kept`
- **Class:** ota-candidate. **Depends:** SL10; SL16.7 for the linked
  state.
- **User flow:** part of J-SL-2 and J-SL-5. The file details in Library
  answer U7's "where did it come from" with one line (`04` §11.6):
  "Stored in Synaplan", "From Nextcloud · a copy is kept in Synaplan" or
  "Linked from Nextcloud · not kept in Synaplan · Open in Nextcloud".
  Administrators also see the location's name. No new control.
- **Exit bullets:**
  1. J-SL-2 and J-SL-5 walked (U10).
  2. The line is on the open file, not in a dialog (U2, U7).
  3. Five locales, words of the master plan §10 (U3).
  4. Unknown placement shows nothing; a linked file whose source is
     offline shows the sentence of §16 (U5, U8).
  5. Dark, V2 and 320 px (U9).

## Phase 3 — cloud files: one read, then no second copy

Design: [`04_cloud_file_reads.md`](./04_cloud_file_reads.md). SL16.1 to
SL16.5 change how every cloud file is read, stored or linked, and need no
step of phases 1 and 2 (§0 #36). SL16.6 and SL16.7 remove the second
copy. The fix of F19 (a changed cloud file empties the Library list) is
not a step of this plan: it is a defect of today with a pull request of
its own, first.

### SL16.1 — A file stays searchable while its new version is read

- **Commit:** `fix(files): a file stays searchable while its new version is read`
- **Class:** backend-only. **Depends:** §0 #26.
- **Why:** F17, F18. A new version removes the old text and vectors
  before it is read.
- **What:**
  - `VectorizationService` can prepare a file's chunks and vectors
    without writing them: in memory, above a few thousand chunks in a
    spool file.
  - `VectorStorageInterface::replaceFile()` (§4) in
    `MariaDBVectorStorage` (one transaction; above a measured size the
    new rows first and the old ones after) and in `QdrantVectorStorage`
    (write over the point ids, then delete the points beyond the new
    count); `VectorStorageFacade` passes it on.
  - A new class does the switch of `04` §6 under `CloudFileIndexGuard`.
    `FileUploadService` is frozen by the size ratchet (F14), so the
    logic moves out of it and the class shrinks.
  - `overwriteFileEntity()`, `reVectorize()` and the two other places in
    `FileUploadService` that delete a file's vectors before they write
    new ones go through the switch. When the new version cannot be read,
    its bytes are deleted, the file stays as it was and is marked
    changed with the reason.
  - `reVectorize()` of a file marked changed keeps the mark unless a new
    version was read (F18).
- **Tests:** SG12 and SG13 as PHPUnit tests on both vector backends (a
  decorator that counts and can fail at a chosen window); the overwrite
  tests of CORE-4; the routing snapshots untouched.
- **Done when:** green; SG13's loop ran on the dev stack against MariaDB
  and against Qdrant (STATUS, with the time of the switch for 2,000
  chunks).

### SL16.2 — Cloud files are read by the worker, one read per file

- **Commit:** `feat(files): cloud files are read by the worker, one read per file`
- **Class:** backend-only. **Depends:** SL16.1, §0 #27, #34 (Ask).
- **Why:** F20, F23. The app waits for extraction and embedding, nothing
  is retried, and a burst of changes reads every version.
- **What:**
  - The migration for `BSTORAGE_READS` and `BSTORAGE_COPIES` (`04` §14);
    entities and repositories in the existing layers.
  - `CloudFileReads` (§4) in `App\Service\Storage\Read\`: `request()`,
    `land()`, `work()`; the stages of `04` §5.1; the short cuts 1, 2, 4,
    5 and 6 (3 needs a source that can be asked: SL16.5); one row per
    file; the lease that ends by itself.
  - One message on the lane `async_extract` wakes the worker, and its
    handler calls `work()`. The lane exists and the worker reads it by
    default, so no worker changes; `app:storage:check` warns when an
    install's own list of lanes lacks it. A change waits its settle time
    with a delayed message.
  - The upload of a cloud file lands the bytes and asks for a read,
    behind `FEATURE_STORAGE_WORKER_READS` (group `STORAGE`, which joins
    `ConfigEnvOverride::OVERRIDABLE_GROUPS` here or in SL11, whichever
    lands first). The answer carries the state. An app that does not
    report that it follows the state keeps today's inline answer (row
    9, §0 #18).
  - A "changed" event records the announced version in the file's row
    of reads. A "deleted" event ends a running read and removes its
    landing.
  - For a stored cloud file the switch adopts the landing as the stored
    object; the object of the version before is deleted after the row
    update.
  - `CloudFileState` reads the row: a read that waits or runs is
    `adding` or `updating`. The apps' six states stay.
  - `app:storage:reads`; one audit line per finished or failed read.
- **Tests:** SG14 and SG16; a read stopped at each stage is repeated by
  the next worker; row 9's contract fixtures unchanged; the new switch in
  `AdminSwitchReachesMembersTest` (a probe or its reason).
- **Done when:** with the switch on, row 9's local Nextcloud adds a
  folder and changes a file, both read by the worker; the times against
  `04` §13 are in STATUS; `docs/CONFIGURATION.md` has the variable.

### SL16.3 — Reads wait, try again and pause when a source is away

- **Commit:** `feat(files): reads wait, try again and pause when a source is away`
- **Class:** backend-only. **Depends:** SL16.2, §0 #31, #34 (Ask), #35
  (Ask).
- **What:** `BSTORAGE_SOURCES` (`04` §14); the reasons and the times of
  `04` §5.5; the pause after three unanswered reads and the probe; the
  turn between accounts and the limit per source (`04` §5.3, §5.4);
  `app:storage:tick` with its line in
  `_docker/backend/lib/container-runtime.sh` and its case in
  `_docker/backend/tests/test-container-runtime.sh`; the settings of
  §0 #31 as `BCONFIG` rows of `STORAGE` with their rows in
  `docs/CONFIGURATION.md`; `app:storage:sources`.
- **Tests:** SG17; each variable wins over the stored value (SG11); a
  lost wake-up message is caught by the tick within a minute.
- **Done when:** the local Nextcloud is stopped for ten minutes while
  files change, and every read gets through after it is back, without a
  click (STATUS). The pull request body says that the chart learns the
  `CONFIG_STORAGE_*` variables.

### SL16.4 — The Library shows what happens to a cloud file

- **Commit:** `feat(files): the Library shows what happens to a cloud file`
- **Class:** ota-candidate. **Depends:** SL16.2; SL16.3 for "Waiting
  for…".
- **User flow:** the page half of J-SL-7, J-SL-8 and J-SL-10. Library,
  one cloud file per row:

```text
Reading 200 files from Nextcloud: 37 are searchable, 2 need a look.

  NAME                      STATE                       SIZE     CHANGED
  Specs/spec.txt   Nextcloud   Searchable by AI          77 B     today 12:04     [ ⋯ ]
  Specs/offer.pdf  Nextcloud   Updating…                 1.2 MB   today 14:02     [ ⋯ ]
                               Synaplan answers from the version of 21 December, 14:02,
                               until the new one is read.
  Specs/plan.docx  Nextcloud   Changed in Nextcloud      340 KB   today 13:40     [ ⋯ ]
  Specs/scan.pdf   Nextcloud   Couldn't be read          4.1 MB   yesterday       [ ⋯ ]

  [ ⋯ ]  Open in Nextcloud · Download · Read again · Remove from Synaplan
```

- **What:** the list and the details carry a cloud file's state, what
  the answers use and the next try (complete OpenAPI, Zod regenerated,
  no hand-written interface); `FileVectorPill` learns Updating…, Changed
  in {source} and Waiting for {source}; the line under the pill; Read
  again and Open in {source} in `FileRowActions.vue` (U12); the line for
  many files and the line for a source that is away (`04` §11.4); a
  notifier beside the ones in `Realtime/Notifier/` that publishes
  `file.state` on `user:{id}`, and the Library's subscription with the
  5-second fallback (`04` §11.5); the sentences of `04` §11.3.
- **Exit bullets** (`docs/UX_CONTRACT.md` §6):
  1. J-SL-7's page half, J-SL-8 and J-SL-10 walked in the browser with
     row 9's local Nextcloud (U10).
  2. Findable in ten seconds: the state is on the row, the reason under
     it, the actions in the row's menu. A state changes without a reload
     and survives one (U2).
  3. Consequence copy in five locales with the words of the master plan
     §10: what "Read again" reads, what "Remove from Synaplan" leaves in
     the cloud (U3).
  4. Empty, error and flag states: no cloud file shows nothing new; a
     state the page does not know shows the neutral pill and never an
     empty list (F19); with the worker switch off the states of today
     stay (U5, U8, U11).
  5. Dark, V2 and 320 px; a row keeps its height when its state changes
     (U9).
- **Tests:** a Vitest spec per new pill state and for an unknown state;
  the list schema accepts every state the backend can send (a test that
  reads the backend's list of states).
- **Done when:** the walks are in STATUS.

### SL16.5 — Changes nobody announced are found

- **Commit:** `feat(files): changes nobody announced are found`
- **Class:** backend-only. **Depends:** SL16.3, §0 #31; row 9's answer
  to §0 #18 for the cloud apps.
- **Why:** F24, and the owner's question: a file can be deleted in the
  cloud without Synaplan hearing of it.
- **What:** `WebDavClient` gains the etag and the file id in a listing,
  a conditional GET and a streamed GET; HTTPS only, the SSRF guard and
  no redirects stay. The comparison of `04` §8.3: for WebDAV sources at
  once; for a cloud app where it reports pickups by id, in listing mode.
  The check when a file is opened (`04` §8.2) and short cut 3. Two "not
  there" answers in a row count as deleted, one alone deletes nothing
  (`04` §8.4). `app:storage:compare`; the result on the source's row.
- **Tests:** SG18 against row 9's fixture app
  (`_devextras/testing/cloud-apps/fixture-app/`) and the WebDAV of the
  local Nextcloud.
- **Done when:** a file changed, one deleted and one moved in the local
  Nextcloud with its events switched off are found by the next
  comparison (STATUS).

### SL16.6 — Temporary copies with a keep time and a room

- **Commit:** `feat(storage): temporary copies with a keep time and a room`
- **Class:** backend-only. **Depends:** SL16.2, SL2, §0 #28–#30, #34
  (Ask).
- **What:** landings of linked files go to `linked-copies/` through
  `FileStore` (`04` §7.1); the hold on a copy in use; the keep time; the
  room, the copies used longest ago first, a read that waits instead of
  going over (`04` §7.2); the sweep and the orphan sweep in the tick;
  delete at once on "deleted", access ended, file removed, cloud
  unlinked and erasure; `pre-backup.sh` leaves the prefix out, with its
  test; `FileEraser` lists the prefix; `app:storage:copies`;
  `app:storage:check` refuses a room under twice the largest file.
  `BFILES.BSTORE` is brought forward by this migration when SL10 has not
  landed (the same `ADD COLUMN IF NOT EXISTS`).
- **Tests:** SG15 on two local stores.
- **Done when:** green. No file is linked yet, so nothing changes for
  people; the dev stack with a keep time of one minute shows a fixture
  copy come and go (STATUS).

### SL16.7 — Linked files are read from their source

- **Commit:** `feat(storage): linked files are read from their source`
- **Class:** backend-only. **Depends:** SL16.6; SL3, SL5 and SL6 (every
  reader of bytes behind the file store); §0 #17–#19, #25, #37, #38;
  row 9's answer to §0 #18.
- **What:**
  - `SourceReader` and the readers of §10: a WebDAV folder connection, a
    cloud app through a pickup by file ids, a mail attachment;
    `canFetch()`.
  - `STORAGE.CLOUD_FILES = link` and `retain_source=0` set `BSTORE =
    'source'` when the source can be read again (`04` §10). Otherwise
    the file is stored, or kept as text only (§0 #37).
  - The read of a linked file keeps its landing as the temporary copy.
  - `FileStore::open()`, `contents()`, `materialize()` and `respond()`
    for a linked file (`04` §9): `POST /api/v1/files/{id}/open`, the
    wait of a direct request, `503` with `Retry-After`, the same fetch
    for everyone who asks.
  - The quota rule of §0 #19.
  - `app:storage:link-cloud-files` with a dry run (§0 #38). Nothing in
    the database records an old `retain_source=0` upload, so the same
    command marks as `source` the rows SL0's audit finds without bytes
    whose source can be read again, as `none` the rest, and lists both.
- **Route access:** the new route has a path variable and is called as
  another account in a `RouteAccessProbe` test.
- **Tests:** each reader against a fixture (row 9's fixture app for the
  pickup, the local Nextcloud for WebDAV); SG10; SG14 for opens; a
  shared folder read by a second person goes through the owner.
- **Done when:** J-SL-5, J-SL-7 and J-SL-9 walked on the dev stack with
  the local Nextcloud (`10_local_environments.md` of row 9), and the
  account's storage use did not grow (STATUS).

### SL16.8 — Cloud files on the storage page

- **Commit:** `feat(admin): cloud files on the storage page`
- **Class:** ota-candidate. **Depends:** SL16.3; SL16.6 for the block
  "Temporary copies". Without SL14 this step opens Admin → Storage with
  the tabs Cloud files and Vectors, and SL14 adds Files.
- **User flow:** an administrator sees which sources answer, what waits
  and what is held, and can try a source now or read the failed files
  again. Wireframe: `04` §12. Pattern: `docs/UX_CONTRACT.md` §4.5.
- **What:** `GET /api/v1/admin/storage/cloud-files` and its two actions
  (admin only, complete OpenAPI, schemas regenerated); the tab; every
  setting of `04` §12 as a field that is locked and names its variable
  when pinned.
- **Exit bullets:**
  1. Walked in the browser: a source stopped, the line "Not answering
     since…", Try now, the reads going through (U10).
  2. Findable in ten seconds: Admin → Storage → Cloud files. The numbers
     come from the ledgers, so they survive a reload and a closed
     browser (U2).
  3. Consequence copy in five locales: what "linked" keeps and does not
     keep, when a temporary copy is deleted, what "Try now" does (U3).
  4. Empty state (no cloud is linked: one sentence and a link to the
     Apps page), error states (a source away, access gone), the page is
     admin-only and always present (U5, U8, U11).
  5. Dark, V2 and 320 px. Pinned fields are locked and name their
     variable (U9).
- **Done when:** the walk is in STATUS with the numbers it showed.

### SL17 — Storage locations, moving files and linked files in the docs

- **Commit:** `docs: storage locations, moving files and linked files`
- **Class:** no-app-impact. **Depends:** SL13, SL16.7.
- **What:** `docs/STORAGE.md` (stores, variables, moves, cloud files and
  how they are read, linked files and their temporary copies, a person's
  connected storage and what Synaplan reads of it, failure sentences); `docs/CONFIGURATION.md`; `deploy/README.md` backups for
  object stores, the audit manifest and the prefix that is in no backup;
  `docs/INSTALLATION.md`: an
  object store instead of a `ReadWriteMany` volume on Kubernetes; the
  operations way to move a local directory (§9); `docs/README.md` index.
- **Done when:** a reader can set up an S3 store and move to it from the
  docs alone (walked by someone who did not write it, logged in STATUS).

## Phase 4 — optional

### SL18 — A WebDAV folder as a storage location

- **Commit:** `feat(storage): a WebDAV folder as a storage location`
- **Class:** backend-only. **Depends:** SL13, §0 #21.
- **What:** `WebDavStorageAdapter` on `WebDavClient`, which gains
  streaming PUT and GET, Range, DELETE, MOVE and ETag; HTTPS only, the
  SSRF guard and no redirects stay. For organisations that want
  Synaplan's own files in a service account's folder on their Nextcloud
  or OpenCloud.
- **Tests:** against the local Nextcloud of row 9's environments; the
  SL3 set served from WebDAV.

### SL19 — Keep only a link for cloud files

- **Commit:** `feat(files): keep only a link for cloud files`
- **Class:** ota-candidate. **Depends:** SL16.7, §0 #20, row 9's go.
- **User flow:** a new journey in row 9's set: in the cloud app's "Make
  searchable" dialog and in a Keep-searchable watch, a choice "Keep a copy
  in Synaplan" (default) or "Only keep it searchable"; in Synaplan, "Keep
  a copy" and "Only keep a link" on a cloud file. Exit bullets as SL15,
  plus row 9's parity rule for the three apps.

## Phase 5 — a person connects and browses their own storage

The design and every screen are in
[`05_connect_and_browse.md`](./05_connect_and_browse.md). The phase is
numbered last and is not built last: SL20.1 and SL20.2 need no other
step, SL20.3 and SL20.4 follow SL16.1, SL16.2 and SL16.4, and SL20.5
follows SL16.5 (§0 #53). Everything is behind `FEATURE_STORAGE_BROWSE`
until SL20.4's walk. The walks use row 9's local Nextcloud and the
seeded demo account's connection "nextcloud folder (ada)".

### SL20.1 — List the folders and files of a connected storage

- **Commit:** `feat(storage): list the folders and files of a connected storage`
- **Class:** backend-only. **Depends:** §0 #41, #50.
- **Why:** F26, F27.
- **What:** `WebDavClient::list()` returns folders and files with etag,
  change date, content type and the server's file id, cuts an answer at
  2,000 entries and says so, and throws on an answer it cannot parse.
  SL16.5 needs the same listing: the step that lands second reuses it.
  `StorageBrowser` with the WebDAV browser and the capabilities of `05`
  §9. The read permission in `BCONNECTIONS.BSCOPES`, checked in one
  place. The routes `GET /api/v1/storage`,
  `GET /api/v1/storage/{connection}/entries` and
  `POST`/`DELETE …/read-permission`, with complete OpenAPI and the Zod
  schemas regenerated. Each entry says whether Synaplan can read it, or
  why not, and carries the Library file and its state when it was added
  (always empty until SL20.3). The switch `STORAGE.BROWSE` with
  `FEATURE_STORAGE_BROWSE` and `STORAGE.BROWSE_PER_MINUTE`, both in
  `docs/CONFIGURATION.md`; a member probe in
  `AdminSwitchReachesMembersTest`. The listing kept for 60 seconds per
  person and folder.
- **Tests:** the listing against recorded answers of Nextcloud,
  OpenCloud and ownCloud (folders, names with spaces and umlauts, an
  empty folder, 2,001 entries, broken XML); a path that leaves the root;
  `RouteAccessProbe` for both routes with a path variable; the variable
  wins over the stored switch; no request without the read permission.
- **Done when:** the root and a subfolder of the demo account's
  Nextcloud are listed through the route, with the time of the first
  and the second call (STATUS).

### SL20.2 — A storage page to connect your own storage

- **Commit:** `feat(settings): a storage page to connect your own storage`
- **Class:** ota-candidate. **Depends:** SL20.1, §0 #39–#41, #51.
- **User flow:** J-SL-11's first half and J-SL-15, on the screens of `05`
  §5.1–§5.6.
- **What:** the section "Storage" in Preferences (`/settings/storage`)
  with the tiles, the list and the status of each storage; the form of
  `DavConnectionForm.vue` in a dialog with the three "Synaplan may"
  boxes; `RegistryConnectionRow.vue` reused for the row (U12), with the
  counts and **Add files** (off until SL20.4). The connect route tests
  before it saves and builds the WebDAV address on the server (F33); the
  Apps form uses the same route. The confirm for a connection made
  before (§5.5). The disconnect dialog of `05` §5.6 with both choices.
  The line "Manage what Synaplan reads: Storage" on the Apps pages. A
  linked cloud app as a row that says where adding starts.
- **Exit bullets** (`docs/UX_CONTRACT.md` §6):
  1. J-SL-11's first half and J-SL-15 walked in the browser (U10).
  2. Findable in ten seconds from Preferences and from Apps; a
     connection made on one page is on the other without a reload (U2).
  3. Consequence copy in five locales with the words of the master plan
     §10: what each "Synaplan may" box allows, what each choice of the
     disconnect dialog keeps and removes (U3).
  4. Empty, error and flag states: the tiles with one sentence; a failed
     test under the field it belongs to, and nothing saved; with the
     switch off no section, no line on Apps, 404 on the routes (U5, U8,
     U11).
  5. Dark, V2 and 320 px; the form's fields carry the house classes
     (U9).
- **Tests:** Vitest for the page's states (none, connected, sign in
  again, not answering, no read permission); a PHPUnit test that a
  failed test leaves no row; the erasure test covers the read
  permission.
- **Done when:** the walks are in STATUS.

### SL20.3 — Add files from a connected storage

- **Commit:** `feat(files): add files from a connected storage`
- **Class:** backend-only. **Depends:** SL20.1, SL16.2 (and with it
  SL16.1), §0 #44, #45 (Ask), #47, #48.
- **Why:** F29, F31.
- **What:** the source values `webdav` and `dropbox` in `File::SOURCES`,
  `UploadOptions`, `fileSources.ts` and the badge, with
  `tests/file-sources-in-sync.test.mjs` green. The migration for
  `BSTORAGE_ADDS` and `BSTORAGE_READS.BADDID` (`05` §13). The WebDAV
  reader of `02` §4 (`canFetch()`, `fetch()` to a stream, `version()`).
  The check on the worker: it walks the chosen folders within the limits
  of `05` §11 and the per-source limit of `04` §5.4, and counts found,
  already there, not readable, bytes, and what the plan allows. The add:
  one file row per file and `CloudFileReads::request()` with the trigger
  `added`. Stop, and the undo of the first seconds. The routes of `05` §8
  for checks and adds, with `RouteAccessProbe`. The entry of SL20.1 now
  carries the Library file and its state. The four limits in
  `docs/CONFIGURATION.md`.
- **Tests:** SG20, SG21, SG22 and SG23 against a WebDAV fixture with
  6,300 files in 12 levels; the same selection added twice adds nothing;
  an add with the storage away waits and resumes (SL16.3's behaviour,
  asserted here once it exists); the size ratchet is untouched (new
  classes under `App\Service\Storage\Connected\`).
- **Done when:** a folder of the local Nextcloud is checked and added
  from the command line (`app:storage:add --check`), its files are
  searchable, and the rate of the reads is in STATUS.

### SL20.4 — Browse your storage and add files from the Library

- **Commit:** `feat(files): browse your storage and add files from the Library`
- **Class:** ota-candidate. **Depends:** SL20.2, SL20.3, SL16.4, §0 #52.
- **User flow:** J-SL-11's second half, J-SL-12, J-SL-13 and J-SL-16's
  first half, on the screens of `05` §6.1–§6.6.
- **What:** `StorageBrowser.vue` (the dialog) with its list, tray and
  check as components of their own, each under 300 lines; the button in
  the upload bar and in an empty folder; the strip that links to GitHub
  removed; the folder picker of the upload bar reused for "Add to"; the
  states and row actions of SL16.4 reused for files that are already in
  Synaplan (U12); the progress line with **Stop adding**; the sentences
  of `05` §6.3 and §6.5 in five locales; the keyboard grid.
- **Exit bullets** (`docs/UX_CONTRACT.md` §6):
  1. J-SL-11 to J-SL-13 and J-SL-16's first half walked in the browser,
     once with the mouse and once with the keyboard only (U10).
  2. Findable in ten seconds: the button is beside "Select files"; a
     closed dialog leaves the progress line; a reload keeps it; the
     storage page's counts lead back to the files (U2).
  3. Consequence copy in five locales: what "Keep up to date" does and
     how often, what stays in the cloud, what counts against the space
     in Synaplan, what **Stop adding** keeps (U3).
  4. Empty, error and flag states: every row of `05` §6.3 and §6.5 with
     its sentence and its way out; with the switch off no button and no
     dialog (U5, U8, U11).
  5. Dark, V2 and 320 px as a full-screen sheet; SG25.
- **Tests:** Vitest for the list (folder, file, added, changed, not
  readable), the tray across folders, the check's cases and the button's
  two names; one Playwright spec for J-SL-12 against the fixture storage
  of the CI stack.
- **Done when:** the walks are in STATUS, the owner has walked J-SL-13,
  and `FEATURE_STORAGE_BROWSE` is on for `web.synaplan.com` by the
  owner's word.

### SL20.5 — A folder of a connected storage is kept up to date

- **Commit:** `feat(files): a folder of a connected storage is kept up to date`
- **Class:** ota-candidate. **Depends:** SL20.4, SL16.3, SL16.5, §0 #46,
  #49; a dated line in row 9's STATUS for CF6.1.
- **Why:** F32.
- **User flow:** J-SL-14 and J-SL-16's second half, on `05` §5.4 and §7.
- **What:** a watch on a connection (`BCLOUDWATCHES.BCONNECTIONID`, the
  accessor, the limits that exist); the comparison of SL16.5 run per
  kept folder: new files become an add of their own, changed files a
  read, missing ones are deleted with `04` §8.4's care; `BKEEPSYNCED` for
  single files; "Kept up to date" on the storage page with **Check
  now** and **Stop**; the line on the Synaplan folder's card; the
  folder that is no longer there; the delete confirmation of a Synaplan
  folder that is kept up to date.
- **Exit bullets** (`docs/UX_CONTRACT.md` §6):
  1. J-SL-14 and J-SL-16's second half walked in the browser (U10).
  2. Findable in ten seconds: the kept folder is on the storage page and
     on the Synaplan folder's card (U2).
  3. Consequence copy in five locales: what following adds, reads again
     and removes; what stopping leaves (U3).
  4. Empty, error and flag states: no kept folder shows no section; a
     storage that is away is `04`'s one line; a folder over the limit
     says so and drops nothing (U5, U8, U11).
  5. Dark, V2 and 320 px (U9).
- **Tests:** SG24; a watch of another account answers 404; the erasure
  test covers the watch.
- **Done when:** the walk is in STATUS with the times between a change
  in Nextcloud and the Library.

### SL20.6 — Browse and add files from Dropbox

- **Commit:** `feat(storage): browse and add files from Dropbox`
- **Class:** ota-candidate. **Depends:** SL20.4, §0 #43.
- **Why:** F28; the proof that a second kind is a browser and a reader
  and no new dialog.
- **What:** the scopes `files.metadata.read` and `files.content.read`;
  `DropboxClient` learns to list a folder in pages, to search, to name a
  file's `rev` and to download to a stream; the Dropbox browser and
  reader; the confirm card of `05` §5.3; "Sign in again" for a
  connection that cannot read; the Apps page's sentences in five
  locales; `docs/CONFIGURATION.md` and the setup guide name the two
  permissions the operator enables in the Dropbox app.
- **Exit bullets:** as SL20.4, walked with a Dropbox test account; the
  storage browser's component is unchanged apart from the search field
  (SG25).
- **Tests:** the client against recorded answers (pages, a cursor that
  expired, a file that moved); SG20 for Dropbox.
- **Done when:** J-SL-12 is walked with Dropbox (STATUS). The body of
  the pull request says what a chart install has to do: nothing new in
  the chart, two permissions in the operator's Dropbox app.
