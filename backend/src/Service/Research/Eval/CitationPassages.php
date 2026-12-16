<?php

declare(strict_types=1);

namespace App\Service\Research\Eval;

use App\Service\Research\UrlContentService;
use App\Service\Research\Spike\PassageSplitter;
use App\Service\Research\Spike\SpikeSources;

/**
 * Finds the text a citation points at. An evidence id uses the passage the
 * reader kept. A URL is read again with the spike reader and the passages
 * that together cover the most of the statement's words and numbers are
 * used (each one picked for what the others lack, a repeated passage once),
 * each with the passage before and after it: a page often puts the version in a
 * heading and the date in the line below. The page is read with both the
 * research reader and the chat reader when one is given: each drops parts the
 * other keeps (a header block, a table), and the judge should see what the
 * page says, not what one reader kept. A page with almost no text is a block
 * page and counts as unreadable.
 */
final class CitationPassages
{
    private const PASSAGES_PER_URL = 4;
    private const CHARS_PER_URL = 2500;
    private const CHARS_TOTAL = 5000;
    private const NUMBER_WEIGHT = 3;
    private const MIN_PAGE_CHARS = 300;

    /**
     * @var array<string, list<string>|null>
     */
    private array $pages = [];

    public function __construct(
        private readonly SpikeSources $sources,
        private readonly PassageSplitter $splitter,
        private readonly ?UrlContentService $chatReader = null,
    ) {
    }

    /**
     * status is "ok", "unknown_ref" when no cited evidence id exists, or
     * "unreadable" when no cited page could be read.
     *
     * @param list<string>                                       $refs
     * @param array<string, array{url: string, passage: string}> $evidence
     *
     * @return array{status: string, passage: string}
     */
    public function forStatement(string $statement, array $refs, array $evidence): array
    {
        $texts = [];
        $unknown = 0;
        $unreadable = 0;
        foreach ($refs as $ref) {
            if (!str_starts_with($ref, 'http')) {
                $passage = $evidence[$ref]['passage'] ?? '';
                if ('' === trim($passage)) {
                    ++$unknown;
                } else {
                    $texts[] = $passage;
                }
                continue;
            }
            $passages = $this->page($ref);
            if (null === $passages) {
                ++$unreadable;
                continue;
            }
            $best = $this->best($statement, $passages);
            $texts[] = mb_substr(implode("\n", [] === $best ? \array_slice($passages, 0, self::PASSAGES_PER_URL) : $best), 0, self::CHARS_PER_URL);
        }
        if ([] === $texts) {
            return ['status' => $unknown > 0 ? 'unknown_ref' : 'unreadable', 'passage' => ''];
        }

        return ['status' => 'ok', 'passage' => mb_substr(implode("\n---\n", $texts), 0, self::CHARS_TOTAL)];
    }

    /**
     * @return list<string>|null
     */
    private function page(string $url): ?array
    {
        if (!\array_key_exists($url, $this->pages)) {
            $texts = array_values(array_filter([$this->researchText($url), $this->chatText($url)], static fn (string $text): bool => '' !== trim($text)));
            $passages = array_map(static fn ($passage): string => $passage->text, $this->splitter->split(implode("\n\n", $texts)));
            // Text both readers or the page repeat counts once: a block page says the same thing twice.
            $distinct = array_unique(array_map(static fn (string $passage): string => trim($passage), $passages));
            $this->pages[$url] = mb_strlen(implode("\n", $distinct)) >= self::MIN_PAGE_CHARS ? $passages : null;
        }

        return $this->pages[$url];
    }

    private function researchText(string $url): string
    {
        try {
            $body = $this->sources->read($url);

            return null === $body->blocked ? $body->text : '';
        } catch (\Throwable) {
            return '';
        }
    }

    private function chatText(string $url): string
    {
        if (null === $this->chatReader) {
            return '';
        }
        try {
            $page = $this->chatReader->fetchForReading($url);

            return $page->success ? $page->extractedText : '';
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * @param list<string> $passages
     *
     * @return list<string>
     */
    private function best(string $statement, array $passages): array
    {
        [$words, $numbers] = $this->terms($statement);
        $need = array_fill_keys(array_keys($words), 1) + array_fill_keys(array_map('strval', array_keys($numbers)), self::NUMBER_WEIGHT);
        $terms = [];
        $texts = [];
        foreach ($passages as $index => $passage) {
            $key = trim($passage);
            if (isset($texts[$key])) {
                continue;
            }
            $texts[$key] = true;
            [$passageWords, $passageNumbers] = $this->terms($passage);
            $terms[$index] = $passageWords + array_fill_keys(array_map('strval', array_keys($passageNumbers)), true);
        }
        $picked = [];
        for ($round = 0; $round < self::PASSAGES_PER_URL; ++$round) {
            $bestIndex = null;
            $bestGain = 0;
            foreach ($terms as $index => $passageTerms) {
                $gain = array_sum(array_intersect_key($need, $passageTerms));
                if ($gain > $bestGain) {
                    $bestGain = $gain;
                    $bestIndex = $index;
                }
            }
            if (null === $bestIndex) {
                break;
            }
            $need = array_diff_key($need, $terms[$bestIndex]);
            unset($terms[$bestIndex]);
            foreach ([$bestIndex - 1, $bestIndex, $bestIndex + 1] as $near) {
                if (isset($passages[$near])) {
                    $picked[$near] = true;
                }
            }
        }
        ksort($picked);
        $shown = [];
        foreach (array_keys($picked) as $index) {
            $shown[trim($passages[$index])] = $passages[$index];
        }

        return array_values($shown);
    }

    /**
     * @return array{0: array<string, true>, 1: array<string, true>}
     */
    private function terms(string $text): array
    {
        $words = [];
        $numbers = [];
        preg_match_all('/\p{L}{4,}/u', mb_strtolower($text), $wordMatches);
        foreach ($wordMatches[0] as $word) {
            $words[$word] = true;
        }
        preg_match_all('/\d+(?:[.,]\d+)*/u', $text, $numberMatches);
        foreach ($numberMatches[0] as $number) {
            $numbers[str_replace(',', '.', $number)] = true;
        }

        return [$words, $numbers];
    }
}
