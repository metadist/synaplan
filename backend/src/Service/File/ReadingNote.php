<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * The honest lines an extraction writes into the text it returns: a slide
 * that is only a picture, a document that could be read only in part, and
 * formulas that could not be calculated.
 * They travel inside the text, so the chat model, search and every other
 * reader see them with no extra plumbing. They never count as content.
 */
final class ReadingNote
{
    public const PICTURE_ONLY_SLIDE = '_(Picture only: this slide has no readable text.)_';

    public const UNIT_PAGE = 'page';

    public const UNIT_SLIDE = 'slide';

    private const PREFIX = '[Reading note: ';

    /**
     * @param int|null $total  pages or slides in the document, when known
     * @param int|null $unread how many of them gave no text
     */
    public static function partial(?int $total, ?int $unread, string $unit = self::UNIT_PAGE): string
    {
        if (null === $total || null === $unread || $unread < 1 || $total <= $unread) {
            return self::PREFIX.'only part of this document could be read. '
                .'The rest seems to be pictures or scans, and its content is missing from the text below.]';
        }

        $rest = 1 === $unread
            ? 'The other one is a picture or a scan, and its content is missing from the text below.]'
            : sprintf('The other %d are pictures or scans, and their content is missing from the text below.]', $unread);

        return self::PREFIX.sprintf('only %d of %d %ss of this document could be read. ', $total - $unread, $total, $unit).$rest;
    }

    /** The file was read as a whole, only the results of its formulas are not certain. */
    public static function formulasNotCalculated(): string
    {
        return self::PREFIX.'the formulas of this file could not be calculated. They stand with the result stored in the file, which can be wrong, '
            .'or without one. Totals over them can be wrong too.]';
    }

    public static function isUncalculated(string $text): bool
    {
        return self::formulasNotCalculated() === self::of($text);
    }

    public static function isPartial(string $text): bool
    {
        return !\in_array(self::of($text), [null, self::formulasNotCalculated()], true);
    }

    /**
     * The note at the top of a text, or null. A text that was cut or
     * condensed after extraction may have lost it; the caller can put it back.
     */
    public static function of(string $text): ?string
    {
        return 1 === preg_match('/^'.preg_quote(self::PREFIX, '/').'[^\n]*\]\s*$/m', $text, $match) ? trim($match[0]) : null;
    }

    /**
     * `$fitted` with the note `$original` carried on top, when fitting lost it.
     */
    public static function carriedOver(string $original, string $fitted): string
    {
        $note = self::of($original);

        return null === $note || null !== self::of($fitted) ? $fitted : $note."\n\n".$fitted;
    }

    /**
     * The text with every reading note taken out, for measuring how much the
     * document itself says.
     */
    public static function withoutNotes(string $text): string
    {
        $text = str_replace(self::PICTURE_ONLY_SLIDE, '', $text);

        return (string) preg_replace('/^'.preg_quote(self::PREFIX, '/').'[^\n]*\]\s*$/m', '', $text);
    }
}
