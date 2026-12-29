<?php

declare(strict_types=1);

namespace App\Service\Chat\Shared;

use App\Entity\Chat;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\SharedChatRepository;

/**
 * What is new in a chat several people write in, for a page that has it open:
 * a mark that changes with every message, and the answer another person is
 * getting right now, as far as it is written.
 *
 * Nothing is kept between two calls. Each one asks again whether the reader
 * may read the chat, in the one place that also decides about the finished
 * answer ({@see ChatWriters::levelOf()}), so the next call after a right is
 * gone brings no further word.
 */
final readonly class LiveChat
{
    public function __construct(
        private ChatRepository $chats,
        private ChatWriters $writers,
        private WritableChats $writable,
        private SharedChats $shared,
        private SharedChatRepository $rows,
        private AnswerInTheMaking $answers,
    ) {
    }

    /**
     * The mark of a chat a page has to keep looking at, because others write
     * in it. Null for every other chat.
     */
    public function markOf(Chat $chat): ?string
    {
        return $this->writable->isOnFor($chat) && $this->shared->counts($chat) ? $this->rows->mark((int) $chat->getId()) : null;
    }

    /**
     * @param string|null $turn  the answer the page is following, as this method named it
     * @param int         $after what the page already has of it
     *
     * @return array{access: string, mark: string, answer: array{turn: string, questionId: int|null, messageId: int|null, replyTo: int, mine: bool, paused: bool, from: int, seq: int, text: string}|null}|null
     *                                                                                                                                                                null when there is no such chat for this reader, or one person writes in it
     */
    public function of(User $reader, int $chatId, ?string $turn = null, int $after = 0): ?array
    {
        $chat = $this->chats->find($chatId);
        $level = $chat instanceof Chat ? $this->writers->levelOf($reader, $chat) : null;
        // Read first: an answer that ends in between is then seen by the next call.
        $mark = $chat instanceof Chat && null !== $level ? $this->markOf($chat) : null;
        if (!$chat instanceof Chat || null === $level || null === $mark) {
            return null;
        }

        return [
            'access' => $chat->getUserId() === $reader->getId() ? 'owner' : $level->value,
            'mark' => $mark,
            'answer' => $this->answers->forReader($chat, (int) $reader->getId(), $turn, $after),
        ];
    }
}
