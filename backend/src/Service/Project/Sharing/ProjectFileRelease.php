<?php

declare(strict_types=1);

namespace App\Service\Project\Sharing;

use App\Doctrine\ReadCommitted;
use App\Entity\File;
use App\Entity\Project;
use App\Repository\ProjectLeaverRepository;
use App\Repository\ProjectRepository;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Takes files of members out of a project. They stay in the library of who
 * added them, in no folder; nothing is deleted.
 */
final readonly class ProjectFileRelease
{
    /** The folder of an indexed text whose file is in none. */
    private const NO_FOLDER = 'DEFAULT';

    public function __construct(
        private ProjectLeaverRepository $rows,
        private ProjectRepository $projects,
        private VectorStorageFacade $vectors,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
    ) {
    }

    /** One file, when the owner of the project removes it. */
    public function file(Project $project, File $file): void
    {
        $after = ReadCommitted::during($this->em->getConnection(), fn (): \Closure => $this->em->wrapInTransaction(function () use ($project, $file): \Closure {
            $this->projects->held((int) $project->getId());

            return $this->release($project, [(int) $file->getId() => $file->getUserId()]);
        }));
        $after();
        $this->em->refresh($file);
    }

    /**
     * Every file of one person; without a person, of everybody but the
     * owner. Within a transaction that holds the project, or deletes it.
     *
     * @return \Closure(): void what is left to do after the commit
     */
    public function filesOf(Project $project, ?int $userId = null): \Closure
    {
        return $this->release($project, $this->rows->filesInFolder($project->getGroupKey(), $project->getUserId(), $userId));
    }

    /**
     * @param array<int, int> $files whose account each file lies in, by its ID
     *
     * @return \Closure(): void
     */
    private function release(Project $project, array $files): \Closure
    {
        $this->rows->releaseFiles((int) $project->getId(), $project->getGroupKey(), array_keys($files));

        return function () use ($files): void {
            foreach ($files as $fileId => $account) {
                try {
                    $this->vectors->updateGroupKey($account, $fileId, self::NO_FOLDER);
                } catch (\Throwable $e) {
                    // The project does not search the file any more in any case: it asks for the files by their rows.
                    $this->logger->error('ProjectFileRelease: the indexed text of a file kept the folder of a project it left', ['file_id' => $fileId, 'error' => $e->getMessage()]);
                }
            }
        };
    }
}
