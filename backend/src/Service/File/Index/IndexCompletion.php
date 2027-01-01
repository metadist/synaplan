<?php

declare(strict_types=1);

namespace App\Service\File\Index;

use App\Entity\File;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\File\CloudFileVersion;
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
     *
     * @return bool false when the file holds another version or was moved by now; it is left as it is
     */
    public function succeed(File $file, int $chunks, IndexRequest|IndexRun $of, string $path, ?string $version): bool
    {
        if (!CloudFileVersion::publish($this->em, $file, $chunks, $path)) {
            return false;
        }
        $this->spool->discard($file->getFilePath());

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
        try {
            $this->storage->deleteByFile($userId, (int) $file->getId());
        } catch (\Throwable $e) {
            $this->logger->error('IndexCompletion: entries of a failed file could not be deleted', ['file_id' => $file->getId(), 'error' => $e->getMessage()]);
        }
        $this->spool->discard($file->getFilePath());
        $file->setStatus('extracted');
        $file->setVectorState(File::VECTOR_STATE_FAILED, $failure);
        $file->setChunkCount(0);
        $this->em->flush();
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

    public function lock(int $fileId): LockInterface
    {
        return $this->locks->createLock('file-index-'.$fileId, self::LOCK_SECONDS);
    }
}
