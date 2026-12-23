# Design — one storage layer for stored and linked files

The target of [`00_master_plan.md`](./00_master_plan.md) in detail.
The facts it builds on are [`01_findings.md`](./01_findings.md). Class
names, variables and SQL here are drafts; each step card in
[`03_steps.md`](./03_steps.md) settles its own.

How a cloud file is read and read again, the temporary copies of linked
files and what people see are in
[`04_cloud_file_reads.md`](./04_cloud_file_reads.md) (added 2026-12-22).
Where this file and that one meet, that one has the detail.

How a person connects their own storage, browses it and adds files is
in [`05_connect_and_browse.md`](./05_connect_and_browse.md) (added
2026-12-22). There a person's storage is what this file calls a source,
never a store.

## 1. Words

| Word | Meaning |
| --- | --- |
| Object | Bytes Synaplan keeps: a file's content, a thumbnail, an export cache, a chat preview, a widget icon |
| Key | The stable name of an object: today's relative path, for example `13/000/00013/2026/12/offer_1765650000_a1b2c3d4.pdf`. It never changes for the life of the object |
| Store | A place where Synaplan keeps objects it owns: a local directory (any mounted path: disk, NAS, NFS, EFS), an S3-compatible bucket, later a WebDAV folder. Named by a slug, for example `local` or `archive` |
| Source | A place where a person's file lives that Synaplan did not write and never moves or deletes: a linked Nextcloud, OpenCloud or ownCloud.online, a WebDAV folder connection, the mail a mail attachment came from; later Dropbox and row 40's OneDrive, SharePoint and Google Drive |
| Placement | Where the bytes of one object are now: a store slug, or `source` |
| Stored file | A file whose bytes are in a store. Every file today |
| Linked file | A file whose bytes are only at its source. Synaplan keeps its text, vectors, thumbnail and the reference, and holds the bytes only as a temporary copy while they are needed |
| Cloud file | A file that came from a source and remembers it, stored or linked |
| Read | Fetch one version of a cloud file, extract its text, make its vectors, switch (`04` §5) |
| Switch | The one step that replaces a file's text and vectors (`04` §6) |
| Temporary copy | The bytes of one version of a linked file in the default store, deleted after their keep time (`04` §7) |
| Node cache | A node's own cache of objects it read from a remote store (§8). Speed only |
| Move | Changing the placement of objects from one store to another without changing a key or an id |

## 2. Principles

1. **One key for life.** A key is made once, by today's scheme, and is the
   address of the object for as long as it exists. URLs, ownership by
   prefix and the anonymous-media rule keep working because the key does
   not change.
2. **The id is the reference.** Vectors, search documents, shares,
   projects and row 9's ledgers point at `BFILES.BID`. Nothing new points
   at a location.
3. **One door.** Every read, write, response and deletion of bytes goes
   through `FileStore` (file rows) or `ObjectStore` (objects without a
   file row).
4. **A placement changes only after a verified copy**, in one conditional
   update, and the old copy stays for the grace period.
5. **Sources are read, never written, moved or deleted.** Copies into a
   cloud stay row 9's deliveries.
6. **A local tool gets a local file.** A remote object never reaches
   ffmpeg, Whisper, `pdftoppm` or the sandbox as a URL.
7. **Environment first.** Every store and setting can be set from the
   environment, and secrets come only from there.
8. **Say what did not happen** (U8). Every failure names the place that
   failed and what was kept.
9. **Old stays until new is ready.** A file's text and vectors change in
   one step, after its new version is read completely.
10. **The ledger is the truth.** What is being read, what is held as a
    temporary copy and which source is away are rows in the database. A
    queue message only wakes a worker.
11. **A temporary copy has an end**, and it is never the address of
    anything.

## 3. Layers

