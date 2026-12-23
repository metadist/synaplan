# Findings — how Synaplan keeps files today

Read on `main` @ `9df0c351b` (2026-12-13) and `metadist/synaplan-charts`
@ `c195f09eb` (2026-12-10). §9 and F17–F25 were read on `main` @
`6c67d0cc3` (2026-12-22), with the three cloud apps at
`synaplan-nextcloud` @ `29ecb04`, `synaplan-opencloud` @ `1d6d804` and
`synaplan-owncloud-online` @ `6008f05`. §10 and F26–F33 were read on
`main` @ `5a439778f` (2026-12-22). Every number comes from a command
in [`STATUS.md`](./STATUS.md). "By reading" means the code was read, not
run.

## 1. Where the bytes are

One directory holds every byte Synaplan keeps for people:
`backend/var/uploads` (`app.upload_dir` in `config/services.yaml`). Web,
worker and scheduler mount the same volume in every deploy file
(`deploy/compose.yaml`, `deploy/quickstart/compose.yaml`,
`deploy/coolify/synaplan.yaml`). `web.synaplan.com` runs three web nodes
on one NFS mount; `FileHelper::resolvePathNfs()` and `fileExistsNfs()`
work around its attribute cache.

The layout comes from `UserUploadPathBuilder` and
`FileStorageService::generateStoragePath()`:

```text
var/uploads/
  13/000/00013/2026/12/offer_1765650000_a1b2c3d4.pdf    a file of account 13
  13/000/00013/2026/12/clip_1765650000_9f8e7d6c_thumb.jpg  its thumbnail
  13/000/00013/plugins/synamail/{backend,frontend,up}    plugin links (symlinks)
  og/12/abc123def456.jpg                                 preview of a shared chat
  widget-icons/13/000/00013/2026/12/wicon_….png          a chat widget's icon
  generated_abc123.png                                   legacy flat media
```

Kinds of object in the tree:

| Kind | Named by | Lifetime | Can be rebuilt |
| --- | --- | --- | --- |
| File content | `BFILES.BFILEPATH` | the file row | no |
| Thumbnail | `BFILES.BTHUMBPATH` (`{name}_thumb.jpg`) | the file row | yes (`ThumbnailService`, `DocumentThumbnailDispatcher`) |
| Export cache (PDF of an office file) | sibling of the file (`DocumentExportService::cachedRelativePaths()`) | until the file changes | yes (Collabora) |
| Preview of a shared chat | `BCHATS.BOGIMAGEPATH` (`og/…`) | the share | yes (`OgImageService::generateOgImage()`) |
| Chat widget icon | an absolute URL in the widget's settings (`WidgetController::uploadIcon()`, `widget-icons/…`) | the widget | no; third-party pages embed the URL |
| Message media | `BMESSAGES.BFILEPATH` (`LONGTEXT`), often in the `/api/v1/files/uploads/…` form | the message | no; `app:files:backfill-media` gives generated media a file row |
| Plugin install | symlinks under `{account}/plugins/{name}/` (`PluginManager`) | the install | yes; it is code, not data |
| Staging copy | `BFILES.BSTAGEPATH` | — | no writer on `main`; only `FileListService` clears it |

Outside the tree, `MeetingNoteStore` writes saved meeting transcripts as
JSON into `var/meeting-notes`. No compose file in this repository mounts
that directory.

## 2. How a file is referenced

Every table that points at a file uses its id, `BFILES.BID`:

| Holder | Reference |
| --- | --- |
| MariaDB chunks | `BRAG.BMID` (the file id; no foreign key) |
| Qdrant points | point id `doc_{userId}_{fileId}_{chunkIndex}` (`VectorChunk::getPointId()`), payload `file_id` (`QdrantVectorStorage::buildPayload()`) |
| Ctrl+K search | `refId` = the file id (`FileDocumentSource`) |
| Message attachments | `BMESSAGE_FILE_ATTACHMENTS.BFILEID` (`Message::$files`) |
| Public links, project files, revisions, cloud copies, pickups, watch items, Notion watches | `BFILEID` (`BFILELINKS`, `BPROJECTFILES`, `BDOCUMENT_REVISIONS`, `BCLOUDDELIVERIES`, `BCLOUDPICKUPFILES`, `BCLOUDWATCHITEMS`, `BNOTIONWATCHES`) |
| Knowledge answers | `file_id` in the tool result (`KnowledgeSearchHelper`) |

