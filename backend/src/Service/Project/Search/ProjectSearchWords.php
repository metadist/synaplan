<?php

declare(strict_types=1);

namespace App\Service\Project\Search;

use App\Model\SearchFold;
use App\Service\SmartSearch\Index\StopWords;

/**
 * The words a search in a project looks for. A person types a whole
 * question as readily as one word, so words that say nothing about the
 * thing itself are left out, unless there is nothing else.
 */
final class ProjectSearchWords
{
    public const MAX_QUERY_CHARS = 200;

    /** What a question about an earlier talk is made of, beside {@see StopWords}. */
    private const TALK = [
        // en
        'did', 'do', 'we', 'us', 'our', 'talk', 'talked', 'talking', 'discuss', 'discussed', 'said', 'say', 'mention', 'mentioned', 'had', 'been', 'they', 'she', 'he', 'at', 'or', 'as', 'be', 'by', 'if', 'so',
        // de
        'wir', 'uns', 'unser', 'unsere', 'über', 'ueber', 'gesprochen', 'geredet', 'besprochen', 'gesagt', 'geschrieben', 'hatten', 'hatte', 'haben', 'wann', 'welche', 'welcher', 'welches', 'im', 'am', 'um', 'zu', 'da', 'es', 'er', 'sie', 'ihr', 'wurde', 'wurden', 'denn', 'nochmal', 'mal',
        // es
        'hemos', 'hablado', 'hablamos', 'dijimos', 'dicho', 'sobre', 'nos', 'cuando', 'cuándo', 'se', 'al', 'lo',
        // fr
        'nous', 'avons', 'parlé', 'discuté', 'dit', 'où', 'ou', 'quand', 'du', 'des', 'au', 'ce', 'cette',
        // tr
        'biz', 'hakkında', 'konuştuk', 'söyledik', 'dedik', 'ne', 'zaman', 'hangi', 'nerde', 'mı', 'mi', 'mu', 'mü',
    ];

    /** @return list<string> folded, each once */
    public static function of(string $query): array
    {
        $all = [];
        foreach (preg_split('/\s+/u', mb_substr(mb_scrub($query, 'UTF-8'), 0, self::MAX_QUERY_CHARS)) ?: [] as $word) {
            $word = SearchFold::fold((string) preg_replace('/^[^\p{L}\p{N}%§€$&@#]+|[^\p{L}\p{M}\p{N}%§€$&@#]+$/u', '', $word));
            if ('' !== $word && !\in_array($word, $all, true)) {
                $all[] = $word;
            }
        }
        $telling = array_values(array_filter($all, static fn (string $word): bool => !self::saysNothing($word)));

        return [] === $telling ? $all : $telling;
    }

    /** One letter is part of almost every text; one digit tells "Room 6" from "Room 7", one CJK character is a word. */
    private static function saysNothing(string $word): bool
    {
        return StopWords::contains($word)
            || \in_array($word, self::TALK, true)
            || (1 === mb_strlen($word) && 1 !== preg_match('/[\p{N}\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]/u', $word));
    }
}
