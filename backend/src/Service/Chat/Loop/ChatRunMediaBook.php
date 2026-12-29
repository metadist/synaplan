<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Service\Media\MediaJob;

/**
 * The list of pictures, films and speech a run started ({@see ChatRunState::$media}):
 * how the model names one (`m1`, `m2`, …), which have not ended, and which
 * the model was not told about yet.
 */
final class ChatRunMediaBook
{
    public const KINDS = [MediaJob::TYPE_IMAGE, MediaJob::TYPE_VIDEO, MediaJob::TYPE_AUDIO];

    private const LABEL_CHARS = 80;
    private const ERROR_CHARS = 300;
    private const JOB_KEY = '/^[A-Za-z0-9_-]{1,64}$/';

    /** The name the model uses for the entry at this index. */
    public static function name(int $index): string
    {
        return 'm'.($index + 1);
    }

    /** The index a name such as "m2" stands for, or null. */
    public static function index(ChatRunState $state, mixed $name): ?int
    {
        $raw = \is_string($name) || \is_int($name) ? strtolower(trim((string) $name)) : '';
        if (1 !== preg_match('/^m?(\d+)$/', $raw, $match)) {
            return null;
        }
        $index = (int) $match[1] - 1;

        return isset($state->media[$index]) ? $index : null;
    }

    /** Whether the entry has ended: with a file, or with the reason it has none. */
    public static function ended(array $entry): bool
    {
        return isset($entry['file']) || isset($entry['error']);
    }

    /** @return list<int> the indexes of entries that have not ended */
    public static function open(ChatRunState $state): array
    {
        return array_keys(array_filter($state->media, static fn (array $entry): bool => !self::ended($entry)));
    }

    /** @return list<int> the indexes of entries the model has not been told the end of */
    public static function untold(ChatRunState $state): array
    {
        return array_keys(array_filter($state->media, static fn (array $entry): bool => true !== ($entry['told'] ?? false)));
    }

    /** Whether at least one entry ended with a file, which then shows under the answer. */
    public static function hasFile(ChatRunState $state): bool
    {
        return array_any($state->media, static fn (array $entry): bool => isset($entry['file']));
    }

    /** Whether the run made media and every entry ended with its file. */
    public static function allMade(ChatRunState $state): bool
    {
        return [] !== $state->media && array_all($state->media, static fn (array $entry): bool => isset($entry['file']));
    }

    public static function label(string $text): string
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($line) > self::LABEL_CHARS ? rtrim(mb_substr($line, 0, self::LABEL_CHARS - 1)).'…' : $line;
    }

    public static function error(string $text): string
    {
        $text = trim($text);

        return '' === $text ? 'It could not be made.' : mb_substr($text, 0, self::ERROR_CHARS);
    }

    /**
     * @return list<array{job: string, kind: string, label: string, file?: int, error?: string, told?: bool}>
     */
    public static function decode(mixed $raw): array
    {
        $out = [];
        foreach (\is_array($raw) ? $raw : [] as $entry) {
            if (!\is_array($entry) || !\is_string($entry['job'] ?? null) || 1 !== preg_match(self::JOB_KEY, $entry['job'])
                || !\in_array($entry['kind'] ?? null, self::KINDS, true)) {
                continue;
            }
            $row = ['job' => $entry['job'], 'kind' => $entry['kind'], 'label' => self::label(\is_string($entry['label'] ?? null) ? $entry['label'] : '')];
            if (\is_int($entry['file'] ?? null) && $entry['file'] > 0) {
                $row['file'] = $entry['file'];
            } elseif (\is_string($entry['error'] ?? null)) {
                $row['error'] = self::error($entry['error']);
            }
            if (true === ($entry['told'] ?? false)) {
                $row['told'] = true;
            }
            $out[] = $row;
        }

        return $out;
    }
}
