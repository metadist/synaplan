<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Entity\File;
use App\Entity\Project;
use App\Repository\FileRepository;
use App\Repository\ProjectRepository;
use App\Service\File\Index\FileIndexed;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * A large file of a project is in the index at last: it is sorted now, as a
 * small one is right after its upload.
 */
#[AsEventListener]
final readonly class ProjectFileIndexed
{
    public function __construct(
        private ProjectRepository $projects,
        private FileRepository $files,
        private ProjectFileQueue $queue,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(FileIndexed $event): void
    {
        if (!Project::isGroupKey($event->groupKey)) {
            return;
        }
        try {
            $project = $this->projects->findOneBy(['groupKey' => $event->groupKey, 'userId' => $event->userId]);
            $file = $this->files->find($event->fileId);
            if ($project instanceof Project && $file instanceof File) {
                $this->queue->added($project, $file);
            }
        } catch (\Throwable $e) {
            // The file is searchable; only its group is missing.
            $this->logger->warning('ProjectFileIndexed: the file was not sorted', ['file' => $event->fileId, 'error' => $e->getMessage()]);
        }
    }
}
