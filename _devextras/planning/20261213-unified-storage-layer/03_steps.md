# Steps — one card per pull request

Each card is one branch, one pull request and one green `All Checks
Passed`, per the loop in the root [`AGENTS.md`](../../../AGENTS.md). The
class is the release class of `.github/mobile-impact-policy.json`; every
path below falls under an existing class (`backend/**`, `frontend/src/**`,
`docs/**`, `deploy/**`, `_devextras/**`). "§0 #n" is a row of the
decision table in [`00_master_plan.md`](./00_master_plan.md); "F n" a
finding in [`01_findings.md`](./01_findings.md); "§n" without a file is
[`02_design.md`](./02_design.md).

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
- **Class:** ota-candidate. **Depends:** SL10; SL16 for the linked state.
- **User flow:** part of J-SL-2 and J-SL-5. The file details in Library
  answer U7's "where did it come from" with one line: "Stored in
  Synaplan" or "Linked from Nextcloud · Open in Nextcloud".
  Administrators also see the location's name. No new control.
- **Exit bullets:**
  1. J-SL-2 and J-SL-5 walked (U10).
  2. The line is on the open file, not in a dialog (U2, U7).
  3. Five locales, words of the master plan §10 (U3).
  4. Unknown placement shows nothing; a linked file whose source is
     offline shows the sentence of §16 (U5, U8).
  5. Dark, V2 and 320 px (U9).

## Phase 3 — linked files

### SL16 — Linked files are read from their source

- **Commit:** `feat(storage): linked files are read from their source`
- **Class:** backend-only. **Depends:** SL10, §0 #17, #18 (row 9), #19.
- **What:** `SourceReader` and the readers of §10 (WebDAV folder
  connection, linked cloud through a pickup by id, mail attachment); the
  read-through cache; `retain_source=0` sets `BSTORE = 'source'` instead
  of leaving a path to nothing; download, chat attachment, file work and
  re-read work for linked files; the quota rule of §0 #19. Nothing in the
  database records an old `retain_source=0` upload, so a command marks as
  `source` the rows SL0's audit finds without bytes whose source has a
  reader, and lists the rest.
- **Tests:** each reader against a fixture (row 9's reference client
  `_devextras/testing/cloud-apps/fixture-app/` for the pickup, the local
  Nextcloud of row 9's environments for WebDAV); SG10; a shared folder
  read by a second person goes through the owner.
- **Done when:** J-SL-5 walked on the dev stack with the local Nextcloud
  (`10_local_environments.md` of row 9).

### SL17 — Storage locations, moving files and linked files in the docs

- **Commit:** `docs: storage locations, moving files and linked files`
- **Class:** no-app-impact. **Depends:** SL13, SL16.
- **What:** `docs/STORAGE.md` (stores, variables, moves, linked files,
  failure sentences); `docs/CONFIGURATION.md`; `deploy/README.md` backups
  for object stores and the audit manifest; `docs/INSTALLATION.md`: an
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
- **Class:** ota-candidate. **Depends:** SL16, §0 #20, row 9's go.
- **User flow:** a new journey in row 9's set: in the cloud app's "Make
  searchable" dialog and in a Keep-searchable watch, a choice "Keep a copy
  in Synaplan" (default) or "Only keep it searchable"; in Synaplan, "Keep
  a copy" and "Only keep a link" on a cloud file. Exit bullets as SL15,
  plus row 9's parity rule for the three apps.
