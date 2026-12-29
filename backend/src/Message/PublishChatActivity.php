<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Ask the worker to tell the owner and current share subjects that a chat
 * turn finished, or that somebody wrote in a chat several people write in.
 * Dispatched after the row is committed so the HTTP stream does not wait on
 * the realtime gateway.
 */
final readonly class PublishChatActivity
{
    /**
     * @param string|null $direction 'IN' for a message of a person, 'OUT' (or null) for an answer
     * @param int|null    $authorId  who wrote the message
     */
    public function __construct(
        private int $chatId,
        private ?string $direction = null,
        private ?int $authorId = null,
    ) {
    }

    public function getChatId(): int
    {
        return $this->chatId;
    }

    /** A job from before an update knows only the chat. */
    public function getDirection(): string
    {
        return $this->direction ?? 'OUT';
    }

    public function getAuthorId(): ?int
    {
        return $this->authorId ?? null;
    }
}
