<?php

declare(strict_types=1);

namespace App\Tests\Architecture\Support;

/**
 * Finds the classes that put something down outside the database: in Redis or
 * the cache, in a file, or in a collection of Qdrant.
 *
 * It sees who holds the tool, not what is stored with it. A class that stores
 * through another one ({@see \App\Service\Run\RedisRunKeys}) is not found, and
 * neither is a new key in a class that is already known.
 */
final class StoreFinder
{
    public const CACHE = 'gets Redis or the cache';
    public const FILE = 'writes files';
    public const COLLECTION = 'talks to the collections of Qdrant itself';

    private const HOLDS_THE_CACHE = [
        // What a constructor or a method is given to store with.
        '/\b(?:CacheItemPoolInterface|(?:TagAware)?CacheInterface|TagAwareAdapterInterface|RedisService)(?:\s*\|\s*null)?\s+\$/',
        // A client of its own, imported or written out.
        '/\bPredis\\\\Client(?:Interface)?\b/',
    ];

    private const WRITES_FILES = [
        // Functions of PHP. `->copy(` and `function copy(` are something else.
        '/(?<![\w>:$])(?<!function )(?:file_put_contents|copy|rename|move_uploaded_file|tempnam|tmpfile)\s*\(/',
        '/(?<![\w>:$])fopen\s*\((?:(?!php:\/\/)[^;])*?,\s*[\'"](?:[waxc]\+?|r\+)[bt]?\+?[\'"]/',
        '/(?<![\w>:$])image(?:png|jpe?g|webp|gif|avif|bmp)\s*\(\s*\$[^;,]+,/',
        // Libraries: the filesystem and the uploads of Symfony, PhpOffice, archives.
        '/->(?:dumpFile|appendToFile)\s*\(/',
        '/\$\w*(?:file|upload)\w*->move\s*\(/i',
        '/\bcreateWriter\s*\([^;]*->save\s*\(/',
        '/->saveAs\s*\(/',
        '/\bZipArchive::(?:CREATE|OVERWRITE)\b/',
        '/\bnew\s+\\\\?SplFileObject\s*\([^;]*,\s*[\'"](?:[waxc]|r\+)/',
        '/->writeImage\s*\(/',
        // The helper of this application.
        '/\bFileHelper::(?:writeFile|replaceFile|replaceBy)\s*\(/',
        // Whoever makes the folder for a file or names one in the temporary folder
        // has something written there, if only by another program (ffmpeg, pdftoppm).
        '/(?<!function )\b(?:mkdir|ensureParentDirectory|sys_get_temp_dir)\s*\(/',
    ];

    private const NAMES_A_COLLECTION = '/\bconst\s+(?:string\s+)?\w*COLLECTION\w*\s*=\s*[\'"]([\w-]+)[\'"]/';

    /**
     * @return list<self::*> how this code stores something
     */
    public static function ways(string $php): array
    {
        $code = self::withoutComments($php);
        $ways = [];
        if (self::matches(self::HOLDS_THE_CACHE, $code)) {
            $ways[] = self::CACHE;
        }
        if (self::matches(self::WRITES_FILES, $code)) {
            $ways[] = self::FILE;
        }
        if (str_contains($code, '/collections/')) {
            $ways[] = self::COLLECTION;
        }

        return $ways;
    }

    /**
     * @return list<string> the collections of Qdrant this code names
     */
    public static function collections(string $php): array
    {
        preg_match_all(self::NAMES_A_COLLECTION, self::withoutComments($php), $found);

        return $found[1];
    }

    /**
     * @param list<string> $patterns
     */
    private static function matches(array $patterns, string $code): bool
    {
        foreach ($patterns as $pattern) {
            // Also when the search gave up (false): what nobody could check has to be looked at.
            if (0 !== preg_match($pattern, $code)) {
                return true;
            }
        }

        return false;
    }

    private static function withoutComments(string $php): string
    {
        $code = '';
        foreach (\PhpToken::tokenize($php) as $token) {
            $code .= $token->is([\T_COMMENT, \T_DOC_COMMENT]) ? ' ' : $token->text;
        }

        return $code;
    }
}