```text
 callers (74 classes today)
 upload · generate · extract · vectorize · serve · attach · file work · WOPI · copy out · erase
        │                                          │
        ▼                                          ▼
 FileStore (file rows)                     ObjectStore (widget icons, chat previews)
 put · rewrite · open · contents · materialize · respond · exists · delete
        │
        ▼
 placement: BFILES.BSTORE        key: BFILES.BFILEPATH
        │
        ├── a store slug ──► StoreRegistry (slugs from the environment)
        │                        ├── local    any mounted directory
        │                        ├── s3       any S3 API endpoint
        │                        └── webdav   a folder on Nextcloud, OpenCloud or ownCloud (phase 4)
        │
        └── 'source' ──────► SourceReader
                                 ├── linked cloud (pickup by id)
                                 ├── WebDAV folder connection
                                 ├── mail attachment (from its mail)
                                 └── later: Dropbox, row 40's sources
                                          │
                                          ▼
                                 temporary copy (default store, linked-copies/…,
                                 a row in BSTORAGE_COPIES, kept 24 h after its last use)
```

The code lives in `App\Service\Storage\` (Application layer). Value
objects an entity needs go to `App\Model\Storage\`; new entities and
repositories follow the existing layers (`backend/deptrac.yaml`).

## 4. Interfaces

Sketches, not final signatures.

```php
namespace App\Service\Storage;

interface StorageAdapter
{
    public function capabilities(): StoreCapabilities;

    /**
     * Never leaves a half-written object under the key.
     *
     * @param resource $body
     */
    public function write(string $key, $body, WriteHints $hints): StoredObject;

    /** @return resource */
    public function open(string $key, ?ByteRange $range = null);

    public function stat(string $key): ?StoredObject;

    public function delete(string $key): void;

    /** @return iterable<StoredObject> */
    public function list(string $prefix, ?string $after = null): iterable;

    /** The real path in a local store; null in every other kind. */
    public function localPath(string $key): ?string;

    public function signedUrl(string $key, int $ttlSeconds, ResponseHints $hints): ?string;
}
```

```php
final readonly class FileStore
{
    /** A new object under a new key in the store new bytes go to. */
    public function put(int $ownerId, string $name, $body, PutOptions $options): StoredObject;

    /** New bytes under the same key: document revisions, WOPI saves, C2PA marks. */
    public function rewrite(File $file, $body): StoredObject;

    /** @return resource */
    public function open(File $file, ?ByteRange $range = null);

    public function contents(File $file, int $maxBytes): string;

    /** A real path for tools; a temporary copy unless the store is local. */
    public function materialize(File $file): LocalCopy;

    public function respond(File $file, Request $request, ResponsePolicy $policy): Response;

    public function exists(File $file): bool;

    /** The bytes, the thumbnail and the export caches; never a source. */
    public function delete(File $file): void;
}
```

```php
interface SourceReader
{
    public function supports(File $file): bool;

    /** Whether this source can be read again by id: the condition for a link. */
    public function canFetch(File $file): bool;

    /**
     * The wanted version into a landing. Answers at once when the source
     * streams, or as "asked" when a cloud app will push the bytes.
     */
    public function fetch(File $file, ?string $knownVersion, int $maxBytes): SourceFetch;

    /** The source's version now, or null when it cannot be asked directly. */
    public function version(File $file): ?string;
}
```

```php
interface VectorStorageInterface
{
    // … today's methods …

    /**
     * A search finds the file with the chunks of the version before, of
     * the new version, or for a moment of both. Never without chunks.
     *
     * @param iterable<VectorChunk> $chunks
     */
    public function replaceFile(int $userId, int $fileId, iterable $chunks): int;
}
```

```php
final readonly class CloudFileReads
{
    /** One row per file: a second request raises the priority and names the newer version. */
    public function request(File $file, ReadTrigger $trigger, ?string $wantedVersion = null): void;

    /** Bytes that came with a request become the landing of that version. */
    public function land(File $file, string $version, $body): void;

    /** The worker's turn: the best due row, through fetch, read, embed and switch. */
    public function work(): bool;
}
```

`ObjectStore` has the same verbs for objects without a file row, keyed
by `BSTORAGE_OBJECTS.BKEY`. `LocalCopy` has `path()` and `release()`.

For a linked file, `FileStore::open()`, `contents()`, `materialize()`
and `respond()` use the temporary copy of the current version when it is
ready, and otherwise ask `CloudFileReads` for a fetch with the priority
"a person waits" (`04` §9). A caller that cannot wait gets a typed
"not here yet" with the sentence.

## 5. Data model

Drafts for SL10 and SL13 (§0 #6, Ask). Raw, idempotent SQL in
`addSql()`, every table with a primary key, no foreign keys (the house
style of `BRAG` and the cloud ledgers).

```sql
-- SL10: placement and checksum
ALTER TABLE BFILES ADD COLUMN IF NOT EXISTS BSTORE VARCHAR(32) NOT NULL DEFAULT 'local';
ALTER TABLE BFILES ADD COLUMN IF NOT EXISTS BSHA256 CHAR(64) NULL;
CREATE INDEX IF NOT EXISTS idx_file_store ON BFILES (BSTORE, BID);
CREATE INDEX IF NOT EXISTS idx_file_path ON BFILES (BFILEPATH);

