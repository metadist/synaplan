<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

/**
 * The text of a calendar file, checked before anything is parsed (Gate
 * G35). The file comes from outside: its size, its number of events, of
 * lines and of nested parts are counted on the raw text, with folded lines
 * joined first, so no way of writing a line gets past the count.
 *
 * What is counted is what the parser gets: the lines go out unfolded, one
 * line end each, and none of them starts with a space or a tab, so the
 * parser has nothing left to join.
 */
final class CalendarFileText
{
    public const MAX_BYTES = 1_048_576;

    /** A line this long is a picture or a text nobody reads to its end. */
    private const LINE_BYTES = 32_768;
    private const MAX_LINES = 60_000;
    private const MAX_DEPTH = 8;

    /** Alarms and time zones beside the events. */
    private const PARTS_PER_EVENT = 12;
    private const PARTS_BASE = 400;

    private function __construct()
    {
    }

    /**
     * @throws CalendarFileRefused
     */
    public static function check(string $text, int $maxEvents): string
    {
        if (\strlen($text) > self::MAX_BYTES) {
            throw new CalendarFileRefused(CalendarFileRefusal::TooMany, 'the file is larger than '.self::MAX_BYTES.' bytes');
        }
        // Joined before the letters are looked at: a fold may part the bytes of one letter.
        $text = self::unfolded(self::utf8Marked($text));
        $text = mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'Windows-1252');

        $lines = explode("\n", $text, self::MAX_LINES + 1);
        if (\count($lines) > self::MAX_LINES) {
            throw new CalendarFileRefused(CalendarFileRefusal::TooMany, 'the file has too many lines');
        }

        return implode("\r\n", self::counted($lines, $maxEvents))."\r\n";
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private static function counted(array $lines, int $maxEvents): array
    {
        $kept = [];
        $events = $parts = $depth = 0;
        foreach ($lines as $line) {
            $head = strtoupper(substr($line, 0, 12));
            if (str_starts_with($head, 'BEGIN:')) {
                ++$parts;
                if (++$depth > self::MAX_DEPTH) {
                    throw new CalendarFileRefused(CalendarFileRefusal::Unreadable, 'the file is nested too deep');
                }
                $events += 'BEGIN:VEVENT' === $head ? 1 : 0;
                if ($events > $maxEvents || $parts > self::PARTS_BASE + self::PARTS_PER_EVENT * $maxEvents) {
                    throw new CalendarFileRefused(CalendarFileRefusal::TooMany, 'the file has more than '.$maxEvents.' events');
                }
            } elseif (str_starts_with($head, 'END:')) {
                $depth = max(0, $depth - 1);
            }
            if (\strlen($line) > self::LINE_BYTES) {
                if (1 !== preg_match('/^(ATTACH|DESCRIPTION|COMMENT|IMAGE|STYLED-DESCRIPTION|X-[A-Z0-9-]+)[;:]/i', $line)) {
                    throw new CalendarFileRefused(CalendarFileRefusal::Unreadable, 'a line of the file is too long');
                }
                continue;
            }
            $kept[] = $line;
        }

        return $kept;
    }

    /**
     * The text with every folded line joined, its lines parted by one line
     * feed. A line end is written in three ways and all of them count; empty
     * lines say nothing and go first, or a continuation behind one would
     * stay a line of its own here and be joined by the parser later.
     */
    private static function unfolded(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = trim((string) preg_replace('/\n{2,}/', "\n", $text), "\n");

        return str_replace(["\n ", "\n\t"], '', $text);
    }

    /** A file that says it is UTF-16 is read as that; the mark at the start goes either way. */
    private static function utf8Marked(string $text): string
    {
        return match (true) {
            str_starts_with($text, "\xEF\xBB\xBF") => substr($text, 3),
            str_starts_with($text, "\xFF\xFE") => mb_convert_encoding(substr($text, 2), 'UTF-8', 'UTF-16LE'),
            str_starts_with($text, "\xFE\xFF") => mb_convert_encoding(substr($text, 2), 'UTF-8', 'UTF-16BE'),
            default => $text,
        };
    }
}
