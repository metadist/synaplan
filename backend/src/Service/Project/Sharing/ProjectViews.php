<?php

declare(strict_types=1);

namespace App\Service\Project\Sharing;

use App\Entity\Chat;
use App\Entity\Project;
use App\Entity\User;
use App\Model\ProjectFileViewer;
use App\Repository\ChatRepository;
use App\Service\Chat\Shared\WriterNames;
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
        private WriterNames $names,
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
        $shared = $this->members->sharedAmong($projects);
        // Every project of one owner has the same parts: asked once, however many there are.
        $byOwner = [];
        $views = [];
        foreach ([...$projects, ...$joined] as $project) {
            $byOwner[$project->getUserId()] ??= $this->byOwner($project->getUserId(), $userId);
            $views[] = $this->view($project, $userId, \in_array($project, $shared, true), $byOwner[$project->getUserId()]);
        }

        return [
            'projects' => $views,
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
        return $this->view($project, $viewerId, $this->members->isShared($project), $this->byOwner($project->getUserId(), $viewerId));
    }

    /**
     * @param array<string, mixed> $byOwner {@see byOwner()}
     *
     * @return array<string, mixed>
     */
    private function view(Project $project, int $viewerId, bool $isShared, array $byOwner): array
    {
        $isOwner = $project->getUserId() === $viewerId;

        return [
            ...$this->presenter->project($project),
            // The pin is one column of the project and the owner's (§0 #238).
            'pinned' => $isOwner && $project->isPinned(),
            'role' => $isOwner ? self::OWNER : self::MEMBER,
            'shared' => !$isOwner || $isShared,
            'canAddSources' => true,
            ...$byOwner,
        ];
    }

    /**
     * What a project says that depends on its owner alone.
     *
     * @return array{owner: array{id: int, name: string}|null, board: bool, calendarFiles: bool, export: bool, sharing: bool}
     */
    private function byOwner(int $ownerId, int $viewerId): array
    {
        return [
            'owner' => $ownerId === $viewerId ? null : ['id' => $ownerId, 'name' => $this->names->byId([$ownerId])[$ownerId]],
            'board' => $this->door->has($ownerId, ProjectFeature::Board),
            'calendarFiles' => $this->door->has($ownerId, ProjectFeature::Calendar),
            'export' => $this->door->has($ownerId, ProjectFeature::Export),
            'sharing' => $this->door->has($ownerId, ProjectFeature::Sharing),
        ];
    }

    /** What cuts the project's files to those the person sees; null for all of them. */
    public function files(Project $project, int $viewerId): ?ProjectFileViewer
    {
        return $this->sight->of($project, $viewerId);
    }

    /**
     * The chats of the person and those shared with the project. While sharing
     * is off, nobody opens the chat of somebody else, so it is not listed.
     *
     * @return list<array<string, mixed>>
     */
    public function chats(Project $project, int $viewerId): array
    {
        $chats = $this->chats->visibleInProject((int) $project->getId(), $viewerId);
        if (!$this->door->has($project->getUserId(), ProjectFeature::Sharing)) {
            $chats = array_values(array_filter($chats, static fn (Chat $chat): bool => $chat->getUserId() === $viewerId));
        }
        $names = $this->names->byId(array_values(array_diff(array_unique(array_map(static fn (Chat $chat): int => $chat->getUserId(), $chats)), [$viewerId])));

        return array_map(fn (Chat $chat): array => $this->chatView($chat, $viewerId, $names), $chats);
    }

    /**
     * @return array<string, mixed>
     */
    public function chat(Chat $chat, int $viewerId): array
    {
        return $this->chatView($chat, $viewerId, $this->names->byId($chat->getUserId() === $viewerId ? [] : [$chat->getUserId()]));
    }

    /**
     * @param array<int, string> $names of the people whose chats are not the viewer's
     *
     * @return array<string, mixed>
     */
    private function chatView(Chat $chat, int $viewerId, array $names): array
    {
        return [
            ...$this->presenter->chat($chat),
            'shared' => $chat->isProjectShared(),
            'owner' => $chat->getUserId() === $viewerId ? null : ['id' => $chat->getUserId(), 'name' => $names[$chat->getUserId()]],
        ];
    }
}
