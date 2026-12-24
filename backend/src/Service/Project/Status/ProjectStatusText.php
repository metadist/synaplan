<?php

declare(strict_types=1);

namespace App\Service\Project\Status;

/**
 * Turns what the model wrote into the status that is stored. The model
 * names an item by its number in the list it was given and a time as a
 * marker; the stored text holds the item's uuid and the time as the page
 * can show it:
 *
 *   [[item:{uuid}|words]]   words that name an item
 *   [[since:2026-11-22]]    a day something has been waiting since
 *   [[on:2026-11-30]]       a day
 *   [[on:2026-11-30T09:00:00Z]]  a moment, in UTC
 *
 * A number that is not in the list becomes its plain words, so the status
 * never links to an item the model made up. A marker that cannot be read
 * leaves no status at all: half a sentence is worse than the old text.
 */
final class ProjectStatusText
{
    /** Two or three sentences fit well below this. */
    public const MAX_CHARS = 700;

    /** Stands for a marker while the rest of the text is checked; control characters are gone by then. */
    private const PLACE = "\x01";

    private const MARKER = '/\[\[(.*?)\]\]/su';
    private const DAY = '/^\d{4}-\d{2}-\d{2}$/';
    private const MOMENT = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?$/';

    /** A day the model copied from a line as it stands there, instead of writing a marker: "Mon 2026-12-21 10:00". */
    private const BARE_DAY = '/(?<![\d-])(?:(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun)\s+)?(\d{4}-\d{2}-\d{2})(?:(?:T| | at )(\d{2}:\d{2})(?!\d))?(?![\d-])/';

    /**
     * Words that stand twice when the model writes one before a day: the
     * page's own words for a day bring them along ("am Freitag", "on
     * Friday"). "avant" and "para" stay, they go in front of "le" and "el".
     */
    private const BEFORE_A_DAY = [
        'en' => 'on|at|by|for|by on|for on',
        'de' => 'am|um|für|zum|bis|bis am|bis zum',
        'fr' => 'le|à|au',
        'es' => 'el|al|a|antes del',
    ];

    private function __construct()
    {
    }

    /**
     * The stored status, led by the language it is written in. The page
     * puts the time words into that language, not into the reader's: a
     * sentence in one language with the days in another reads as broken.
     */
    public static function inLanguage(string $text, string $locale): string
    {
        $words = self::BEFORE_A_DAY[$locale] ?? null;
        if (null !== $words) {
            $text = (string) preg_replace('/(?<![\p{L}\p{N}])(?:'.$words.')\s+(?=\[\[on:)/iu', '', $text);
        }

        return 1 === preg_match('/^[a-z]{2}$/', $locale) ? '[[lang:'.$locale.']]'.$text : $text;
    }

    /** The language a stored status names in front of its text, or null when it names none. */
    public static function languageOf(?string $stored): ?string
    {
        return 1 === preg_match('/^\[\[lang:([a-z]{2})\]\]/', $stored ?? '', $match) ? $match[1] : null;
    }

    /**
     * Whether a reader of this language finds the status in another one. A
     * status that names no language is taken as it is.
     */
    public static function isForeignTo(?string $stored, ?string $language): bool
    {
        $written = self::languageOf($stored);

        return null !== $language && null !== $written && $written !== $language;
    }

    /**
     * @param array<int, string> $uuids the items the model was given: number => uuid
     * @param \DateTimeZone      $zone  the zone the model was given times in
     */
    public static function stored(string $written, array $uuids, \DateTimeZone $zone): ?string
    {
        $text = mb_scrub($written, 'UTF-8');
        $text = trim((string) preg_replace('/[\p{Cc}\p{Zl}\p{Zp}\s]+/u', ' ', $text));
        if ('' === $text || mb_strlen($text) > self::MAX_CHARS) {
            return null;
        }

        // Each marker leaves a placeholder behind, so a bracket that is left over is one no marker owns.
        $markers = [];
        $text = (string) preg_replace_callback(self::MARKER, static function (array $match) use ($uuids, $zone, &$markers): string {
            $markers[] = self::marker($match[1], $uuids, $zone);

            return self::PLACE.(\count($markers) - 1).self::PLACE;
        }, $text);
        if (\in_array(null, $markers, true) || str_contains($text, '[[') || str_contains($text, ']]')) {
            return null;
        }
        // A bare day would be shown as it is, in no language and soon out of date: it becomes the marker it should have been.
        $text = (string) preg_replace_callback(self::BARE_DAY, static function (array $match) use ($zone, &$markers): string {
            $marker = self::on($match[1].(isset($match[2]) ? 'T'.$match[2] : ''), $zone);
            if (null === $marker) {
                return $match[0];
            }
            $markers[] = $marker;

            return self::PLACE.(\count($markers) - 1).self::PLACE;
        }, $text);
        $text = trim((string) preg_replace_callback('/'.self::PLACE.'(\d+)'.self::PLACE.'/', static fn (array $match): string => (string) $markers[(int) $match[1]], $text));

        return '' === $text ? null : $text;
    }

    /**
     * @param array<int, string> $uuids
     */
    private static function marker(string $inner, array $uuids, \DateTimeZone $zone): ?string
    {
        [$kind, $value] = array_pad(explode(':', $inner, 2), 2, '');
        $value = trim($value);

        return match (trim($kind)) {
            // The model sometimes writes the kind of the line in place of "item".
            'item', 'task', 'date', 'decision', 'cost', 'note' => self::item($value, $uuids),
            'since' => self::isDay($value) ? '[[since:'.$value.']]' : null,
            'on' => self::on($value, $zone),
            default => null,
        };
    }

    /**
     * @param array<int, string> $uuids
     */
    private static function item(string $value, array $uuids): ?string
    {
        [$number, $words] = array_pad(explode('|', $value, 2), 2, '');
        $words = trim(strtr($words, ['|' => ' ', '[' => '', ']' => '']));
        if ('' === $words) {
            return null;
        }
        $number = trim($number);
        $uuid = ctype_digit($number) ? ($uuids[(int) $number] ?? null) : null;

        return null === $uuid ? $words : '[[item:'.$uuid.'|'.$words.']]';
    }

    private static function on(string $value, \DateTimeZone $zone): ?string
    {
        if (self::isDay($value)) {
            return '[[on:'.$value.']]';
        }
        if (1 !== preg_match(self::MOMENT, $value) || !self::isDay(substr($value, 0, 10))) {
            return null;
        }
        try {
            $at = new \DateTimeImmutable($value, $zone);
        } catch (\Exception) {
            return null;
        }

        return '[[on:'.$at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z').']]';
    }

    private static function isDay(string $value): bool
    {
        return 1 === preg_match(self::DAY, $value)
            && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4));
    }
}
