<?php

declare(strict_types=1);

namespace App\Service\Document\Model;

use PhpOffice\PhpSpreadsheet\Shared\Date;

/**
 * A workbook stores a day as a number, and only the format of the cell says
 * that it is one. Models read and write days as text.
 */
final class SheetDate
{
    private const DAY_ZERO = '1899-12-30';
    private const WRITTEN = '/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2}))?)?$/';

    /** @return float|null null when the text is no day, or the cell shows none */
    public static function number(mixed $text, ?string $format): ?float
    {
        if (!\is_string($text) || !self::isDay($format) || 1 !== preg_match(self::WRITTEN, trim($text), $part)
            || !checkdate((int) $part[2], (int) $part[3], (int) $part[1]) || (int) $part[1] <= 1904) {
            return null;
        }
        $day = new \DateTimeImmutable($part[1].'-'.$part[2].'-'.$part[3], new \DateTimeZone('UTC'));
        $days = (int) new \DateTimeImmutable(self::DAY_ZERO, new \DateTimeZone('UTC'))->diff($day)->days;
        $seconds = (int) ($part[4] ?? 0) * 3600 + (int) ($part[5] ?? 0) * 60 + (int) ($part[6] ?? 0);

        return $days + $seconds / 86_400;
    }

    /** @return string|null null when the cell shows no day */
    public static function text(mixed $number, ?string $format): ?string
    {
        if ((!\is_int($number) && !\is_float($number)) || $number < 1 || $number > 2_958_465 || !self::isDay($format)) {
            return null;
        }
        $seconds = (int) round(($number - floor($number)) * 86_400);
        $day = new \DateTimeImmutable(self::DAY_ZERO, new \DateTimeZone('UTC'))->modify(sprintf('+%d days +%d seconds', (int) floor($number), $seconds));

        return $day->format(0 === $seconds % 86_400 ? 'Y-m-d' : 'Y-m-d H:i');
    }

    /** Formats for the time alone show no day, and `[h]:mm` counts hours. */
    public static function isDay(?string $format): bool
    {
        $codes = (string) preg_replace('/"[^"]*"|\\\\.|\[[^\]]*\]/', '', $format ?? '');

        return 1 === preg_match('/[yd]/i', $codes) && Date::isDateTimeFormatCode((string) $format);
    }
}
