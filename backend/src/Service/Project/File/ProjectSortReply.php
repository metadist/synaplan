<?php

declare(strict_types=1);

namespace App\Service\Project\File;

/**
 * The sort model's answer `{group, summary}` after the clean-up of `03`
 * §20.4: the group is one line of one to three words and at most 64
 * characters, the "Read:" line one line of at most 300. An answer that is
 * not that JSON object leaves both empty. Nothing of the model's text
 * reaches the row without passing through here.
 */
final readonly class ProjectSortReply
{
    public const MAX_WORDS = 3;
    public const SUMMARY_MAX = 300;

    /**
     * @param string|null $raw  the model's answer as it came, kept only for the G27 recordings
     * @param float|null  $cost what the call was charged, when the price is known
     */
    private function __construct(
        public ?string $group,
        public ?string $summary,
        public ?string $raw = null,
        public ?float $cost = null,
    ) {
    }

    public static function none(?string $raw = null, ?float $cost = null): self
    {
        return new self(null, null, $raw, $cost);
    }

    /**
     * @param list<string> $groups the project's groups; a name that matches
     *                             one of them case-insensitively takes its spelling
     */
    public static function parse(string $raw, array $groups, ?float $cost = null): self
    {
        $data = self::decode($raw);
        if (null === $data) {
            return self::none($raw, $cost);
        }

        return new self(
            self::group($data['group'] ?? null, $groups),
            self::summary($data['summary'] ?? null),
            $raw,
            $cost,
        );
    }

    /**
     * The answer for a drop of files, `{files: [{n, group, summary}]}`: one
     * reply per file in order. A file the answer leaves out, names twice or
     * numbers out of range keeps an empty group. Two spellings of one name
     * in the same answer become the first one.
     *
     * @param list<string> $groups
     *
     * @return list<self>
     */
    public static function parseMany(string $raw, int $count, array $groups, ?float $cost = null): array
    {
        $share = null !== $cost && $count > 0 ? $cost / $count : null;
        $replies = array_fill(0, $count, self::none(null, $share));
        if ($count > 0) {
            $replies[0] = self::none($raw, $share);
        }
        $data = self::decode($raw, 6);
        $entries = \is_array($data['files'] ?? null) ? $data['files'] : [];
        $seen = [];
        foreach ($entries as $entry) {
            $n = \is_array($entry) && \is_int($entry['n'] ?? null) ? $entry['n'] : 0;
            if ($n < 1 || $n > $count || isset($seen[$n])) {
                continue;
            }
            $seen[$n] = true;
            $group = self::group($entry['group'] ?? null, $groups);
            if (null !== $group && !\in_array($group, $groups, true)) {
                $groups[] = $group;
            }
            $replies[$n - 1] = new self($group, self::summary($entry['summary'] ?? null), 1 === $n ? $raw : null, $share);
        }

        return $replies;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function decode(string $raw, int $depth = 4): ?array
    {
        $text = trim($raw);
        if (1 === preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $text, $m)) {
            $text = $m[1];
        }
        if (!str_starts_with($text, '{')) {
            return null;
        }
        try {
            $data = json_decode($text, true, $depth, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return \is_array($data) && !array_is_list($data) ? $data : null;
    }

    /**
     * @param list<string> $groups
     */
    private static function group(mixed $raw, array $groups): ?string
    {
        if (!\is_string($raw)) {
            return null;
        }
        $name = ProjectGroupName::clean(trim($raw, " \t\"'`.,:;!?"));
        if (null === $name || \count(explode(' ', $name)) > self::MAX_WORDS) {
            return null;
        }
        foreach ($groups as $existing) {
            if (0 === strcasecmp(mb_strtolower($existing), mb_strtolower($name))) {
                return $existing;
            }
        }

        return $name;
    }

    private static function summary(mixed $raw): ?string
    {
        if (!\is_string($raw)) {
            return null;
        }
        $line = trim((string) preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $raw));
        if ('' === $line) {
            return null;
        }

        return mb_strlen($line) > self::SUMMARY_MAX ? rtrim(mb_substr($line, 0, self::SUMMARY_MAX - 1)).'…' : $line;
    }
}
