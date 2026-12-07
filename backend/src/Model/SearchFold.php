<?php

declare(strict_types=1);

namespace App\Model;

/**
 * Case-folds text for keyword matching, one code point for one code point.
 *
 * mb_strtolower() writes the Turkish capital dotted I (U+0130) as "i" plus a
 * combining dot (U+0307). A tokenizer on letters then splits "İnvoice" into
 * "i" and "nvoice", a LIKE pattern with the dot matches neither "İnvoice"
 * nor "invoice", and every "İ" adds a code point, so an offset found in the
 * lowered text points past the same word in the original.
 *
 * Simple case folding maps each code point to exactly one, so offsets carry
 * over. It leaves "İ" alone; it becomes "i" here, which is how MariaDB's
 * utf8mb4_unicode_ci compares it. Everything that matches words against that
 * collation folds with this one function: the search index query, its
 * snippets and setting matcher, and the chat's word-for-word search.
 */
final class SearchFold
{
    public static function fold(string $text): string
    {
        return mb_convert_case(str_replace('İ', 'i', $text), MB_CASE_FOLD_SIMPLE);
    }
}
