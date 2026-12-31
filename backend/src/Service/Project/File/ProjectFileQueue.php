<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\User;
use App\Message\ProcessProjectFile;
use App\Repository\FileRepository;
use App\Repository\FolderFileQuery;
use App\Repository\ProjectFileRepository;
use App\Service\File\Mail\MailFilesConfig;
use App\Service\Project\Sharing\ProjectFileSight;
use App\Service\RateLimitService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Hands project files to the background unit ({@see ProcessProjectFile}):
 * a file that was just read is sorted, a picture, film or recording that
 * waits unread is read first. There is no count per drop; the person's
 * rate limit and budget are the brake (§0 #146).
 */
final readonly class ProjectFileQueue
{
    public function __construct(
        private ProjectFileLane $lane,
        private ProjectFileRepository $rows,
        private FileRepository $files,
        private FolderFileQuery $folder,
        private RateLimitService $rates,
        private EntityManagerInterface $em,
        private ProjectFileRows $recorder,
        private ProjectFileSight $sight,
    ) {
    }

    /**
     * After a file was added or read. A picture, film or recording that
     * waits unread goes to the background reader and its row says
     * "Reading…". A read file the sorter will place is marked too, so the
     * list keeps asking until the group lands. So is every read mail,
     * also one that sits in another mail and has that mail's group already:
     * its unit still has to pass the group on to its own attachments, and
     * they wait for its mark ({@see ProjectSourcePresenter}). A file that
     * is neither read nor waiting to be read (it failed, or is still being
     * read in the request) is left alone.
     *
     * @param int|null $payerId who asked for the reading, when it may be somebody else than who added the file
     */
    public function added(Project $project, File $file, ?ProjectFile $row = null, ?int $payerId = null): void
    {
        $row ??= $this->rows->findInProject((int) $project->getId(), (int) $file->getId());
        if (!$row instanceof ProjectFile) {
            return;
        }
        $this->addedAll($project, [[$file, $row]], $payerId);
    }

    /**
     * {@see added()} for the files of one drop. Every row is marked and
     * stored before the first hand-over, so the unit that runs first
     * already sees the whole drop waiting and sorts it in one call.
     *
     * @param list<array{File, ProjectFile}> $drop
     */
    public function addedAll(Project $project, array $drop, ?int $payerId = null): void
    {
        $handOver = [];
        foreach ($drop as [$file, $row]) {
            if (ProjectSourcePresenter::isUnread($file, $row)) {
                $row->setReadQueuedAt(time(), $payerId);
            } elseif (File::VECTOR_STATE_VECTORIZED !== $file->getVectorState()) {
                continue;
            } elseif (self::waitsForSorter($row) || MailFilesConfig::isMailExtension($file->getFileType())) {
                $row->setReadQueuedAt(time(), $payerId);
            }
            $handOver[] = (int) $file->getId();
        }
        $this->em->flush();
        $this->lane->handOver((int) $project->getId(), $handOver);
    }

    private static function waitsForSorter(ProjectFile $row): bool
    {
        return ProjectFile::BY_AI === $row->getGroupBy() && null === $row->getGroup() && null === $row->getParentFileId();
    }

    /**
     * A file a project chat dropped or made ({@see ProjectFileIntake}). It
     * goes to the background unit whatever its state: the unit indexes it
     * under the project's folder first, then sorts it.
     */
    public function arrived(Project $project, File $file, ProjectFile $row, ?int $payerId = null): void
    {
        $row->setReadQueuedAt(time(), $payerId);
        $this->em->flush();
        $this->lane->handOver((int) $project->getId(), [(int) $file->getId()]);
    }

    /**
     * "Read now" for every unread file the person may manage: a member's
     * own, and every one the owner sees. Whoever asks pays. Over their rate
     * limit or budget nothing changes (429).
     *
     * @return int how many files went to the reader
     */
    public function readAll(Project $project, User $user): int
    {
        FileReadingAdmission::admit($this->rates, $user);
        $userId = (int) $user->getId();
        $viewer = $this->sight->of($project, $userId);
        if (null !== $viewer && $userId !== $project->getUserId()) {
            $viewer = $viewer->within([$userId]);
        }
        $queued = [];
        $before = null;
        do {
            $files = $this->folder->part($project->getUserId(), $project->getGroupKey(), $before, $viewer);
            $rows = $this->rows->byFiles((int) $project->getId(), array_column($files, 'id'));
            foreach ($files as $file) {
                $before = $file->id;
                $row = $rows[$file->id] ?? null;
                if (!ProjectSourcePresenter::isUnread($file, $row)) {
                    continue;
                }
                $row ??= $this->newRow($project, $file->id);
                if (null !== $row) {
                    $row->setReadQueuedAt(time(), $userId);
                    $queued[] = $file->id;
                }
            }
        } while (FolderFileQuery::PART === \count($files));
        $this->em->flush();
        $this->lane->handOver((int) $project->getId(), $queued);

        return \count($queued);
    }

    /** Null when the file was deleted a moment ago. */
    private function newRow(Project $project, int $fileId): ?ProjectFile
    {
        $file = $this->files->find($fileId);

        return $file instanceof File ? $this->recorder->record($project, $file, $file->getUserId()) : null;
    }
}
