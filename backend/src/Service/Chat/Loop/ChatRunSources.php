<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Service\Research\Run\Stage\DraftSentences;

use App\AI\Messages\Tools\WebFetchTool;
use App\AI\Messages\Tools\WebSearchTool;
use App\Service\Research\Run\Ledger\CanonicalUrl;

/**
 * The web sources a chat run read, and the answer's citations of them in
 * the form the check before delivery reads.
 *
 * A source is a page this run's `web_search` listed or its `web_fetch`
 * read, with the text the model saw of it: the result's title and
 * snippets, or the page. A link in the answer to such a page becomes the
 * marker `[eN]` the check knows, after its text; a link to a page the run
 * did not read stays as it is and is not checked. The link's text names the
 * source and is not a claim to check: the report holds only its number,
 * fenced by {@see LABEL}, so a period in it ("Example Inc. blog") cannot
 * split the sentence it stands in.
 */
final class ChatRunSources
{
    /** An invisible separator around a link text's number, removed before anything is shown. */
    public const LABEL = "\u{2063}";

    /** A URL may hold balanced brackets, as in `wiki/Langenfeld_(Rheinland)`. */
    private const URL = 'https?:\/\/(?:[^\s()<>\[\]"]|\([^\s()<>]*\))+';
    private const LINK = '/(?<!!)\[([^\]\n]*)\]\(\s*<?('.self::URL.')>?(?:\s+"[^"\n]*")?\s*\)/u';
    private const AUTOLINK = '/<(https?:\/\/[^\s>]+)>/u';
    /** A URL on its own, also in brackets after a sentence; not the target of a link `[..](url`. */
    private const BARE = '/(?<![\w\/\[<"=])(?<!\]\()'.self::URL.'/u';
    private const RESULT_START = '/\n(?=\[\d+\] )/';
    private const LABELLED = '/'.self::LABEL.'(\d+)'.self::LABEL.' ?/u';
    /** Named or bare markers that open a part, as "⁣0⁣ [e1]" does after a full stop. */
    private const LEADING_CITATION = '/^(?:(?:'.self::LABEL.'\d+'.self::LABEL.' ?)?\[\s*e\d+(?:\s*,\s*e\d+)*\s*\]\s*)+/u';

    /**
     * @param list<array<string, mixed>> $messages the run's transcript
     *
     * @return array<string, string> canonical URL to the text the model saw of it
     */
    public static function read(array $messages): array
    {
        $out = [];
        foreach ($messages as $message) {
            $content = $message['content'] ?? null;
            if ('tool' !== ($message['role'] ?? null) || !\is_string($content)) {
                continue;
            }
            $found = match ($message['name'] ?? null) {
                WebSearchTool::NAME => self::results($content),
                WebFetchTool::NAME => self::page($content),
                default => [],
            };
            foreach ($found as $url => $text) {
                $out[$url] = isset($out[$url]) ? $out[$url]."\n".$text : $text;
            }
        }

        return $out;
    }

    /**
     * Rewrites the answer's links to read sources as `[eN]` markers.
     *
     * @param array<string, string> $sources from {@see read()}
     *
     * @return array{report: string, passages: array<string, string>, urls: array<string, string>, labels: list<string>}
     */
    public static function cite(string $answer, array $sources): array
    {
        $answer = str_replace(self::LABEL, '', $answer);
        $ids = [];
        $urls = [];
        $labels = [];
        $marker = static function (string $url) use ($sources, &$ids, &$urls): ?string {
            $url = rtrim($url, '.,;:!?');
            $key = CanonicalUrl::key($url);
            if (null === $key || !isset($sources[$key])) {
                return null;
            }
            $ids[$key] ??= 'e'.(\count($ids) + 1);
            $urls[$ids[$key]] ??= $url;

            return '['.$ids[$key].']';
        };
        $report = (string) preg_replace_callback(self::LINK, static function (array $m) use ($marker, &$labels): string {
            $mark = $marker($m[2]);
            if (null === $mark) {
                return $m[0];
            }
            $label = trim($m[1]);
            if ('' === $label) {
                return $mark;
            }
            $labels[] = $label;

            return self::LABEL.(\count($labels) - 1).self::LABEL.' '.$mark;
        }, $answer);
        $report = (string) preg_replace_callback(self::AUTOLINK, static fn (array $m): string => $marker($m[1]) ?? $m[0], $report);
        $report = (string) preg_replace_callback(self::BARE, static function (array $m) use ($marker): string {
            $url = rtrim($m[0], '.,;:!?');
            $mark = $marker($url);

            return null === $mark ? $m[0] : $mark.substr($m[0], \strlen($url));
        }, $report);
        $passages = [];
        foreach ($ids as $key => $id) {
            $passages[$id] = $sources[$key];
        }

        return ['report' => $report, 'passages' => $passages, 'urls' => $urls, 'labels' => $labels];
    }