CREATE TABLE IF NOT EXISTS BSTORAGE_OBJECTS (
    BID BIGINT NOT NULL AUTO_INCREMENT,
    BKEY VARCHAR(255) NOT NULL,
    BSTORE VARCHAR(32) NOT NULL,
    BKIND VARCHAR(24) NOT NULL,          -- widget_icon | chat_preview
    BOWNERID BIGINT NOT NULL,
    BBYTES BIGINT NOT NULL DEFAULT 0,
    BSHA256 CHAR(64) NULL,
    BCREATED BIGINT NOT NULL,
    PRIMARY KEY (BID),
    UNIQUE KEY uniq_storage_object_key (BKEY),
    KEY idx_storage_object_owner (BOWNERID),
    KEY idx_storage_object_store (BSTORE, BID)
);

-- SL13: the move ledger
CREATE TABLE IF NOT EXISTS BSTORAGE_MOVES (
    BID BIGINT NOT NULL AUTO_INCREMENT,
    BFROM VARCHAR(32) NOT NULL,
    BTO VARCHAR(32) NOT NULL,
    BSCOPE JSON NOT NULL,                -- {"all":true} | {"owner":13} | {"owner":13,"folder":"…"} | {"createdBefore":1767225600}
    BSTATE VARCHAR(16) NOT NULL,         -- planned | running | paused | done | failed | cancelled | rolled_back
    BDRYRUN TINYINT(1) NOT NULL DEFAULT 0,
    BTOTAL INT NOT NULL DEFAULT 0,
    BMOVED INT NOT NULL DEFAULT 0,
    BSKIPPED INT NOT NULL DEFAULT 0,
    BFAILED INT NOT NULL DEFAULT 0,
    BBYTES BIGINT NOT NULL DEFAULT 0,
    BGRACEUNTIL BIGINT NULL,
    BCREATEDBY BIGINT NOT NULL,
    BCREATED BIGINT NOT NULL,
    BSTARTED BIGINT NULL,
    BFINISHED BIGINT NULL,
    BREASON VARCHAR(500) NULL,
    PRIMARY KEY (BID),
    KEY idx_storage_move_state (BSTATE)
);

