<?php

declare(strict_types=1);

namespace App\Service\Project\Sharing;

use App\Entity\Project;
use App\Entity\Share;
use App\Repository\GroupMemberRepository;
use App\Repository\GroupRepository;
use App\Repository\ShareRepository;
use App\Repository\UserRepository;
use App\Service\Chat\Shared\WriterNames;
use App\Service\Iam\AuditLogWriter;
use App\Service\Iam\Permission;
use App\Service\Project\ProjectException;

/**
 * Who is in a project, and going out of it. Inviting and removing is
 * sharing the project ({@see \App\Service\Iam\ResourceKind\ProjectKind}).
 */
final readonly class ProjectMembership
{
    public function __construct(
        private ProjectMembers $members,
        private ShareRepository $shares,
        private GroupMemberRepository $groupMembers,
        private GroupRepository $groups,
        private UserRepository $users,
        private ProjectDepartures $departures,
        private AuditLogWriter $audit,
    ) {
    }

    /**
     * @return list<array{userId: int, name: string, role: string, isYou: bool, invited: bool, groups: list<array{id: int, name: string}>}> the owner first
     */
    public function of(Project $project, int $readerId): array
    {
        $ownerId = $project->getUserId();
        ['users' => $invited, 'groups' => $groupIds] = $this->shares->subjectsOf(ProjectMembers::KIND, $project->getUuid(), Permission::Edit);
        $through = $this->through($groupIds);
        $names = [];
        foreach ($this->users->findBy(['id' => [$ownerId, ...$this->members->idsOf($project)]]) as $user) {
            $names[(int) $user->getId()] = WriterNames::of($user);
        }
        // The owner first, then by name.
        asort($names, \SORT_STRING | \SORT_FLAG_CASE);
        $names = [$ownerId => $names[$ownerId] ?? ''] + $names;
        $people = [];
        foreach ($names as $userId => $name) {
            $isOwner = $userId === $ownerId;
            $people[] = [
                'userId' => $userId,
                'name' => $name,
                'role' => $isOwner ? ProjectViews::OWNER : ProjectViews::MEMBER,
                'isYou' => $userId === $readerId,
                // By themselves: this alone can be taken back for one person (§0 #236).
                'invited' => !$isOwner && \in_array($userId, $invited, true),
                'groups' => $isOwner ? [] : ($through[$userId] ?? []),
            ];
        }

        return $people;
    }

    /**
     * @throws ProjectException 403 for the owner, 409 for a person a group brings in: they leave the group
     */
    public function leave(Project $project, int $userId): void
    {
        if ($userId === $project->getUserId()) {
            throw ProjectException::forbidden('The owner cannot leave the project');
        }
        ['groups' => $groupIds] = $this->shares->subjectsOf(ProjectMembers::KIND, $project->getUuid(), Permission::Edit);
        $groups = $this->through($groupIds)[$userId] ?? [];
        if ([] !== $groups) {
            throw ProjectException::limit('You are in this project through '.implode(', ', array_column($groups, 'name')).'. Leave the group to leave the project.', ProjectException::MEMBER_BY_GROUP);
        }
        $share = $this->shares->findOneForSubject(ProjectMembers::KIND, $project->getUuid(), Share::SUBJECT_USER, $userId);
        if (null === $share) {
            throw ProjectException::notFound('Project');
        }
        $this->shares->remove($share);
        $this->audit->record($userId, 'share.revoke', ProjectMembers::KIND, $project->getUuid(), ['subjectType' => Share::SUBJECT_USER, 'subjectId' => $userId, 'reason' => 'left']);
        $this->departures->settleAll([$project->getUuid()]);
    }

    /**
     * @param list<int> $groupIds
     *
     * @return array<int, list<array{id: int, name: string}>> by person
     */
    private function through(array $groupIds): array
    {
        $names = [];
        foreach ($this->groups->findByIds($groupIds) as $group) {
            $names[(int) $group->getId()] = $group->getName();
        }
        $through = [];
        foreach ($this->groupMembers->findByGroupIds($groupIds) as $member) {
            $groupId = $member->getGroupId();
            $through[$member->getUserId()][] = ['id' => $groupId, 'name' => $names[$groupId] ?? ''];
        }

        return $through;
    }
}
