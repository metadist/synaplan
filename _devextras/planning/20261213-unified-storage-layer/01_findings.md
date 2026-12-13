# Findings — how Synaplan keeps files today

Read on `main` @ `9df0c351b` (2026-12-13) and `metadist/synaplan-charts`
@ `c195f09eb` (2026-12-10). Every number comes from a command in
[`STATUS.md`](./STATUS.md). "By reading" means the code was read, not run.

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
