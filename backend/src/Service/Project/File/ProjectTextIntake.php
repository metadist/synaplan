<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\User;
use App\Service\Project\ProjectException;
use App\Service\Project\Sharing\ProjectDoor;
use App\Service\Project\Sharing\ProjectFeature;

/**
 * A text a tool files under the key of a project's folder. Only somebody who
 * is in the project can do that, and the file gets its project row like every
 * other source, so in a shared project it is private until it is shown.
 */
final readonly class ProjectTextIntake
{
    public function __construct(
        private ProjectDoor $door,
        private ProjectFileRows $rows,
    ) {
    }

    /**
     * @throws ProjectException 404 for a project the person is not in, 409 for a full one
     */
    public function open(User $user, string $groupKey): Project
    {
        $uuid = substr($groupKey, \strlen(Project::GROUP_KEY_PREFIX));
        if (!$this->door->opens($user, ProjectFeature::Projects, $uuid)) {
            throw ProjectException::notFound('Project');
        }
        $project = $this->door->enter($uuid, (int) $user->getId());
        $this->rows->assertRoom($project, 1);

        return $project;
    }

    /** @throws ProjectException 404 when the person left in the meantime: the file is in their library then */
    public function add(Project $project, File $file): void
    {
        $this->rows->record($project, $file, $file->getUserId(), ProjectFile::ORIGIN_MADE);
    }
}
