# Unified storage layer — STATUS

Step log for [`00_master_plan.md`](./00_master_plan.md). A walk or a run
is an entry here, not a chat message. Numbers come from commands, with
the command next to them.

| Step | State | PR | Notes |
| ---- | ----- | -- | ----- |
| SL0 | not started | — | |
| SL1 | not started | — | waits for SL0, §0 #1; the production numbers need the owner |
| SL2 | not started | — | |
| SL3 | not started | — | |
| SL4 | not started | — | |
| SL5 | not started | — | read row 22's S3 first |
| SL6 | not started | — | |
| SL7 | not started | — | waits for §0 #16 |
| SL8 | not started | — | waits for §0 #15; read rows 43 and 18 first |
| SL9 | not started | — | waits for §0 #23 |
| SL10 | not started | — | waits for §0 #6 (Ask), #10, #14 |
| SL11 | not started | — | waits for §0 #7 |
| SL12 | not started | — | waits for §0 #5 (Ask), #8, #22 (Ask) |
| SL13 | not started | — | waits for §0 #6 (Ask), #9, #11–#13 |
| SL14 | not started | — | |
| SL15 | not started | — | |
| SL16.1 | not started | — | waits for §0 #26; needs no other step |
| SL16.2 | not started | — | waits for §0 #27, #34 (Ask) |
| SL16.3 | not started | — | waits for §0 #31, #34 (Ask), #35 (Ask) |
| SL16.4 | not started | — | |
| SL16.5 | not started | — | the cloud apps' half waits for §0 #18 (row 9) |
| SL16.6 | not started | — | waits for SL2 and §0 #28–#30, #34 (Ask) |
| SL16.7 | not started | — | waits for SL3, SL5, SL6 and §0 #17–#19, #25, #37, #38 |
| SL16.8 | not started | — | |
| SL17 | not started | — | |
| SL18 | not started | — | waits for §0 #21 |
| SL19 | not started | — | waits for §0 #20 and row 9 |
| SL20.1 | not started | — | waits for §0 #41, #50; needs no other step |
| SL20.2 | not started | — | waits for §0 #39–#41, #51 |
| SL20.3 | not started | — | waits for SL16.2 and §0 #44, #45 (Ask), #47, #48 |
| SL20.4 | not started | — | waits for SL16.4 and §0 #52 |
| SL20.5 | not started | — | waits for SL16.5 and §0 #46 (row 9), #49 |
| SL20.6 | not started | — | waits for §0 #43; the operator's Dropbox app needs two permissions |

## Plan written, 2026-12-13

Read on `main` @ `9df0c351b` and `metadist/synaplan-charts` @ `c195f09eb`.
Commands run from the repository root unless a path says otherwise.

