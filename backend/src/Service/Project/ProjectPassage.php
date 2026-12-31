<?php

declare(strict_types=1);

namespace App\Service\Project;

/**
 * One row the knowledge search returned, as a project chat reads it.
 */
final class ProjectPassage
{
    /**
     * The file of a row that lies in this project's folder, in one of the
     * accounts the folder was searched in, or null. Any other row is left
     * alone: the project only speaks for its own files.
     *
     * @param non-empty-list<int>  $accounts
     * @param array<string, mixed> $passage
     */
    public static function fileOf(array $passage, array $accounts, string $groupKey): ?int
    {
        $fileId = $passage['file_id'] ?? null;
        if (!is_numeric($fileId) || (int) $fileId < 1) {
            return null;
        }
        if (($passage['group_key'] ?? null) !== $groupKey || !\in_array((int) ($passage['owner_id'] ?? $accounts[0]), $accounts, true)) {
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
     * The best score of each file of this folder, the best file first.
     *
     * @param non-empty-list<int>              $accounts
     * @param array<int, array<string, mixed>> $passages
     *
     * @return array<int, float>
     */
    public static function bestByFile(array $passages, array $accounts, string $groupKey): array
    {
        $best = [];
        foreach ($passages as $passage) {
            $fileId = self::fileOf($passage, $accounts, $groupKey);
            if (null !== $fileId) {
                $best[$fileId] = max($best[$fileId] ?? 0.0, self::score($passage));
            }
        }
        arsort($best);

        return $best;
    }
}
