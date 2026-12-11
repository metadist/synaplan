<?php

declare(strict_types=1);

namespace App\Tests\Architecture\Support;

/**
 * The three size numbers of a PHP source file, read from the token stream.
 *
 * - lines of the file
 * - parameters of every constructor (one per class in the file)
 * - lines of every function or method body, from the `function` keyword to
 *   the closing brace
 *
 * Lines are lines of code. A line that holds only a comment is left out, in
 * the file and in a method, so a note never counts against a size limit. A
 * blank line counts, and so does a line with code and a comment.
 *
 * Pure PHP (`PhpToken`), no dependency. Used by {@see \App\Tests\Architecture\SizeRatchetTest}
 * and by `make metrics`. {@see SourceNotes} reads the declarations found here
 * to check their notes. A closure is not a method and is not counted; an
 * abstract or interface method has no body and is not counted.
 */
final class SourceMetrics
{
    /** Scope name for `new class { … }`; its methods are not the enclosing class's. */
    public const ANONYMOUS = '{anonymous}';

    /**
     * @param array<string, int>                                                              $constructorParams "Class" => parameter count
     * @param array<string, int>                                                              $methodLines       "Class::method" => lines; "::function" for a free function
     * @param list<\PhpToken>                                                                 $tokens            the token stream the numbers were read from
     * @param list<array{name: string, index: int}>                                           $classes           every named class, interface, trait and enum, with the index of its keyword token
     * @param list<array{name: string, index: int, bodyStart: int, bodyEnd: int, lines: int}> $methods           every function with a body: its "Class::method" name, the indexes of its `function` keyword and of its braces, and its lines
     * @param array<int, true>                                                                $commentOnlyLines  the numbers of the lines that hold only a comment
     */
    private function __construct(
        public readonly int $lines,
        public readonly array $constructorParams,
        public readonly array $methodLines,
        public readonly array $tokens,
        public readonly array $classes,
        public readonly array $methods,
        private readonly array $commentOnlyLines,
    ) {
    }

    /**
     * The lines of code from line $first to line $last, both included: every
     * line but the ones that hold only a comment. 0 when $last is before $first.
     */
    public function codeLinesBetween(int $first, int $last): int
    {
        return self::countCodeLines($first, $last, $this->commentOnlyLines);
    }

    public static function ofFile(string $path): self
    {
        $code = file_get_contents($path);
        if (false === $code) {
            throw new \RuntimeException("Cannot read {$path}");
        }

        return self::ofCode($code);
    }

    /**
     * Measures $code in one walk over its tokens: every class with its
     * constructor, and every function with a body from its `function`
     * keyword to its closing brace.
     */
    public static function ofCode(string $code): self
    {
        $tokens = \PhpToken::tokenize($code);
        $count = count($tokens);
        $commentOnlyLines = self::commentOnlyLines($tokens);

        $constructorParams = [];
        $methodLines = [];
        $classes = [];
        $methods = [];
        $depth = 0;
        /** @var list<array{0: string, 1: int}> $classStack name and the brace depth outside the class body */
        $classStack = [];
        $currentClass = '';

        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];

