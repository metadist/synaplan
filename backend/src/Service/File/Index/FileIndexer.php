<?php

declare(strict_types=1);

namespace App\Service\File\Index;

use App\Entity\File;
use App\Message\IndexFileChunks;
use App\Model\FileIndexingRow;
use App\Repository\FileIndexingQuery;
use App\Service\File\FileFailure;
use App\Service\File\VectorizationService;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Puts the text of a file into the index and leaves the file in a state that
 * says how it went: `vectorized`, `vectorizing` while a worker does the rest,
 * or failed with a reason.
 *
 * The request that asked for it indexes for {@see REQUEST_SECONDS} itself, so
 * a usual file is searchable when it answers. What is left then is put aside
 * ({@see IndexSpool}) and indexed in short steps ({@see IndexStep}).
 *
 * One at a time puts a file into the index, and the next one begins with
 * nothing of the one before. So a text that is outdated by now, because the
 * file was changed in the office editor, never stays beside the new one.
 */
final readonly class FileIndexer
{
    /** Well below the time a proxy waits for an answer. */
    public const REQUEST_SECONDS = 20;

    /** How often the reaper wakes a silent run before it gives the file up. */
    private const MAX_NUDGES = 12;

    public function __construct(
        private VectorizationService $vectors,
        private VectorStorageFacade $storage,
        private IndexSpool $spool,
        private FileIndexingQuery $rows,
        private IndexCompletion $completion,
        private MessageBusInterface $bus,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
    ) {
    }

    /** When a request that starts now stops indexing itself. */
    public static function deadline(): float
    {
        return microtime(true) + self::REQUEST_SECONDS;
    }

    /**
     * Whatever the index holds of the file is replaced. The caller deletes
     * nothing: it does not know whether a newer text is in there by now.
     *
     * @param string|null $version the version of a cloud file the text is of, when each one is counted as read
     */
    public function index(File $file, IndexRequest $request, ?string $version = null): IndexOutcome
    {
        $fileId = (int) $file->getId();
        $path = $file->getFilePath();
        $rowGroup = $file->getGroupKey();
        $stamp = $this->completion->stampOf($path);
        $lock = null;

        try {
            $isBegun = $this->completion->alone($fileId, function () use ($file, $request, $path, $stamp, &$lock): bool {
                if (!$this->isCurrent($file, $request, $path, $stamp)) {
                    return false;
                }
                $lock = $this->dropEarlierRun($file);
                $file->setStatus(FileIndexingRow::STATUS);
                $file->setVectorState(File::VECTOR_STATE_PENDING);
                $this->em->flush();

                return true;
            });
            if (!$isBegun) {
                return IndexOutcome::failed($request->groupKey);
            }
            if (null === $lock) {
                return $this->leaveToWorker($file, $request, $version, $rowGroup, $this->storage->getProviderName(), $stamp, null);
            }
            $until = $request->until ?? self::deadline();
            $silent = false;
            [$stored, $failed] = [0, 0];
            $pause = function (IndexedPart $part) use ($file, $path, $stamp, $lock, $until, &$silent, &$stored, &$failed): bool {
                $lock->refresh();
                if ($silent) {
                    // The end of a file may be text the model does not take. This was not the end.
                    throw new \RuntimeException('The model did not answer for a part of the file');
                }
                $silent = $part->stored === $stored && $part->failed > $failed;
                [$stored, $failed] = [$part->stored, $part->failed];

                return !$silent && (microtime(true) >= $until || $this->isReplaced($file, $path, $stamp));
            };
            $result = $this->vectors->vectorizeAndStore(
                $request->text,
                $request->userId,
                $fileId,
                $request->groupKey,
                $request->fileType,
                $request->markdown,
                $request->modelId,
                // Without a stored file there is no place for the rest.
                '' === $path ? null : $pause,
            );
            $part = $result['part'];
            $isCurrent = $this->isCurrent($file, $request, $path, $stamp);
            $done = $result['success'] && !($silent && null !== $result['rest']);
            if ($isCurrent && !$done && '' !== $path && null !== $part && $part->stored > 0) {
                // It broke off in between: a worker starts again, once the model and the store answer.
                return $this->leaveToWorker($file, $request, $version, $rowGroup, $part->store, $stamp, $lock);
            }
            if (!$isCurrent || !$done) {
                return $this->failed($file, $request, $path, $stamp, $lock);
            }

            $groupKey = $this->folderNow($file, $request, $rowGroup);
            if (null !== $result['rest'] && null !== $part) {
                $run = $this->newRun($file, $request, $version, $part->modelId, $groupKey, $part->store, $stamp);
                $run->stored = $part->stored;
                $run->failed = $part->failed;

                return $this->handOver($file, $request, $path, $run, $result['rest'], $lock)
                    ? IndexOutcome::pending($run->stored, $groupKey, $result['provider'])
                    : $this->failed($file, $request, $path, $stamp, $lock);
            }

            return $this->completion->succeed($file, $result['chunks_created'], $request, $path, $version, $stamp)
                ? IndexOutcome::done($result['chunks_created'], $groupKey, $result['provider'])
                : $this->failed($file, $request, $path, $stamp, $lock);
        } catch (\Throwable $e) {
            $this->logger->error('FileIndexer: the file could not be indexed', ['file_id' => $fileId, 'error' => $e->getMessage()]);

            return $this->failed($file, $request, $path, $stamp, $lock);
        } finally {
            if (true === $lock?->isAcquired()) {
                $lock->release();
            }
        }
    }

    /**
     * Nothing half-indexed stays. A text that is not the one of the file any
     * more takes its entries along as well: the newer version is read for
     * itself, and there may be no text in it at all. What the row says is then
     * about that one.
     *
     * @param LockInterface|null $lock the lock of the file, when this request has put something into the index
     */
    private function failed(File $file, IndexRequest $request, string $path, ?string $stamp, ?LockInterface $lock): IndexOutcome
    {
        $end = function () use ($file, $request, $path, $stamp, $lock): void {
            if ($this->isCurrent($file, $request, $path, $stamp)) {
                $this->completion->fail($file, $request->userId, FileFailure::NOT_SAVED);
            } elseif (true === $lock?->isAcquired()) {
                $this->completion->dropEntries($request->userId, (int) $file->getId());
            }
        };
        try {
            $this->completion->alone((int) $file->getId(), $end);
        } catch (LockException) {
            // While the store of the locks is away, nobody else begins with the file either.
            $end();
        }

        return IndexOutcome::failed($request->groupKey);
    }

    /** Whether the text that was asked for is still the one of the file. A newer one may be in the index already, or put aside for it. */
    private function isCurrent(File $file, IndexRequest $request, string $path, ?string $stamp): bool
    {
        return !$this->isReplaced($file, $path, $stamp) && $this->rows->holds((int) $file->getId(), $request->text);
    }

    /**
     * Whether a newer version took the place of the one that was read, from a
     * cloud or from the office editor. That one is read for itself, and
     * nothing said here may be about it.
     *
     * @phpstan-impure the file and its row are looked up each time
     */
    private function isReplaced(File $file, string $path, ?string $stamp): bool
    {
        if ($this->completion->stampOf($path) !== $stamp) {
            return true;
        }
        $row = $this->rows->find((int) $file->getId());

        return null !== $row && $row->path !== $path;
    }

    /**
     * A file that has said "indexing" for too long: the message of its run got
     * lost, or the process that indexed it died. A run is woken where it
     * stands; without one the file ends as failed and can be read again.
     *
     * @return bool whether the file goes on
     */
    public function revive(File $file): bool
    {
        $fileId = (int) $file->getId();
        $run = $this->spool->load($file->getFilePath(), $fileId);
        if (null !== $run && $run->nudges < self::MAX_NUDGES) {
            ++$run->nudges;
            if ($this->saved($file->getFilePath(), $run)) {
                $this->rows->touch($fileId);
                $this->bus->dispatch(new IndexFileChunks($run->userId, $fileId, $run->token, $run->step));

                return true;
            }
        }
        $this->logger->warning('FileIndexer: indexing stopped and is given up', ['file_id' => $fileId, 'had_run' => null !== $run]);
        null === $run
            ? $this->completion->fail($file, $file->getUserId(), FileFailure::INTERRUPTED)
            : $this->completion->giveUp($file, $run, FileFailure::INTERRUPTED);

        return false;
    }

    /** The reaper goes on with the next file when the storage takes nothing. */
    private function saved(string $path, IndexRun $run): bool
    {
        try {
            return $this->spool->save($path, $run);
        } catch (\RuntimeException $e) {
            $this->logger->error('FileIndexer: the state of a run could not be saved', ['file_id' => $run->fileId, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * A file changed in the office editor in which nothing is written any more.
     *
     * @param callable(): bool $isCurrent whether nobody has changed it again since; what is in the index can be of that version
     *
     * @return bool false when somebody has, or still puts the text before into the index
     *
     * @throws \RuntimeException when the index does not delete it
     */
    public function clear(File $file, callable $isCurrent): bool
    {
        return $this->completion->alone((int) $file->getId(), function () use ($file, $isCurrent): bool {
            if (!$isCurrent()) {
                return false;
            }
            $lock = $this->dropEarlierRun($file);
            $lock?->release();

            return null !== $lock;
        });
    }

    /**
     * New text replaces a run still working on the old one, whose worker
     * notices after the window it is just storing.
     *
     * @return LockInterface|null the lock of the file, or null when somebody else still puts it into the index
     */
    private function dropEarlierRun(File $file): ?LockInterface
    {
        $fileId = (int) $file->getId();
        $run = $this->spool->load($file->getFilePath(), $fileId);
        $this->spool->discard($file->getFilePath());
        $lock = $this->completion->lock($fileId);
        if (!$lock->acquire()) {
            return null;
        }
        // Entries that stay would be found beside the new ones, so this has to work.
        $this->storage->deleteByFile($run->userId ?? $file->getUserId(), $fileId, true);

        return $lock;
    }

    /**
     * The whole text goes to a worker: it takes the lock the earlier one
     * still holds, and deletes what that one stored last.
     */
    private function leaveToWorker(File $file, IndexRequest $request, ?string $version, ?string $rowGroup, string $store, ?string $stamp, ?LockInterface $lock): IndexOutcome
    {
        $chunks = $this->vectors->chunksOf($request->text, $request->markdown);
        $modelId = $this->vectors->resolveEmbeddingModelId($request->modelId, $request->groupKey, $request->userId);
        if (null === $modelId || !$chunks->valid()) {
            throw new \RuntimeException('There is no text or no model to index it with');
        }
        $groupKey = $this->folderNow($file, $request, $rowGroup);
        $path = $file->getFilePath();

        return $this->handOver($file, $request, $path, $this->newRun($file, $request, $version, $modelId, $groupKey, $store, $stamp), $chunks, $lock)
            ? IndexOutcome::pending(0, $groupKey, $store)
            : $this->failed($file, $request, $path, $stamp, $lock);
    }

    private function newRun(File $file, IndexRequest $request, ?string $version, int $modelId, string $groupKey, string $store, ?string $stamp): IndexRun
    {
        $run = new IndexRun(
            bin2hex(random_bytes(8)),
            (int) $file->getId(),
            $request->userId,
            $request->fileType,
            $modelId,
            $groupKey,
            $file->getGroupKey(),
            $request->retainSource,
            $request->usageSource,
            $request->readerId,
        );
        $run->store = $store;
        $run->version = $version;
        $run->stamp = $stamp;

        return $run;
    }

    /**
     * @param \Iterator<int, array{content: string, start_line: int, end_line: int}> $chunks
     * @param LockInterface|null                                                     $lock   of this request; the worker needs it from then on
     *
     * @return bool false when the file has another text by now: the place is for what is left of that one
     */
    private function handOver(File $file, IndexRequest $request, string $path, IndexRun $run, \Iterator $chunks, ?LockInterface $lock): bool
    {
        $isPutAside = $this->completion->alone($run->fileId, function () use ($file, $request, $path, $run, $chunks): bool {
            if (!$this->isCurrent($file, $request, $path, $run->stamp)) {
                return false;
            }
            $this->spool->create($path, $run, $chunks);

            return true;
        });
        if ($isPutAside) {
            $lock?->release();
            $this->bus->dispatch(new IndexFileChunks($run->userId, $run->fileId, $run->token, $run->step));
        }

        return $isPutAside;
    }

    /**
     * The folder the entries are in now. A file moved while it was indexed
     * takes them along; else the file joins the folder it was indexed for.
     */
    private function folderNow(File $file, IndexRequest $request, ?string $rowGroup): string
    {
        $fileId = (int) $file->getId();
        $row = $this->rows->find($fileId);
        if (null === $row) {
            throw new \RuntimeException('The file was deleted while it was indexed');
        }
        if ($row->groupKey !== $rowGroup) {
            $moved = $row->groupKey ?? '';
            $this->storage->updateGroupKey($request->userId, $fileId, $moved);
            $this->em->refresh($file);

            return $moved;
        }
        if ('' !== trim($request->groupKey) && 'DEFAULT' !== $request->groupKey && $request->groupKey !== $rowGroup) {
            $file->setGroupKey($request->groupKey);
            $this->em->flush();
        }

        return $request->groupKey;
    }
}