CREATE TABLE IF NOT EXISTS BSTORAGE_MOVE_ITEMS (
    BID BIGINT NOT NULL AUTO_INCREMENT,
    BMOVEID BIGINT NOT NULL,
    BFILEID BIGINT NULL,
    BOBJECTID BIGINT NULL,
    BKEY VARCHAR(255) NOT NULL,
    BSTATE VARCHAR(16) NOT NULL,         -- pending | switched | cleaned | skipped | failed | rolled_back
    BBYTES BIGINT NOT NULL DEFAULT 0,
    BSHA256 CHAR(64) NULL,
    BATTEMPTS SMALLINT NOT NULL DEFAULT 0,
    BREASON VARCHAR(64) NULL,
    BUPDATED BIGINT NOT NULL,
    PRIMARY KEY (BID),
    UNIQUE KEY uniq_storage_move_item (BMOVEID, BKEY),
    KEY idx_storage_move_item_state (BMOVEID, BSTATE)
);
```

- `BSTORE` defaults to `local`, so every existing row is right without a
  backfill. Two values are reserved: `source`, the bytes are only at the
  source (§10), and `none`, the file is kept as text only (§0 #37).
- The tables of the cloud file reads, `BSTORAGE_READS`,
  `BSTORAGE_COPIES` and `BSTORAGE_SOURCES`, are drafted in `04` §14
  (§0 #34).
- `BSHA256` is filled on every new write, by `app:storage:audit
  --checksums` and by a move.
- `idx_file_path` serves the key lookup of the path routes (F11).
- Message media that only `BMESSAGES.BFILEPATH` names get a file row
  from `app:files:backfill-media`, extended in SL10 from generated media
  to every such path. Until it has run, such a path resolves to `local`.

## 6. Where new bytes go

- **v1 has one rule:** the store named by `STORAGE.DEFAULT`
  (`CONFIG_STORAGE_DEFAULT`), which must not be read-only. A read-only
  store serves and can be moved from, and takes no new bytes.
- Thumbnails and export caches go to their file's store.
- Temporary bytes (materialized copies, uploads in flight, compute
  scratch) never go to a store: `var/storage-tmp`.
- The temporary copy of a linked file is the one exception with a rule
  of its own: it goes to the default store under `linked-copies/`, so
  web and worker processes on different nodes see the same copy, and it
  is deleted after its keep time (`04` §7).
- The landing of a new version of a stored cloud file goes to the
  default store under a new key of today's scheme, and becomes the
  file's stored object at the switch.
- Rules by group (data residency), by kind and by age are later
  ([`00_master_plan.md`](./00_master_plan.md) §9).

## 7. Writing

- **`put()`** builds the key with today's scheme
  (`UserUploadPathBuilder`, year, month, cleaned name, time, 4 random
  bytes) and hands the stream to the store:
  - local: a temporary file in the target directory, then `rename()`;
  - s3: one PUT up to 16 MiB, multipart above, with
    `x-amz-checksum-sha256` where the endpoint supports it;
  - webdav: PUT, as `WebDavClient` does today.

  SHA-256 is computed while the bytes stream. The caller stores
  `BFILEPATH`, `BSTORE`, `BSHA256` and `BFILESIZE`, as it stores the path
  and size today.
- **`rewrite()`** writes new bytes under the same key in the same store,
  under the file lock, and updates size and checksum. Document revisions,
  WOPI saves and C2PA marks use it.
- **Overwrite in place (CORE-4)** keeps its shape and changes its
  order: new bytes under a new key in the default store, the new text
  and vectors made from them, then the switch (`04` §6), and only after
  the row update the old object deleted. The same id. It is the only
  path that writes vectors, because the content changed. When the new
  version cannot be read, the new bytes are deleted and the file stays
  as it was (§0 #26).
- **HEIC to JPEG** stays in memory before `put()`.
- **Providers** return bytes or a temporary file; the media pipeline calls
  `put()` (SL5).
- **Quota** is checked before `put()`, as today.

## 8. Reading and serving

- `open()` returns a stream, with an optional byte range.
- `contents()` reads small objects whole: vision payloads, text files,
  mail.
- `materialize()` returns a `LocalCopy`:
  - local store: the real path, nothing copied;
  - any other store or a source: a download into
    `var/storage-tmp/{random}.{extension}` (the extension is kept, because
    some tools pick a decoder by it), deleted on `release()` and swept
    after an hour by the scheduler.
- A node cache serves objects of a remote store that are read more than
  once in a turn (vision, extraction, file work): `var/storage-cache`,
  keyed by store, key and checksum, at most `STORAGE_CACHE_MAX_MB` per
  node, least recently used out first, nothing older than the keep time
  of a temporary copy. A local store does not use it.
- The node cache is not where a linked file's bytes are held. Those are
  a temporary copy in the default store with a row of its own (`04` §7);
  a node may cache that object like any other, and drops it when the
  copy is deleted.
- A linked file is opened from its temporary copy, or fetched once for
  everyone who asks (`04` §9). The text preview and every list need no
  bytes.
- `respond()`:
  - local: `BinaryFileResponse` exactly as today: Range, `setAutoEtag()`,
    the cache headers, `nosniff`, `Referrer-Policy`. The NFS checks move
    into the local adapter.
  - s3 and webdav: a `StreamedResponse` with `Content-Length`,
    `Accept-Ranges`, `Content-Range` for a Range request (passed to the
    store), an ETag from `BSHA256` and the same headers.
  - s3 with signed media switched on (§0 #8) and a media type: a redirect
    to a URL signed for 5 minutes, with the content type and disposition
    set, only after the same access check. The bucket's host then has to
    be allowed in the CSP, and the access log no longer sees the bytes.
- The routes stay: `/api/v1/files/uploads/{key}`, `/up/{key}`,
  `/api/v1/files/{id}/download`, `/api/v1/public/files/{token}`, WOPI
  GetFile.
- A path route resolves its key in this order: `BFILES` by `BFILEPATH`,
  then `BSTORAGE_OBJECTS` by `BKEY`, then message paths without a row
  (`local`).

## 9. Moving files

A move is an administrator's request: from store A to store B, with a
scope, as a dry run or for real. Scopes: everything in A; one account;
one knowledge folder of one account; files created before a date.
Objects without a file row move with "everything" or with their owner.

```text
plan   for each object in scope whose placement is A: an item (pending)
       dry run: count, bytes, the export caches that are dropped; stop
