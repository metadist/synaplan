<?php

declare(strict_types=1);

namespace App\Service\File\Mail;

/**
 * The name an attachment is stored under. It comes from the mail, so it is
 * cleaned like an upload's name and never decides a path: only the last
 * segment is kept, control characters go, and the length is bounded.
 */
final class AttachmentName
{
    public const FALLBACK = 'attachment';
    private const MAX_LENGTH = 120;
    private const MAX_EXTENSION_LENGTH = 16;

    public static function clean(string $raw, string $fallbackExtension = ''): string
    {
        $name = mb_check_encoding($raw, 'UTF-8') ? $raw : mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        $name = str_replace('\\', '/', $name);
        $slash = strrpos($name, '/');
        if (false !== $slash) {
            $name = substr($name, $slash + 1);
        }
        $name = (string) preg_replace('/[\x00-\x1F\x7F]|[<>:"|?*]/u', '', $name);
        $name = (string) preg_replace('/\s+/u', ' ', $name);
        $name = trim($name, " .\t");

        $extension = strtolower(pathinfo($name, \PATHINFO_EXTENSION));
        if (mb_strlen($extension) > self::MAX_EXTENSION_LENGTH) {
            $extension = '';
        }
        $base = '' === $extension ? $name : mb_substr($name, 0, mb_strlen($name) - mb_strlen($extension) - 1);
        $base = trim($base, ' .');
        if ('' === $base) {
            $base = self::FALLBACK;
        }
        if ('' === $extension && '' !== $fallbackExtension) {
            $extension = $fallbackExtension;
        }

        $room = self::MAX_LENGTH - ('' === $extension ? 0 : mb_strlen($extension) + 1);
        $base = rtrim(mb_substr($base, 0, max(1, $room)), ' .');

        return '' === $extension ? $base : $base.'.'.$extension;
    }
}
