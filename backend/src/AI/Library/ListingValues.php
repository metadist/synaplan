<?php

declare(strict_types=1);

namespace App\AI\Library;

/**
 * Reads one typed value out of a decoded list row. A value of the wrong type
 * is absent, never guessed.
 */
final class ListingValues
{
    /**
     * @return list<string>
     */
    public static function strings(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }

    public static function text(mixed $value): ?string
    {
        return is_string($value) && '' !== trim($value) ? trim($value) : null;
    }

    public static function positiveInt(mixed $value): ?int
    {
        return is_int($value) && $value > 0 ? $value : null;
    }

    /** A price already in USD per million: a finite number of zero or more. */
    public static function price(mixed $value): ?float
    {
        if (!is_int($value) && !is_float($value)) {
            return null;
        }

        $value = (float) $value;

        return is_finite($value) && $value >= 0.0 ? $value : null;
    }

    public static function percent(mixed $value): ?float
    {
        return is_int($value) || is_float($value) ? round((float) $value, 2) : null;
    }

    public static function bool(mixed $value): ?bool
    {
        return is_bool($value) ? $value : null;
    }

    /** `Y-m-d` from a date or a timestamp string. */
    public static function date(mixed $value): ?string
    {
        $value = self::text($value);

        return null !== $value && 1 === preg_match('/^\d{4}-\d{2}-\d{2}/', $value) ? substr($value, 0, 10) : null;
    }

    /** Lower case; `unknown` is no answer. */
    public static function quantization(mixed $value): ?string
    {
        $value = self::text($value);

        return null === $value || 'unknown' === strtolower($value) ? null : strtolower($value);
    }

    /**
     * @return array<string, mixed>
     */
    public static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
