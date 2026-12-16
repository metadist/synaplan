<?php

declare(strict_types=1);

namespace App\Service\Project\Table;

/**
 * How `<`, `<=`, `>`, `>=` order a text column (PJ87). Two ways only, and
 * both hold for every cell of the column or the question is refused:
 *
 * - Numbered: the value is a text and then a number ("Customer 0900"), and
 *   every cell is that same text and a number. The numbers are compared.
 * - Alphabetical: the value holds no digit. Cells are ordered as a
 *   dictionary would, without case, ä next to a.
 *
 * Anything else ("A1-10", a column that mixes "Customer 0900" and "VIP")
 * has no order a person would agree with, so it is not guessed.
 */
final readonly class TableTextOrder
{
    private const NUMBERED = '/^(\D*?)\s*(\d+)$/u';

    private function __construct(private bool $numbered, private string $prefix, private string $value, private ?\Collator $collator = null)
    {
    }

    /**
     * @param list<string> $cells every cell of the column
     *
     * @throws TableQueryRefused when the column has no such order
     */
    public static function of(string $column, string $value, array $cells): self
    {
        $folded = TableQuery::folded($value);
        if (1 === preg_match(self::NUMBERED, $folded, $m) && '' !== trim($m[1])) {
            $prefix = trim($m[1]);
            foreach ($cells as $cell) {
                $cell = TableQuery::folded($cell);
                if ('' !== $cell && (1 !== preg_match(self::NUMBERED, $cell, $c) || trim($c[1]) !== $prefix)) {
                    throw new TableQueryRefused(sprintf('Column "%s" holds "%s", which is not written like "%s" (the same text, then a number), so < and > cannot order it. Use =, != or contains, or run_code. Nothing was computed.', $column, TableQuery::shown($cell), TableQuery::shown($value)));
                }
            }

            return new self(true, $prefix, $m[2]);
        }
        if (1 !== preg_match('/\d/', $folded)) {
            return new self(false, '', $folded, class_exists(\Collator::class) ? new \Collator('root') : null);
        }

        throw new TableQueryRefused(sprintf('"%s" is neither a number, a date, a text and then a number, nor a text without digits, so < and > cannot order column "%s" by it. Use =, != or contains, or run_code. Nothing was computed.', TableQuery::shown($value), $column));
    }

    /** What the answer says about the order. */
    public function words(): string
    {
        return $this->numbered
            ? sprintf(' (ordered by the number after "%s")', TableQuery::shown($this->prefix))
            : ' (ordered alphabetically, without case)';
    }

    /** Below zero, zero or above zero as the cell orders before, with or after the value. */
    public function compare(string $cell): int
    {
        $cell = TableQuery::folded($cell);
        if ($this->numbered) {
            preg_match(self::NUMBERED, $cell, $m);

            return self::digits($m[2] ?? '0') <=> self::digits($this->value);
        }
        $order = $this->collator?->compare($cell, $this->value);
        if (\is_int($order)) {
            return $order;
        }

        return strcmp($cell, $this->value);
    }

    /**
     * Digits as a pair that orders like their number, however long: no leading zeros, length first.
     *
     * @return array{int, string}
     */
    private static function digits(string $digits): array
    {
        $digits = ltrim($digits, '0');

        return [\strlen($digits), $digits];
    }
}
