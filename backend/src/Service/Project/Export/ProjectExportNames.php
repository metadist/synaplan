<?php

declare(strict_types=1);

namespace App\Service\Project\Export;

/**
 * Names for the folders and files inside the ZIP. A name comes from a
 * person, a mail or a website, so it is data: no part of it can leave its
 * folder, and what comes out can be unpacked on Windows, macOS and Linux.
 * Two names that differ only in case, or not at all, get a number.
 *
 * Windows unpacks no path of more than 259 signs, counted the way it
 * counts them (UTF-16), the folder it unpacks into included. So the name
 * of the ZIP, a path inside it and the folder of a group each have a
 * length of their own: 60 and 150 leave some 45 signs for the place the
 * person unpacks in, such as `C:\Users\name\Downloads`.
 */
final class ProjectExportNames
{
    private const MAX_BYTES = 180;
    private const ARCHIVE_UNITS = 60;
    private const ARCHIVE_GROUP_UNITS = 20;
    private const PATH_UNITS = 150;
    private const GROUP_UNITS = 50;
    /** Room for the number of a name that is taken: ` (99999)`. */
    private const NUMBER_UNITS = 8;
    private const RESERVED = '/^(?:con|prn|aux|nul|com[0-9¹²³]|lpt[0-9¹²³]|conin\$|conout\$)(?:\s*\.|\s*$)/iu';

    /** @var array<string, true> every path that is taken, folded */
    private array $taken = [];

    /** @var array<string, int> the last number a name was given */
    private array $numbers = [];

    /** @var array<string, string> group => its folder */
    private array $folders = [];

    /** The folder of a group inside `files`; the same group always gets the same one. */
    public function group(string $group): string
    {
        return '' === $group ? 'files' : $this->folders[$group] ??= $this->free('files', $group, 'group', '', self::GROUP_UNITS);
    }

    /** A free path for this name in the folder; the extension is kept, or `$extension` is added. */
    public function path(string $folder, string $name, string $fallback, string $extension = ''): string
    {
        return $this->free($folder, $name, $fallback, $extension, self::PATH_UNITS - self::units($folder) - 1);
    }

    /** The name of the ZIP itself, without `.zip`: the project, and the group where it holds only one. */
    public static function archive(string $project, ?string $group): string
    {
        $group = self::cut(self::clean((string) $group), self::ARCHIVE_GROUP_UNITS);
        $tail = '' === $group ? '' : ' - '.$group;
        $project = self::cut(self::clean($project), self::ARCHIVE_UNITS - self::units($tail) - 1);
        if ('' === $project) {
            $project = 'project';
        }

        // Unpacked, the ZIP becomes a folder of this name.
        return (1 === preg_match(self::RESERVED, $project.$tail) ? '_' : '').$project.$tail;
    }

    /** @param int $units how long the name may be with its extension and its number */
    private function free(string $folder, string $name, string $fallback, string $extension, int $units): string
    {
        $name = self::clean($name);
        if ('' === $extension) {
            if (1 === preg_match('/^(.+)(\.[\p{L}\p{N}_]{1,15})$/Dsu', $name, $parts)) {
                [, $name, $extension] = $parts;
            }
        }
        $name = self::cut($name, $units - self::units($extension) - self::NUMBER_UNITS);
        if ('' === $name) {
            $name = $fallback;
        }
        // macOS takes `._` for what belongs to another file and drops it.
        if (1 === preg_match(self::RESERVED, $name) || str_starts_with($name, '._')) {
            $name = '_'.$name;
        }

        $path = $folder.'/'.$name.$extension;
        $wanted = self::fold($path);
        while (isset($this->taken[self::fold($path)])) {
            $this->numbers[$wanted] = ($this->numbers[$wanted] ?? 1) + 1;
            $path = $folder.'/'.$name.' ('.$this->numbers[$wanted].')'.$extension;
        }
        $this->taken[self::fold($path)] = true;

        return $path;
    }

    /** One line without a separator, a sign Windows refuses, or one that is not seen. */
    public static function clean(string $name): string
    {
        $name = mb_scrub($name, 'UTF-8');
        $name = (string) preg_replace('/[\p{Cc}\p{Zl}\p{Zp}]+/u', ' ', $name);
        $name = (string) preg_replace('/(?![\x{200C}\x{200D}])\p{Cf}/u', '', $name);
        // Composed once nothing unseen stands between a letter and its accent any more.
        $name = \Normalizer::normalize($name, \Normalizer::FORM_C) ?: $name;
        // A sign Unicode has not given out stops the unpacker of macOS.
        $name = (string) preg_replace('/[\/\\\\:*?"<>|]|\p{Cn}/u', '-', $name);

        return rtrim(ltrim($name), ' .');
    }

    /** The start of the name that fits, never half a letter and no blank or dot at its end. */
    private static function cut(string $name, int $units): string
    {
        $name = mb_substr(mb_strcut($name, 0, self::MAX_BYTES, 'UTF-8'), 0, max(1, $units), 'UTF-8');
        while (self::units($name) > max(1, $units)) {
            $name = mb_substr($name, 0, -1, 'UTF-8');
        }

        // A joiner that lost what it joined stays unseen and is no name.
        return (string) preg_replace('/[ .\x{200C}\x{200D}]+$/Du', '', $name);
    }

    /** The length Windows counts: UTF-16, where an emoji takes two. */
    private static function units(string $text): int
    {
        return intdiv(\strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    /** How a disk tells two names apart that ignores case and how a letter is composed. */
    private static function fold(string $path): string
    {
        return self::decomposed(mb_convert_case(self::decomposed($path), \MB_CASE_FOLD, 'UTF-8'));
    }

    private static function decomposed(string $path): string
    {
        return \Normalizer::normalize($path, \Normalizer::FORM_D) ?: $path;
    }
}
