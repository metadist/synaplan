<?php

declare(strict_types=1);

namespace App\Service\Project;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\File\FileFailure;
use App\Service\File\FileHelper;
use App\Service\File\FileStorageService;
use App\Service\File\FileUploadService;
use App\Service\File\Index\FileIndexer;
use App\Service\File\Index\IndexRequest;
use App\Service\Project\File\FileReadingAdmission;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use App\Service\RateLimitService;
use App\Service\Usage\StorageQuotaService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Stores the text of a link or pasted-text source, indexes it under the
 * project's folder, and checks the account's limits before any of it.
 */
final readonly class ProjectSourceIndexer
{
    private const REASON_MAX = 500;

    public function __construct(
        private FileStorageService $storage,
        private FileIndexer $indexer,
        private VectorStorageFacade $vectorStorage,
        private StorageQuotaService $quota,
        private RateLimitService $rates,
        private EntityManagerInterface $em,
        private UserRepository $users,
    ) {
    }

    /** In whose account the file lies: their storage takes what is read into it. */
    public function personOf(File $file): ?User
    {
        return $this->users->find($file->getUserId());
    }

    /**
     * Checked before a page is fetched or a text is stored, so a burst of
     * requests cannot make the server fetch pages without limit.
     */
    public function assertRate(User $user): void
    {
        FileReadingAdmission::limit($this->rates, $user);
    }

    /**
     * Reading a picture, film or recording costs a model call: over the
     * person's monthly budget it waits (429) and nothing changes.
     */
    public function assertBudget(User $user): void
    {
        FileReadingAdmission::budget($this->rates, $user);
    }

    /** @param User $user in whose account the file lies */
    public function assertStorage(User $user, int $bytes): void
    {
        try {
            $this->quota->checkStorageLimit($user, $bytes);
        } catch (\RuntimeException $e) {
            throw ProjectException::limit($e->getMessage(), ProjectException::STORAGE_FULL);
        }
    }

    /**
     * Replaces the stored text and the index entries of the row. A row whose
     * text cannot be stored or indexed ends as failed with the reason. The
     * rest of a long text is indexed by a worker.
     */
    public function index(File $file, User $user, Project $project, string $text, string $title): void
    {
        $stored = $this->storage->storeRawContent($text, $file->getUserId(), $title.'.txt', 'text/plain');
        if (!$stored['success']) {
            $this->fail($file, (string) ($stored['error'] ?? 'The text could not be stored'), FileFailure::NOT_SAVED);

            return;
        }
        $oldPath = $file->getFilePath();
        if ('' !== $oldPath) {
            $this->storage->deleteFile($oldPath);
        }
        $file->setFilePath((string) $stored['path'])->setFileSize((int) $stored['size'])->setFileText($text);
        $file->setStatus('extracted');
        $this->em->flush();

        $this->indexText($file, $user, $project);
    }

    /**
     * Indexes the text a file already carries under the project's folder.
     * The stored file stays as it is: a made document keeps its own format.
     *
     * @return bool whether the file is in the index now; false also while a worker indexes the rest of it
     */
    public function indexStored(File $file, User $user, Project $project): bool
    {
        return $this->indexText($file, $user, $project);
    }

    private function indexText(File $file, User $user, Project $project): bool
    {
        $this->vectorStorage->deleteByFile($file->getUserId(), (int) $file->getId());
        $indexed = $this->indexer->index($file, new IndexRequest(
            $file->getFileText(),
            $file->getUserId(),
            $project->getGroupKey(),
            FileHelper::getFileTypeCode('txt'),
            usageSource: 'PROJECT',
            readerId: $user->getId(),
        ));

        return $indexed->success && !$indexed->pending;
    }

    /**
     * What a read that gave nothing leaves on the row. A file whose text is
     * there but not in the index keeps it and says so already, and one that
     * somebody else is just reading is theirs.
     *
     * @param array{error?: string, errorType?: string, code?: string} $result of {@see FileUploadService::describeVectorizeAndSort()}
     */
    public function failRead(File $file, array $result): void
    {
        $type = $result['errorType'] ?? null;
        if (\in_array($type, ['already_reading', 'vectorization_failed'], true)) {
            return;
        }
        $this->fail($file, $result['error'] ?? 'The file could not be read', $result['code'] ?? ('not_extractable' === $type ? FileFailure::NO_TEXT : null));
    }

    /**
     * Marks a row failed with its reason. The reason lives in the file text
     * of a failed row, which is never indexed.
     *
     * @param string|null $failure the {@see FileFailure} code the page says; null keeps the one the reader of the file has set
     */
    public function fail(File $file, string $reason, ?string $failure = null): void
    {
        $file->setStatus('failed');
        $file->setVectorState(File::VECTOR_STATE_FAILED, $failure);
        $file->setFileText(mb_substr($reason, 0, self::REASON_MAX));
        $this->em->flush();
    }
}
