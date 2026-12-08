<?php

declare(strict_types=1);

namespace App\Service\Project;

use App\Entity\Project;
use App\Repository\FileRepository;
use App\Service\Knowledge\KnowledgeContextFormatter;

/**
 * A chat in a project gets a short file whole, not in the pieces the search
 * found.
 *
 * The search returns the pieces of a file that fit the question, up to its
 * limit. In a project with many files, a table rarely arrives with every
 * piece, and two neighbouring pieces share rows. An answer that counts over
 * such a table misses rows or counts them twice and cannot know it. So a
 * file whose text fits comes whole, every row once, in place of its pieces.
 * A file that does not fit keeps its pieces, and each piece says that it is
 * one, so the answer does not count over it.
 */
final readonly class ProjectWholeFiles
{
    /** The longest text that still comes whole. About 700 rows of a guest list. */
    public const FILE_MAX_CHARS = 24_000;

    /** The room all whole files of one answer share. */
    public const TOTAL_MAX_CHARS = 48_000;

    /** Row key: this source is the whole text of its file. */
    public const WHOLE = KnowledgeContextFormatter::WHOLE_FILE;

    /** Row key: this source is one piece of a file that did not fit whole. */
    public const PART = KnowledgeContextFormatter::FILE_PART;

    public function __construct(private FileRepository $files)
    {
    }

    /**
     * @param array<int, array<string, mixed>> $passages the search's result rows
     *
     * @return list<array<string, mixed>> the rows a project chat answers from
     */
    public function complete(int $userId, ?string $groupKey, array $passages): array
    {
        $passages = array_values($passages);
        if (null === $groupKey || !Project::isGroupKey($groupKey)) {
            return $passages;
        }

        $best = [];
        foreach ($passages as $passage) {
            $fileId = self::fileOf($passage, $userId, $groupKey);
            if (null !== $fileId) {
                $best[$fileId] = max($best[$fileId] ?? 0.0, self::score($passage));
            }
        }
        if ([] === $best) {
            return $passages;
        }

        $texts = $this->texts($userId, $groupKey, array_keys($best));
        $whole = self::fitting($best, $texts);

        $out = [];
        $placed = [];
        foreach ($passages as $passage) {
            $fileId = self::fileOf($passage, $userId, $groupKey);
            if (null === $fileId || !isset($texts[$fileId])) {
                $out[] = $passage;
                continue;
            }
            if (!isset($whole[$fileId])) {
                $out[] = $passage + [self::PART => true];
                continue;
            }
            if (isset($placed[$fileId])) {
                continue;
            }
            $placed[$fileId] = true;
            $out[] = self::wholeRow(self::firstPiece($passages, $fileId, $userId, $groupKey), $whole[$fileId], $best[$fileId]);
        }

        return $out;
    }

    /**
     * The stored text of the person's own files in this project's folder.
     *
     * @param list<int> $fileIds
     *
     * @return array<int, string>
     */
    private function texts(int $userId, string $groupKey, array $fileIds): array
    {
        $texts = [];
        foreach ($this->files->findByUserAndIds($userId, $fileIds) as $file) {
            if ($file->getUserId() !== $userId || $file->getGroupKey() !== $groupKey) {
                continue;
            }
            $text = trim(str_replace(["\r\n", "\r"], "\n", $file->getFileText()));
            if ('' !== $text) {
                $texts[(int) $file->getId()] = $text;
            }
        }

        return $texts;
    }

    /**
     * The files that come whole: the best found first, until the room is used.
     *
     * @param array<int, float>  $best  best score per file
     * @param array<int, string> $texts
     *
     * @return array<int, string>
     */
    private static function fitting(array $best, array $texts): array
    {
        arsort($best);
        $room = self::TOTAL_MAX_CHARS;
        $whole = [];
        foreach (array_keys($best) as $fileId) {
            $length = isset($texts[$fileId]) ? mb_strlen($texts[$fileId]) : null;
            if (null === $length || $length > self::FILE_MAX_CHARS || $length > $room) {
                continue;
            }
            $whole[$fileId] = $texts[$fileId];
            $room -= $length;
        }

        return $whole;
    }

    /**
     * The file of a row that is the person's own and lies in this folder, or null.
     *
     * @param array<string, mixed> $passage
     */
    private static function fileOf(array $passage, int $userId, string $groupKey): ?int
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

    /**
     * The file's found piece that starts earliest, so the source row opens at the start.
     *
     * @param list<array<string, mixed>> $passages
     *
     * @return array<string, mixed>
     */
    private static function firstPiece(array $passages, int $fileId, int $userId, string $groupKey): array
    {
        $first = [];
        foreach ($passages as $passage) {
            if (self::fileOf($passage, $userId, $groupKey) !== $fileId) {
                continue;
            }
            if ([] === $first || (int) ($passage['start_line'] ?? 0) < (int) ($first['start_line'] ?? 0)) {
                $first = $passage;
            }
        }

        return $first;
    }

    /**
     * @param array<string, mixed> $piece
     *
     * @return array<string, mixed>
     */
    private static function wholeRow(array $piece, string $text, float $score): array
    {
        return [
            'chunk_text' => $text,
            'score' => $score,
            'distance' => $score,
            'start_line' => 0,
            'end_line' => 0,
            self::WHOLE => true,
        ] + $piece;
    }

    /** @param array<string, mixed> $passage */
    private static function score(array $passage): float
    {
        $score = $passage['score'] ?? null;

        return is_numeric($score) ? (float) $score : 0.0;
    }
}
