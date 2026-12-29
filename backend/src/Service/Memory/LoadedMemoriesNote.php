<?php

declare(strict_types=1);

namespace App\Service\Memory;

/**
 * What a reply notes about the memories its turn had in the prompt
 * ({@see \App\Entity\MessageMeta::KEY_MEMORIES_LOADED}): each memory's id
 * and the time of its last change as the turn read it, `id:time`, comma
 * separated. A memory whose time the turn did not know is noted by its id
 * alone.
 *
 * The time tells a memory that was changed after the turn read it from one
 * that still says what the reply was written from (#3527).
 */
final class LoadedMemoriesNote
{
    private const READ_AT = ':';

    /**
     * @param array<array-key, mixed> $loaded the memories of the turn, as the reply metadata holds them
     */
    public static function write(array $loaded): string
    {
        $read = [];
        foreach ($loaded as $memory) {
            if (!is_array($memory) || !is_numeric($memory['id'] ?? null) || (int) $memory['id'] <= 0) {
                continue;
            }
            $changedAt = is_numeric($memory['updated'] ?? null) ? (int) $memory['updated'] : 0;
            $read[] = $changedAt > 0 ? (int) $memory['id'].self::READ_AT.$changedAt : (string) (int) $memory['id'];
        }

        return implode(',', $read);
    }

    /**
     * @return array<int, int|null> memory id → the time of its last change as the turn read it, null where it is not noted
     */
    public static function read(string $note): array
    {
        $read = [];
        foreach (explode(',', $note) as $entry) {
            [$id, $changedAt] = [...explode(self::READ_AT, trim($entry), 2), ''];
            if (ctype_digit($id) && (int) $id > 0) {
                $read[(int) $id] = ctype_digit($changedAt) ? (int) $changedAt : null;
            }
        }

        return $read;
    }
}
