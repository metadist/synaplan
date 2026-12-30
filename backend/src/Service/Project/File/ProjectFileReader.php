<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\User;
use App\Service\File\FileStorageService;
use App\Service\File\FileUploadService;
use App\Service\Project\ProjectSourceIndexer;
use App\Service\RateLimitService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Reads one picture, film or recording of a project in the background, with
 * the describe path of the library, on the budget of the person who added
 * it. When the rate limit or the budget stops it, the file stays stored and
 * unread ("Not read yet" + "Read now"). A file that gives no text ends as
 * failed with the reason.
 */
final readonly class ProjectFileReader
{
    public function __construct(
        private FileUploadService $uploads,
        private ProjectSourceIndexer $indexer,
        private RateLimitService $rates,
        private FileStorageService $storage,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * A read file keeps its "queued" mark: the unit clears it with
     * {@see release()} once the file is sorted, so the list says "Reading…"
     * until then. A stopped file loses it at once and shows "Read now".
     *
     * @return bool whether the file is read now; false also while a worker indexes the rest of it ({@see ProjectFileIndexed})
     */
    public function read(Project $project, File $file, ProjectFile $row, User $user): bool
    {
        $row->setTakenAt(ProjectCaptureTime::of(
            $this->storage->getAbsolutePath($file->getFilePath()),
            $file->getFileType(),
            $project->getTimezone(),
        ) ?? $row->getTakenAt());

        if (!$this->rates->checkCostBudget($user)['allowed']) {
            $this->release($row);

            return false;
        }
        $result = $this->uploads->describeVectorizeAndSort($file, $user);
        if (!$result['success']) {
            if ('rate_limited' === ($result['errorType'] ?? null)) {
                $this->release($row);

                return false;
            }
            $this->indexer->failRead($file, $result);
        }
        $this->em->flush();

        return $result['success'] && File::VECTOR_STATE_VECTORIZED === $file->getVectorState();
    }

    /**
     * A file a project chat dropped or made is not in the index yet. Its own
     * text is indexed under the project's folder; a picture, film or
     * recording without text is read first, on the person's budget. A file
     * that gives nothing stays listed as it is: its text is never replaced
     * by a reason, a made document is edited from it.
     *
     * @return bool whether the file is in the index now
     */
    public function index(Project $project, File $file, ProjectFile $row, User $user): bool
    {
        if (!ProjectSourcePresenter::isFromChat($row) || ProjectSourcePresenter::isBeingRead($file->getStatus())
            || \in_array($file->getVectorState(), [File::VECTOR_STATE_FAILED, File::VECTOR_STATE_NOT_APPLICABLE], true)
        ) {
            return false;
        }
        if ('' !== trim($file->getFileText())) {
            return $this->indexer->indexStored($file, $user, $project);
        }
        if (!$this->rates->checkCostBudget($user)['allowed']) {
            return false;
        }
        $result = $file->isMedia()
            ? $this->uploads->describeVectorizeAndSort($file, $user)
            : $this->uploads->reVectorize($file, $user, $project->getGroupKey());
        $this->em->flush();

        return $result['success'] && File::VECTOR_STATE_VECTORIZED === $file->getVectorState();
    }

    /**
     * The unit stopped without an answer: the file is no longer waiting.
     */
    public function release(ProjectFile $row): void
    {
        $row->setReadQueuedAt(null);
        $this->em->flush();
    }
}
