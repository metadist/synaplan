<?php

declare(strict_types=1);

namespace App\Service\Message;

use App\AI\Stream\ThinkingFilter;
use App\Entity\Message;

/**
 * The thinking a model wrote into its answer (`<think>…</think>`) is for the
 * person who asked. In a chat several people write in, the others read the
 * answer without it, and so does everybody who opens a public link.
 */
final class PersonalThinking
{
    private function __construct()
    {
    }

    /**
     * @param int|null $readerId null for a public link, whose reader never gets it
     * @param bool     $together whether several people write in the chat; what somebody else than its owner asked counts always
     */
    public static function isFor(?int $readerId, Message $message, bool $together): bool
    {
        if (null === $readerId) {
            return false;
        }
        $person = Message::personOf($message);

        return $person === $readerId || (!$together && $person === $message->getUserId());
    }

    /** The text of a message as this reader gets it. What a person wrote themselves stays as it is. */
    public static function text(?int $readerId, Message $message, bool $together): string
    {
        return 'IN' === $message->getDirection() || self::isFor($readerId, $message, $together)
            ? $message->getText()
            : ThinkingFilter::strip($message->getText());
    }

    /**
     * A row of {@see MessageApiFormatter} as this reader gets it.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function row(?int $readerId, Message $message, bool $together, array $row): array
    {
        if ('IN' === $message->getDirection() || self::isFor($readerId, $message, $together)) {
            return $row;
        }
        $row['text'] = ThinkingFilter::strip((string) $row['text']);
        $row['thinking_seconds'] = null;
        if (\is_array($row['taskPlan']['cards'] ?? null)) {
            $row['taskPlan']['cards'] = array_map(
                static fn (mixed $card): mixed => \is_array($card) && \is_string($card['text'] ?? null)
                    ? ['text' => ThinkingFilter::strip($card['text'])] + $card
                    : $card,
                $row['taskPlan']['cards'],
            );
        }

        return $row;
    }
}