    /**
     * The statements of a cited answer. A named link right after a full stop
     * ("… in 2025. [symfony.com](…) Next …") cites the sentence before it,
     * like a bare marker does: its text, fenced by {@see LABEL}, would
     * otherwise open the next sentence and lend it the page. Every statement
     * stays the text it holds in the report, so it is found there again.
     *
     * @return list<string>
     */
    public static function sentences(string $report): array
    {
        $out = [];
        $at = [];
        $offset = 0;
        foreach (DraftSentences::split($report) as $part) {
            $pos = strpos($report, $part, $offset);
            $last = array_key_last($out);
            if (false !== $pos && null !== $last && null !== $at[$last]
                && 1 === preg_match(self::LEADING_CITATION, $part, $lead)
                && 1 === preg_match('/[.!?]["”*_)]*$/u', $out[$last])) {
                $end = $at[$last] + \strlen($out[$last]);
                $gap = substr($report, $end, $pos - $end);
                if ('' === trim($gap) && !str_contains($gap, "\n")) {
                    $cite = rtrim($lead[0]);
                    $out[$last] .= $gap.$cite;
                    $rest = ltrim(substr($part, \strlen($cite)));
                    $offset = $pos + \strlen($part);
                    if ('' !== $rest) {
                        $out[] = $rest;
                        $at[] = $pos + \strlen($part) - \strlen($rest);
                    }
                    continue;
                }
            }
            $out[] = $part;
            $at[] = false === $pos ? null : $pos;
            $offset = false === $pos ? $offset : $pos + \strlen($part);
        }

        return $out;
    }

    /**
     * The sources a statement cites, by marker id.
     *
     * @return list<string>
     */
    public static function markerIds(string $sentence): array
    {
        preg_match_all(DraftSentences::MARKER, $sentence, $markers);
        preg_match_all('/e\d+/i', implode(' ', $markers[0]), $ids);

        return array_values(array_unique(array_map('strtolower', $ids[0])));
    }

    /** The text the check judges: a link's text is left out, its marker stays. */
    public static function withoutLabels(string $text): string
    {
        return (string) preg_replace(self::LABELLED, '', $text);
    }

    /**
     * The text as the person read it, the link's text included.
     *
     * @param list<string> $labels from {@see cite()}
     */
    public static function shown(string $text, array $labels): string
    {
        return (string) preg_replace_callback(
            self::LABELLED,
            static fn (array $m): string => ($labels[(int) $m[1]] ?? '').' ',
            $text,
        );
    }

    /**
     * @return array<string, string>
     */
    private static function results(string $content): array
    {
        $out = [];
        foreach (preg_split(self::RESULT_START, $content) ?: [] as $block) {
            if (1 !== preg_match('/^URL: (\S+)$/m', $block, $url)) {
                continue;
            }
            $key = CanonicalUrl::key($url[1]);
            if (null === $key) {
                continue;
            }
            $text = trim((string) preg_replace('/^URL: \S+$\n?/m', '', $block));
            $text = trim((string) preg_replace('/^\[\d+\] /', '', $text));
            $out[$key] = isset($out[$key]) ? $out[$key]."\n".$text : $text;
        }

        return $out;
    }

    /**
     * A page `web_fetch` read: "Title: …", "URL: …", a blank line, the text.
     * A failed read has no such head and gives nothing.
     *
     * @return array<string, string>
     */
    private static function page(string $content): array
    {
        if (1 !== preg_match('/\ATitle: ([^\n]*)\nURL: (\S+)\n/', $content, $head)) {
            return [];
        }
        $key = CanonicalUrl::key($head[2]);
        if (null === $key) {
            return [];
        }

        return [$key => trim($head[1]."\n".substr($content, \strlen($head[0])))];
    }
}