| What | Command or place | Result |
| --- | --- | --- |
| Container bindings of the directory | `rg -c "%kernel.project_dir%/var/uploads" backend/config/services.yaml` | 57 |
| `#[Autowire]` attributes naming it | `rg -o "Autowire\('%app.upload_dir%'\)\|Autowire\('%kernel.project_dir%/var/uploads'\)" backend/src \| wc -l` | 9 |
| Classes holding the directory | `rg -l '\$uploadDir\|\$uploadsDir' backend/src \| wc -l` | 74: `App\AI` 20, File/Document/Office 19, Media/Message/handlers 13, other services 11, controllers 6, task runners 5 (the same command per directory) |
| Uses of the property | `rg -o 'this->uploads?Dir\b' backend/src \| wc -l` | 158 |
| `getFilePath()` calls | `rg -o 'getFilePath\(\)' backend/src \| wc -l`; `rg -l … \| wc -l` | 136 in 71 files |
| Controllers streaming from disk | `rg -l 'new BinaryFileResponse' backend/src/Controller` | 8 |
| Files building the serve prefix | `rg -l 'files/uploads/' backend/src \| wc -l` | 39 |
| Classes injecting `FileStorageService` | `rg -l 'FileStorageService \$' backend/src \| wc -l` | 30 |
| Test files naming the directory | `rg -l 'uploadDir\|uploadsDir\|var/uploads' backend/tests \| wc -l` | 86 |
| Vector reference | `backend/src/Service/RAG/VectorStorage/DTO/VectorChunk.php` `getPointId()`; `QdrantVectorStorage::buildPayload()`; `RagDocument` | `doc_{userId}_{fileId}_{chunkIndex}`; payload without a path; `BRAG.BMID` is the file id |
| Search index reference | `backend/src/Service/SmartSearch/Index/Source/FileDocumentSource.php` | `refId` is the file id |
| Re-keying vectors once | `backend/migrations/Version20261207180000.php` | MariaDB chunks moved to file ids; Qdrant left alone because its point ids embed the file id |
| Index on the path | `rg -n "BFILEPATH" backend/migrations \| rg -i "index\|key "` | none; `BMESSAGES.BFILEPATH` is `LONGTEXT` (`Version20260417000000`) |
| Bytes dropped with `retain_source=0` | `FileUploadService::discardStoredBinary()`; `FileController::downloadFile()` | bytes deleted, `BFILEPATH` kept; download answers "File not found on disk" unless the file is a generated document |
| Quota | `StorageQuotaService::getStorageUsage()` | `SUM(BFILESIZE)` over every row of the account |
| Plugin link target | scratch tree: `mkdir -p u/13/000/00013/plugins/demo u/13/000/100013 && ln -s ../../../ u/13/000/00013/plugins/demo/up && cd u/13/000/00013/plugins/demo/up && pwd -P && ls` | resolves to `u/13/000`, which lists `00013` and `100013` |
| Readers of that link | `rg -n "/up/\|'up'\|\"up\"" backend/src/Service/Plugin backend/src/Controller/Plugin plugins` | only `PluginManager`, which creates and checks it |
| Backup and symlinks | `deploy/scripts/pre-backup.sh`, the `find "$DATA_DIR/uploads" -type l` check | exits 1 on any symlink in the uploads directory |
| Mounts of `var/` in production compose files | `rg -n "/var/www/backend/var" deploy/compose.yaml deploy/quickstart/compose.yaml deploy/coolify/synaplan.yaml docker-compose-minimal.yml` | uploads, Whisper models and cache; never `var/meeting-notes` |
| Chart uploads volume | `charts/synaplan/templates/pvc.yaml`, `charts/synaplan/values.yaml` in `metadist/synaplan-charts` | `accessMode` defaults to `ReadWriteMany`, 10 GiB, `enabled: false` ("REQUIRED for production"); worker, scheduler and a second web replica must share it or stay on one node |
| Frozen file classes | `rg -n "FileController\|FileProcessor\|FileUploadService\|StaticUploadController" backend/tests/Architecture/sizeRatchetBaseline.json` | `FileController` 1,887 lines and 25 parameters; `FileProcessor` 1,618 and 17; `FileUploadService` 1,009 and 12; `StaticUploadController::serve` 153 lines |
| Sources a file can have | `File::SOURCES` | 17 values |
| Release classes of the new paths | `.github/mobile-impact-policy.json` | `backend/**` backend-only, `frontend/src/**` ota-candidate, `docs/**` and `deploy/**` no-app-impact, `_devextras/**` listed |
| Step prefix free | `rg -n "\bSL[0-9]+\b\|J-SL-" _devextras/planning` before this folder | no match |

No code was changed and nothing was run against an installation. F8 and
F10 are by reading; SL1 checks both on a `deploy/` install.

## Revised for cloud files, 2026-12-22

The owner asked for a cache and a solid process for reading a cloud file
and reading it again. The answer is
[`04_cloud_file_reads.md`](./04_cloud_file_reads.md); SL16 became
SL16.1–SL16.8. Read on `main` @ `6c67d0cc3`, with `synaplan-nextcloud` @
`29ecb04`, `synaplan-opencloud` @ `1d6d804` and
`synaplan-owncloud-online` @ `6008f05`. Commands run from the repository
root unless a path says otherwise.

