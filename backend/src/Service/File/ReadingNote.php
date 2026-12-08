<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * The honest lines an extraction writes into the text it returns: a slide
 * that is only a picture, and a document that could be read only in part.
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
        if (null === $total || null === $unread || $unread < 1 || $total < $unread) {
            return self::PREFIX.'very little text could be read from this document. '
                .'It seems to consist of pictures or scans, and their content is missing from the text below.]';
        }

        $rest = 1 === $unread
            ? 'The other one is a picture or a scan, and its content is missing from the text below.]'
            : sprintf('The other %d are pictures or scans, and their content is missing from the text below.]', $unread);

        return self::PREFIX.sprintf('only %d of %d %ss of this document could be read. ', $total - $unread, $total, $unit).$rest;
    }

    public static function isPartial(string $text): bool
    {
        return null !== self::of($text);
    }

    /**
     * The partial-read note a text carries, or null. A text that was cut or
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

        return null === $note || self::isPartial($fitted) ? $fitted : $note."\n\n".$fitted;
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
