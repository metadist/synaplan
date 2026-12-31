<?php

declare(strict_types=1);

namespace App\Service\Project;

use App\Entity\Chat;
use App\Entity\Project;
use App\Repository\ChatRepository;
use App\Service\Project\Brief\ProjectBriefDispatcher;
use App\Service\Project\Sharing\ProjectMembers;

/**
 * Moves a chat into a project or out of it. Moving out removes the access to
 * the project's sources for later turns; the earlier answers stay as they are.
 * Only web chats join: the other channels never read the project.
 */
final readonly class ProjectChatMembership
{
    private const TITLE_MAX = 255;

    public function __construct(
        private ProjectService $projects,
        private ProjectsAccess $access,
        private ChatRepository $chats,
        private ProjectBriefDispatcher $brief,
        private ProjectMembers $members,
    ) {
    }

    /**
     * Starts a new web chat of the person inside the project; it is theirs
     * alone until they share it with the project.
     */
    public function start(Project $project, int $userId, ?string $title): Chat
    {
        $chat = new Chat();
        $chat->setUserId($userId);
        $title = null === $title ? '' : trim($title);
        if ('' !== $title) {
            $chat->setTitle(mb_substr($title, 0, self::TITLE_MAX));
        }
        $this->move($chat, $project->getUuid());

        return $chat;
    }

    /**
     * @param string|null $projectUuid the project to join, null to leave
     */
    public function move(Chat $chat, ?string $projectUuid): void
    {
        $projectId = null;
        if (null !== $projectUuid && '' !== $projectUuid) {
            $projectId = (int) $this->projectFor($projectUuid, $chat->getUserId())->getId();
            if (Chat::SOURCE_WEB !== $chat->getSource()) {
                throw ProjectException::invalid('Only web chats can join a project');
            }
        }
        ['moved' => $moved, 'left' => $left] = $this->chats->moveTo($chat, $projectId);
        if (!$moved) {
            throw ProjectException::notFound('Chat');
        }
        if ($left !== $projectId) {
            $this->leftProject($left, $chat);
        }
    }

    private function projectFor(string $uuid, int $userId): Project
    {
        if (null !== $joined = $this->members->joined($uuid, $userId)) {
            return $joined;
        }
        if (!$this->access->allowsOwner($userId)) {
            throw ProjectException::notFound('Project');
        }

        return $this->projects->get($uuid, $userId);
    }

    /** What the chat said must not stay in the brief of the project it left. */
    private function leftProject(?int $projectId, Chat $chat): void
    {
        if (null !== $projectId) {
            $this->brief->afterChatLeft($projectId, $chat->getUserId());
        }
    }
}
