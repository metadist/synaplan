<?php

declare(strict_types=1);

namespace App\Service\Usage;

use App\Entity\Message;

/**
 * The extra usage rows of an answer: what the turn spent besides its chat
 * call. The stream writes the turn's own list under one key. A writer in
 * another process (a run, a picture it started) writes its row under a key
 * of its own, so neither can drop the other's row when both write at once.
 */
final class TurnUsageRows
{
    public const KEY = 'ai_usage_extra';
    private const OWNED = self::KEY.':';
    private const MAX_KEY = 64;

    /** The meta key of one owner's row, such as "run:<id>" or "job:<key>". */
    public static function key(string $owner): string
    {
        $key = self::OWNED.$owner;

        return \strlen($key) <= self::MAX_KEY ? $key : self::OWNED.md5($owner);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function put(Message $message, string $owner, array $row): void
    {
        $message->setMeta(self::key($owner), (string) json_encode($row));
    }

    public static function has(Message $message, string $owner): bool
    {
        return null !== $message->getMeta(self::key($owner));
    }

    /**
     * The turn's list and every owned row, in that order.
     *
     * @return list<array<string, mixed>>
     */
    public static function all(Message $message): array
    {
        $rows = self::decode($message->getMeta(self::KEY), true);
        foreach ($message->getMetadata() as $meta) {
            if (str_starts_with($meta->getMetaKey(), self::OWNED)) {
                $rows = [...$rows, ...self::decode($meta->getMetaValue(), false)];
            }
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function decode(?string $stored, bool $list): array
    {
        $decoded = null === $stored || '' === $stored ? null : json_decode($stored, true);
        if (!\is_array($decoded)) {
            return [];
        }
        if (!$list) {
            return [$decoded];
        }

        return array_values(array_filter($decoded, static fn (mixed $row): bool => \is_array($row)));
    }
}