run    per item, at most CONFIG_STORAGE_MOVE_CONCURRENCY (4) at once, through Messenger
       1  take the file lock (the one overwrite, revisions, WOPI saves and delete take)
       2  read the row again; placement no longer A, or key changed → skipped
       3  stream A → B under the same key, SHA-256 on the way; the thumbnail too
       4  stat on B: same size; same checksum (the store's, or B read back once)
       5  UPDATE BFILES SET BSTORE = 'B' WHERE BID = ? AND BSTORE = 'A' AND BFILEPATH = ?
            one row → switched   no row → delete the copy on B, skipped
       6  delete the export caches on A
       7  release the lock
grace  switched items keep their copy on A until the move's grace ends (7 days)
clean  after the grace: delete the copy on A → cleaned
back   within the grace, "Move back": the same conditional update from B to A,
       then delete the copy on B → rolled_back; nothing is copied
```

Properties:

- Every item ends in a terminal state with one reason: "changed during
  the move", "Archive did not answer", "the copy did not match".
- **Resumable.** A stopped worker leaves items pending; a restart repeats
  them from step 1. Copying again under the same key is harmless.
- **Repeatable.** A second run of the same move finds nothing with
  placement A in its scope.
- **Readers never wait.** A reader that resolved A before step 5 reads A,
  which still exists during the grace.
- **Writers wait for the lock.** An overwrite after the switch writes its
  new key to the default store. The cleaner deletes only the item's own
  key.
- **Nothing else is written.** Not `BRAG`, not Qdrant, not the search
  index, not `BMESSAGES`, shares, links or project rows (SG3).
- **Erasure during a move:** the row is gone, so the item is skipped and
  the copy on B deleted.
- **Limits:** the concurrency setting and an optional bandwidth cap.
- **CLI for env-only installs:** `app:storage:move --from=local
  --to=archive [--owner=13] [--folder=KEY] [--created-before=2026-06-01]
  [--dry-run] [--wait]`, `app:storage:move:status`,
  `app:storage:move:back {id}`. The admin page calls the same service.

**Moving a local install to a new disk** is a move between two local
stores: declare `disk2` with `STORAGE_DISK2_KIND=local` and
`STORAGE_DISK2_ROOT=/mnt/nas/synaplan`, move from `local` to `disk2`,
then make `disk2` the default. Files stay available the whole time. The
operations alternative (copy the directory, point `STORAGE_LOCAL_ROOT` at
the copy, restart, run the audit) needs no code and is documented in SL17.

## 10. Linked files

The process that reads a linked file, its temporary copy and what people
see are in [`04_cloud_file_reads.md`](./04_cloud_file_reads.md). This
section keeps what belongs to the storage layer.

**What Synaplan keeps:** the row, `BFILETEXT`, the vectors, the thumbnail
(in the default store), the source locator (`BSOURCE`,
`BSOURCEINSTANCE`, `BSOURCEID`, `BSOURCEETAG`), `BSTORE = 'source'`, and
`BFILEPATH` as the key the bytes would have. A path route for that key
is therefore answered from the temporary copy or from the source. The
bytes themselves are held only as a temporary copy (`04` §4, §7).

**Which files are linked:** `04` §10. A file is linked only when its
source can be read again by id (`SourceReader::canFetch()`).

**Readers by source:**

| `BSOURCE` | Reader | Notes |
| --- | --- | --- |
| `nextcloud`, `opencloud`, `owncloud` with a platform instance | a pickup by file ids, as the file's owner | Needs an id selector in row 9's pickup: additive to contract v1, decided in row 9 (§0 #18, `04` §16). Up to 50 files per pickup. The app pushes the bytes, so the fetch answers "asked" and the read goes on when they land. The bytes land as a temporary copy, not in a new file row. In listing mode the same pickup compares versions without moving bytes |
| a file read from a WebDAV folder connection | GET with the connection's credential, streamed, with `If-None-Match` | Today such a file is a hidden working copy whose `BSOURCE` is the connection's channel or `api` and whose `BSOURCEID` is the remote path (`FolderFetchRunner::storeWorkingCopy()`). The connection id must be recorded too: `BSOURCEINSTANCE` as `connection:{id}`, or a new source value `webdav` (settled in SL16.7). `WebDavClient` gains the etag and the file id in a listing, a conditional and a streamed GET (F24, SL16.5) |
| `mail_attachment` | read again from the mail file named by `BSOURCEID` | |
| every other source | none | Such files are always stored. Dropbox (today a destination only) and row 40's sources get a reader when they get a way in |

- **Version.** A temporary copy is served when the source confirmed its
  version within the last 5 minutes, or cannot be asked directly. A
  source that can be asked gets one cheap question first; a newer
  version is fetched and starts a read (`04` §8.2).
- **Permissions.** The read runs as the file's owner, through the owner's
  identity or connection and within the cloud's read scope (row 9 #30).
  A person a folder is shared with reads through the owner, as they read
  the owner's copy today; the read is logged with both ids.
- **Failure.** Source unreachable or access gone: one sentence naming the
  source and what is still true, nothing written (`04` §11.3). A read
  waits and tries again; a source that stays away is paused (`04` §5.5).
- **Deleting** a linked file in Synaplan never deletes it at the source.
- **Quota:** §0 #19.
- **Changing** between "keep a copy" and "link only" per file is SL19:
  one fetch and `put()` under the file's key, or a delete of the stored
  bytes after the source's version is checked. For a whole instance it
  is the command of §0 #38.
- **Text only.** A file whose bytes were dropped on request and whose
  source cannot be read again has `BSTORE = 'none'`. It has no bytes
  anywhere, and every request for them answers with one sentence
  (§0 #37).

## 11. Capabilities instead of per-cloud decisions

Each store and source declares what it can do. A feature asks for a
capability, never for a product name.

| Capability | local | s3 | webdav store | linked cloud | WebDAV connection |
| --- | --- | --- | --- | --- | --- |
| write | yes | yes | yes | no | no |
| read | yes | yes | yes | yes, through a pickup | yes |
| read again by id | — | — | — | when the app reports pickups by id | yes |
| range | yes | yes | most servers | from the temporary copy | most servers |
| version | mtime | ETag | ETag | etag from the app | ETag |
| server checksum | no | SHA-256 on most endpoints | some (Nextcloud) | no | no |
| list | yes | yes | yes | through a pickup | yes |
| delete | yes | yes | yes | never | never |
| signed URL | no | yes | no | no | no |
| local path | yes | no | no | no | no |

A later source fills its own column: Dropbox, for example, has range,
a revision as version, its own content hash and temporary links.

| Feature | Needs |
| --- | --- |
| Show and download | read |
| Seek in audio and video | range, or the temporary copy |
| New files go here | write |
| Move files here or away | write and delete on the target, read on the origin |
| Link instead of copy | a source reader with "read again by id" and version |
| Follow changes (stale, Keep synced) | version |
| Check integrity | stat, and a checksum where there is one |
| Fast media | signed URL |

Row 9's app features (`app_capabilities`: deliveries, pickups, read scope,
source events, watches, trials, file sets) stay the protocol layer. A
linked cloud's storage capabilities derive from them: pickups give read,
source events give version.

## 12. Configuration

Drafts; SL11 settles the names with `docs/CONFIGURATION.md` and a test
in which each variable wins.

| Variable | Default | Meaning |
| --- | --- | --- |
| `STORAGE_STORES` | `local` | Store slugs, comma separated. `local` always exists; `source` is reserved |
| `STORAGE_<SLUG>_KIND` | `local` for `local` | `local`, `s3` or `webdav` |
| `STORAGE_<SLUG>_LABEL` | the slug | The name on the admin page |
| `STORAGE_<SLUG>_ROOT` | `%kernel.project_dir%/var/uploads` for `local` | The directory of a local store |
| `STORAGE_<SLUG>_ENDPOINT`, `_REGION`, `_BUCKET`, `_PREFIX`, `_PATH_STYLE` | — | An S3 store |
| `STORAGE_<SLUG>_ACCESS_KEY_ID`, `_SECRET_ACCESS_KEY` | — | An S3 store's credential. Secret |
| `STORAGE_<SLUG>_SSE`, `_SSE_KEY_ID` | — | Server-side encryption of an S3 store |
| `STORAGE_<SLUG>_SIGNED_MEDIA` | `0` | §0 #8 |
| `STORAGE_<SLUG>_URL`, `_USERNAME`, `_PASSWORD` | — | A WebDAV store (phase 4). The password is secret |
| `CONFIG_STORAGE_DEFAULT` | `local` | Where new bytes go (`BCONFIG` `STORAGE.DEFAULT`) |
| `CONFIG_STORAGE_READ_ONLY` | empty | Slugs that take no new bytes (`STORAGE.READ_ONLY`) |
| `CONFIG_STORAGE_MOVE_GRACE_DAYS` | `7` | §0 #11 |
| `CONFIG_STORAGE_MOVE_CONCURRENCY` | `4` | Items copied at once per move |
| `STORAGE_CACHE_MAX_MB` | `2048` | The node cache of a remote store, per node |
| `STORAGE_TMP_DIR` | `%kernel.project_dir%/var/storage-tmp` | Materialized copies |
| `CONFIG_STORAGE_CLOUD_FILES` | `copy` | New cloud files are copied or linked (§0 #25) |
| `FEATURE_STORAGE_WORKER_READS` | off, then on | Cloud files are read by the worker (§0 #27) |
| `CONFIG_STORAGE_COPY_KEEP_HOURS`, `_COPY_MAX_GB` | `24`, `10` | Keep time and room of temporary copies (§0 #28, #29) |
| `CONFIG_STORAGE_READ_SETTLE_SECONDS`, `_READ_PER_SOURCE` | `60`, `2` | The settle time of a change and the fetches at once per source (§0 #31) |
| `CONFIG_STORAGE_FRESH_SECONDS`, `_OPEN_WAIT_SECONDS` | `300`, `15` | How long a confirmed version counts as current; how long a direct request waits for a fetch |
| `CONFIG_STORAGE_FULL_CHECK_HOURS`, `_POLL_MINUTES` | `24`, `60` | Comparison of a cloud app and of a source without events |
| `CONFIG_STORAGE_SOURCE_AWAY_DAYS` | `30` | When people are told that a source stays away (§0 #32) |

- `STORAGE` joins `ConfigEnvOverride::OVERRIDABLE_GROUPS`; the admin page
  shows a pinned field as locked and names the variable.
- Secrets never go to `BCONFIG`, an API answer (the page shows "set" or
  "missing"), a log line or a test fixture (tests use obvious fakes).
- The chart learns the variables and can drop the `ReadWriteMany` volume
  when the default store is an object store. The pull request body says
  so (`AGENTS.md`).

## 13. Deleting and erasure

- `FileStore::delete()` removes the bytes, the thumbnail and the export
  caches from the file's store. For a linked file it removes the
  thumbnail and every temporary copy, and ends a running read. It never
  touches the source.
- Erasure (`FileEraser`) deletes per row and per object in the store each
  one names, then lists the account's prefix in every store and deletes
  what is left. That replaces the `glob()` walk and also catches orphans.
  It lists the account's shard under `linked-copies/` too and removes
  the account's rows in the three read tables.
- A "deleted" event from a source removes the vectors and the temporary
  copy at once under the file's lock (`04` §8.4).
- The reapers (ephemeral, source-deleted, stuck files) call `delete()`.
- Move items of deleted rows end skipped, and their copies on the target
  are deleted.

## 14. Backups and restore

- **Local stores:** as today. `pre-backup.sh` archives each local store's
  root, read from `STORAGE_*`. After SL8 the tree holds no symlinks.
- **Temporary copies are in no backup.** `pre-backup.sh` leaves out
  `linked-copies/`. For an object store the docs name the prefix to
  exclude from replication and offer a lifecycle rule on it as a second
  net. A restore therefore starts without temporary copies, and the
  sweep removes their rows.
- **Object stores:** the bucket's own versioning or replication, set up by
  the operator and documented in SL17. `app:storage:audit --manifest`
  writes the key, size and checksum of every placed object next to the
  database dump; `--against=<manifest>` checks a restored bucket.
- A database restored to an earlier point leaves objects without rows.
  The audit lists them. Deleting orphans is an explicit command, never
  automatic.

## 15. Security

- Keys come from the server, never from a request. A path route resolves
  its key to a row or object and runs today's access check before any
  store is asked.
- S3 credentials come only from the environment, with the least
  privilege: get, put, delete and list on one bucket and prefix. The
  bucket is private; server-side encryption is recommended.
- Signed URLs live 5 minutes, only for media, only after the access
  check, never for a public link's download.
- Endpoints come from the administrator, but requests go through the
  egress policy (row 22, `EGRESS.MODE`). A WebDAV store uses
  `WebDavClient`: HTTPS only, the SSRF guard, no redirects.
- Source reads use the owner's credential and the cloud's read scope. A
  pickup is single-use and bound to one person and one selector (row 9
  C16).
- Temporary and cache directories are per node, mode `0700`, swept, with
  random names.
- A temporary copy is reached only through its file: the access check of
  the file's own route runs first, and no route takes a key under
  `linked-copies/`. Its name carries random bytes. It is deleted at once
  when the source says the file is gone or the access ended.
- A fetch for one person never serves another: the copy belongs to the
  file row, and a file shared in Synaplan is read through its owner, as
  today.
- ffmpeg keeps `-protocol_whitelist file`.
- Logs name store slugs and keys, never credentials.

## 16. Failure sentences (U8)

Drafts in English; the step that shows them ships all five locales. The
sentences of the cloud file reads are complete in `04` §11.3.

| Where | People see | Administrators also see |
| --- | --- | --- |
| A store does not answer | "Synaplan could not open this file right now. Nothing was changed." | "The storage location Archive did not answer." |
| Linked file, source offline, no temporary copy | "Synaplan could not reach cloud.example.com, so the file could not be opened. Its text is still searchable." | "cloud.example.com has not answered since 13:52. 214 reads wait." |
| Linked file, source offline, a temporary copy is there | "Synaplan could not reach cloud.example.com. This is the copy from today, 12:04." | the same |
| Linked file, access gone | "Synaplan may no longer read this file in Nextcloud. It still answers from the version of 21 December. Connect Nextcloud again, or remove the file from Synaplan." | — |
| A new version could not be read | "Synaplan could not read the new version of offer.pdf because it is password-protected. It still answers from the version of 21 December." | the reason code |
| A file kept as text only | "Synaplan kept only the text of this file, as asked when it was added, so there is nothing to download." | — |
| A move item failed | — | "offer.pdf was not moved: Archive did not confirm the copy. It stays on Local disk." |
| A store test failed | — | "Synaplan could not write a test file to Archive: access was denied. Check the access key." |

## 17. Performance

- **Local store:** no change. No copy, the same response class.
- **S3:** the first byte arrives in tens of milliseconds inside one
  region. Extraction, vision and file work read each object once per turn
  through the cache. SL1 measures a Range seek in a 1 GB video, 10,000
  small reads and a 500 MB multipart upload, on MinIO and on one hosted
  S3.
- **Moves** are bounded by the concurrency and bandwidth settings. SL1
  estimates the time per GB.
- **Path lookups** get an index (F11).
- **Cloud file reads** have targets of their own (`04` §13): the upload
  request, the time until a file is searchable, the switch without a
  gap, opening with and without a temporary copy, and what a source that
  is away costs.
