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

    /** The line after the hits that says how many pages were read ({@see \App\Plug\WebSearch\SearchResultSet}). */
    private const PAGES_READ_NOTE = "\nThe full text of ";

    /**
     * Every line that starts a hit, also one whose number starts another
     * hit as well ("ambiguous"): its label must not stay where a model reads it.
     * `head` is the length of the hit's "[n] title" and "URL: …" lines.
     *
     * @return list<array{number: int, title: string, url: string, offset: int, length: int, head: int, ambiguous: bool}>
     */
    public static function labels(string $content): array
    {
        preg_match_all(self::HIT, self::outsidePages($content), $matches, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE);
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
                'head' => \strlen($m[0][0]),
            ];
        }

        return array_map(
            static fn (array $hit): array => $hit + ['ambiguous' => 1 !== $seen[$hit['number']]],
            $hits,
        );
    }

    /**
     * The hits of a `web_search` result, each with its text up to the next
     * hit. Only lines outside the page frames count: a page whose text reads
     * like a hit ("[7] …" then "URL: …") or like the note after the hits adds
     * no hit, passes no address off as a result and cuts no other hit short.
     *
     * @return list<array{number: int, title: string, url: string, body: string}>
     */
    public static function blocks(string $content): array
    {
        $end = strpos(self::outsidePages($content), self::PAGES_READ_NOTE);
        $end = false === $end ? \strlen($content) : $end;
        $hits = array_values(array_filter(self::labels($content), static fn (array $hit): bool => $hit['offset'] < $end));
        $blocks = [];
        foreach ($hits as $i => $hit) {
            $start = $hit['offset'] + $hit['head'];
            $stop = $hits[$i + 1]['offset'] ?? $end;
            $blocks[] = [
                'number' => $hit['number'],
                'title' => $hit['title'],
                'url' => $hit['url'],
                'body' => substr($content, $start, max(0, $stop - $start)),
            ];
        }

        return $blocks;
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

    /** The content with every page frame blanked, so offsets stay those of the content. */
    private static function outsidePages(string $content): string
    {
        return (string) preg_replace_callback(
            '~'.preg_quote(SearchHitPassages::OPEN, '~').'.*?(?:'.preg_quote(SearchHitPassages::CLOSE, '~').'|\z)~s',
            static fn (array $m): string => str_repeat(' ', \strlen($m[0])),
            $content,
        );
    }
}
