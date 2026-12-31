<?php

declare(strict_types=1);

namespace App\Service\Research\Run\Stage;

use App\Service\Research\Run\Ledger\PassageText;

/**
 * A revision checks a cited sentence again unless the same words with the
 * same citations already stood under the same headings in the checked part
 * of the previous report. A sentence moved out of Not confirmed or under
 * another heading, or one that now cites other evidence, is checked again.
 */
final class ChangedSentences
{
    /**
     * @param list<array{id: string, sentence: string, bare: string, context: string, passages: string}> $ask
     *
     * @return array{0: list<array{id: string, sentence: string, bare: string, context: string, passages: string}>, 1: list<array{id: string, sentence: string, bare: string, context: string, passages: string}>}
     */
    public static function split(string $prior, array $ask): array
    {
        $known = [];
        foreach (DraftSentences::placed(CheckReport::withoutNotConfirmed($prior)) as $item) {
            $key = self::key($item);
            if (null !== $key) {
                $known[$key] = true;
            }
        }
        $changed = [];
        $same = [];
        foreach ($ask as $item) {
            $key = self::key($item);
            if (null !== $key && isset($known[$key])) {
                $same[] = $item;
            } else {
                $changed[] = $item;
            }
        }

        return [$changed, $same];
    }

    /**
     * @param array{sentence: string, context: string, ...} $item
     */
    private static function key(array $item): ?string
    {
        if (1 !== preg_match(DraftSentences::MARKER, $item['sentence']) || '' === DraftSentences::bare($item['sentence'])) {
            return null;
        }

        return DraftSentences::key($item['sentence']).'|'.PassageText::normalise($item['context']);
    }
}
