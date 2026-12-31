<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Entity\Project;
use App\Repository\ProjectFileRepository;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectSource;
use App\Service\Project\Sharing\ProjectFileSight;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What a person does with groups: move a file, take it out of every group
 * (Undo of a sort), rename a group. Each of these marks the files `person`,
 * so the sorter leaves them alone from then on (`03` §20.4).
 */
final readonly class ProjectFileGroups
{
    public function __construct(
        private ProjectFileRepository $rows,
        private ProjectFileRows $recorder,
        private ProjectSourcePresenter $presenter,
        private EntityManagerInterface $em,
        private ProjectFolderFiles $folder,
        private ProjectFileSight $sight,
    ) {
    }

    /**
     * A null group takes the file out of every group.
     *
     * @param array<string, mixed> $body
     *
     * @throws ProjectException 404 for a file the person does not see, 403 for one of somebody else
     */
    public function move(Project $project, int $fileId, array $body, int $byUserId): ProjectSource
    {
        $file = $this->folder->toManage($project, $fileId, $byUserId);
        if (!\array_key_exists('group', $body)) {
            throw ProjectException::invalid('group is required; null takes the file out of every group');
        }
        $name = null === $body['group'] ? null : ProjectGroupName::require($body['group'], 'group');
        $row = $this->recorder->record($project, $file, $file->getUserId());
        $row->placeByPerson($name);
        $this->em->flush();

        return $this->presenter->presentInProject($project, $file, $row, $this->sight->of($project, $byUserId));
    }

    /**
     * The owner renames every file of the group they see. A member may while
     * every file they see in it is their own. A file somebody else keeps
     * private is neither moved nor spoken of.
     *
     * @return int the number of files that moved
     *
     * @throws ProjectException 404 for a group the person does not see, 403 for a member when files of others are in it
     */
    public function rename(Project $project, mixed $from, mixed $to, int $byUserId): int
    {
        $old = ProjectGroupName::require($from, 'from');
        $new = ProjectGroupName::require($to, 'to');
        if ($old === $new) {
            throw ProjectException::invalid('from and to are the same group');
        }
        $files = $this->rows->inGroup($project->getGroupKey(), $old, $this->sight->viewer($project, $byUserId));
        if ([] === $files) {
            throw ProjectException::notFound('Group');
        }
        if ([] !== array_filter($files, static fn (int $addedBy): bool => !ProjectFolderFiles::manages($project, $addedBy, $byUserId))) {
            throw ProjectException::forbidden('This group has files of others. Only the owner of the project can rename it');
        }

        return $this->rows->renameGroup((int) $project->getId(), $old, $new, array_keys($files));
    }
}
