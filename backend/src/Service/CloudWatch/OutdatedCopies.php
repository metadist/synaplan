<?php

declare(strict_types=1);

namespace App\Service\CloudWatch;

use App\Entity\File;
use App\Model\FileIndexingRow;
use App\Repository\CloudWatchItemRepository;
use App\Repository\CloudWatchRepository;
use App\Repository\FileRepository;
use App\Service\File\CloudFileIndexGuard;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * One cloud file is one file in Synaplan. Watches used to store a file of its
 * own for every watch and every version, and those rows are still there. A new
 * version goes into the newest of them, so the others would answer with what
 * the cloud file said before.
 *
 * They leave the search and stay in the library: a chat or a project may use
 * them.
 */
final readonly class OutdatedCopies
{
    public function __construct(
        private FileRepository $files,
        private CloudFileIndexGuard $guard,
        private VectorStorageFacade $vectors,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
        private CloudWatchRepository $watches,
        private CloudWatchItemRepository $items,
    ) {
    }

    /** @param File $current the file of this cloud file, searchable in its newest version */
    public function leaveSearch(File $current): void
    {
        $sourceId = $current->getSourceId();
        $instanceId = $current->getSourceInstance();
        if (null === $sourceId || null === $instanceId) {
            return;
        }
        foreach ($this->files->findCopiesOfRemotes($current->getSource(), [$sourceId], $instanceId, $current->getUserId()) as $copy) {
            if ($copy === $current || !$this->isOutdated($copy, $current) || $this->isNewer($copy, $current, $instanceId)) {
                continue;
            }
            try {
                $this->guard->exclusive((int) $copy->getId(), fn () => $this->remove($copy));
            } catch (\Throwable $error) {
                // The file that was just read is searchable all the same, and its next version tries this again.
                $this->logger->warning('An outdated copy of a cloud file is still searchable', ['file_id' => $copy->getId(), 'error' => $error->getMessage()]);
            }
        }
    }

    private function isOutdated(File $copy, File $current): bool
    {
        if ($copy->isEphemeral()
            || $copy->getSourceInstance() !== $current->getSourceInstance()
            || in_array($copy->getVectorState(), [File::VECTOR_STATE_NONE, File::VECTOR_STATE_NOT_APPLICABLE], true)) {
            return false;
        }

        // A second file with the same content, searchable, says nothing old.
        return File::VECTOR_STATE_VECTORIZED !== $copy->getVectorState() || $copy->getSourceEtag() !== $current->getSourceEtag();
    }

    /** The person may have stored a later version as a file of its own. */
    private function isNewer(File $copy, File $current, string $instanceId): bool
    {
        return $this->items->cameBefore(
            $this->watches->searchableIdsOf($current->getUserId(), $instanceId),
            (string) $current->getSourceId(),
            $current->getSourceEtag() ?? '',
            $copy->getSourceEtag() ?? '',
        );
    }

    private function remove(File $copy): void
    {
        $this->vectors->deleteByFile($copy->getUserId(), (int) $copy->getId());
        $copy->setStale(false);
        $copy->setVectorState(File::VECTOR_STATE_NONE);
        if (FileIndexingRow::STATUS === $copy->getStatus()) {
            // Ends the run that still indexes it.
            $copy->setStatus('extracted');
        }
        $this->entityManager->flush();
    }
}
