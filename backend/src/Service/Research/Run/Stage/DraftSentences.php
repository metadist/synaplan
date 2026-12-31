<?php

declare(strict_types=1);

namespace App\Service\Research\Run\Stage;

use App\Service\Research\Run\Ledger\PassageText;

/**
 * Splits a draft into the statements the fact-check looks at. Headings,
 * the sources section, table rules and table headers are skipped. A table
 * row is one statement, whatever full stops its cells hold: "feat." or two
 * sentences in a cell do not break the row apart. Which lines are rows is
 * decided in one place, tableRows(). A list marker such as "1." or "-" is not part
 * of a statement, the dot in "12. März", "Mar. 12", "Art. 5", "z. B." or
 * "feat. Rihanna" does not end one, nor does a dot inside a bracket that
 * is still open, as in "(approx. 5 weeks)". A part that starts with a
 * comma or a small letter (after "..." inside a quote) continues the
 * sentence. Markers that stand after the full stop belong to the sentence
 * before them and close it: only punctuation, the emphasis that wraps the
 * sentence, or a bracket that is still open joins what follows to it.
 *
 * A statement from one line is that line's text as written, white space
 * included, so the check finds it in the report again when it removes it.
 */
final class DraftSentences
{
    public const MARKER = '/\[\s*e\d+(?:\s*,\s*e\d+)*\s*\]/i';

    private const SOURCES = '/^#{1,6}\s*(?:sources?|references?|quellen|literatur|fuentes|referencias|r[ée]f[ée]rences|kaynaklar|kaynak[çc]a)\b/iu';
    private const ABBREVIATION_END = '/(?:\b(?:Art|Abs|Buchst|Bst|Nr|Ziff|lit|Kap|Rn|Anh|bzw|ca|vgl|ggf|Mio|Mrd|etc|vs|No|Vol|Sec|Ch|pp|ff|Dr|Prof|St|Mr|Mrs|Ms|Mme|cf|al|feat|Feat)|\b\p{L}|(?<![\d.])\d{1,2})\.$/u';
    private const CONTINUES = '/^(?:[,;:)\]]|\p{Ll})/u';
    private const CONTINUES_AFTER_MARKERS = '/^[,;:)\]]/u';
    /** Markers, alone or in a bracket that holds only markers: "[e1]", "([e1], [e2])". */
    private const MARKER_RUN = '(?:\[\s*e\d+(?:\s*,\s*e\d+)*\s*\]|\(\s*\[\s*e\d+(?:\s*,\s*e\d+)*\s*\](?:\s*[,;]?\s*\[\s*e\d+(?:\s*,\s*e\d+)*\s*\])*\s*\))';
    private const MARKER_BRACKET = '/\(\s*\[\s*e\d+(?:\s*,\s*e\d+)*\s*\](?:\s*[,;]?\s*\[\s*e\d+(?:\s*,\s*e\d+)*\s*\])*\s*\)/iu';
    private const LEADING_MARKERS = '/^((?:'.self::MARKER_RUN.'\s*)+)(.*)$/isu';
    private const CLOSING_MARKS = '/^(\*+|_+|~+|`+|"|”)(\s*)(.*)$/su';
    private const BLOCK_START = '/^(?:#{1,6}\s|[-*+•]\s|\d{1,3}[.)]\s|>|`{3}|~{3})/u';
    private const WORD = '/[\p{L}\p{N}]/u';
    /** How far back an open bracket is looked for, so a bracket nobody closed does not swallow the paragraph. */
    private const BRACKET_REACH = 240;
    /** A line that is bold as a whole stands for a heading, below the six real levels. */
    private const BOLD_LINE = '/^(\*\*|__)(?:(?!\1).)+\1:?$/u';
    private const BOLD_LEVEL = 7;
    /** "Tomorrow:" before a list or a table. */
    private const OPENS = '/:(?:\*\*|__)?$/u';
    private const CONTEXT_CHARS = 400;
    private const LIST_MARKER = '/^(?:[-*+•]|\d{1,3}[.)])\s+/u';
    public const TABLE_RULE = '/^\|?\s*:?-{3,}:?\s*(?:\|\s*:?-{3,}:?\s*)*\|?$/';

    /**
     * @return list<string>
     */
    public static function split(string $report): array
    {
        return array_column(self::placed($report), 'sentence');
    }

