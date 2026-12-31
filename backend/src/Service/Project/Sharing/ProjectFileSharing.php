<?php

declare(strict_types=1);

namespace App\Service\Project\Sharing;

use App\Doctrine\ReadCommitted;
use App\Entity\File;
use App\Entity\Project;
use App\Repository\ProjectVisibilityRepository;
use App\Service\Iam\AuditLogWriter;
use App\Service\Project\File\ProjectFileRows;
use App\Service\Project\File\ProjectFolderFiles;
use App\Service\Project\ProjectException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Shows a file from somebody's private chat to everybody in the project
 * (`03` §23), with its attachments and what the board read out of it.
 */
final readonly class ProjectFileSharing
{
    public function __construct(
        private ProjectFolderFiles $folder,
        private ProjectFileRows $rows,
        private ProjectPrivacy $privacy,
        private ProjectVisibilityRepository $visibility,
        private ProjectQuestionsInSight $questions,
        private ProjectOpening $opening,
        private AuditLogWriter $audit,
        private EntityManagerInterface $em,
    ) {
    }

    /** @throws ProjectException 404 for a file somebody else keeps to themselves, 422 when nobody else is in the project */
    public function share(Project $project, int $fileId, int $userId): File
    {
        $file = $this->folder->find($project, $fileId);
        $isOpen = null !== $file && $this->folder->isForEverybody($project, $file);
        if (null === $file || (!$isOpen && $file->getUserId() !== $userId)) {
            throw ProjectException::notFound('Source');
        }
        if ($isOpen) {
            return $file;
        }
        $this->assertShared($project);
        // A file that reached the folder another way has no row yet that could say who sees it.
        $this->rows->record($project, $file, $userId);
        ReadCommitted::during($this->em->getConnection(), fn (): bool => $this->em->wrapInTransaction(function () use ($project, $fileId, $userId): bool {
            $held = $this->privacy->hold($project);
            $this->visibility->showFile((int) $held->getId(), $fileId, $userId);
            $this->questions->keepOnlyWhatEverybodySees((int) $held->getId());

            return true;
        }));
        $this->audit->record($userId, 'project.file.shared', ProjectMembers::KIND, $project->getUuid(), ['file' => $fileId]);
        $this->opening->writeStatusAnew($project);

        return $file;
    }

    private function assertShared(Project $project): void
    {
        if (!$this->privacy->isShared($project)) {
            throw ProjectException::invalid('Nobody else is in this project yet', ProjectException::NOT_SHARED);
        }
    }
}
