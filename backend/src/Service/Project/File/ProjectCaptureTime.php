<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Service\Calendar\TimeZoneName;

/**
 * When a picture was taken, from `DateTimeOriginal` of its EXIF block
 * (`03` §20.4), in UTC. Only a JPEG is read here: it is the picture the
 * background reader takes. Any other picture, a missing or broken block, or
 * a date that cannot be true gives null. The date a scan or an export wrote
 * (`DateTimeDigitized`) is not a capture time. Position and place names are
 * not read here (PJ73).
 */
final class ProjectCaptureTime
{
    private const EXTENSIONS = ['jpg', 'jpeg'];
    private const EARLIEST = '1970-01-01';

    /**
     * @param string      $absolutePath a path the file catalog resolved, never one from a request
     * @param string|null $timezone     the project's time zone, for a camera that wrote no offset
     */
    public static function of(string $absolutePath, string $extension, ?string $timezone): ?\DateTimeImmutable
    {
        if (!\in_array(strtolower($extension), self::EXTENSIONS, true) || !\function_exists('exif_read_data') || !is_file($absolutePath)) {
            return null;
        }
        try {
            $exif = @exif_read_data($absolutePath, 'EXIF', false);
        } catch (\Throwable) {
            return null;
        }
        if (!\is_array($exif)) {
            return null;
        }

        return self::parse($exif['DateTimeOriginal'] ?? null, $exif['OffsetTimeOriginal'] ?? null, $timezone);
    }

    public static function parse(mixed $value, mixed $offset, ?string $timezone): ?\DateTimeImmutable
    {
        if (!\is_string($value) || 1 !== preg_match('/^\d{4}:\d{2}:\d{2} \d{2}:\d{2}:\d{2}$/', trim($value))) {
            return null;
        }
        $zone = self::zone($offset, $timezone);
        $taken = \DateTimeImmutable::createFromFormat('!Y:m:d H:i:s', trim($value), $zone);
        if (false === $taken || $taken->format('Y:m:d H:i:s') !== trim($value)) {
            return null;
        }
        $utc = $taken->setTimezone(new \DateTimeZone('UTC'));
        if ($utc < new \DateTimeImmutable(self::EARLIEST) || $utc > new \DateTimeImmutable('+1 day')) {
            return null;
        }

        return $utc;
    }

    private static function zone(mixed $offset, ?string $timezone): \DateTimeZone
    {
        if (\is_string($offset) && 1 === preg_match('/^[+-]\d{2}:\d{2}$/', trim($offset))) {
            return new \DateTimeZone(trim($offset));
        }
        if (null !== $timezone && TimeZoneName::isKnown($timezone)) {
            return new \DateTimeZone($timezone);
        }

        return new \DateTimeZone('UTC');
    }
}