    /**
     * The statements, each with the text that says what it is about: the
     * headings above it, the line that opens its list or table, the column
     * titles, and what stands before it in the same line. "At most 5 °C"
     * names no day without them.
     *
     * @return list<array{sentence: string, context: string}>
     */
    public static function placed(string $report): array
    {
        $lines = preg_split("/\r\n|\r|\n/u", $report) ?: [];
        $out = [];
        $inSources = false;
        $headings = [];
        $opening = '';
        $columns = '';
        $rows = self::tableRows($lines);
        foreach ($lines as $index => $line) {
            $trimmed = trim($line);
            if (str_starts_with($trimmed, '#')) {
                $inSources = 1 === preg_match(self::SOURCES, $trimmed);
                $headings = self::under($headings, strspn($trimmed, '#'), ltrim($trimmed, '# '));
                $opening = '';
                continue;
            }
            if ($inSources || '' === $trimmed || self::isTableRule($trimmed)) {
                continue;
            }
            // A row stays a row when a dividing line follows it directly.
            if (isset($rows[$index])) {
                $out[] = ['sentence' => $trimmed, 'context' => self::context([...$headings, $opening, $columns])];
                continue;
            }
            if (self::isTableRule(trim($lines[$index + 1] ?? ''))) {
                $columns = $trimmed;
                continue;
            }
            $isItem = 1 === preg_match(self::LIST_MARKER, $trimmed);
            $trimmed = preg_replace(self::LIST_MARKER, '', $trimmed) ?? $trimmed;
            $opening = $isItem ? $opening : '';
            $before = '';
            foreach (self::sentencesOf($trimmed) as $part) {
                $markersOnly = '' === trim(self::withoutMarkers($part));
                if ($markersOnly && [] !== $out) {
                    $out[array_key_last($out)]['sentence'] .= ' '.$part;
                    continue;
                }
                $out[] = ['sentence' => $part, 'context' => self::context([...$headings, $opening, $before])];
                $before .= ' '.$part;
            }
            if (1 === preg_match(self::BOLD_LINE, self::bare($trimmed))) {
                $headings = self::under($headings, self::BOLD_LEVEL, $trimmed);
                $opening = '';
            } elseif (1 === preg_match(self::OPENS, self::bare($trimmed))) {
                $opening = $trimmed;
            }
        }

        return $out;
    }

    /**
     * The headings a line stands under once this one is read: it replaces
     * those of its own level and below.
     *
     * @param array<int, string> $headings by level
     *
     * @return array<int, string>
     */
    private static function under(array $headings, int $level, string $heading): array
    {
        return array_filter($headings, static fn (int $above): bool => $above < $level, ARRAY_FILTER_USE_KEY) + [$level => $heading];
    }

    /**
     * @param list<string> $parts a long one keeps its end, which is next to the statement
     */
    private static function context(array $parts): string
    {
        $kept = [];
        foreach ($parts as $part) {
            $part = self::bare($part);
            if ('' !== $part) {
                $kept[] = mb_strlen($part) > self::CONTEXT_CHARS ? '… '.mb_substr($part, -self::CONTEXT_CHARS) : $part;
            }
        }

        return implode("\n", $kept);
    }