            if ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM])) {
                $previous = self::previousMeaningful($tokens, $i);
                if (null !== $previous && $previous->is(T_DOUBLE_COLON)) {
                    continue; // Foo::class
                }
                if (null !== $previous && $previous->is(T_NEW)) {
                    $classStack[] = [self::ANONYMOUS, $depth];
                    $currentClass = self::ANONYMOUS;
                    continue;
                }
                $name = self::nextMeaningful($tokens, $i);
                if (null !== $name && $name->is(T_STRING)) {
                    $classStack[] = [$name->text, $depth];
                    $currentClass = $name->text;
                    $classes[] = ['name' => $name->text, 'index' => $i];
                }
                continue;
            }

            if ($token->is('{') || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                ++$depth;
                continue;
            }
            if ($token->is('}')) {
                --$depth;
                if ([] !== $classStack && $depth === $classStack[count($classStack) - 1][1]) {
                    array_pop($classStack);
                    $currentClass = [] === $classStack ? '' : $classStack[count($classStack) - 1][0];
                }
                continue;
            }

            if (!$token->is(T_FUNCTION)) {
                continue;
            }

            $nameToken = self::nextMeaningful($tokens, $i);
            if (null === $nameToken || !$nameToken->is(T_STRING)) {
                continue; // closure: `function (` or `function &(`
            }
            $method = $nameToken->text;
            $startLine = $token->line;

            // Parameter list.
            $open = self::indexOfNext($tokens, $i, '(');
            if (null === $open) {
                continue;
            }
            [$close, $params] = self::countTopLevelParameters($tokens, $open);

            if ('__construct' === $method) {
                $constructorParams[$currentClass] = $params;
            }

            // Body: the first `{` or `;` after the parameter list (return
            // types and attributes cannot contain braces).
            $bodyStart = null;
            for ($j = $close + 1; $j < $count; ++$j) {
                if ($tokens[$j]->is('{')) {
                    $bodyStart = $j;
                    break;
                }
                if ($tokens[$j]->is(';')) {
                    break;
                }
            }
            if (null === $bodyStart) {
                continue; // abstract / interface method
            }

            $bodyDepth = 0;
            $bodyEnd = $bodyStart;
            for ($j = $bodyStart; $j < $count; ++$j) {
                $t = $tokens[$j];
                if ($t->is('{') || $t->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                    ++$bodyDepth;
                } elseif ($t->is('}')) {
                    --$bodyDepth;
                    if (0 === $bodyDepth) {
                        $bodyEnd = $j;
                        break;
                    }
                }
            }

            $lines = self::countCodeLines($startLine, $tokens[$bodyEnd]->line, $commentOnlyLines);
            $methodLines[$currentClass.'::'.$method] = $lines;
            $methods[] = ['name' => $currentClass.'::'.$method, 'index' => $i, 'bodyStart' => $bodyStart, 'bodyEnd' => $bodyEnd, 'lines' => $lines];
        }

        $fileLines = substr_count($code, "\n") + ('' === $code || str_ends_with($code, "\n") ? 0 : 1);

        return new self($fileLines - count($commentOnlyLines), $constructorParams, $methodLines, $tokens, $classes, $methods, $commentOnlyLines);
    }

    /**
     * The lines that hold a comment and nothing else. A comment of several
     * lines counts on each of them; a line it shares with code does not count.
     *
     * @param list<\PhpToken> $tokens
     *
     * @return array<int, true> line number => true
     */
    private static function commentOnlyLines(array $tokens): array
    {
        $comment = [];
        $code = [];

        // Sort every line a token reaches into "holds a comment" or "holds
        // code". A token that ends with its line break ends on that line.
        foreach ($tokens as $token) {
            if ($token->is(T_WHITESPACE)) {
                continue;
            }
            $last = $token->line + substr_count($token->text, "\n") - (str_ends_with($token->text, "\n") ? 1 : 0);
            for ($line = $token->line; $line <= $last; ++$line) {
                if ($token->is([T_COMMENT, T_DOC_COMMENT])) {
                    $comment[$line] = true;
                } else {
                    $code[$line] = true;
                }
            }
        }

        return array_diff_key($comment, $code);
    }

    /**
     * @param array<int, true> $commentOnlyLines
     */
    private static function countCodeLines(int $first, int $last, array $commentOnlyLines): int
    {
        $lines = 0;
        for ($line = $first; $line <= $last; ++$line) {
            if (!isset($commentOnlyLines[$line])) {
                ++$lines;
            }
        }

        return $lines;
    }

    /**
     * @param list<\PhpToken> $tokens
     *
     * @return array{0: int, 1: int} index of the closing `)` and the parameter count
     */
    private static function countTopLevelParameters(array $tokens, int $open): array
    {
        $count = count($tokens);
        $depth = 0;
        $commas = 0;
        $sawParameter = false;
        $lastMeaningfulWasComma = false;

        for ($j = $open; $j < $count; ++$j) {
            $t = $tokens[$j];
            if ($t->is(['(', '[', '{']) || $t->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE])) {
                ++$depth;
                if ($j !== $open) {
                    $sawParameter = true;
                    $lastMeaningfulWasComma = false;
                }
                continue;
            }
            if ($t->is([')', ']', '}'])) {
                --$depth;
                if (0 === $depth) {
                    $params = $sawParameter ? $commas + 1 - ($lastMeaningfulWasComma ? 1 : 0) : 0;

                    return [$j, $params];
                }
                $lastMeaningfulWasComma = false;
                continue;
            }
            if ($t->isIgnorable()) {
                continue;
            }
            if (1 === $depth && $t->is(',')) {
                ++$commas;
                $lastMeaningfulWasComma = true;
                continue;
            }
            $sawParameter = true;
            $lastMeaningfulWasComma = false;
        }

        return [$count - 1, $sawParameter ? $commas + 1 : 0];
    }

    /**
     * @param list<\PhpToken> $tokens
     */
    private static function nextMeaningful(array $tokens, int $from): ?\PhpToken
    {
        $count = count($tokens);
        for ($j = $from + 1; $j < $count; ++$j) {
            if (!$tokens[$j]->isIgnorable()) {
                return $tokens[$j];
            }
        }

        return null;
    }

    /**
     * @param list<\PhpToken> $tokens
     */
    private static function previousMeaningful(array $tokens, int $from): ?\PhpToken
    {
        for ($j = $from - 1; $j >= 0; --$j) {
            if (!$tokens[$j]->isIgnorable()) {
                return $tokens[$j];
            }
        }

        return null;
    }

    /**
     * @param list<\PhpToken> $tokens
     */
    private static function indexOfNext(array $tokens, int $from, string $text): ?int
    {
        $count = count($tokens);
        for ($j = $from + 1; $j < $count; ++$j) {
            if ($tokens[$j]->is($text)) {
                return $j;
            }
            if ($tokens[$j]->is(['{', ';'])) {
                return null;
            }
        }

        return null;
    }
}
