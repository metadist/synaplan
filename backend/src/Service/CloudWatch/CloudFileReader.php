<?php

declare(strict_types=1);

namespace App\Service\CloudWatch;

use App\Entity\File;
use App\Entity\User;
use App\Model\FileIndexingRow;
use App\Service\File\CloudFileState;
use App\Service\File\FileFailure;
use App\Service\File\FileUploadService;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Has one version of a cloud file read and made searchable. It takes a place
 * in the person's limit for reading files, and nothing of another version
 * stays beside it in the search.
 */
final readonly class CloudFileReader
{
    public function __construct(
        private FileUploadService $uploads,
        private VectorStorageFacade $vectors,
        private ReadingSlots $slots,
        private OutdatedCopies $copies,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param bool $keepText the text was read before, only its place in the search is missing
     *
     * @return array<string, mixed>|null what the upload service answered, or null when the person's limit has no place left
     */
    public function read(File $file, User $user, string $version, bool $keepText): ?array
    {
        if (!$this->slots->take($user, (int) $file->getId(), $version)) {
            return null;
        }
        $this->startOver($file, $keepText);
        $result = $this->uploads->processFile($file, $user, null, $version);
        $this->entityManager->refresh($file);

        return $result;
    }

    /** This version is through, or not read after all: its place in the limit is free. */
    public function ended(File $file, User $user, string $version): void
    {
        $this->slots->release($user, (int) $file->getId(), $version);
    }

    /** The file is searchable. Other files of the same cloud file with what it said before are not any more. */
    public function replaceCopies(File $file): void
    {
        $this->copies->leaveSearch($file);
    }

    /**
     * A newer version came in while the one before was read. What was read of
     * that one must not stay among its vectors. The newer one is read next;
     * when it was already, nobody would do it again, so it is done here.
     */
    public function makeWayFor(File $newer, User $user): void
    {
        if (in_array($newer->getStatus(), ['extracting', FileIndexingRow::STATUS], true)) {
            // The person has it read right now. Without its first vectors it would have holes.
            return;
        }
        $version = $newer->getSourceEtag() ?? '';
        $wasRead = CloudFileState::SEARCHABLE === CloudFileState::of($newer, $version);
        $this->startOver($newer, false);
        if (!$wasRead) {
            return;
        }
        $result = $this->uploads->processFile($newer, $user, null, $version);
        $this->entityManager->refresh($newer);
        if (true !== $result['success'] && $version === $newer->getSourceEtag() && File::VECTOR_STATE_FAILED !== $newer->getVectorState()) {
            // It shows as failed, and the person can have it read again.
            $newer->setVectorState(File::VECTOR_STATE_FAILED, FileFailure::INTERRUPTED);
        }
    }

    /** Text and vectors of what was read before must not mix with what is read next. */
    private function startOver(File $file, bool $keepText): void
    {
        $hasText = $keepText && '' !== trim($file->getFileText());
        if (!$hasText) {
            $file->setFileText('');
        }
        $file->setStatus($hasText ? 'extracted' : 'uploaded');
        $file->setVectorState(File::VECTOR_STATE_PENDING);
        $this->entityManager->flush();
        $this->vectors->deleteByFile($file->getUserId(), (int) $file->getId());
    }
}
