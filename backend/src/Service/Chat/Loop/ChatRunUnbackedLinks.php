<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Service\Research\Run\Ledger\CanonicalUrl;


/**
 * Takes the links off statements the check found unbacked
 * ({@see ChatRunCheck}). The statement stays, so the answer still reads whole, but it
 * no longer names a page that does not state it. A link that stands as a
 * citation (at the end of the sentence, in brackets, next to another one)
 * leaves with its text when that text is a site's name ("php.net", "Kungl.
 * Vetenskapsakademien"); a link whose words carry the sentence ("says the
 * blog") keeps them without the link. Every other sentence keeps its links.
 *
 * A statement whose figures stand on other pages the run saw is not left
 * bare: it names those pages instead, by their site.
 */
final class ChatRunUnbackedLinks
{
    /** Characters that would end or break a Markdown link, written as their percent codes. */
    private const LINK_SAFE = ['(' => '%28', ')' => '%29', '[' => '%5B', ']' => '%5D', '<' => '%3C', '>' => '%3E', '"' => '%22', '`' => '%60', '\\' => '%5C'];

    private const LABEL = ChatRunSources::LABEL;

    /** A marker, with the link text before it when the link had one. */
    private const MARK = '(?:'.self::LABEL.'\d+'.self::LABEL.' )?\[e\d+\]';

    /**
     * @param array{report: string, passages: array<string, string>, urls: array<string, string>, labels: list<string>} $cited     from {@see ChatRunSources::cite()} of the answer
     * @param list<string>                                                                                                $sentences the statements to unlink, as the check names them
     * @param array<string, list<string>>                                                                                 $moved     the statements whose figures stand on other pages the run saw, each with those pages
     *
     * @return string the answer in Markdown, or the answer unchanged when no sentence was found
     */
    public static function strip(string $answer, array $cited, array $sentences, array $moved = []): string
    {
        $wanted = array_fill_keys(array_filter($sentences, static fn (string $s): bool => '' !== $s), true);
        $report = $cited['report'];
        $changed = false;
        // The check names a sentence without its link texts; the report still holds them.
        foreach (array_unique(ChatRunSources::sentences($report)) as $written) {
            $named = ChatRunSources::withoutLabels($written);
            if (!isset($wanted[$named]) && !isset($moved[$named])) {
                continue;
            }
            $at = strpos($report, $written);
            $plain = self::unlinked($written, $cited['labels']);
            if (isset($moved[$named])) {
                $plain = self::citing($plain, $moved[$named], $cited);
            }
            if (false === $at || $plain === $written) {
                continue;
            }
            $report = substr($report, 0, $at).$plain.substr($report, $at + \strlen($written));
            $changed = true;
        }

        return $changed ? self::markdown($report, $cited) : $answer;
    }

    /**
     * The sentence with the given pages as its citations, before the mark that ends it.
     *
     * @param list<string>                                                                                                $urls
     * @param array{report: string, passages: array<string, string>, urls: array<string, string>, labels: list<string>} $cited gains the pages it did not name yet
     */
    private static function citing(string $sentence, array $urls, array &$cited): string
    {
        $marks = [];
        foreach ($urls as $url) {
            $key = CanonicalUrl::key($url);
            $id = null;
            foreach ($cited['urls'] as $known => $written) {
                if (CanonicalUrl::key($written) === $key) {
                    $id = $known;
                    break;
                }
            }
            $host = (string) preg_replace('/^www\./', '', CanonicalUrl::host($url) ?? '');
            // The page's address comes from a tool result: only a plain host name is written as a link text.
            if (null === $key || 1 !== preg_match('/^[\p{L}\p{N}.\-]+(?::\d+)?$/u', $host)) {
                continue;
            }
            if (null === $id) {
                $id = 'e'.(\count($cited['urls']) + 1);
                $cited['urls'][$id] = strtr($url, self::LINK_SAFE);
            }
            $cited['labels'][] = $host;
            $marks[] = self::LABEL.(\count($cited['labels']) - 1).self::LABEL.' ['.$id.']';
        }
        if ([] === $marks || 1 !== preg_match('/^(.*?)([.!?:;,]?\s*)$/us', $sentence, $m)) {
            return $sentence;
        }

        return $m[1].' '.implode(', ', $marks).$m[2];
    }

    /** @param list<string> $labels */
    private static function unlinked(string $sentence, array $labels): string
    {
        $mark = self::MARK;
        // Citations in brackets, alone or in a list: "(welt.de)", "([1], [2])".
        $text = (string) preg_replace('/\s*\(\s*'.$mark.'(?:\s*[,;]\s*'.$mark.')*\s*\)/u', '', $sentence);
        // Citations that end the sentence: a site's name goes, words that carry the sentence ("says the blog") stay.
        $text = (string) preg_replace_callback(
            '/\s*'.$mark.'(?:\s*[,;]?\s*'.$mark.')*(?=\s*[.!?:;,]?\s*$)/u',
            static function (array $m) use ($labels): string {
                preg_match_all('/'.self::LABEL.'(\d+)'.self::LABEL.'/u', $m[0], $found);
                $kept = array_filter(
                    array_map(static fn (string $n): string => trim($labels[(int) $n] ?? ''), $found[1]),
                    // "the blog", "dem Blog" carry the sentence; a site's name ("php.net", "Kungl. Vetenskapsakademien") does not.
                    static fn (string $label): bool => 1 === preg_match('/^\p{Ll}\S*\s/u', $label),
                );

                return [] === $kept ? '' : ' '.implode(', ', $kept);
            },
            $text,
        );
        // A link inside the sentence keeps its words.
        $text = (string) preg_replace_callback(
            '/'.self::LABEL.'(\d+)'.self::LABEL.' \[e\d+\]/u',
            static fn (array $m): string => $labels[(int) $m[1]] ?? '',
            $text,
        );
        $text = (string) preg_replace('/\s*\[e\d+\]/u', '', $text);
        $text = (string) preg_replace('/[ \t]{2,}/u', ' ', $text);

        return (string) preg_replace('/[ \t]+([.!?:;,])/u', '$1', $text);
    }

    /**
     * The report back in Markdown: each marker becomes its link again.
     *
     * @param array{report: string, passages: array<string, string>, urls: array<string, string>, labels: list<string>} $cited
     */
    private static function markdown(string $report, array $cited): string
    {
        $text = (string) preg_replace_callback(
            '/'.self::LABEL.'(\d+)'.self::LABEL.' \[(e\d+)\]/u',
            static function (array $m) use ($cited): string {
                $url = $cited['urls'][$m[2]] ?? null;
                $label = $cited['labels'][(int) $m[1]] ?? '';

                return null === $url ? $label : '['.$label.']('.$url.')';
            },
            $report,
        );
        $text = (string) preg_replace_callback(
            '/\[(e\d+)\]/u',
            static fn (array $m): string => isset($cited['urls'][$m[1]]) ? '<'.$cited['urls'][$m[1]].'>' : $m[0],
            $text,
        );

        return str_replace(self::LABEL, '', $text);
    }
}
