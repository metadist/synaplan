<?php

declare(strict_types=1);

namespace App\Service\Project\Sharing;

use App\Entity\GroupMember;
use App\Entity\Project;
use App\Entity\Share;
use App\Repository\GroupMemberRepository;
use App\Repository\ProjectRepository;
use App\Repository\ShareRepository;
use App\Service\Iam\IamConfig;
use App\Service\Iam\Permission;
use App\Service\Project\ProjectsAccess;
use Symfony\Component\DependencyInjection\Attribute\Lazy;

/**
 * Who works in a project besides its owner: the people it is shared with, by
 * themselves or through a group. Asked anew every time and never remembered,
 * so a right that was taken back ends with the next question.
 *
 * It reads the shares directly instead of asking `AccessGate`, because the
 * gate itself asks here who may write in a chat of a project.
 *
 * Lazy: the search index, the gate and the groups have it at hand on every
 * request, and most of them are not about a project.
 */
#[Lazy]
final readonly class ProjectMembers
{
    /** The kind a project has among the things that can be shared. */
    public const KIND = 'project';

    public function __construct(
        private ShareRepository $shares,
        private GroupMemberRepository $groups,
        private ProjectRepository $projects,
        private ProjectsAccess $access,
        private IamConfig $iam,
    ) {
    }

    /**
     * Whether the project was shared with anybody. The rows answer, not the
     * switch: what is private in a shared project stays so while sharing is
     * switched off.
     */
    public function isShared(Project $project): bool
    {
        return $this->shares->existsFor(self::KIND, $project->getUuid());
    }

    /**
     * {@see isShared()} for a list, with one question to the database.
     *
     * @param list<Project> $projects
     *
     * @return list<Project>
     */
    public function sharedAmong(array $projects): array
    {
        $shared = $this->shares->sharedAmong(self::KIND, array_map(static fn (Project $project): string => $project->getUuid(), $projects));

        return array_values(array_filter($projects, static fn (Project $project): bool => \in_array($project->getUuid(), $shared, true)));
    }

    /** Whether the person is a member now. The owner is none. */
    public function isMember(Project $project, int $userId): bool
    {
        return $userId > 0
            && $userId !== $project->getUserId()
            && $this->isOpen($project)
            && $this->iam->isSharingEnabled($userId)
            && [] !== $this->shares->grantedByName($userId, $this->groupsOf($userId), self::KIND, Permission::Edit, $project->getUuid());
    }

    public function has(Project $project, int $userId): bool
    {
        return $userId === $project->getUserId() || $this->isMember($project, $userId);
    }

    /** Whether the person works in the project with others now: its owner or a member, while it can be shared. */
    public function worksIn(Project $project, int $userId): bool
    {
        return $userId === $project->getUserId() ? $this->isOpen($project) && $this->isShared($project) : $this->isMember($project, $userId);
    }

    /**
     * @return list<Project> every project the person works in with others, their own among them
     */
    public function workplacesOf(int $userId): array
    {
        if (!$this->access->sharingExists()) {
            return [];
        }

        return [...$this->open($this->sharedAmong($this->projects->findByOwner($userId))), ...$this->projectsOf($userId)];
    }

    /** The project behind an address, when the person is a member of it. */
    public function joined(string $uuid, int $userId): ?Project
    {
        $project = $this->access->sharingExists() ? $this->projects->findByUuid($uuid) : null;

        return null !== $project && $this->isMember($project, $userId) ? $project : null;
    }

    /**
     * @return list<Project> the projects of others the person is a member of
     */
    public function projectsOf(int $userId): array
    {
        if (!$this->access->sharingExists() || !$this->iam->isSharingEnabled($userId)) {
            return [];
        }
        $uuids = $this->shares->grantedByName($userId, $this->groupsOf($userId), self::KIND, Permission::Edit);

        return $this->open(array_filter($this->projects->findByUuids($uuids), static fn (Project $project): bool => $project->getUserId() !== $userId));
    }

    /**
     * @return list<int> the members, without the owner
     */
    public function idsOf(Project $project): array
    {
        return $this->isOpen($project) ? array_values(array_filter($this->invitedTo($project), $this->iam->isSharingEnabled(...))) : [];
    }

    /**
     * Everybody the project was shared with, whatever the switches say now:
     * switching sharing off for a day throws nobody out.
     *
     * @return list<int> without the owner
     */
    public function invitedTo(Project $project): array
    {
        ['users' => $people, 'groups' => $groups] = $this->shares->subjectsOf(self::KIND, $project->getUuid(), Permission::Edit);
        foreach ($this->groups->findByGroupIds($groups) as $member) {
            $people[] = $member->getUserId();
        }
        $people = array_values(array_diff(array_unique($people), [$project->getUserId()]));
        sort($people);

        return $people;
    }

    /**
     * @return list<string> the UUIDs of the projects a group is in
     */
    public function sharedWithGroup(int $groupId): array
    {
        $uuids = [];
        foreach ($this->shares->findBySubject(Share::SUBJECT_GROUP, $groupId) as $share) {
            if (self::KIND === $share->getResourceKind()) {
                $uuids[] = $share->getResourceId();
            }
        }

        return $uuids;
    }

    /**
     * The projects that are open now. Each owner is asked about once.
     *
     * @param array<Project> $projects
     *
     * @return list<Project>
     */
    private function open(array $projects): array
    {
        $isOpen = [];
        foreach ($projects as $project) {
            $isOpen[$project->getUserId()] ??= $this->isOpen($project);
        }

        return array_values(array_filter($projects, static fn (Project $project): bool => $isOpen[$project->getUserId()]));
    }

    /** Projects and sharing them are on for the owner: a member needs neither (§0 #237). */
    private function isOpen(Project $project): bool
    {
        return $this->access->allowsSharingOwner($project->getUserId()) && $this->access->allowsOwner($project->getUserId());
    }

    /**
     * @return list<int>
     */
    private function groupsOf(int $userId): array
    {
        return array_map(static fn (GroupMember $member): int => $member->getGroupId(), $this->groups->findByUserId($userId));
    }
}
