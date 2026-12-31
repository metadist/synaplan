<?php

declare(strict_types=1);

namespace App\Service\Research\Run\Stage;

/**
 * Splits the statements the checker reads so one call fits its input budget,
 * and its verdicts fit the checker's output cap. A single statement is never
 * split, even when it is longer than the budget.
 */
final class CheckBatches
{
    /**
     * Statements in one call. The checker compares names, dates and numbers
     * item by item; with a long list it misses more of them, and a small
     * model leaves most of the list without a verdict.
     */
    public const MAX_STATEMENTS = 5;

    /** Calls the budget lets begin at once: 30 statements. */
    public const PER_BUDGET = 6;

    private const OVERHEAD_CHARS = 80;

    /**
     * @param list<array{id: string, sentence: string, bare: string, context: string, passages: string}> $items
     *
     * @return list<list<array{id: string, sentence: string, bare: string, context: string, passages: string}>>
     */
    public function groups(array $items, int $chars, int $maxStatements = self::MAX_STATEMENTS): array
    {
        $groups = [];
        $current = [];
        $size = 0;
        foreach ($items as $item) {
            $cost = mb_strlen($item['bare'].$item['context'].$item['passages']) + self::OVERHEAD_CHARS;
            if ([] !== $current && ($size + $cost > $chars || count($current) >= $maxStatements)) {
                $groups[] = $current;
                $current = [];
                $size = 0;
            }
            $current[] = $item;
            $size += $cost;
        }
        if ([] !== $current) {
            $groups[] = $current;
        }

        return $groups;
    }
}
