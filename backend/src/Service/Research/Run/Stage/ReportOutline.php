<?php

declare(strict_types=1);

namespace App\Service\Research\Run\Stage;

/**
 * What a line of a report stands under, read from top to bottom: headings,
 * a bold line, a line that opens a list or a table, the list item above a
 * nested one, the column titles, and what stands before it in the same
 * paragraph. Each of them has a rank, and a new one ends all of its own
 * rank and below.
 */
final class ReportOutline
{
    /** Headings have the ranks 1 to 6. */
    private const BOLD = 7;
    private const OPENING = 8;
    /** Plus the indentation of the item. */
    private const ITEM = 9;
    private const COLUMNS = PHP_INT_MAX;

    private const BOLD_LINE = '/^(\*\*|__)(?:(?!\1).)+\1:?$/u';
    /** "**It rains.**", but not "**Friday, 1.1.**". */
    private const BOLD_SENTENCE = '/[^\d]\.(?:\*\*|__):?$/u';
    private const OPENS = '/:(?:\*\*|__)?$/u';
    private const MAX_CHARS = 400;

    /** @var array<int, string> by rank, the outermost first */
    private array $above = [];
    private string $block = '';
    private int $rank = self::OPENING;
    private bool $cited = false;

    public function heading(int $level, string $text): void
    {
        $this->endBlock();
        $this->put($level, $text);
    }

    public function columns(int $indent, string $titles): void
    {
        $this->endBlock();
        $this->drop(self::ITEM + $indent);
        $this->put(self::COLUMNS, $titles);
    }

    public function row(): void
    {
        $this->endBlock();
        if (!isset($this->above[self::COLUMNS])) {
            $this->drop(self::ITEM);
        }
    }

    public function blank(): void
    {
        $this->endBlock();
        $this->drop(self::COLUMNS);
    }

    public function item(int $indent): void
    {
        $this->endBlock();
        $this->rank = self::ITEM + $indent;
        $this->drop($this->rank);
    }

    /** A line of a paragraph. Right under another line it goes on with that one, unless one of them is bold as a whole. */
    public function text(int $indent, string $line): void
    {
        if ($this->rank < self::ITEM && self::isBold($this->block) || self::isBold(DraftSentences::bare($line))) {
            $this->endBlock();
        }
        if ('' === $this->block) {
            $this->rank = $indent > 0 ? self::ITEM + $indent : self::OPENING;
            $this->drop($this->rank);
        }
    }

    public function sentence(string $sentence): void
    {
        $this->cited = $this->cited || 1 === preg_match(DraftSentences::MARKER, $sentence);
        $this->block = trim($this->block.' '.DraftSentences::bare($sentence));
    }

    /** One line per rank. A long one keeps its end, which is next to the statement. */
    public function context(): string
    {
        $lines = [];
        foreach ([...$this->above, $this->block] as $text) {
            if ('' !== $text) {
                $lines[] = mb_strlen($text) > self::MAX_CHARS ? '… '.mb_substr($text, -self::MAX_CHARS) : $text;
            }
        }

        return implode("\n", $lines);
    }

    /** Once a line or paragraph is over, it can stand above what follows. */
    private function endBlock(): void
    {
        $block = $this->block;
        if ('' !== $block) {
            if ($this->rank >= self::ITEM) {
                $this->put($this->rank, $block);
            } elseif (self::isBold($block)) {
                $this->drop(self::BOLD);
                if (!$this->cited && 1 !== preg_match(self::BOLD_SENTENCE, $block)) {
                    $this->put(self::BOLD, $block);
                }
            } elseif (1 === preg_match(self::OPENS, $block)) {
                $this->put(self::OPENING, $block);
            }
        }
        $this->block = '';
        $this->cited = false;
    }

    private static function isBold(string $line): bool
    {
        return 1 === preg_match(self::BOLD_LINE, $line);
    }

    private function put(int $rank, string $text): void
    {
        $this->drop($rank);
        $this->above[$rank] = DraftSentences::bare($text);
    }

    private function drop(int $rank): void
    {
        $this->above = array_filter($this->above, static fn (int $above): bool => $above < $rank, ARRAY_FILTER_USE_KEY);
    }
}
