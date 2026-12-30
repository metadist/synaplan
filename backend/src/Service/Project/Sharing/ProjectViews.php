<?php

declare(strict_types=1);

namespace App\Service\Project\Sharing;

use App\Entity\Chat;
use App\Entity\Project;
use App\Entity\User;
use App\Model\ProjectFileViewer;
use App\Repository\ChatRepository;
use App\Repository\UserRepository;
use App\Service\Project\ProjectPresenter;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\ProjectService;

/** Projects and their chats as one person sees them. */
final readonly class ProjectViews
{
    public const OWNER = 'owner';
    public const MEMBER = 'member';

    public function __construct(
        private ProjectPresenter $presenter,
        private ProjectService $projects,
        private ProjectMembers $members,
        private ProjectDoor $door,
        private ProjectsAccess $access,
        private ChatRepository $chats,
        private UserRepository $users,
        private ProjectFileSight $sight,
    ) {
    }

    /**
     * The own projects and those shared with the person.
     *
     * @return array<string, mixed>
     */
    public function list(User $user): array
    {
        $userId = (int) $user->getId();
        $canCreate = $this->access->allows($user);
        $projects = $canCreate ? $this->projects->list($userId) : [];
        $joined = $this->members->projectsOf($userId);

        return [
            'projects' => array_map(fn (Project $project): array => $this->project($project, $userId), [...$projects, ...$joined]),
            'board' => $this->access->allowsBoard($user),
            'calendarFiles' => $this->access->allowsCalendar($user),
            'export' => $this->access->allowsExport($user),
            'canCreate' => $canCreate,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function project(Project $project, int $viewerId): array
    {
        $ownerId = $project->getUserId();
        $isOwner = $ownerId === $viewerId;

        return [
            ...$this->presenter->project($project),
            // The pin is one column of the project and the owner's (§0 #238).
            'pinned' => $isOwner && $project->isPinned(),
            'role' => $isOwner ? self::OWNER : self::MEMBER,
            'shared' => !$isOwner || $this->members->isShared($project),
            'owner' => $isOwner ? null : ['id' => $ownerId, 'name' => $this->name($ownerId)],
            'board' => $this->door->has($ownerId, ProjectFeature::Board),
            'calendarFiles' => $this->door->has($ownerId, ProjectFeature::Calendar),
            'export' => $this->door->has($ownerId, ProjectFeature::Export),
        ];
    }

    /** What cuts the project's files to those the person sees; null for all of them. */
    public function files(Project $project, int $viewerId): ?ProjectFileViewer
    {
        return $this->sight->of($project, $viewerId);
    }

    /**
     * The chats of the person and those shared with the project.
     *
     * @return list<array<string, mixed>>
     */
    public function chats(Project $project, int $viewerId): array
    {
        return array_map(fn (Chat $chat): array => $this->chat($chat, $viewerId), $this->chats->visibleInProject((int) $project->getId(), $viewerId));
    }

    /**
     * @return array<string, mixed>
     */
    public function chat(Chat $chat, int $viewerId): array
    {
        $isOwn = $chat->getUserId() === $viewerId;

        return [
            ...$this->presenter->chat($chat),
            'shared' => $chat->isProjectShared(),
            'owner' => $isOwn ? null : ['id' => $chat->getUserId(), 'name' => $this->name($chat->getUserId())],
        ];
    }

    private function name(int $userId): string
    {
        return $this->users->find($userId)?->getDisplayName() ?? '';
    }
}
