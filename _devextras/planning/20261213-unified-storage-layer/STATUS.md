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
| SL16 | not started | — | waits for §0 #17, #18 (row 9), #19 |
| SL17 | not started | — | |
| SL18 | not started | — | waits for §0 #21 |
| SL19 | not started | — | waits for §0 #20 and row 9 |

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