| What | Command or place | Result |
| --- | --- | --- |
| An overwrite removes the version before first (F17) | `backend/src/Service/File/FileUploadService.php`, `overwriteFileEntity()` from line 427 | `deleteFile($oldPath)` 441, `deleteByFile()` 443, `setFileText('')` 455, `setStale(false)` 462, state pending 463: all before the new version is read |
| A re-vectorize removes the vectors first (F17, F18) | the same file, `reVectorize()` from line 723 | `deleteByFile()` 730; the stored text is embedded when it is not empty (748); `setStale(false)` 781 |
| Who calls it | `rg -n -e '->reVectorize\(' backend/src` | 4: `FileController` 1752, `PromptController` 1610, `ProjectFileReader` 93, `CloudSourceEvents` 165 |
| Vectors are written in windows | `rg -n "EMBED_BATCH_SIZE\|storeChunkBatch\|deleteByFile" backend/src/Service/File/VectorizationService.php` | windows of 8 chunks; a failure deletes by file (line 282) |
| No call replaces a file's chunks | `backend/src/Service/RAG/VectorStorage/VectorStorageInterface.php`, `MariaDBVectorStorage.php`, `QdrantVectorStorage.php` | `storeChunk`, `storeChunkBatch`, `deleteByFile`. MariaDB deletes with `DELETE FROM BRAG WHERE BUID = :userId AND BMID = :fileId` and inserts a window in one transaction; Qdrant writes by point id |
| `BRAG` columns | `rg -n "name: 'B[A-Z_]+'" backend/src/Entity/RagDocument.php` | `BID`, `BUID`, `BMID`, `BGROUPKEY`, `BTYPE`, `BSTART`, `BEND`, `BTEXT`, `BEMBED`, `BCREATED`: no chunk number and no version |
| The stored text | `rg -n "BFILETEXT" backend/src/Entity/File.php`; `rg -n "truncat\|substr(\$extractedText" backend/src/Service/File/FileUploadService.php backend/src/Service/File/FileProcessor.php` | type `text`; no cut of the extracted text in these two classes (by reading) |
| The upload reads inside the request (F20) | `sed -n 286,326p backend/src/Service/File/FileUploadService.php` | extract, then vectorize, before the answer; line 320 drops the bytes when `retainSource` is false |
| `retain_source` defaults to keeping (F21) | `rg -n "retain_source\|retainSource" backend/src` | `UploadOptions::$retainSource = true`; `FileController` line 264 reads an absent field as true |
| No app sends it (F21) | `rg -n "retain_source\|retainSource" . -g '!node_modules' -g '!vendor' -g '!dist'` in each of the three app repositories | no match in any |
| What the Nextcloud app reads from the upload answer | `rg -n "vectorized\|chunks_created" lib` in `synaplan-nextcloud` | `lib/Controller/ApiController.php` 316–317 |
| Source events (F23) | `backend/src/Service/File/CloudSourceEvents.php` | `changed` (102–122) sets `BSTALE` and the state `stale` and stores no version; `moved` renames; `deleted` (139–153) deletes the vectors under the lock; `restored` within `GRACE_SECONDS = 604800` calls `reVectorize()` |
| The lock per file | `rg -n "cloud-file-index" backend/src` | `CloudFileIndexGuard` line 39, 30 seconds |
| Pickups (F22) | `rg -n "HOUR_LIMIT\|TTL = \|MAX_FILES\|MAX_BYTES\|MAX_FILE_BYTES\|countSince" backend/src/Service/PlatformLink/PickupService.php`; `PickupScope::allows()` | 20 per person and hour, ticket 600 s, 50 files, 200 MiB, 100 MiB per file; selectors `folder_id`, `folder_path` and `pattern`, checked against the read scope; none by file id |
| The apps' side of a pickup | `rg -il pickup . -g '!node_modules' -g '!vendor' -g '!dist'` in each app repository | `PickupJob.php` and `FolderRead.php` in `synaplan-nextcloud` and `synaplan-owncloud-online`; `pickup.go` in `synaplan-opencloud` |
| WebDAV client (F24) | `sed -n 125,160p backend/src/Service/Dav/WebDavClient.php` | the listing asks for `displayname`, `getcontentlength` and `resourcetype` and returns name, path and size; `get()` returns a string |
| The queue lane | `rg -n "async_extract" backend/config/packages/messenger.yaml docker-compose.yml docker-compose-minimal.yml _docker/backend/lib/container-runtime.sh` | the lane exists ("File Extraction"), no message is routed to it, and every worker start names it (`SYNAPLAN_WORKER_TRANSPORTS`). In `metadist/synaplan-charts` @ `fd7762b`, `worker.transports` replaces the list when it is set; it is empty by default (`templates/worker-deployment.yaml`, `values.yaml`) |
| Which events an app sends | `rg -n '"(changed\|deleted\|restored\|moved)"' backend -g '*.go'` in `synaplan-opencloud`; `rg -n "'(changed\|deleted\|restored\|moved)'" lib` in `synaplan-nextcloud` | OpenCloud: `sources.go` compares kept etags and sends `changed` and `deleted`. Nextcloud: `SourceEventListener.php` and `SourceEventsJob.php` send all four. All three apps answer `reupload` (`ReuploadJob.php`, `sources.go`) |
| Recurring commands | `rg -n "run_scheduler_job" _docker/backend/lib/container-runtime.sh` | lines in this file: `app:cloud-deliveries:sweep` every 60 s, `app:cloud-watches:sweep` every 300 s, `app:cloud-files:reap` every 900 s |
| The apps' file states | `backend/src/Service/File/CloudFileState.php` | `searchable`, `adding`, `updating`, `changed`, `failed`, `none` |
| The Library's states (F19) | `rg -n "VECTOR_STATE_" backend/src/Entity/File.php`; `rg -n "fileVectorStateSchema\|\.parse(" frontend/src/services/filesService.ts` | the backend has 6 states with `stale`; the page's schema lists 5 without it (line 180) and `listFiles()` parses strictly (line 722) |
| F19 reproduced | dev stack, the seeded demo account, its file `spec.txt` (source `nextcloud`): `UPDATE BFILES SET BSTALE=1, BVECTORSTATE='stale' WHERE BID=<id>`, which is what `changed()` writes; then `/files` in headless Chromium; the row was put back afterwards | before: the list shows the file as "Searchable by AI". After: `GET /api/v1/files` answers 200 with `vector_state: "stale"`, the console says "Failed to load files: ZodError", and the list shows no file |
| The Library does not update by itself (F25) | `rg -n "setInterval\|subscribe(" frontend/src/views/FilesView.vue`; `frontend/src/components/FileSelectionModal.vue` 562–591; `rg -n 'user:\$\{' frontend/src` | no timer and no subscription in the Library; the chat's picker polls every 2,000 ms; `user:{id}` is used by `mediaJobs`, `approvals` and `chats` |
| Contract v1 | `rg -n "CF5\.10" _devextras/planning/2026-archive/20261013-cloud-file-sharing/STATUS.md` | "planned": not frozen |
| Names free | `git grep -n -E "SL16\.[0-9]\|J-SL-(7\|8\|9\|10)\|SG1[2-9]\|BSTORAGE_(READS\|COPIES\|SOURCES)\|linked-copies\|app:storage:tick" origin/main` before this change | no match |

