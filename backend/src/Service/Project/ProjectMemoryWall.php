<?php

declare(strict_types=1);

namespace App\Service\Project;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Repository\ChatRepository;
use App\Service\Chat\Shared\SharedChats;

/**
 * The wall between a project, or a chat several people write in, and the
 * person's own memory.
 *
 * One question: does this message, or this chat, belong to one of them? Then
 * it reads no personal memory, feedback, digest or "other chat" tail, and
 * nothing from it is written into one. The answer comes from the chat's own
 * `BPROJECTID`, from the messages somebody else wrote there
 * ({@see SharedChats}), and from the mark every message written in either
 * carries, so a chat that left its project keeps those messages behind the
 * wall. It does not depend on `PROJECTS.ENABLED`: switching the feature off
 * must not open what was written while it was on.
 */
final readonly class ProjectMemoryWall
{
    /** The reason a skipped read or write is logged with. */
    public const REASON = 'project';

    /** The value of the mark in a shared chat that is in no project any more. */
    private const NO_PROJECT = '0';

    public function __construct(
        private ChatRepository $chats,
        private SharedChats $shared,
    ) {
    }

    public function holds(Message $message): bool
    {
        return null !== $message->getMeta(MessageMeta::KEY_PROJECT)
            || $this->holdsChatId($message->getChatId());
    }

    public function holdsChatId(?int $chatId): bool
    {
        if (null === $chatId || $chatId <= 0) {
            return false;
        }
        $chat = $this->chats->find($chatId);

        return $chat instanceof Chat && $this->holdsChat($chat);
    }

    public function holdsChat(?Chat $chat): bool
    {
        return null !== $chat?->getProjectId() || $this->shared->counts($chat);
    }

    /**
     * A copy of a project message is a project message: the mark goes with
     * the text, into whichever chat the copy is written.
     */
    public static function carry(Message $from, Message $to, ?int $projectIdOfSourceChat = null): void
    {
        $mark = $from->getMeta(MessageMeta::KEY_PROJECT)
            ?? (null !== $projectIdOfSourceChat ? (string) $projectIdOfSourceChat : null);
        if (null !== $mark && null === $to->getMeta(MessageMeta::KEY_PROJECT)) {
            $to->setMeta(MessageMeta::KEY_PROJECT, $mark);
        }
    }

    /** Marks a message that holds what somebody else wrote. */
    public static function keepOut(Message $message): void
    {
        if (null === $message->getMeta(MessageMeta::KEY_PROJECT)) {
            $message->setMeta(MessageMeta::KEY_PROJECT, self::NO_PROJECT);
        }
    }

    /**
     * Marks a message that is written while its chat is in a project, or in a
     * chat somebody else wrote in: the answer knows what they wrote.
     */
    public function mark(Message $message): void
    {
        $chatId = $message->getChatId();
        if (null === $chatId || $chatId <= 0 || null !== $message->getMeta(MessageMeta::KEY_PROJECT)) {
            return;
        }
        $chat = $this->chats->find($chatId);
        if ($chat instanceof Chat && $this->holdsChat($chat)) {
            $message->setMeta(MessageMeta::KEY_PROJECT, (string) ($chat->getProjectId() ?? self::NO_PROJECT));
        }
    }
}
