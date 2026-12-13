# Unified storage layer: keep, link and move files in one way

**Status:** 2026-12-13. Plan only. §0 is open. Nothing is built.
**Owner:** product owner.
**Roadmap:** row 57. Steps `SL0`–`SL19`, journeys `J-SL-1`–`J-SL-6`,
gates `SG1`–`SG11`.
**Binding:** root [`AGENTS.md`](../../../AGENTS.md) ("Configured from the
environment", "Do not silence a red check", "Ask first"),
[`docs/UX_CONTRACT.md`](../../../docs/UX_CONTRACT.md), and row 9
[`20261013-cloud-file-sharing`](../20261013-cloud-file-sharing/00_master_plan.md),
whose §3 rows 27, 29, 30, 40 and 44 (files not paths, pickups, read
scope, files that remember their cloud, contract v1) bind every step that
reads from a linked cloud.
**Code map taken on:** `main` @ `9df0c351b` (2026-12-13) and
`metadist/synaplan-charts` @ `c195f09eb` (2026-12-10).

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

**The concept in three sentences.** Every byte Synaplan keeps goes
through one file store and lives in a storage location the administrator
declares: a local directory, an S3-compatible bucket or, later, a WebDAV
folder. A file keeps its key and its id for life, so moving it to another
location changes one column after a verified copy and nothing else: no
link, chat, share or vector notices. A file from a person's cloud can
also be kept as a link only, with its text and vectors in Synaplan and
its bytes read from the cloud when someone opens it.

## Start here

1. [`01_findings.md`](./01_findings.md) — where the bytes are, how a file
   is referenced, every way in and out, who touches the directory, the
   findings F1–F16.
2. [`02_design.md`](./02_design.md) — words, interfaces, schema, writing,
   reading, moves, linked files, capabilities, configuration, security.
3. [`03_steps.md`](./03_steps.md) — one card per step.
4. [`STATUS.md`](./STATUS.md) — the step log and the commands behind every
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
- **Environment first.** Every store and setting can be set from the
  environment; secrets come only from there and never reach `BCONFIG`, a
  log, a fixture or an answer.
- **Ask first** for the schema (SL10, SL13), the S3 client (SL12), the
  MinIO job in CI (SL12) and the rule in `AGENTS.md` (SL9).
- **Row 9 has the right of way** on the cloud apps' protocols. A change
  to contract v1 is additive and decided in row 9's STATUS.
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
| 17 | **Linked files.** An upload with `retain_source=0` becomes a linked file (`BSTORE = 'source'`): Synaplan keeps text, vectors, thumbnail and reference and reads the bytes from the source when needed | Yes, with a read-through cache per node | ☐ |
| 18 | **A pickup by remote id** for reading a linked cloud file | Ask row 9 to add an id selector before CF5.10 freezes contract v1; after the freeze it is an additive change with a dated decision in row 9's STATUS | ☐ row 9 |
| 19 | **Quota of a linked file** | 0 bytes: Synaplan keeps no copy. Today such a file counts its full size | ☐ |
| 20 | **"Only keep a link" as a person's choice** (the cloud apps' dialog, Keep-searchable watches) | Later (SL19). v1 links only what an app sends with `retain_source=0` | ☐ |
| 21 | **WebDAV as a storage location** (Synaplan's own files in an organisation's Nextcloud or OpenCloud folder) | Phase 4, after S3 | ☐ |
| 22 | **CI for the S3 adapter** | Unit tests against an in-process fake; one integration job against MinIO in the test compose | ☐ Ask |
| 23 | **A rule in `AGENTS.md`** after SL9: "Bytes go through `FileStore`; no class outside `App\Service\Storage\` builds a path under the upload directory" | Yes | ☐ |
| 24 | **Encryption at rest** | The location's own (disk encryption, S3 server-side encryption). No encryption by Synaplan in v1 | ☐ |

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
  found on disk".
- No checksums and no audit. Plugin links in the tree block the self-host
  backup (by reading); meeting transcripts are kept in a directory that no
  compose file mounts.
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
         ▼                     ▼              ▼    SourceReader ─► read-through cache
  local directory        S3-compatible     WebDAV   linked Nextcloud, OpenCloud,
  (disk, NAS, NFS, EFS)  bucket            folder   ownCloud.online (pickup by id),
  "local", "disk2"       "archive"         (later)  WebDAV folder, mail attachment
         ▲                     ▲
         └─────── move ────────┘   copy → verify → switch one column → 7-day grace → delete old

  a move never touches: BID · BFILEPATH · URLs · BRAG · Qdrant · search index · messages · shares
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
   vectors and a reference, and is read from its cloud when opened:
   download, chat, file work and re-reading all work.
6. **Capabilities, not product names.** Each location and each source says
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
| J-SL-5 | A person opens a file linked from Nextcloud (no copy in Synaplan), downloads it and uses it in file work; then Nextcloud is offline and she opens it again | First it opens and the run reads it. Then: "Synaplan could not reach cloud.example.com, so the file could not be opened. Its text is still searchable." |
| J-SL-6 | An administrator deletes an account whose files are in two locations | The files are gone from both; the audit finds none of the account's keys |

J-SL-3 and J-SL-4 are also walked from the command line
(`app:storage:move`), the way an install configured only from the
environment runs them.

## 4. What we do not rebuild

- **The key scheme, the routes and the access checks.** They stay; the
  store sits behind them.
- **The vector layer.** MariaDB `VECTOR`, Qdrant, the facade and the
  re-vectorize runs stay as they are.
