<?php

declare(strict_types=1);

namespace App\Service\Iam\ResourceKind;

use App\Entity\Project;
use App\Entity\Share;
use App\Repository\ProjectRepository;
use App\Service\Iam\Exception\ShareNotAllowedException;
use App\Service\Iam\Permission;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\Sharing\ProjectDepartures;
use App\Service\Project\Sharing\ProjectMembers;
use App\Service\Project\Sharing\ProjectOpening;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * A project shared with people and groups: whoever it is shared with is a
 * member. There is one level, stored as `edit`, and no share with everyone.
 * The id is the project's UUID.
 */
final readonly class ProjectKind implements ShareableResourceKindInterface, ChecksEachGrant, PreparesEachGrant
{
    public const KEY = ProjectMembers::KIND;

    public function __construct(
        private ProjectRepository $projects,
        // Every write to the database builds all kinds; only a share of a project asks these.
        #[Autowire(lazy: true)] private ProjectsAccess $access,
        #[Autowire(lazy: true)] private ProjectOpening $opening,
        #[Autowire(lazy: true)] private ProjectDepartures $departures,
    ) {
    }

    public function key(): string
    {
        return self::KEY;
    }

    /** Null also while projects cannot be shared for their owner: then there is nothing to share or to manage. */
    public function ownerId(string $resourceId): ?int
    {
        $project = $this->access->sharingExists() ? $this->projects->findByUuid($resourceId) : null;
        $ownerId = $project?->getUserId();

        return null !== $ownerId && $this->access->allowsOwner($ownerId) && $this->access->allowsSharingOwner($ownerId) ? $ownerId : null;
    }

    public function describe(string $resourceId): ResourceCard
    {
        return $this->describeMany([$resourceId])[$resourceId];
    }

    public function describeMany(array $resourceIds): array
    {
        $byUuid = [];
        foreach ($this->projects->findByUuids($resourceIds) as $project) {
            $byUuid[$project->getUuid()] = self::card($project);
        }
        $out = [];
        foreach ($resourceIds as $id) {
            $out[$id] = $byUuid[$id] ?? new ResourceCard($id, $id, 'folder');
        }

        return $out;
    }

    public function listOwnedBy(int $userId): iterable
    {
        foreach ($this->projects->findByOwner($userId) as $project) {
            yield self::card($project);
        }
    }

    public function onShareChanged(string $resourceId, ?array $revokedSubject = null): void
    {
        if (null !== $revokedSubject) {
            $this->departures->settleAll([$resourceId]);
        }
    }

    /** None by itself: {@see assertGrantable()} looks at the audience. */
    public function supportedPermissions(): array
    {
        return [];
    }

    public function assertGrantable(string $resourceId, string $subjectType, Permission $level): void
    {
        if (Permission::Edit !== $level) {
            throw KindVeto::unsupported($level);
        }
        if (Share::SUBJECT_EVERYONE === $subjectType) {
            throw new ShareNotAllowedException('A project cannot be shared with everyone. Choose people or groups.');
        }
    }

    public function assertShareable(string $resourceId): void
    {
    }

    public function grant(string $resourceId, \Closure $store): void
    {
        $project = $this->projects->findByUuid($resourceId);
        if (!$project instanceof Project) {
            throw new \InvalidArgumentException('This item was not found.');
        }
        $this->opening->letIn($project, $store);
    }

    private static function card(Project $project): ResourceCard
    {
        return new ResourceCard($project->getUuid(), $project->getName(), 'folder', ['ownerId' => $project->getUserId()]);
    }
}
