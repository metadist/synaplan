<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Service\Project\ProjectException;

/**
 * A group name of a project file: one line, at most 64 characters, no
 * control characters (`03` §20.4). The same rule holds for a name a person
 * types and, later, for a name the sorter proposes.
 */
final class ProjectGroupName
{
    public const MAX_LENGTH = 64;

    /**
     * The cleaned name, or null when nothing usable is left.
     */
    public static function clean(string $raw): ?string
    {
        if (1 === preg_match('/[\r\n]/', $raw)) {
            return null;
        }
        $name = (string) preg_replace('/[\p{Cc}\p{Cf}]+/u', '', $raw);
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ('' === $name || mb_strlen($name) > self::MAX_LENGTH) {
            return null;
        }

        return $name;
    }

    /**
     * For a name a person sent: the cleaned name, or 422 with the rule.
     */
    public static function require(mixed $raw, string $field): string
    {
        $name = \is_string($raw) ? self::clean($raw) : null;
        if (null === $name) {
            throw ProjectException::invalid($field.' must be one line of 1 to '.self::MAX_LENGTH.' characters');
        }

        return $name;
    }
}
