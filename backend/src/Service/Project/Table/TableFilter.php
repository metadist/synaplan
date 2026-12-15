<?php

declare(strict_types=1);

namespace App\Service\Project\Table;

/**
 * One filter of a table question (PJ87), checked and ready to test a cell.
 *
 * The kind says how the cell is compared: as text, as a number, as a date
 * (the value is a date key, or a year or a month of one), or as a text in
 * its own order ({@see TableTextOrder}).
 */
final readonly class TableFilter
{
    public const TEXT = 'text';
    public const NUMBER = 'number';
    public const DATE = 'date';
    public const ORDERED_TEXT = 'ordered_text';

    public function __construct(
        public int $index,
        public string $op,
        public string $value,
        public string $kind,
        public string $label,
        public ?int $number = null,
        public ?TableDates $dates = null,
        public ?TableTextOrder $order = null,
    ) {
    }

    /**
     * Whether the cell passes, or null when it holds no number or no date to compare,
     * so the row is left out and the answer names it.
     */
    public function passes(string $cell): ?bool
    {
        $cell = trim($cell);
        if ('empty' === $this->op || 'not_empty' === $this->op) {
            return ('' === $cell) === ('empty' === $this->op);
        }
        if ('contains' === $this->op) {
            return '' !== $this->value && false !== mb_stripos($cell, $this->value);
        }
        if ('=' === $this->op || '!=' === $this->op) {
            return $this->equal($cell) === ('=' === $this->op);
        }
        if ('' === $cell) {
            return false;
        }
        $order = $this->order($cell);
        if (null === $order) {
            return null;
        }

        return match ($this->op) {
            '<' => $order < 0,
            '<=' => $order <= 0,
            '>' => $order > 0,
            default => $order >= 0,
        };
    }

    private function equal(string $cell): bool
    {
        if (self::DATE === $this->kind) {
            $key = $this->dates?->key($cell);

            return null !== $key && str_starts_with($key, $this->value);
        }
        if (TableQuery::folded($cell) === TableQuery::folded($this->value)) {
            return true;
        }
        $left = TableNumbers::read($cell);
        $right = TableNumbers::read($this->value);

        return null !== $left && null !== $right && $left[0] === $right[0];
    }

    private function order(string $cell): ?int
    {
        if (self::NUMBER === $this->kind) {
            $read = TableNumbers::read($cell);

            return null === $read ? null : $read[0] <=> $this->number;
        }
        if (self::DATE === $this->kind) {
            $key = $this->dates?->key($cell);

            return null === $key ? null : strcmp(substr($key, 0, \strlen($this->value)), $this->value) <=> 0;
        }

        return $this->order?->compare($cell);
    }
}
