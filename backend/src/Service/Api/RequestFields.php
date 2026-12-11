<?php

declare(strict_types=1);

namespace App\Service\Api;

/**
 * Strict readers for request body fields. A missing field and an explicit
 * `null` both read as null. A field that is present with the wrong type or
 * outside its range throws {@see InvalidRequestField}: nothing is cast, so
 * the string "false" is not true and "abc" is not 0.
 */
final class RequestFields
{
    /** Largest JSON body a gateway route decodes (the same cap as OpenAI). */
    public const MAX_BODY_BYTES = 50 * 1024 * 1024;

    private function __construct()
    {
    }

    public static function bodyTooLarge(string $raw): bool
    {
        return \strlen($raw) > self::MAX_BODY_BYTES;
    }

    /**
     * Read a field of a nested object, naming it by its full path
     * (`thinking.budget_tokens`) when it is refused.
     *
     * @template T
     *
     * @param callable(): T $read
     *
     * @return T
     */
    public static function nested(string $parent, callable $read): mixed
    {
        try {
            return $read();
        } catch (InvalidRequestField $e) {
            $path = $parent.'.'.$e->param;
            throw new InvalidRequestField($path, $path.substr($e->getMessage(), \strlen($e->param)));
        }
    }

    /**
     * @param array<string, mixed> $body
     */
    public static function number(array $body, string $key, float $min, float $max): ?float
    {
        $value = $body[$key] ?? null;
        if (null === $value) {
            return null;
        }
        if ((!\is_int($value) && !\is_float($value)) || is_nan((float) $value) || $value < $min || $value > $max) {
            throw new InvalidRequestField($key, sprintf('%s must be a number between %s and %s.', $key, self::format($min), self::format($max)));
        }

        return (float) $value;
    }

    /**
     * @param array<string, mixed> $body
     */
    public static function integer(array $body, string $key, int $min, int $max): ?int
    {
        $value = $body[$key] ?? null;
        if (null === $value) {
            return null;
        }
        if (\is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX) {
            $value = (int) $value;
        }
        if (!\is_int($value) || $value < $min || $value > $max) {
            throw new InvalidRequestField($key, sprintf('%s must be a whole number between %d and %d.', $key, $min, $max));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $body
     */
    public static function boolean(array $body, string $key): ?bool
    {
        $value = $body[$key] ?? null;
        if (null !== $value && !\is_bool($value)) {
            throw new InvalidRequestField($key, sprintf('%s must be true or false.', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $body
     */
    public static function string(array $body, string $key, int $maxLength): ?string
    {
        $value = $body[$key] ?? null;
        if (null === $value) {
            return null;
        }
        if (!\is_string($value) || mb_strlen($value) > $maxLength) {
            throw new InvalidRequestField($key, sprintf('%s must be a string of at most %d characters.', $key, $maxLength));
        }

        return $value;
    }

    private static function format(float $value): string
    {
        return rtrim(rtrim(sprintf('%.2f', $value), '0'), '.');
    }
}
