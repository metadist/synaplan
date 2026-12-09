<?php

declare(strict_types=1);

namespace App\Service\Project;

/**
 * One row the knowledge search returned, as a project chat reads it.
 */
final class ProjectPassage
{
    /**
     * The file of a row that is the person's own and lies in this project's
     * folder, or null. A shared row and a row of another folder are left
     * alone: the project only speaks for its own files.
     *
     * @param array<string, mixed> $passage
     */
    public static function fileOf(array $passage, int $userId, string $groupKey): ?int
    {
        $fileId = $passage['file_id'] ?? null;
        if (!is_numeric($fileId) || (int) $fileId < 1 || !empty($passage['shared'])) {
            return null;
        }
        if (($passage['group_key'] ?? null) !== $groupKey || (int) ($passage['owner_id'] ?? $userId) !== $userId) {
            return null;
        }

        return (int) $fileId;
    }

    /** @param array<string, mixed> $passage */
    public static function score(array $passage): float
    {
        $score = $passage['score'] ?? null;

        return is_numeric($score) ? (float) $score : 0.0;
    }

    /**
     * The best score of each of the person's files in this folder, the best file first.
     *
     * @param array<int, array<string, mixed>> $passages
     *
     * @return array<int, float>
     */
    public static function bestByFile(array $passages, int $userId, string $groupKey): array
    {
        $best = [];
        foreach ($passages as $passage) {
            $fileId = self::fileOf($passage, $userId, $groupKey);
            if (null !== $fileId) {
                $best[$fileId] = max($best[$fileId] ?? 0.0, self::score($passage));
            }
        }
        arsort($best);

        return $best;
    }
}
