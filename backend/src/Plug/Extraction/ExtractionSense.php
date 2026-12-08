<?php

declare(strict_types=1);

namespace App\Plug\Extraction;

use App\Service\File\ReadingNote;

/**
 * Does an extracted text say what the document says? Length and entropy
 * cannot tell: forty footers are long and varied, and so are forty slide
 * headings with nothing under them. This looks at what a reader would look
 * at: how many letters and digits there are, on how many of the pages or
 * slides, and whether they are characters at all.
 */
final readonly class ExtractionSense
{
    /** Letters and digits a page or slide needs before it counts as read. */
    public const MIN_UNIT_SUBSTANCE = 40;

    /** A numbered line on fewer pages than this is not taken for a header or footer. */
    private const MIN_FURNITURE_REPEATS = 3;

    /** Below this a whole document says next to nothing. */
    public const MIN_DOCUMENT_SUBSTANCE = 20;

    /** A document this large with next to no text holds pictures, not a short note. */
    public const HEAVY_SOURCE_BYTES = 100 * 1024;

    /** More than this share of pages or slides without text makes the read thin. */
    private const THIN_UNIT_SHARE = 0.5;

    /** A text made of this share of undecodable glyphs cannot be read. */
    private const JUNK_SHARE = 0.2;

    private const MIN_JUNK_CHARACTERS = 20;

    /**
     * @param list<string>|null $units       the text of each page or slide when the caller knows it
     * @param int|null          $sourceBytes size of the file the text came from
     */
    public function assess(string $text, ?array $units = null, ?int $sourceBytes = null): SenseVerdict
    {
        $text = ReadingNote::withoutNotes($text);
        $substance = self::substance($text);
        $units ??= self::unitsIn($text);
        if (0 === $substance) {
            // Forty slide headings with nothing under them are no text, but
            // they are a count: the chain remembers that forty slides exist.
            return SenseVerdict::empty(null !== $units && \count($units) >= 2 ? \count($units) : null);
        }
        if (self::isUnreadable($text)) {
            return SenseVerdict::unreadable($substance);
        }

        if (null === $units || \count($units) < 2) {
            $thin = $substance < self::MIN_DOCUMENT_SUBSTANCE
                && null !== $sourceBytes
                && $sourceBytes >= self::HEAVY_SOURCE_BYTES;

            return $thin ? SenseVerdict::thin($substance) : SenseVerdict::ok($substance);
        }

        $unread = 0;
        foreach ($units as $unit) {
            if (!self::isRead($unit)) {
                ++$unread;
            }
        }

        return $unread / \count($units) > self::THIN_UNIT_SHARE
            ? SenseVerdict::thin($substance, \count($units), $unread)
            : SenseVerdict::ok($substance, \count($units), $unread);
    }

    /**
     * A page or slide counts as read when it holds enough letters and
     * digits, and they are characters a person can read.
     */
    public static function isRead(string $unit): bool
    {
        $unit = ReadingNote::withoutNotes($unit);

        return self::substance($unit) >= self::MIN_UNIT_SUBSTANCE && !self::isUnreadable($unit);
    }

    /**
     * Letters and digits in the text. The `## Slide 3 — Untitled` and
     * `## Page 3` headings a reader adds are scaffolding, not content.
     */
    public static function substance(string $text): int
    {
        $text = (string) preg_replace_callback(
            '/^#{1,6}\s+(?:Slide|Page)\s+\d+(?:\s+—\s+(.*))?$/mu',
            static fn (array $match): string => 'Untitled' === trim($match[1] ?? '') ? '' : ($match[1] ?? ''),
            $text,
        );

        return (int) preg_match_all('/[\p{L}\p{N}]/u', $text);
    }

    /**
     * Letters and digits of the text, with the lines that only repeat
     * counted once.
     *
     * A line that comes back word for word is one line. A header or footer
     * also carries the page number, so `Page 3 of 40` and `Page 4 of 40`
     * are one line too: lines that differ only in a page counter count once
     * when they come back on at least half of the pages. Every other figure
     * is data and stays. Two table rows that differ in their numbers are
     * two rows.
     *
     * @param int $units pages or slides the document is known to have
     */
    public static function distinctSubstance(string $text, int $units): int
    {
        $lines = [];
        $numbered = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $key = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $line)));
            if ('' === $key || isset($lines[$key])) {
                continue;
            }
            $lines[$key] = $line;
            $furniture = self::withoutPageCounter($key, $units);
            if (null !== $furniture) {
                $numbered[$furniture][] = $key;
            }
        }

        $onMostPages = max(self::MIN_FURNITURE_REPEATS, (int) ceil($units / 2));
        foreach ($numbered as $keys) {
            if (\count($keys) >= $onMostPages) {
                foreach (\array_slice($keys, 1) as $key) {
                    unset($lines[$key]);
                }
            }
        }

        return self::substance(implode("\n", $lines));
    }

    /**
     * The line with its page counter (`12`, `12/40`, `12 of 40`) replaced,
     * or null when it is not a numbered header or footer. Such a line has
     * words, one number that can be a page of this document, and no other
     * figure. A counter with a total names this document's page count:
     * `1/100` in a 40-page document is a ratio. `Revenue 2024: 100`,
     * `Margin 12 %`, `€ 30` and `Product 1 EUR 1001` are data.
     */
    private static function withoutPageCounter(string $line, int $units): ?string
    {
        $counter = '/(?<![\d.,€$£])(?<![€$£]\s)(\d{1,4})(?:(?:\s*\/\s*|\s+(?:of|von|de|sur)\s+)(\d{1,4}))?'
            .'(?!\d)(?![.,]\d)(?!\s*(?:[%‰€$£]|(?:eur|usd|gbp|chf)\b))/u';
        if (1 !== preg_match($counter, $line, $found) || (int) $found[1] > $units) {
            return null;
        }
        if ('' !== ($found[2] ?? '') && (int) $found[2] !== $units) {
            return null;
        }

        $rest = (string) preg_replace($counter, '#', $line, 1);
        if (1 === preg_match('/\d/', $rest) || 1 !== preg_match('/\p{L}/u', $rest)) {
            return null;
        }

        return $rest;
    }

    /**
     * The text cut at the slide or page headings a reader wrote, when there
     * are at least two of them.
     *
     * @return list<string>|null
     */
    private static function unitsIn(string $text): ?array
    {
        $pieces = preg_split('/^(?=##\s+(?:Slide|Page)\s+\d+\b)/mu', $text);
        if (false === $pieces) {
            return null;
        }

        $units = array_values(array_filter(
            $pieces,
            static fn (string $piece): bool => 1 === preg_match('/^##\s+(?:Slide|Page)\s+\d+\b/u', $piece),
        ));

        return \count($units) >= 2 ? $units : null;
    }

    /**
     * A PDF whose fonts carry no character map comes out as replacement
     * marks, private-use glyphs or `(cid:12)` codes. That is text nobody can
     * read, however much of it there is.
     */
    public static function isUnreadable(string $text): bool
    {
        $visible = (int) preg_match_all('/\S/u', $text);
        if (0 === $visible) {
            return false;
        }

        $junk = (int) preg_match_all('/[\x{FFFD}\p{Co}\p{Cn}]/u', $text);
        if (preg_match_all('/\(cid:\d+\)/', $text, $codes) > 0) {
            $junk += (int) array_sum(array_map(strlen(...), $codes[0]));
        }

        return $junk >= self::MIN_JUNK_CHARACTERS && $junk / $visible >= self::JUNK_SHARE;
    }
}
