<?php

declare(strict_types=1);

namespace App\Tests\Architecture\Support;

/**
 * The notes a PHP source file is missing, by the rule in docs/CODE_NOTES.md:
 *
 * 1. a class, an interface, a trait and an enum has an intro
 * 2. a public method with a body of more than 5 lines has a method note, and
 *    so has every method of 30 lines or more
 * 3. a method of 30 lines or more has a block note inside
 *
 * Reads the declarations and their sizes from {@see SourceMetrics}, so "30
 * lines" is the number the size ratchet measures: lines of code from the
 * `function` keyword to the closing brace. Used by {@see CodeNotesOffenders}
 * for the notes ledger. It can tell that a note is there, not that it is true.
 */
final class SourceNotes
{
    public const LONG_METHOD_LINES = 30;
    public const BODY_LINES_WITHOUT_NOTE = 5;

    /** The start of a comment line that is a tag, a tool instruction or a reminder, not a sentence about the code. */
    private const NOT_A_NOTE = '/^(@|\{@inheritdoc\}|phpstan-|phpcs:|psalm-|noinspection\b|todo\b|fixme\b)/i';

    /** What may stand between a doc comment and the keyword of the declaration it belongs to, attributes aside. */
    private const HEAD_TOKENS = [T_WHITESPACE, T_COMMENT, T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_ABSTRACT, T_FINAL, T_READONLY];

    /**
     * What $code is missing, one sentence per missing note with its line:
     * the intros first, then the methods from top to bottom. Empty when the
     * file meets the rule.
     *
     * @return list<string>
     */
    public static function missingIn(string $code): array
    {
        $metrics = SourceMetrics::ofCode($code);
        $tokens = $metrics->tokens;
        $missing = [];

        // Rule 1: the doc comment above each class, interface, trait and enum.
        foreach ($metrics->classes as $class) {
            if (!self::head($tokens, $class['index'])['noted']) {
                $missing[] = sprintf('line %d: %s has no intro', $tokens[$class['index']]->line, $class['name']);
            }
        }

        // Rules 2 and 3: the doc comment above each method that needs one,
        // and a `//` line inside each long method.
        foreach ($metrics->methods as $method) {
            $line = $tokens[$method['index']]->line;
            $head = self::head($tokens, $method['index']);
            $long = $method['lines'] >= self::LONG_METHOD_LINES;
            $body = $metrics->codeLinesBetween($tokens[$method['bodyStart']]->line + 1, $tokens[$method['bodyEnd']]->line - 1);

            if (!$head['noted'] && ($long || ($head['public'] && $body > self::BODY_LINES_WITHOUT_NOTE))) {
                $missing[] = sprintf('line %d: %s() has no method note', $line, $method['name']);
            }
            if ($long && !self::hasBlockNote($metrics, $method['bodyStart'], $method['bodyEnd'])) {
                $missing[] = sprintf('line %d: %s() has %d lines and no block note inside', $line, $method['name'], $method['lines']);
            }
        }

        return $missing;
    }

    /**
     * Whether a comment says something about the code: at least one of its
     * lines holds words and is not a tag (`@return`), an instruction to a
     * tool (PHPStan, the code sniffer) or a reminder (`TODO`).
     */
    public static function saysSomething(string $comment): bool
    {
        foreach (preg_split('/\R/', $comment) ?: [] as $line) {
            $text = trim($line, " \t/*");
            if (1 !== preg_match(self::NOT_A_NOTE, $text) && 1 === preg_match('/\pL/u', $text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reads the head of a declaration backwards from its keyword: over its
     * modifiers and attributes to the doc comment above it, if there is one.
     *
     * @param list<\PhpToken> $tokens
     * @param int             $index  the `class`, `interface`, `trait`, `enum` or `function` token
     *
     * @return array{noted: bool, public: bool} whether a doc comment that says something stands above, and whether no modifier makes the declaration private or protected
     */
    private static function head(array $tokens, int $index): array
    {
        $public = true;
        for ($i = $index - 1; $i >= 0; --$i) {
            $token = $tokens[$i];
            if ($token->is(T_DOC_COMMENT)) {
                return ['noted' => self::saysSomething($token->text), 'public' => $public];
            }
            if ($token->is(']')) {
                $i = self::attributeStart($tokens, $i);
                continue;
            }
            if (!$token->is(self::HEAD_TOKENS)) {
                break;
            }
            $public = $public && !$token->is([T_PRIVATE, T_PROTECTED]);
        }

        return ['noted' => false, 'public' => $public];
    }

    /**
     * The index of the `#[` that the `]` at $close ends. An array inside the
     * attribute has brackets of its own, so the brackets are counted.
     *
     * @param list<\PhpToken> $tokens
     */
    private static function attributeStart(array $tokens, int $close): int
    {
        $depth = 0;
        for ($i = $close; $i >= 0; --$i) {
            if ($tokens[$i]->is(']')) {
                ++$depth;
            } elseif ($tokens[$i]->is('[') || $tokens[$i]->is(T_ATTRIBUTE)) {
                --$depth;
                if (0 === $depth) {
                    return $i;
                }
            }
        }

        return 0;
    }

    /**
     * Whether a `//` comment on a line of its own that says something stands
     * between the braces at $bodyStart and $bodyEnd.
     */
    private static function hasBlockNote(SourceMetrics $metrics, int $bodyStart, int $bodyEnd): bool
    {
        for ($i = $bodyStart + 1; $i < $bodyEnd; ++$i) {
            $token = $metrics->tokens[$i];
            $alone = 0 === $metrics->codeLinesBetween($token->line, $token->line);
            if ($alone && $token->is(T_COMMENT) && str_starts_with($token->text, '//') && self::saysSomething($token->text)) {
                return true;
            }
        }

        return false;
    }
}
