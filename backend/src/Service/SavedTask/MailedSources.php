<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

/**
 * The sources of a result that leaves by mail.
 *
 * In the chat `[2]` points at the list of sources under the answer. A mail has
 * no such list, so the mark becomes a link to the page, named by its site.
 */
final class MailedSources
{
    /**
     * One or more marks in a row, `[1][3]` or `[1], [3]`. A mark that is a
     * link already is left alone, and so is a number in inline code.
     */
    private const MARKS = '/(`+)(?!`).*?(?<!`)\1(?!`)(*SKIP)(*F)|[ \t]*\[\d{1,3}\](?:,?[ \t]*\[\d{1,3}\])*(?![(\[:])/';

    /** The first or last line of a block of code. */
    private const FENCE = '/^\s*(?:>\s*)*(`{3,}|~{3,})/';

    /**
     * @param array<string, mixed>|null $searchResults what the run found, as the web search returns it
     */
    public static function linked(string $content, ?array $searchResults): string
    {
        $results = $searchResults['results'] ?? null;
        if (!is_array($results) || [] === $results) {
            return $content;
        }
        $results = array_values($results);

        $lines = explode("\n", $content);
        $code = null;
        foreach ($lines as $i => $line) {
            $fence = 1 === preg_match(self::FENCE, $line, $match) ? $match[1][0] : null;
            if (null !== $code) {
                $code = $fence === $code ? null : $code;
            } elseif (null !== $fence) {
                $code = $fence;
            } else {
                $lines[$i] = self::linkedLine($line, $results);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * A line that shows the address of a source already needs no second link to it.
     *
     * @param list<mixed> $results
     */
    private static function linkedLine(string $line, array $results): string
    {
        return preg_replace_callback(self::MARKS, static function (array $marks) use ($line, $results): string {
            preg_match_all('/\d+/', $marks[0], $numbers);
            $links = [];
            foreach ($numbers[0] as $number) {
                $url = self::address($results[(int) $number - 1] ?? null);
                if (null === $url) {
                    return $marks[0];
                }
                if (!self::shows($line, $url)) {
                    $links[$url] = self::link($url);
                }
            }

            return [] === $links ? '' : ' ('.implode(', ', $links).')';
        }, $line) ?? $line;
    }

    /** The whole address stands in the line, not only the beginning of a longer one. */
    private static function shows(string $line, string $url): bool
    {
        return 1 === preg_match('~'.preg_quote($url, '~').'(?=$|[\s)\]>"\'*,;|]|[.:!?](?:\s|$))~', $line);
    }

    /** The page of a search result, or null when the number names none. */
    private static function address(mixed $result): ?string
    {
        $url = is_array($result) && is_string($result['url'] ?? null) ? trim($result['url']) : '';

        return 1 === preg_match('~^https?://[^/\s]~i', $url) ? $url : null;
    }

    private static function link(string $url): string
    {
        $site = parse_url($url, \PHP_URL_HOST);

        return sprintf(
            '[%s](%s)',
            is_string($site) ? preg_replace('/^www\./i', '', $site) : 'link',
            strtr($url, ['(' => '%28', ')' => '%29', ' ' => '%20', '<' => '%3C', '>' => '%3E']),
        );
    }
}
