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
     * Letters and digits on the lines that differ from each other. A footer
     * repeated on every page is one line, whatever page number it carries.
     */
    public static function distinctSubstance(string $text): int
    {
        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $key = mb_strtolower(trim((string) preg_replace('/[\p{N}\s]+/u', ' ', $line)));
            $lines[$key] ??= $line;
        }

        return self::substance(implode("\n", $lines));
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
