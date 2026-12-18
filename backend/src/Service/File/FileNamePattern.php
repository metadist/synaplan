<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * Picks the files of a folder listing that a plan step names.
 *
 * `*` stands for any run of characters and case does not count. A name the
 * step wrote as it is wins. Only when no file fits it that way do a space, a
 * hyphen and an underscore stand for one another, a run of them for one: a
 * model that writes `qa live 2026-bericht.pdf` for the file
 * `qa-live-2026-bericht.pdf` still means that file, while a folder that holds
 * both `Vertrag-final.pdf` and `Vertrag_final.pdf` gives exactly the one named.
 * An empty pattern and `*` take every name.
 */
final class FileNamePattern
{
    /** A space (also the no-break ones), a hyphen or an underscore, one or more. */
    private const SEPARATORS = '[\s\x{00A0}\x{202F}_\-]+';

    /**
     * @template T of array{name: string}
     *
     * @param list<T> $rows
     *
     * @return list<T>
     */
    public static function pick(string $pattern, array $rows): array
    {
        $exact = array_values(array_filter($rows, static fn (array $row): bool => self::matches($pattern, $row['name'])));
        if ([] !== $exact) {
            return $exact;
        }

        return array_values(array_filter($rows, static fn (array $row): bool => self::matchesLoosely($pattern, $row['name'])));
    }

    /** The name as written, with `*` as the only wildcard. */
    public static function matches(string $pattern, string $name): bool
    {
        if ('' === $pattern || '*' === $pattern) {
            return true;
        }

        return 1 === preg_match('/^'.self::glob($pattern).'$/i', $name);
    }

    /**
     * Separators stand for one another. A pattern or a name that is not
     * valid UTF-8 (a WebDAV href in Latin-1) is only ever matched as written.
     */
    public static function matchesLoosely(string $pattern, string $name): bool
    {
        if (self::matches($pattern, $name)) {
            return true;
        }
        if (!mb_check_encoding($pattern, 'UTF-8') || !mb_check_encoding($name, 'UTF-8')) {
            return false;
        }

        $parts = preg_split('/'.self::SEPARATORS.'/u', $pattern);
        if (false === $parts) {
            return false;
        }
        $regex = implode(self::SEPARATORS, array_map(self::glob(...), $parts));

        return 1 === preg_match('/^'.$regex.'$/iu', $name);
    }

    private static function glob(string $part): string
    {
        return str_replace('\*', '.*', preg_quote($part, '/'));
    }
}
