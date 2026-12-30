<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\MessageRepository;
use App\Repository\RunRepository;
use App\Repository\UserRepository;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Loop\ChatRunEnd;
use Psr\Clock\ClockInterface;

/**
 * The last exchange of a chat as the board's extraction reads it: the
 * newest answer to one person and the question it answers, read from the
 * chat as it is stored. What somebody else asked in the chat, and the
 * answer to it, is passed over, and so is what people said to
 * each other: that is read by itself ({@see said()}).
 *
 * Whether that person's words count is not asked here but by the caller
 * ({@see ProjectBoardVoices}).
 *
 * A person who writes on before the job runs does not lose that exchange:
 * their newer messages are passed over while the answer is fresh. An old
 * answer is not read again because a later turn got none.
 */
final readonly class ProjectBoardExchange
{
    /** The last exchange is among the newest rows of the chat. Where several people write, much can be said before an answer is there. */
    private const RECENT = 40;
    private const RECENT_CHARS = 40000;

    /** The job of an answer runs within seconds; ten minutes covers a busy queue. */
    private const FRESH_SECONDS = 600;

    public function __construct(
        private ChatRepository $chats,
        private MessageRepository $messages,
        private UserRepository $users,
        private RunRepository $runs,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Null when there is no such chat, the person wrote nothing in it, or
     * no fresh answer to them is stored. `before` is the message the person had
     * written when the assistant asked them back on a card and they answered
     * with this message instead of on the card.
     *
     * @return array{chat: Chat, user: User, question: Message, answer: Message, before: ?Message}|null
     */
    public function last(int $chatId, int $userId): ?array
    {
        $chat = $this->chats->find($chatId);
        $user = $this->users->find($userId);
        if (!$chat instanceof Chat || !$user instanceof User) {
            return null;
        }

        $answer = null;
        $asked = null;
        $waiting = false;
        $rows = $this->recent($chat, $userId);
        foreach ($rows as $at => $message) {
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
            if (!$fromPerson) {
                continue;
            }
            // The message before the answer, unless that one still waits for its own.
            $asked ??= $at;
            if ($message->getTrackingId() === $answer->getTrackingId()) {
                $asked = $at;
                break;
            }
        }
        if (null === $answer || null === $asked) {
            return null;
        }

        return ['chat' => $chat, 'user' => $user, 'question' => $rows[$asked], 'answer' => $answer, 'before' => $this->answeredBy(\array_slice($rows, $asked + 1), $chatId, $userId)];
    }

    /**
     * The message a run of this chat asked the person back about, when that
     * run ended because they answered in the chat: the row before is the
     * run's own reply, and the one before that is what they had written.
     *
     * @param list<Message> $older the rows before the answering message, newest first
     */
    private function answeredBy(array $older, int $chatId, int $userId): ?Message
    {
        $asked = false;
        foreach ($older as $message) {
            if ($message->isHidden() || $message->isContinuationRequest()) {
                continue;
            }
            if ('IN' === $message->getDirection()) {
                return $asked && '' !== trim($message->getText()) ? $message : null;
            }
            $run = $asked ? null : $this->runs->findOneForUser((string) $message->getMeta(ChatRunDelivery::META, ''), $userId);
            if (null === $run || $run->getChatId() !== $chatId || ChatRunEnd::AnsweredInChat->value !== $run->getOutcome()) {
                return null;
            }
            $asked = true;
        }

        return null;
    }

    /**
     * The person's newest message while its answer waits for them: the
     * run asked something back. The row of that run's own answer is open and
     * holds at most what it said so far; it is where the answer will stand.
     * Null when there is no such chat, the person wrote nothing in it, or an
     * answer of another run stands after the message.
     *
     * @return array{chat: Chat, user: User, question: Message, reply: ?Message}|null
     */
    public function asking(int $chatId, int $userId, string $runId): ?array
    {
        $chat = $this->chats->find($chatId);
        $user = $this->users->find($userId);
        if (!$chat instanceof Chat || !$user instanceof User) {
            return null;
        }

        $reply = null;
        foreach ($this->recent($chat, $userId) as $message) {
            if ('OUT' === $message->getDirection() && $message->getMeta(ChatRunDelivery::META) === $runId) {
                $reply = $message;

                continue;
            }
            if ($message->isHidden() || $message->isContinuationRequest() || '' === trim($message->getText())) {
                continue;
            }

            return 'IN' === $message->getDirection() ? ['chat' => $chat, 'user' => $user, 'question' => $message, 'reply' => $reply] : null;
        }

        return null;
    }

    /**
     * What this person said to the others in the chat. Null when somebody
     * else said it, or the AI was asked after all.
     *
     * @return array{chat: Chat, user: User, said: Message}|null
     */
    public function said(int $chatId, int $userId, int $messageId): ?array
    {
        $chat = $this->chats->find($chatId);
        $user = $this->users->find($userId);
        $said = $this->messages->find($messageId);
        if (!$chat instanceof Chat || !$user instanceof User
            || !$said instanceof Message || $said->getChatId() !== $chatId || Message::personOf($said) !== $userId
            || null === $said->getMeta(MessageMeta::KEY_AMONG_PEOPLE) || '' === trim($said->getText())) {
            return null;
        }

        return ['chat' => $chat, 'user' => $user, 'said' => $said];
    }

    /** @return list<Message> the person's own messages and the answers to them, newest first */
    private function recent(Chat $chat, int $userId): array
    {
        return array_values(array_filter(
            array_reverse($this->messages->findChatHistory($chat->getUserId(), (int) $chat->getId(), self::RECENT, self::RECENT_CHARS)),
            static fn (Message $message): bool => Message::personOf($message) === $userId && null === $message->getMeta(MessageMeta::KEY_AMONG_PEOPLE),
        ));
    }
}
