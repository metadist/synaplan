<?php

declare(strict_types=1);

namespace App\Service\Usage;

/**
 * The price of one input token and one output token, from a catalog price
 * and its unit.
 *
 * A unit that counts characters, images, seconds or requests prices no
 * token. Tokens used on such a side are not billed, and the side is listed
 * in {@see $refused}: the caller logs the row and stores it as "price
 * unknown". A side without a price or without tokens is never refused,
 * because there is nothing to bill on it.
 */
final readonly class TokenRates
{
    public const INPUT = 'in';
    public const OUTPUT = 'out';

    /**
     * @param list<self::INPUT|self::OUTPUT> $refused the sides whose tokens are not billed
     */
    private function __construct(
        public float $input,
        public float $output,
        public array $refused,
    ) {
    }

    public static function of(float $priceIn, string $inUnit, float $priceOut, string $outUnit, bool $inputUsed, bool $outputUsed): self
    {
        $input = self::perToken($priceIn, $inUnit);
        $output = self::perToken($priceOut, $outUnit);

        $refused = [];
        if (null === $input && $priceIn > 0.0 && $inputUsed) {
            $refused[] = self::INPUT;
        }
        if (null === $output && $priceOut > 0.0 && $outputUsed) {
            $refused[] = self::OUTPUT;
        }

        return new self($input ?? 0.0, $output ?? 0.0, $refused);
    }

    /**
     * Null when the unit does not count tokens.
     */
    public static function perToken(float $price, string $unit): ?float
    {
        return match (strtolower($unit)) {
            'per1m', 'per1mtokens' => $price / 1_000_000,
            'per1k', 'per1000' => $price / 1_000,
            'per1' => $price,
            default => null,
        };
    }
}