    /**
     * @return list<string>
     */
    private static function sentencesOf(string $line): array
    {
        // Every second entry is the white space that stood between two parts.
        $parts = preg_split('/(?<=[.!?])(\s+)/u', $line, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $out = [];
        $gap = '';
        for ($i = 0, $count = count($parts); $i < $count; $i += 2) {
            $part = $parts[$i];
            $closed = false;
            // "One. [e1] Two. [e2]" breaks after each full stop, so [e1] opens the second part.
            if ([] !== $out && 1 === preg_match(self::LEADING_MARKERS, $part, $match)) {
                $markers = rtrim($match[1]);
                $out[array_key_last($out)] .= $gap.$markers;
                $gap = substr($match[1], strlen($markers));
                $part = $match[2];
                $closed = true;
                // "**One. [e1]** Two." closes its emphasis right after the marker.
                if ('' === $gap && 1 === preg_match(self::CLOSING_MARKS, $part, $close) && self::closes($out[array_key_last($out)], $close[1])) {
                    $out[array_key_last($out)] .= $close[1];
                    $gap = $close[2];
                    $part = $close[3];
                }
            }
            if ('' !== $part) {
                if ([] !== $out && self::continues($out[array_key_last($out)], $part, $closed)) {
                    $out[array_key_last($out)] .= $gap.$part;
                } else {
                    $out[] = $part;
                }
            }
            $gap = $parts[$i + 1] ?? '';
        }

        return $out;
    }

    /** The text without its citation markers, a bracket that held only markers included. */
    public static function withoutMarkers(string $text): string
    {
        return (string) preg_replace([self::MARKER_BRACKET, self::MARKER], '', $text);
    }

    /** The sentence without citation markers and the space they left before punctuation. */
    public static function bare(string $sentence): string
    {
        $text = self::withoutMarkers($sentence);
        $text = (string) preg_replace('/\s+([,.;:!?])/u', '$1', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * The lines that are rows of a table, by index; a header and its rule
     * line are not. A line that opens and closes with a pipe is always a
     * row. Under a header and a rule line a row may leave the outer pipes
     * out ("Song | Notes" over "--- | ---"); such a table ends at a blank
     * line, at a line without a pipe, or where another block starts: a
     * heading, a list item, a quote, a code fence. Inside a table a line
     * of dashes under a row is a dividing line, so that row is no header.
     *
     * @param list<string> $lines
     *
     * @return array<int, true>
     */
    public static function tableRows(array $lines): array
    {
        $rows = [];
        $inTable = false;
        foreach ($lines as $index => $line) {
            $trimmed = trim($line);
            if (self::isTableRule($trimmed)) {
                $inTable = str_contains($trimmed, '|') && str_contains($lines[$index - 1] ?? '', '|');
                continue;
            }
            if (!$inTable && self::isTableRule(trim($lines[$index + 1] ?? ''))) {
                continue;
            }
            if (!self::isTableRow($trimmed)) {
                $inTable = $inTable && str_contains($trimmed, '|') && 1 !== preg_match(self::BLOCK_START, $trimmed);
                if (!$inTable) {
                    continue;
                }
            }
            $rows[$index] = true;
        }

        return $rows;
    }

    /** A line that opens and closes with a pipe: a table header or one of its rows. */
    public static function isTableRow(string $line): bool
    {
        $line = trim($line);

        return str_starts_with($line, '|') && str_ends_with($line, '|') && strlen($line) > 1;
    }

    /**
     * Emphasis or a quote mark right after a marker closes the statement
     * when the statement opened it and has not closed it yet. Otherwise
     * it opens the next one: "One. [e1]**Two. [e2]**".
     */
    private static function closes(string $statement, string $marks): bool
    {
        return '”' === $marks || 1 === substr_count($statement, $marks) % 2;
    }

    /**
     * Whether a part belongs to the statement before it. After markers
     * that statement is closed, so a small letter starts a new one
     * ("iPhone costs …"), unless a bracket is still open. A part without a
     * letter or a digit is what closes the statement: the emphasis around
     * it, a quote mark, a bracket.
     */
    private static function continues(string $before, string $part, bool $afterMarkers): bool
    {
        if (1 !== preg_match(self::WORD, $part)) {
            return true;
        }

        return $afterMarkers
            ? 1 === preg_match(self::CONTINUES_AFTER_MARKERS, $part) || self::insideBracket($before)
            : self::dotInsideSentence($before, $part);
    }

    private static function dotInsideSentence(string $before, string $after): bool
    {
        if (1 === preg_match(self::CONTINUES, $after)
            || 1 === preg_match(self::ABBREVIATION_END, $before)
            || self::insideBracket($before)) {
            return true;
        }

        return 1 === preg_match('/(?:^|\P{L})(\p{L}+)\.$/u', $before, $tail)
            && PassageText::isMonth($tail[1])
            && 1 === preg_match('/^\d/', $after);
    }

    /** Whether the text ends inside a round bracket, counting brackets inside brackets. */
    private static function insideBracket(string $text): bool
    {
        $depth = 0;
        foreach (mb_str_split(mb_substr($text, -self::BRACKET_REACH)) as $char) {
            if ('(' === $char) {
                ++$depth;
            } elseif (')' === $char && $depth > 0) {
                --$depth;
            }
        }

        return $depth > 0;
    }

    private static function isTableRule(string $line): bool
    {
        return str_contains($line, '-') && 1 === preg_match(self::TABLE_RULE, $line);
    }
}
