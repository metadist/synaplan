<?php

declare(strict_types=1);

namespace App\Service\Research\Run;

use App\Entity\Chat;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Service\Chat\Shared\SharedChats;

/**
 * No research starts in a chat several people write in (§0 #125): it may
 * read its person's own files, and its report would stand under the messages
 * of everybody.
 */
final readonly class ResearchChatGate
{
    public function __construct(
        private ChatRepository $chats,
        private SharedChats $shared,
    ) {
    }

    /**
     * Says nothing about a chat of somebody else: the start does not find it.
     *
     * @param mixed $chatId as the request or the parent run names it
     *
     * @throws ResearchRejected
     */
    public function check(User $user, mixed $chatId): void
    {
        $chat = \is_numeric($chatId) ? $this->chats->find((int) $chatId) : null;
        if ($chat instanceof Chat && $chat->getUserId() === $user->getId() && $this->shared->counts($chat)) {
            throw new ResearchRejected(400, 'invalid', 'chat_id', 'Several people write in this chat, so no research starts here. Use a chat of your own for that.');
        }
    }
}
