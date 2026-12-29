<?php

declare(strict_types=1);

namespace App\Service\Knowledge;

/**
 * The `[Memory:ID]` and `[Message:ID]` citations an answer carries.
 *
 * A citation belongs to the answer it was written in. Quoted as older
 * context it is only an id the model can copy, and the memory behind it
 * may be changed or gone by then (#3527).
 */
final class CitationTags
{
    /** `[Memory:42]`, also with the dots a model adds when it cuts a long id, and with a blank before the bracket closes. */
    public const MEMORY = '/\[Memory\s*:\s*(\d+)\.{0,3}\s*\]/i';

    /** From this length on cited digits may be the start of an id: models cut long ids short. */
    public const PREFIX_MIN_DIGITS = 10;

    private const MEMORY_WITH_GAP = '/[ \t]*\[Memory\s*:\s*(\d+)\.{0,3}\s*\]/i';

    private const ANY_WITH_GAP = '/[ \t]*\[(?:Memory|Message)\s*:\s*\d+\.{0,3}\s*\]/i';

    /**
     * Older text as it is quoted into a prompt: without its citations, and
     * without the blank that stood before each.
     */
    public static function strip(string $text): string
    {
        if (false === stripos($text, '[me')) {
            return $text;
        }

        $stripped = preg_replace(self::ANY_WITH_GAP, '', $text);

        return is_string($stripped) ? $stripped : $text;
    }

    /**
     * The memory ids a text cites, each once, as the digits it wrote.
     *
     * @return list<string>
     */
    public static function memoryIds(string $text): array
    {
        if (false === stripos($text, '[memory') || false === preg_match_all(self::MEMORY, $text, $matches)) {
            return [];
        }

        return array_values(array_unique($matches[1]));
    }

    /**
     * Whether the digits a text cited can mean one of these memories: an id
     * as it is, or the start of one the model cut short. Two ids that start
     * alike both match, so a cut citation says that such a memory may exist,
     * never which one was meant.
     *
     * @param list<string> $ids
     */
    public static function canMean(string $cited, array $ids): bool
    {
        $cited = ltrim($cited, '0');
        if (in_array($cited, $ids, true)) {
            return true;
        }
        if (strlen($cited) < self::PREFIX_MIN_DIGITS) {
            return false;
        }

        foreach ($ids as $id) {
            if (str_starts_with($id, $cited)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The text without the citations of these memories. Any other citation
     * stays as it is.
     *
     * @param list<string> $ids as {@see memoryIds()} returned them
     */
    public static function withoutMemories(string $text, array $ids): string
    {
        if ([] === $ids) {
            return $text;
        }

        $kept = preg_replace_callback(
            self::MEMORY_WITH_GAP,
            static fn (array $match): string => in_array($match[1], $ids, true) ? '' : $match[0],
            $text,
        );

        return is_string($kept) ? $kept : $text;
    }
}
