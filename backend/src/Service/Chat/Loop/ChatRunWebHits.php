<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\AI\Messages\Tools\SearchHitPassages;

/**
 * The pages in the text of a `web_search` or `web_fetch` result: where each
 * hit starts, its number, title and address.
 *
 * A hit starts with "[k] title" and "URL: …" on the next line. Page text,
 * a title or a description come from the web and can hold a line that looks
 * the same, so a line inside a `<page_text>` frame is never a hit, and a
 * number that starts two hits names none of them: a page cannot pass its own
 * address off as another hit.
 */
final class ChatRunWebHits
{
    private const HIT = '/^\[(\d+)\] ([^\n]*)\nURL: (\S+)$/m';

    private const FETCHED = '/\ATitle: ([^\n]*)\nURL: (\S+)\n/';

    /**
     * The hits of a search result, in their order.
     *
     * @return list<array{number: int, title: string, url: string, offset: int, length: int}> offset and length of the "[k] " label in bytes
     */
    public static function hits(string $content): array
    {
        return array_values(array_filter(self::labels($content), static fn (array $hit): bool => !$hit['ambiguous']));
    }

    /**
     * Every line that starts a hit, also one whose number starts another
     * hit as well ("ambiguous"): its label must not stay where a model reads it.
     *
     * @return list<array{number: int, title: string, url: string, offset: int, length: int, ambiguous: bool}>
     */
    public static function labels(string $content): array
    {
        $framed = (string) preg_replace_callback(
            '~'.preg_quote(SearchHitPassages::OPEN, '~').'.*?(?:'.preg_quote(SearchHitPassages::CLOSE, '~').'|\z)~s',
            static fn (array $m): string => str_repeat(' ', \strlen($m[0])),
            $content,
        );
        preg_match_all(self::HIT, $framed, $matches, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE);
        $hits = [];
        $seen = [];
        foreach ($matches as $m) {
            $number = (int) $m[1][0];
            $seen[$number] = ($seen[$number] ?? 0) + 1;
            $hits[] = [
                'number' => $number,
                'title' => $m[2][0],
                'url' => $m[3][0],
                'offset' => $m[0][1],
                'length' => \strlen($m[1][0]) + 3,
            ];
        }

        return array_map(
            static fn (array $hit): array => $hit + ['ambiguous' => 1 !== $seen[$hit['number']]],
            $hits,
        );
    }

    /**
     * The page a `web_fetch` read: "Title: …", "URL: …", a blank line, the text.
     *
     * @return array{title: string, url: string}|null
     */
    public static function fetched(string $content): ?array
    {
        return 1 === preg_match(self::FETCHED, $content, $m) ? ['title' => $m[1], 'url' => $m[2]] : null;
    }
}