No product code was changed. F19 was run against the dev stack only; one
row of the seeded demo account was changed and put back. F17, F18 and
F20–F25 are by reading. The numbers of `04` §13 are targets: each step
measures its own and logs it here.

## Added: connect and browse a person's storage, 2026-12-22

The owner asked for a page where each person connects their own storage,
reachable from the preferences and from the Library, and for listing a
cloud's files and adding them to knowledge folders. The answer is
[`05_connect_and_browse.md`](./05_connect_and_browse.md) with the steps
SL20.1–SL20.6. Read on `main` @ `5a439778f`. Commands run from the
repository root.

| What | Command or place | Result |
| --- | --- | --- |
| Nothing lists a connection for a person (F26) | `rg -n -e '->list\(' backend/src -g '*.php'`; `rg -n "Route\(" backend/src/Controller/ConnectionController.php` | one caller of the WebDAV listing, `FolderFetchRunner` line 346; the connection routes are list, create, update, delete and test |
| The listing (F27) | `sed -n 132,190p backend/src/Service/Dav/WebDavClient.php` | PROPFIND depth 1 for `displayname`, `getcontentlength`, `resourcetype`; a collection is skipped (`$props['collection']`); an answer that does not load as XML returns `[]` |
| What a sign-in may do (F28) | `rg -n "SCOPES = " backend/src/Service/Dropbox/DropboxOAuthConfig.php backend/src/Service/Microsoft/MicrosoftOAuthConfig.php`; `rg -n "public function" backend/src/Service/Dropbox/DropboxClient.php backend/src/Service/Microsoft/GraphClient.php` | Dropbox: `account_info.read`, `files.content.write`, calls `currentAccount` and `upload`. Microsoft: mail, calendar and profile, no file call |
| What the Apps page promises (F28) | `rg -n "does not browse" frontend/src/i18n/locales/en/tools.json` | "Synaplan does not browse your other files." in the Dropbox text |
| Source values (F29) | `sed -n 37,56p backend/src/Entity/File.php` | 17 values, none for a WebDAV or Dropbox connection |
| Where connecting is (F30) | the dev stack as `demo@synaplan.com` in headless Chromium: `/files`, `/channels/connections`, `/settings`, `/apps`, `/apps/webdav` | `/channels/connections` lands on `/apps/connected`; Preferences has no storage section; `/apps/webdav` is "Cloud folders & calendar" with "Tasks can save results there"; the Library has "Select files", "New folder", folder cards and a strip with a Nextcloud and an OpenCloud button |
| The demo account's connection | the same walk, `/apps/webdav` | "nextcloud folder (ada)", Connected |
| Uploads are the only way to a searchable file (F31) | `rg -n "public function upload" backend/src/Service/File/FileUploadService.php` | `uploadBatch(array $uploadedFiles, …)` |
| A watch can name a connection (F32) | `sed -n 58,66p backend/src/Entity/CloudWatch.php`; `rg -n -i "connectionId" backend/src/Entity/CloudWatch.php backend/src/Service/CloudWatch backend/src/Command/SweepCloudWatchesCommand.php` | the column `BCONNECTIONID` and its property on line 65; no accessor and no other match |
| Row 9's plan for it | `rg -n "CF6.1" _devextras/planning/2026-archive/20261013-cloud-file-sharing/06_sprints.md` | "WebDAV feeder (`04` §D): scheduled scan … same watch model"; CF6.x is "optional, after P3" in its STATUS |
| Watches per person | `rg -n "DEFAULT_PER" backend/src/Service/CloudWatch/WatchLimits.php` | 20 per person, 1,000 per instance |
| A failed first test keeps the connection (F33) | `sed -n 95,108p frontend/src/components/config/DavConnectionForm.vue` | create, then test; on a failure an error is shown and the function returns |
| The address is built in the browser (F33) | `sed -n 28,38p` of the same file | `/remote.php/dav/files/{user}` for Nextcloud, `/remote.php/webdav` for OpenCloud |
| The size limit of one file | `rg -n "MAX_FILE_SIZE" backend/src/Service/File/FileStorageService.php` | 128 MB for an upload; a pickup takes 100 MiB per file |
| Row 40's personal sources | `rg -n "KC2\|KC6a" _devextras/planning/20261102-permission-aware-connectors/00_master_plan.md` | KC2 OneDrive and SharePoint with a folder picker, KC6a Google Drive |
| Names free | `git grep -n -E "SL20\|J-SL-1[1-6]\|SG2[0-5]\|BSTORAGE_ADDS\|api/v1/storage\|STORAGE_BROWSE" origin/main` before this change | no match |

No product code was changed and no data was written: the dev stack was
only opened and read. F26–F29 and F31–F33 are by reading; F30 was seen
on the dev stack. The screens of `05` are drawings; SL20.2 and SL20.4
walk them before they are built (U1).
