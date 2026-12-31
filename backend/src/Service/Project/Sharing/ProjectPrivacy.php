<?php

declare(strict_types=1);

namespace App\Service\Project\Sharing;

use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Repository\ChatRepository;
use App\Repository\ProjectFileRepository;
use App\Repository\ProjectRepository;

/**
 * The one rule for what comes out of a chat or a file of a shared project
 * (§0 #55, #99): from a chat the person shared with the project it is for
 * everybody, from every other chat for the person alone.
 *
 * A writer asks after {@see hold()}, inside its transaction. The first
 * invitation and the sharing of a chat hold the same row, so nothing is
 * written by a rule that stopped being true.
 */
final readonly class ProjectPrivacy
{
    public function __construct(
        private ProjectMembers $members,
        private ProjectRepository $projects,
        private ChatRepository $chats,
        private ProjectFileRepository $files,
    ) {
    }

    /** Holds the project's row until the transaction ends; the first statement of it. */
    public function hold(Project $project): Project
    {
        return $this->projects->held((int) $project->getId()) ?? $project;
    }

    public function ofChat(Project $project, ?int $chatId, int $userId): ProjectPlace
    {
        return $this->place($project, $userId, fn (): bool => null !== $chatId && $this->chats->isSharedWithProject($chatId, (int) $project->getId()));
    }

    public function ofMessage(Project $project, int $messageId, int $userId): ProjectPlace
    {
        return $this->place($project, $userId, fn (): bool => $this->chats->isMessageSharedWithProject($messageId, (int) $project->getId()));
    }

    /** A file without a project row says nothing about who may see it, so what is read out of it is private. */
    public function ofFile(Project $project, int $fileId, int $userId): ProjectPlace
    {
        return $this->place($project, $userId, fn (): bool => ProjectFile::VISIBILITY_PROJECT === $this->files->visibilityOf((int) $project->getId(), $fileId));
    }

    /** Whether the person is the owner or a member now. */
    public function isIn(Project $project, int $userId): bool
    {
        return $this->members->has($project, $userId);
    }

    /**
     * In whose accounts files of the project can lie, whatever the switches
     * say now: files that are hidden for a day still count.
     *
     * @return list<int>
     */
    public function accounts(Project $project): array
    {
        return [$project->getUserId(), ...$this->members->invitedTo($project)];
    }

    public function isShared(Project $project): bool
    {
        return $this->members->isShared($project);
    }

    /**
     * @param \Closure(): bool $isForEverybody
     */
    private function place(Project $project, int $userId, \Closure $isForEverybody): ProjectPlace
    {
        if (!$this->members->isShared($project)) {
            return ProjectPlace::alone($userId);
        }

        return $isForEverybody() ? ProjectPlace::forEverybody() : ProjectPlace::forOne($userId);
    }
}
