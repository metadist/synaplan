<?php

declare(strict_types=1);

namespace App\Service\File\Index;

use App\Entity\File;
use App\Entity\User;
use App\Repository\FileIndexingQuery;
use App\Repository\UserRepository;
use App\Service\File\CloudFileVersion;
use App\Service\File\FileHelper;
use App\Service\File\FileStorageService;
use App\Service\File\Office\EditedFileMarks;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use App\Service\RateLimitService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

/**
 * The end of indexing a file, the same for the request and for the worker.
 */
final readonly class IndexCompletion
{
    /** Renewed after every window; a worker that died lets go of the file after this. */
    public const LOCK_SECONDS = 300;

    public function __construct(
        private FileStorageService $files,
        private VectorStorageFacade $storage,
        private IndexSpool $spool,
        private FileIndexingQuery $rows,
        private EditedFileMarks $marks,
        private RateLimitService $rates,
        private UserRepository $users,
        private LockFactory $locks,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param string      $path    where the file was stored when its text was read
     * @param string|null $version the version of a cloud file that was read, when each one is counted
     * @param string|null $stamp   {@see stampOf()} the file whose text it is
     *
     * @return bool false when the file holds another version or text, was moved, or has a newer run by now; it is left as it is
     */
    public function succeed(File $file, int $chunks, IndexRequest|IndexRun $of, string $path, ?string $version, ?string $stamp): bool
    {
        $fileId = (int) $file->getId();
        // A run put aside before there was a stamp has none, and neither has a file without a stored source.
        $isUnchanged = fn (): bool => (null === $stamp || $stamp === $this->stampOf($path))
            && ($of instanceof IndexRun ? $this->isInPlace($of, $path) : $this->rows->holds($fileId, $of->text));
        // Nobody begins with a newer text in between: it would find the file done, and never come into the index.
        $isPublished = $this->alone($fileId, function () use ($file, $chunks, $of, $path, $isUnchanged): bool {
            if (!CloudFileVersion::publish($this->em, $file, $chunks, $path, $isUnchanged)) {
                return false;
            }
            // A request has put nothing aside when it ends here.
            if ($of instanceof IndexRun) {
                $this->spool->discard($path);
            }

            return true;
        });
        if (!$isPublished) {
            return false;
        }

        if (!$of->retainSource && '' !== $path) {
            $this->dropSource($file, $path);
        }
        $reader = null === $of->usageSource || null === $of->readerId ? null : $this->users->find($of->readerId);
        if ($reader instanceof User) {
            // Counted once per file, and per version of a cloud file, however often it is read again.
            $this->rates->recordFileAnalysisOnce($reader, (int) $file->getId(), ['filename' => $file->getFileName(), 'source' => $of->usageSource], $version);
        }

        return true;
    }

    /**
     * Nothing half-indexed stays searchable. The text stays: a chat can use
     * the file, and it can be read again.
     */
    public function fail(File $file, int $userId, string $failure): void
    {
        $this->dropEntries($userId, (int) $file->getId());
        $this->spool->discard($file->getFilePath());
        $file->setStatus('extracted');
        $file->setVectorState(File::VECTOR_STATE_FAILED, $failure);
        $file->setChunkCount(0);
        $this->em->flush();
    }

    /** Only for who holds the lock of the file, or knows that nobody works on it. */
    public function dropEntries(int $userId, int $fileId): void
    {
        try {
            $this->storage->deleteByFile($userId, $fileId, true);
        } catch (\Throwable $e) {
            $this->logger->error('IndexCompletion: entries of a file that is not searchable could not be deleted', ['file_id' => $fileId, 'error' => $e->getMessage()]);
        }
    }

    /** What was put aside for this run goes. A newer one can have taken its place at any moment, and that one stays. */
    public function discard(IndexRun $run, string $path): void
    {
        $this->alone($run->fileId, function () use ($run, $path): void {
            if ($this->isInPlace($run, $path)) {
                $this->spool->discard($path);
            }
        });
    }

    /** @return bool false when a newer run or a newer version has the place by now: the file is left as it is */
    public function giveUp(File $file, IndexRun $run, string $failure): bool
    {
        return $this->alone($run->fileId, function () use ($file, $run, $failure): bool {
            if (!$this->isInPlace($run, $file->getFilePath())) {
                return false;
            }
            $this->fail($file, $run->userId, $failure);

            return true;
        });
    }

    private function isInPlace(IndexRun $run, string $path): bool
    {
        return $run->token === $this->spool->load($path, $run->fileId)?->token;
    }

    /** Not when somebody has changed the file in the office editor: the text in the index is then the one before. */
    private function dropSource(File $file, string $path): void
    {
        CloudFileVersion::locked($this->em, $file, function () use ($file, $path): void {
            if ($path === $file->getFilePath() && null === $this->marks->of($path)) {
                $this->files->deleteFile($path);
            }
        });
    }

    /**
     * One at a time begins with a file, or puts aside what is left of it. Two
     * that read different versions would else take each other's place.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function alone(int $fileId, callable $work): mixed
    {
        $lock = $this->locks->createLock('file-index-begin-'.$fileId, self::LOCK_SECONDS);
        $lock->acquire(true);
        try {
            return $work();
        } finally {
            $lock->release();
        }
    }

    public function lock(int $fileId): LockInterface
    {
        return $this->locks->createLock('file-index-'.$fileId, self::LOCK_SECONDS);
    }

    /** Changes with every save in the office editor and every version a chat makes of the file. */
    public function stampOf(string $path): ?string
    {
        return '' === $path ? null : FileHelper::versionStamp($this->files->getAbsolutePath($path));
    }

    /** It was changed in the office editor, and is not read again yet. */
    public function isEdited(string $path): bool
    {
        return null !== $this->marks->of($path);
    }
}
