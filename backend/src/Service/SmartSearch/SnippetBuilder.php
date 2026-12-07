<?php

declare(strict_types=1);

namespace App\Service\SmartSearch;

use App\Service\SmartSearch\Index\SearchFold;

/**
 * A short excerpt of a body around the first matched word.
 */
final class SnippetBuilder
{
    public const LENGTH = 160;
    private const LEAD = 40;

    /**
     * The match is found in the folded body and cut from the original one;
     * {@see SearchFold} keeps both the same length, so the offset fits.
     *
     * @param list<string> $terms words to look for, folded here like the body
     */
    public static function build(string $body, array $terms): ?string
    {
        $body = trim((string) preg_replace('/\s+/u', ' ', $body));
        if ('' === $body) {
            return null;
        }

        $haystack = SearchFold::fold($body);
        $position = null;
        foreach ($terms as $term) {
            $found = mb_strpos($haystack, SearchFold::fold($term));
            if (false !== $found && (null === $position || $found < $position)) {
                $position = $found;
            }
        }

        $start = null === $position ? 0 : max(0, $position - self::LEAD);
        $excerpt = mb_substr($body, $start, self::LENGTH);
        $prefix = $start > 0 ? '…' : '';
        $suffix = $start + self::LENGTH < mb_strlen($body) ? '…' : '';

        return $prefix.trim($excerpt).$suffix;
    }
}
