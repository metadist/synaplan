<?php

declare(strict_types=1);

namespace App\Tests\Integration\Config\Support;

/**
 * The string values each PHP file of a source tree uses.
 *
 * A file uses a value when it holds the quoted literal outside a constant
 * declaration, or when it refers to a class constant that holds the value
 * (`self::KEY`, `static::KEY`, `SomeConfig::KEY`). Declaring a constant is
 * not a use: a config class can name a setting it never reads. Comments do
 * not count either.
 */
final class StringUses
{
    /**
     * @param list<array{path: string, code: string, uses: array<string, true>}> $files
     */
    private function __construct(private readonly array $files)
    {
    }

    /**
     * @param list<string> $skip path prefixes (absolute) whose files are left out
     */
    public static function of(string $directory, array $skip): self
    {
        $parsed = [];
        $constants = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            \assert($file instanceof \SplFileInfo);
            $path = $file->getPathname();
            if ('php' !== $file->getExtension()) {
                continue;
            }
            $code = (string) file_get_contents($path);
            $tokens = self::parse($code);
            foreach ($tokens['constants'] as $name => $value) {
                $constants[$tokens['class']][$name] = $value;
            }
            foreach ($skip as $prefix) {
                if (str_starts_with($path, $prefix)) {
                    continue 2;
                }
            }
            $parsed[] = ['path' => $path, 'code' => $code] + $tokens;
        }

        $files = [];
        foreach ($parsed as $file) {
            $uses = $file['literals'];
            foreach ($file['references'] as [$class, $name]) {
                $owner = 'self' === $class || 'static' === $class ? $file['class'] : $class;
                if (isset($constants[$owner][$name])) {
                    $uses[$constants[$owner][$name]] = true;
                }
            }
            $files[] = ['path' => $file['path'], 'code' => $file['code'], 'uses' => $uses];
        }

        return new self($files);
    }

    /**
     * Whether one file uses every value given.
     */
    public function usedTogether(string ...$values): bool
    {
        foreach ($this->files as $file) {
            if ([] === array_diff_key(array_flip($values), $file['uses'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a file whose code contains $marker uses $value.
     */
    public function usedWhere(string $marker, string $value): bool
    {
        foreach ($this->files as $file) {
            if (isset($file['uses'][$value]) && str_contains($file['code'], $marker)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{class: string, constants: array<string, string>, literals: array<string, true>, references: list<array{string, string}>}
     */
    private static function parse(string $code): array
    {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($code),
            static fn (\PhpToken $token): bool => !$token->is([\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT]),
        ));
        $class = '';
        $constants = [];
        $literals = [];
        $references = [];
        $declared = [];

        foreach ($tokens as $i => $token) {
            if ($token->is([\T_CLASS, \T_INTERFACE, \T_TRAIT, \T_ENUM]) && '' === $class && ($tokens[$i + 1] ?? null)?->is(\T_STRING)) {
                $class = $tokens[$i + 1]->text;
            }
            if ($token->is([\T_CONST, \T_CASE])) {
                // const NAME = 'value', NAME2 = 'value'; (an optional type comes first)
                for ($j = $i + 1; isset($tokens[$j]) && !\in_array($tokens[$j]->text, [';', '{'], true); ++$j) {
                    $next = $tokens[$j + 1] ?? null;
                    $value = $tokens[$j + 2] ?? null;
                    $after = $tokens[$j + 3] ?? null;
                    if ($tokens[$j]->is(\T_STRING) && '=' === $next?->text && $value?->is(\T_CONSTANT_ENCAPSED_STRING) && \in_array($after?->text, [',', ';'], true)) {
                        $constants[$tokens[$j]->text] = self::unquote($value->text);
                        $declared[$j + 2] = true;
                    }
                }
            }
            if ($token->is(\T_DOUBLE_COLON) && ($tokens[$i + 1] ?? null)?->is(\T_STRING) && 'class' !== $tokens[$i + 1]->text) {
                $owner = $tokens[$i - 1] ?? null;
                if (null !== $owner && $owner->is([\T_STRING, \T_STATIC, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED])) {
                    $segments = explode('\\', $owner->text);
                    $references[] = [end($segments), $tokens[$i + 1]->text];
                }
            }
        }
        foreach ($tokens as $i => $token) {
            if ($token->is(\T_CONSTANT_ENCAPSED_STRING) && !isset($declared[$i])) {
                $literals[self::unquote($token->text)] = true;
            }
        }

        return ['class' => $class, 'constants' => $constants, 'literals' => $literals, 'references' => $references];
    }

    private static function unquote(string $literal): string
    {
        return substr($literal, 1, -1);
    }
}
