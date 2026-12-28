<?php

declare(strict_types=1);

namespace App\Service\Project\Export;

/**
 * Names for the folders and files inside the ZIP. A name comes from a
 * person, a mail or a website, so it is data: no part of it can leave its
 * folder, and what comes out can be unpacked on Windows, macOS and Linux.
 * Two names that differ only in case, or not at all, get a number.
 */
final class ProjectExportNames
{
    private const MAX_BYTES = 180;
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
        return '' === $group ? 'files' : $this->folders[$group] ??= $this->path('files', $group, 'group');
    }

    /** A free path for this name in the folder; the extension is kept, or `$extension` is added. */
    public function path(string $folder, string $name, string $fallback, string $extension = ''): string
    {
        $name = self::clean($name);
        if ('' === $extension) {
            if (1 === preg_match('/^(.+)(\.[\p{L}\p{N}_]{1,15})$/Dsu', $name, $parts)) {
                [, $name, $extension] = $parts;
            }
        }
        $name = rtrim(mb_strcut($name, 0, self::MAX_BYTES, 'UTF-8'), ' .');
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
