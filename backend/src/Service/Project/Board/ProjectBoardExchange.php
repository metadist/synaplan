<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\MessageRepository;
use App\Repository\UserRepository;
use Psr\Clock\ClockInterface;

/**
 * The last exchange of a chat as the board's extraction reads it: the
 * newest answer and the person's message before it, read from the chat as
 * it is stored and only for the chat's owner.
 *
 * A person who writes on before the job runs does not lose that exchange:
 * their newer messages are passed over while the answer is fresh. An old
 * answer is not read again because a later turn got none.
 */
final readonly class ProjectBoardExchange
{
    /** The last exchange is among the newest rows of the chat. */
    private const RECENT = 6;
    private const RECENT_CHARS = 40000;

    /** The job of an answer runs within seconds; ten minutes covers a busy queue. */
    private const FRESH_SECONDS = 600;

    public function __construct(
        private ChatRepository $chats,
        private MessageRepository $messages,
        private UserRepository $users,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Null when the chat is not this person's, the person wrote nothing, or
     * no fresh answer is stored.
     *
     * @return array{chat: Chat, user: User, question: Message, answer: Message}|null
     */
    public function last(int $chatId, int $userId): ?array
    {
        $chat = $this->chats->find($chatId);
        $user = $this->users->find($userId);
        if (!$chat instanceof Chat || !$user instanceof User || $chat->getUserId() !== $userId) {
            return null;
        }

        $answer = null;
        $waiting = false;
        /** @var Message $message */
        foreach (array_reverse($this->messages->findChatHistory($userId, $chatId, self::RECENT, self::RECENT_CHARS)) as $message) {
            // The request behind "Continue response" is not something the person said.
            if ($message->isHidden() || $message->isContinuationRequest() || '' === trim($message->getText())) {
                continue;
            }
            $fromPerson = 'IN' === $message->getDirection();
            if (null === $answer) {
                if ($fromPerson) {
                    $waiting = true;

                    continue;
                }
                if ($waiting && $this->clock->now()->getTimestamp() - $message->getUnixTimestamp() > self::FRESH_SECONDS) {
                    return null;
                }
                $answer = $message;
                continue;
            }
            if ($fromPerson) {
                return ['chat' => $chat, 'user' => $user, 'question' => $message, 'answer' => $answer];
            }
        }

        return null;
    }
}