- **Row 9's protocols.** Pickups, copies, watches and source events stay
  the way the apps talk to Synaplan; linked reads use a pickup.
- **Copies out.** `DestinationProvider` stays the way files are sent to a
  cloud, a mail or a link. A store is Synaplan's own place, not a
  destination.
- **The quota model**, apart from §0 #19.

### Related tracks

| Row | Track | Relation |
| --- | --- | --- |
| 9 | Cloud file sharing | Owns the apps' protocols and contract v1. Linked reads need a pickup by id (§0 #18), best added before CF5.10 freezes v1. Its watches keep storing copies until SL19 |
| 22 | Architecture update | Makes web and worker processes interchangeable but leaves the uploads volume shared. An object store as the default location lifts the chart's `ReadWriteMany` volume (AU34 in `synaplan-charts`). SL5 touches the providers its S3 turns into units |
| 40 | Permission-aware connectors | Its sources (OneDrive, SharePoint, Google Drive, Confluence) become source readers; "Open in OneDrive" is a linked file |
| 13 | Collabora | WOPI reads and saves go through the file store (SL6). The WOPI lock and the file lock are different things |
| 46 | Projects and shared chats | Project files are file rows; the loop's file tools read through the file store. Read its `HANDOFF.md` before SL4–SL6 |
| 43, 18 | Hosted plugins, out-of-process plugins | Plugin installs leave the upload directory (SL8) |
| 49 | Meeting notes | Transcripts become stored objects (SL7) |
| 5 | Secure Compute | The sandbox gets its inputs pushed and never needed a shared volume; a local copy is enough |
| 54 | Public API hardening | `/api/v1/files/*` keeps its shape; the new routes are admin only |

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
| **Phase 3 — linked files** | | | |
| SL16 | `feat(storage): linked files are read from their source` | backend-only | SL10, §0 #17–#19 |
| SL17 | `docs: storage locations, moving files and linked files` | no-app-impact | SL13, SL16 |
| **Phase 4 — optional** | | | |
| SL18 | `feat(storage): a WebDAV folder as a storage location` | backend-only | SL13, §0 #21 |
| SL19 | `feat(files): keep only a link for cloud files` | ota-candidate | SL16, §0 #20 |

A commit title that starts with `feat` bumps the minor version
(`AGENTS.md`). SL0, SL10–SL16, SL18 and SL19 do; the refactors of phase
1 bump the patch.

Phases 2 and 3 can run side by side once SL10 has landed: moves need
SL11–SL13, linked files need only SL10 and row 9's answer to §0 #18.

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
| SG10 | Linked files work and fail honestly | Download, chat attachment, file work and re-read of a linked file from a WebDAV connection and a linked Nextcloud; then the source offline | it works; offline, the sentence names the source and says the text is still searchable; nothing half-written |
| SG11 | The environment wins | A test per variable; the admin field locked with its name; the API answer, logs and fixtures searched for the fake secret | the variable wins; the secret appears nowhere |

## 7. Risks

| Risk | Answer |
| --- | --- |
| A refactor across 74 classes breaks something quietly | Phase 1 is split by area, one pull request each; SG1 and SL3's characterization; the ledger shows what is left |
| A move loses a file | Copy, verify, switch, grace, then delete; the audit before the clean; rollback within the grace (SG4–SG6) |
| Object storage is slower for many small reads (thumbnails, vision) | The read-through cache; thumbnails stay small; SL1 measures before SL12 is built |
| Streaming media through PHP holds a stream worker per viewer | FrankenPHP's stream pool serves it; signed media URLs are the per-store opt-in (§0 #8) |
| A remote location is unreachable | Reads fail with the sentence of `02` §16; writes stay on the default location; a location can be made read-only while it is fixed |
| Credentials leak | Environment only, never in `BCONFIG`, answers or logs; least-privilege bucket policy; SG11 |
| Backups miss the bucket | `docs/STORAGE.md` and `deploy/README.md` say what the operator backs up; the audit manifest checks a restore |
| Linked reads widen access | They run as the owner within the cloud's read scope; a shared file reads exactly what the owner's copy would have given (`02` §10) |
| Row 9 freezes contract v1 without an id selector | §0 #18 asks before CF5.10; afterwards the change is additive and dated |
| Galera and long migrations | Raw idempotent SQL; the object scan of SL10 runs as a batched command, not in the migration |

## 8. Non-goals

- No new key scheme, no renaming of existing files.
- No deduplication of identical files.
- No encryption by Synaplan (§0 #24).
- No two-way sync of the Library with a cloud (row 9's non-goal too).
- No new cloud app features; row 9 owns them.
- No change to the vector backends.
- No files in the database.
- No location chosen by a person in v1.
- No Azure Blob or Google Cloud Storage adapter in v1; their S3
  interfaces (where they have one) work through `s3`.

## 9. Later

- Placement rules: a group's files in its own bucket (data residency),
  generated media in object storage and documents on disk, files not
  opened for a year in a cheaper location.
- "Keep a copy" and "Only keep a link" for people (SL19).
- A person's own cloud as the place for what Synaplan makes for them.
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

**Banned in people's copy:** bucket, object, key, store, S3, checksum,
placement, vector, chunk, path. The admin page may say "S3-compatible",
"bucket" and "checksum" under **Advanced**.

## 11. Change log

| Date | Change |
| --- | --- |
| 2026-12-13 | Plan written after a read of the storage, vector, import and serving code on `main` (`9df0c351b`) and of the Helm chart (`c195f09eb`). §0 open. |
