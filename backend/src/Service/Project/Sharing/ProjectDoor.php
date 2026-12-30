<?php

declare(strict_types=1);

namespace App\Service\Project\Sharing;

use App\Entity\Project;
use App\Entity\User;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\ProjectService;

/**
 * Who comes into a project. Its owner does by their own plan; a member by the
 * plan of the owner, whatever they pay themselves (§0 #237).
 *
 * A route is for the owner until it asks for {@see enter()} by name, so a
 * route nobody thought about refuses a member with 403.
 */
final readonly class ProjectDoor
{
    public function __construct(
        private ProjectService $projects,
        private ProjectMembers $members,
        private ProjectsAccess $access,
    ) {
    }

    /** Whether a part of projects is there for this person: anywhere, or in the project they ask for. */
    public function opens(User $user, ProjectFeature $feature, ?string $uuid = null): bool
    {
        $userId = (int) $user->getId();
        $joined = null === $uuid ? null : $this->members->joined($uuid, $userId);

        return $this->has($joined?->getUserId() ?? $userId, $feature);
    }

    /** Whether the person has a list of projects: their own, or one somebody shares with them. */
    public function opensList(User $user): bool
    {
        return $this->access->allows($user) || [] !== $this->members->projectsOf((int) $user->getId());
    }

    /** Whether a part is there in this project, for everybody who comes into it. */
    public function has(int $ownerId, ProjectFeature $feature): bool
    {
        return match ($feature) {
            ProjectFeature::Projects => $this->access->allowsOwner($ownerId),
            ProjectFeature::Board => $this->access->allowsBoardOwner($ownerId),
            ProjectFeature::Calendar => $this->access->allowsCalendarOwner($ownerId),
            ProjectFeature::Export => $this->access->allowsExportOwner($ownerId),
            ProjectFeature::Sharing => $this->access->allowsOwner($ownerId) && $this->access->allowsSharingOwner($ownerId),
        };
    }

    /**
     * The project for its owner or a member.
     *
     * @throws ProjectException 404 for everybody else
     */
    public function enter(string $uuid, int $userId): Project
    {
        return $this->members->joined($uuid, $userId) ?? $this->projects->get($uuid, $userId);
    }

    /**
     * The project for its owner alone.
     *
     * @throws ProjectException 403 for a member, 404 for a stranger
     */
    public function own(string $uuid, int $userId): Project
    {
        if (null !== $this->members->joined($uuid, $userId)) {
            throw ProjectException::forbidden();
        }

        return $this->projects->get($uuid, $userId);
    }
}