**The "embedded vectorization reference" is the file id, not a
location.** No chunk, point or search document holds a path, a store or a
URL. Re-vectorizing reads the stored text (`BFILETEXT`) and touches the
bytes only when that text is empty (`FileUploadService::reVectorize()`).
So moving bytes needs no write to any vector, as long as the file id stays.

The one time a vector reference had to change shows why the id must stay:
`Version20261207180000` re-keyed WordPress wizard chunks from message ids
to file ids in MariaDB and left Qdrant alone, because Qdrant point ids
embed the file id.

The location is `BFILES.BFILEPATH`, a path relative to the upload
directory. That same string is also:

- **the public address.** `/api/v1/files/uploads/{path}`
  (`StaticUploadController`) and `/up/{path}` (`FileServeController`)
  serve by path. The `/api/v1/files/uploads/…` form is stored in
  `BMESSAGES.BFILEPATH`, written into message text, handed to WhatsApp and
  to image-to-video providers, and saved as an absolute URL for widget
  icons that other websites embed. 39 files in `src/` build that prefix.
- **an ownership check.** `MediaMarkerReader::isOwnStoredFile()` accepts a
  model's `[IMAGE:…]` marker only when the path starts with the account's
  own directory.
- **a capability.** `AnonymousMediaGate` serves a file without a session
  when its name carries 128 random bits.

