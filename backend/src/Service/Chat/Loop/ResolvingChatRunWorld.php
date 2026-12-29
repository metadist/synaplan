<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\Chat;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\MessageMetaRepository;
use App\Repository\UserRepository;
use App\Service\Chat\Incognito\IncognitoSessions;
use App\Service\Chat\Shared\ChatWriters;
use App\Service\Chat\Shared\SharedChats;
use App\Service\Project\Item\ProjectZone;
use App\Service\Project\ProjectChatScope;

/**
 * Reads the person, the chat and the project from the database at every
 * unit, never from the checkpoint: a suspended account, a deleted chat, a
 * chat moved out of its project or a right to write that was taken back takes
 * effect at the next unit. So does letting others write in a chat: a run that
 * began before them may have read what is not for them.
 */
final readonly class ResolvingChatRunWorld implements ChatRunWorld
{
    public function __construct(
        private UserRepository $users,
        private ChatRepository $chats,
        private ProjectChatScope $projects,
        private ChatLoopConfig $config,
        private IncognitoSessions $incognito,
        private MessageMetaRepository $meta,
        private ChatWriters $writers,
        private SharedChats $shared,
    ) {
    }

    public function resolve(ChatRunState $state): ChatRunScope|ChatRunEnd
    {
        if (!$this->config->allows($state->userId)) {
            return ChatRunEnd::LoopOff;
        }
        $user = $this->users->find($state->userId);
        if (!$user instanceof User || !$user->isActive()) {
            return ChatRunEnd::AccountGone;
        }
        if (null !== $state->incognito) {
            // An incognito run lives as long as the tab's session: a session
            // that ran out or was left ends the run at its next unit.
            return $this->incognito->owns($state->userId, $state->incognito)
                ? ChatRunScope::incognito($user, $state->incognito, $this->incognito->files($state->incognito), $state->savedContext)
                : ChatRunEnd::ChatGone;
        }
        $chat = $this->chats->find($state->chatId);
        if (!$chat instanceof Chat) {
            return ChatRunEnd::ChatGone;
        }
        if (!$this->writers->allows($user, $chat)) {
            // Removed from the chat while the run worked: it ends, and what it said so far stays.
            return ChatRunEnd::StoppedByUser;
        }
        $shared = $this->shared->counts($chat);
        if ($shared && !$state->shared) {
            return ChatRunEnd::ChatShared;
        }
        $project = $this->projects->forChat($chat, $this->screenZone($state))?->within($state->window);

        return new ChatRunScope($user, $chat, $project, shared: $shared);
    }

    /**
     * The zone of the screen the run's turn was sent from: the board is said
     * in it at every unit, as it was at the first.
     */
    private function screenZone(ChatRunState $state): ?string
    {
        return null === $state->incomingMessageId
            ? null
            : $this->meta->findByMessageAndKey($state->incomingMessageId, ProjectZone::TURN_META)?->getMetaValue();
    }
}
