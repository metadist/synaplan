<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Entity\File;
use App\Entity\Project;
use App\Repository\ProjectFileRepository;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectSource;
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
    ) {
    }

    /**
     * The file must already be checked to belong to the project. A null
     * group takes the file out of every group.
     *
     * @param array<string, mixed> $body
     */
    public function move(Project $project, File $file, array $body, int $byUserId): ProjectSource
    {
        if (!\array_key_exists('group', $body)) {
            throw ProjectException::invalid('group is required; null takes the file out of every group');
        }
        $name = null === $body['group'] ? null : ProjectGroupName::require($body['group'], 'group');
        $row = $this->recorder->record($project, $file, $byUserId);
        $row->placeByPerson($name);
        $this->em->flush();

        return $this->presenter->presentInProject($project, $file, $row);
    }

    /**
     * @return int the number of files that moved
     */
    public function rename(Project $project, mixed $from, mixed $to): int
    {
        $old = ProjectGroupName::require($from, 'from');
        $new = ProjectGroupName::require($to, 'to');
        if ($old === $new) {
            throw ProjectException::invalid('from and to are the same group');
        }
        $moved = $this->rows->renameGroup((int) $project->getId(), $old, $new);
        if (0 === $moved) {
            throw ProjectException::notFound('Group');
        }

        return $moved;
    }
}