A path lookup has no index: `BFILES` declares none on `BFILEPATH`
(`Version20260417000000`, the entity's index list), and
`BMESSAGES.BFILEPATH` is `LONGTEXT`. `StaticUploadController::resolveFileContext()`
queries both by path on every owner-checked request.

## 3. How bytes come in

Every way in ends as a local copy:

| Way in | Code | What is kept |
| --- | --- | --- |
| Library upload, chat attachment, API upload | `FileController::uploadFiles()` → `FileUploadService` → `FileStorageService::storeUploadedFile()` | a copy |
| Nextcloud, OpenCloud, ownCloud.online apps | the same upload with `source`, `source_id`, `source_etag`, `overwrite`, `keep_synced`, `retain_source` | a copy; with `retain_source=0` the bytes are deleted after the vectors exist |
| Overwrite in place (CORE-4) | `FileUploadService::overwriteFileEntity()` | new bytes under a new path, same file id, old vectors deleted, text re-read |
| Watched folders (Keep searchable) | `WatchUpload::receive()` → `FileStorageService` | a copy per version |
| Fetch during a run, linked cloud | `FolderFetchRunner::fromCloud()` → pickup (`PickupService`) | a new hidden file row per file |
| Fetch during a run, WebDAV folder | `FolderFetchRunner::storeWorkingCopy()` → `storeRawContent()` | a new hidden file row per file |
| Mail as files, WhatsApp, Telegram, Notion, compute output, generated media | `MailFileIntake`, `WhatsAppService`, `NotionFilePush`, `ComputeArtefactStore`, `GeneratedFileRegistrar`, `MediaUploadStore` and others | a copy |

`retain_source=0` is the only "reference instead of copy" mode, and it is
half done: `FileUploadService::discardStoredBinary()` deletes the bytes but
leaves `BFILEPATH` naming the deleted file. A download then answers
"File not found on disk" (`FileController::downloadFile()`; only generated
documents are rebuilt from their text). File work, attachments and a
re-read fail the same way. Nothing fetches the bytes from the source again.

The quota sums `BFILESIZE` over all of a person's rows
(`StorageQuotaService::getStorageUsage()`), so those files still count in
full.

## 4. How bytes go out

- **Served.** 8 controllers stream a file from disk with
  `BinaryFileResponse` (`FileController`, `StaticUploadController`,
  `FileServeController`, `PublicFileController`, `GuestChatController`,
  `WidgetExportController`, `CloudDeliveryController`, `WopiController`);
  `PluginAssetResponder` does the same for plugin code. Range requests for
  video seeking come from `BinaryFileResponse::prepare()`.
- **Copied out.** `DestinationProvider::send()` with `webdav`, `dropbox`,
  `platform` (row 9's notify-then-fetch), `email`, `share_link` and the
  calendar targets `caldav` and `m365_calendar`. They read the local file.
- **Read by tools that need a path.** ffmpeg (with
  `FfmpegLocalInput::OPTIONS`, so it reads only the local file system),
  ffprobe, Whisper, `pdftoppm` and the PDF text layer, the HEIC
  converter, C2PA signing, the Collabora export cache, the sandbox's
  mounted inputs (`CodeRunRunner`).
- **Rewritten in place.** `DocumentRevisionService::writeBinary()` and
  `restore()` render a document into the same path; WOPI saves
  (`WopiFileUpdate`) and C2PA marks (`ContentCredentialsMark`) also write
  the same path.

## 5. Who touches the directory

74 classes hold the directory as a string (`$uploadDir` or `$uploadsDir`).
They are wired by 57 bindings in `config/services.yaml` and 9 `#[Autowire]`
attributes, use the property 158 times and build paths themselves.
`getFilePath()` is called 136 times in 71 files. `FileStorageService`,
the closest thing to a storage service, is injected into 30 classes, but
it is not the only writer.

| Area | Classes holding the directory |
| --- | --- |
| `App\AI` (providers, speech, vision, `AiFacade`) | 20 |
| `Service/File`, `Service/Document`, `Service/Office` | 19 |
| `Service/Media`, `Service/Message`, `MessageHandler` | 13 |
| Other services (compute, desktop, mail reply, guard, research PDF reader, Telegram, vision encoder, WhatsApp, extraction probe, upload sandbox subscriber) | 11 |
| Controllers | 6 |
| `Service/Multitask` runners | 5 |

Some providers write generated media straight into the directory (for
example `XaiProvider`, `MistralProvider`, `OpenAISpeech`, `GoogleSpeech`,
`PiperProvider`). 86 test files name the directory.

Erasure walks the account's directory with `glob()` (`FileEraser`).
Plugin installs and their assets are found through
`FileStorageService::getUserBaseAbsolutePath()`.

## 6. Deployments

- **Compose.** One `uploads` volume or `./data/uploads` bind, shared by
  web, worker and scheduler.
- **Helm chart.** `persistence.uploads` asks for a `ReadWriteMany`
  volume of 10 GiB and is off by default ("REQUIRED for production").
  Its comments say the worker, the scheduler and every second web
  replica share it, so they need `ReadWriteMany` storage or affinity that
  keeps them on one node (`charts/synaplan/values.yaml`,
  `templates/pvc.yaml`). Row 22 makes the processes interchangeable but
  does not address this volume.
- **Backups.** `deploy/scripts/pre-backup.sh` tars `data/uploads` with a
  SHA-256 manifest; `post-restore.sh` verifies it and swaps the directory.
  The script refuses a tree that contains any symlink.
- **AWS.** The data volume of the instance holds database, uploads and
  vectors (`deploy/aws/cloudformation/architecture.md`).

## 7. Findings

| # | Prio | Finding | Evidence |
| --- | --- | --- | --- |
| F1 | P1 | Vectors, search documents and every other table reference a file by id, never by location. A move of bytes needs no vector write. | §2; `VectorChunk::getPointId()`, `RagDocument`, `FileDocumentSource`, `FileUploadService::reVectorize()` |
| F2 | P1 | The storage path is also the public address, an ownership check and a capability, and it is stored in messages, message text, widget settings on third-party pages and links already sent. It cannot change. | §2; `StaticUploadController`, `MediaMarkerReader`, `AnonymousMediaGate`, `WidgetController` |
| F3 | P1 | There is no storage layer. 74 classes reach the directory by hand, 8 controllers stream from disk, providers write into it. Supporting a second place for bytes today means touching all of them. | §5 |
| F4 | P1 | Every import from a cloud ends as a local copy, and each way in writes its own: app uploads, overwrites, watches, pickups and WebDAV reads. | §3 |
| F5 | P1 | `retain_source=0` drops the bytes and leaves a path to nothing: download, attachment, file work and re-read fail; the quota still counts the file. | §3; `FileUploadService::discardStoredBinary()`, `FileController::downloadFile()`, `StorageQuotaService` |
| F6 | P2 | More than one process needs one shared volume: NFS for the three web nodes, `ReadWriteMany` in the chart. There is no object storage option. | §1, §6 |
| F7 | P2 | No integrity data: no checksum per file, no command that lists rows whose bytes are missing or bytes without a row. Lost binaries are a known class (issue #1190). | `File`; `FileController::regenerateMissingBinary()` |
| F8 | P2 | Plugin installs are symlinks in the account's upload directory, and the self-host backup refuses any symlink there. By reading, a `deploy/` install where one person installed a plugin cannot be backed up. | `PluginManager::installPlugin()`; `deploy/scripts/pre-backup.sh` |
| F9 | P2 | The plugin link `up` resolves to the shard directory one level above the account directory its comment names (checked with a scratch symlink). In an install with more than 100,000 accounts that directory holds other accounts. Nothing on `main` reads through it. | `PluginManager::installPlugin()`; STATUS |
| F10 | P2 | Saved meeting transcripts live in `var/meeting-notes`, which no compose file mounts. By reading, they are lost when the backend container is recreated, and each web container has its own. | `MeetingNoteStore`; `services.yaml`; compose files |
| F11 | P2 | A by-path lookup scans `BFILES` and `BMESSAGES` on every owner-checked media request: `BFILEPATH` has no index on either table. | §2 |
| F12 | P3 | Vector storage already has the shape files lack: an interface, a facade, a provider chosen from the environment or `BCONFIG`, a per-file copy that reuses embeddings, and an admin page. | `VectorStorageInterface`, `VectorStorageFacade`, `VectorStorageConfig`, `VectorMigrationService`, `/admin/vectors` |
| F13 | P3 | Copies out already use adapters (`DestinationProvider`), and `WebDavClient` covers PROPFIND, MKCOL, PUT, GET and listing with the SSRF guard, HTTPS only and no redirects. It has no DELETE, MOVE, Range or ETag yet. | `Service/Destination`, `Service/Dav/WebDavClient.php` |
| F14 | P3 | Several file classes are frozen by the size ratchet: `FileController` 1,887 lines and 25 constructor parameters, `FileProcessor` 1,618 and 17, `FileUploadService` 1,009 and 12, `StaticUploadController::serve()` 153 lines. A migration must swap `string $uploadDir` for the store, not add a parameter. | `backend/tests/Architecture/sizeRatchetBaseline.json` |
| F15 | P3 | Settings must be set from the environment, and a value stored encrypted cannot be pinned through `CONFIG_*`. Storage credentials therefore come from the environment. | `AGENTS.md` "Configured from the environment"; `ConfigEnvOverride` |
| F16 | P3 | Backups cover a local directory only. An object store needs its own backup and a manifest Synaplan can check. | `deploy/scripts/pre-backup.sh`, `post-restore.sh` |
| F17 | P1 | A new version deletes the old one before it is read. An overwrite removes the stored file, the vectors and the text first; a re-vectorize removes the vectors first; the new vectors are then written window by window. Meanwhile the file is in no answer, and when the read fails it has no text and no vectors left. | §9; `FileUploadService::overwriteFileEntity()`, `reVectorize()`, `VectorizationService::vectorizeAndStore()` |
| F18 | P2 | A re-vectorize of a file whose source changed embeds the stored text of the version before and clears the "changed" mark. The new version was never read, and nothing says so any more. | §9; `FileUploadService::reVectorize()` |
| F19 | P1 | A cloud file that changed at its source empties the Library list of its owner. The list answers `vector_state: "stale"`, the page's schema does not know that value, the parse throws and no file is shown. Reproduced on the dev stack. A defect of today; it gets its own fix. | §9; `CloudSourceEvents::changed()`, `FileListService`, `frontend/src/services/filesService.ts`; STATUS |
| F20 | P2 | A cloud file is read inside the upload request: extraction and embedding run while the app waits. Nothing is retried, nothing remembers a read that failed, and a burst of changes reads every version. | §9; `FileUploadService` (the upload path), `messenger.yaml` |
| F21 | P2 | Nobody asks for "do not keep the file". `retain_source` defaults to keeping, and none of the three cloud apps sends it. Whether a cloud file is linked has to be decided in Synaplan. | §9; `FileController::uploadFiles()`, `UploadOptions`; STATUS |
| F22 | P1 | Synaplan cannot ask a cloud app for one file. A pickup selects by folder and pattern, inside the person's read scope, at most 20 times an hour per person, with up to 50 files and 200 MB. A file made searchable on its own, outside a folder the person lets Synaplan read, cannot be fetched again. | §9; `PickupService`, `PickupScope` |
| F23 | P2 | A "changed" event marks the file and does not record the version it announces. Nothing can tell later which version is wanted. | §9; `CloudSourceEvents::changed()` |
| F24 | P3 | The WebDAV client cannot follow a file: its listing asks for name, size and type only (no etag, no file id), and `get()` reads a file into one string. Adds to F13. | §9; `WebDavClient::list()`, `get()` |
| F25 | P3 | The Library does not update by itself: no poll and no realtime subscription, so a state changes only on a reload. Of a cloud file it shows the source badge and the pill, with no word for "changed" or "kept up to date". The chat's file picker polls every 2 seconds; the realtime channel `user:{id}` carries chats, media jobs and approvals and nothing about files. | §9; `FilesView.vue`, `FileVectorPill.vue`, `FileSelectionModal.vue`, `stores/mediaJobs.ts`, `stores/approvals.ts` |
| F26 | P1 | A person cannot look into a connected storage from Synaplan. No route answers the content of a connection and the frontend has no such call. The only listing is the chat's `fetch_from_folder`, one folder into a run. | §10; `rg -n "->list\(" backend/src` |
| F27 | P1 | The WebDAV listing cannot carry a browser: it leaves folders out, returns name, path and size only, has no pages, and reads an answer it cannot parse as an empty folder. Adds to F24. | §10; `WebDavClient::list()`, `parseListing()` |
| F28 | P1 | No connection was made to read files. Dropbox asks for `account_info.read` and `files.content.write`, Microsoft 365 for mail and calendar, and the Apps page says "Synaplan does not browse your other files." A WebDAV app password can read everything, and its page describes it as a place to save results. | §10; `DropboxOAuthConfig::SCOPES`, `MicrosoftOAuthConfig::SCOPES`, `tools.json` |
| F29 | P2 | A file from a connection has no source of its own: `File::SOURCES` has no `webdav` and no `dropbox`. A working copy of `fetch_from_folder` takes the channel's word or `api`, keeps no version and is deleted after a day. | §10; `File::SOURCES`, `FolderFetchRunner::storeWorkingCopy()` |
| F30 | P2 | The way to connect is far from the files. Preferences has no storage section, connections are under Apps → "Cloud folders & calendar", and the Library's only hint is a strip at the bottom whose buttons open the cloud apps on GitHub. | §10; the dev stack, 2026-12-22 |
| F31 | P2 | Everything that makes a file searchable starts from an upload request: `FileUploadService::uploadBatch()` takes uploaded files. Adding from a storage needs the worker reads of `04`, not a third path. | §10; `FileUploadService` |
| F32 | P3 | Following a connection is prepared and unused: `BCLOUDWATCHES.BCONNECTIONID` exists, no code reads it, and `app:cloud-watches:sweep` does nothing for WebDAV. Row 9 planned the scan as CF6.1. | §10; `Entity/CloudWatch.php`, row 9 `06_sprints.md` |
| F33 | P3 | A WebDAV connection whose first test fails is kept: the form creates, tests, and returns on a failure without removing the row. The WebDAV address is put together in the browser. | §10; `DavConnectionForm.vue`, `createAndTest()` |

## 8. What is fine — do not "fix" it

- **The file id as the one reference.** Keep it. It is why a move can be
  invisible to vectors, search, shares, projects and the cloud apps.
- **The key scheme.** It shards by account, carries randomness for the
  anonymous-media rule and is already in URLs everywhere. A new store
  keeps it byte for byte.
- **The source columns.** `BSOURCE`, `BSOURCEINSTANCE`, `BSOURCEID`,
  `BSOURCEETAG`, `BKEEPSYNCED` and `BSOURCEDELETEDAT` already locate a
  cloud file and its version (row 9, CORE-4). A linked file needs no new
  locator for linked clouds.
- **Row 9's protocols.** Pickups, copies, watches and source events stay
  the way the apps talk to Synaplan. This plan reads through them.
- **The vector layer.** MariaDB `VECTOR` and Qdrant stay as they are.
- **The source events and the restore window.** `changed`, `moved`,
  `deleted` and `restored`, the 7 days in which a deleted file can come
  back, and the lock per file that keeps a delete and a write apart
  (`CloudFileIndexGuard`). The read process uses them as they are.
- **The apps' file states.** `searchable`, `adding`, `updating`,
  `changed`, `failed`, `none` (`CloudFileState`). The Library should
  speak them too.
- **The stored text.** `BFILETEXT` holds a file's whole text, so new
  vectors for a new embedding model need no bytes.

## 9. How a cloud file is read and read again

Added on 2026-12-22 for [`04_cloud_file_reads.md`](./04_cloud_file_reads.md).

**The first read.** A cloud app uploads the file to
`POST /api/v1/files/upload` with `source`, `source_id`, `source_etag`
and optionally `overwrite` and `keep_synced`. The request stores the
bytes, extracts the text and embeds it before it answers
(`FileUploadService`, the upload path; the Nextcloud app reads
`vectorized` and `chunks_created` from the answer). No queue is involved:
`messenger.yaml` has a lane `async_extract` for "file extraction" that
the worker reads by default (`SYNAPLAN_WORKER_TRANSPORTS`; the chart's
`worker.transports` replaces the list when it is set) and no message is
routed to.

**A change.** The app sends a `changed` event. The Nextcloud and
ownCloud.online apps send it, and `moved`, `deleted` and `restored`,
from listeners; the OpenCloud app compares the etags it kept and sends
`changed` and `deleted` only (`sources.go`). `CloudSourceEvents`
sets `BSTALE` and the vector state `stale`, keeps the vectors, and does
not store the announced version. For a file that is kept up to date
(`BKEEPSYNCED`) the answer lists it under `reupload`, and the app uploads
the new version with `overwrite`. `overwriteFileEntity()` then, in this
order: deletes the stored file of the version before, deletes its
vectors, stores the new path, empties `BFILETEXT`, clears the mark and
sets the state to pending. Only after that is the new version read. A
failure at this point leaves a file without text and vectors.

**A re-vectorize** (`reVectorize()`, called by the Library action, the
prompt editor, project files and the `restored` event) deletes the
vectors first, embeds `BFILETEXT` when it is not empty, and clears the
"changed" mark on success. The new vectors are written in windows of 8
chunks (`VectorizationService::EMBED_BATCH_SIZE`); a failure deletes
what was written.

**A delete.** `deleted` sets `BSOURCEDELETEDAT`, deletes the vectors at
once under the lock `cloud-file-index:{id}` and hides the file (the
Doctrine filter `source_deleted`). `restored` within 604,800 seconds
embeds the stored text again. `app:cloud-files:reap` removes the rest
after the window (every 15 minutes on the scheduler).

**Asking the cloud.** Synaplan can ask a cloud app for files only through
a pickup: it notifies the app, the app claims a ticket (600 seconds),
lists, and uploads what Synaplan accepts. The selector is a folder
(`folder_id` or `folder_path`) with a pattern; `PickupScope` allows it
only inside the person's read scope; `PickupService::HOUR_LIMIT` is 20
per person, `MAX_FILES` 50, `MAX_BYTES` 200 MiB, `MAX_FILE_BYTES`
100 MiB. There is no selector for one file by its id.

**What the Library shows.** The list returns `vector_state` as stored,
including `stale`. `fileVectorStateSchema` in `filesService.ts` lists
`none`, `pending`, `vectorized`, `failed` and `not_applicable`, and
`listFiles()` parses the answer strictly. With one changed cloud file the
parse throws ("Failed to load files: ZodError") and the list is empty.

## 10. How a person connects a storage, and what Synaplan can list

Added on 2026-12-22 for [`05_connect_and_browse.md`](./05_connect_and_browse.md).

**Connections.** A connection is a row in `BCONNECTIONS` that belongs to
one person (`BOWNERID`), with a type (`webdav`, `caldav`, `dropbox`,
`m365` and others), a status, a JSON of scopes (`BSCOPES`) and a JSON of
settings. Its secret is in the credential vault, not in the row. The
routes are `GET`, `POST`, `PATCH` and `DELETE` under
`/api/v1/connections` and `POST …/{id}/test`. No route limits how many a
person has. A WebDAV connection keeps `base_url`, `username`, the folder
for results (default "Synaplan") and what to do on a name conflict.

**Where a person finds them.** `/channels/connections` redirects to the
Apps pages. Apps → "Cloud folders & calendar" (`/apps/webdav`) has the
WebDAV form: Nextcloud or ownCloud, OpenCloud, or another WebDAV address;
server, username, app password, the folder for results and, for
Nextcloud, a calendar. The form creates the connection and then tests
it; a failed test shows an error and leaves the connection in the list.
Dropbox and Microsoft 365 have their own Apps pages with a sign-in; an
administrator enables the provider once (`DROPBOX.*`, `M365.*`), then
each person connects their own account. Preferences (`/settings`) has
the sections Profile, Language & appearance, Chat & AI, Data & privacy,
Billing, Security, App, Legal and Delete account.

**What can be listed.** `WebDavClient::list()` sends a PROPFIND with
depth 1 for `displayname`, `getcontentlength` and `resourcetype`, skips
every collection and returns name, path and size. `get()` returns the
file as one string. The client allows HTTPS only, uses the SSRF guard
with pinned DNS, follows no redirect and waits 20 seconds.
`DropboxClient` can ask for the account and upload a file.
`GraphClient` reads and sends mail and creates calendar entries.

**The one reader that exists.** The chat tool `fetch_from_folder`
(`FolderFetchRunner`) lists or fetches one folder, without subfolders,
from a WebDAV connection or through a pickup from a linked cloud, within
the pickup's limits (50 files, 200 MiB, 100 MiB per file). What it
fetches are working copies: hidden from the Library, deleted after 24
hours, without a version.

**What the Library offers.** An upload bar with "Select files", "New
folder" and the target folder; folders as cards; a list of all files; a
strip "Synaplan integrates with leading file-sharing solutions" with a
button per cloud app. A Synaplan folder is a `group_key`: it can be
created, shared, used in a chat and deleted, and it exists on the server
from its first file on. The sources the Library can name are in
`fileSources.ts`, which mirrors `File::SOURCES`.

**Following.** Row 9's watches belong to a linked cloud app
(`BIDENTITYID`). The column for a connection is there and unused. A
person may have 20 watches (`WatchLimits::DEFAULT_PER_PERSON`).
