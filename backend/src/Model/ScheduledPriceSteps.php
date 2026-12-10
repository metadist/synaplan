<?php

declare(strict_types=1);

namespace App\Model;

/**
 * Prices a provider has announced for a fixed date.
 *
 * A provider sometimes publishes both sides of a price change in advance
 * ("$2.00 through November 30, 2026. $4.00 starting December 1, 2026."). The
 * catalog row carries the earlier price; an entry here records the date and
 * the later one. Before the date the earlier price applies, from the date on
 * the later one.
 *
 * Two readers use it:
 *   - {@see ModelCatalog::all()} hands out the price in force, so a seed run
 *     writes it to BMODELS and a fresh install starts on it.
 *   - CostCalculationService asks per request, with the request's own time, so
 *     billing switches at the date even while BMODELS still holds the other
 *     side (no deploy since the date, or a LiteLLM sync that moved early or
 *     late).
 *
 * A stored price that is neither side of the step is left alone: an operator
 * or a price sync set it on purpose, and it stays theirs.
 *
 * Entries are keyed by canonical provider plus upstream model id, the same key
 * as {@see ModelCatalog::litellmDeviationKey()}, so a reseller offering the
 * same model id under its own price list is never touched. Prices are USD in
 * the entry's `unit`: `per1M` for a per-token row (per 1M tokens), `perChar`
 * for a text-to-speech row billed by the characters it speaks. A stored price
 * in any other unit is left alone. The step starts at 00:00 UTC of
 * `effectiveFrom`: providers do not publish the hour, and UTC is the earliest
 * reading, so a request is never billed below the rate the provider charges
 * for it.
 *
 * Once a step is in force everywhere, fold it into the catalog row (make the
 * later price the row's price) and delete the entry.
 */
final class ScheduledPriceSteps
{
    private const PRICE_EPSILON = 1e-9;

    /** The stored unit spellings, lowercased, that each step unit accepts. */
    private const UNIT_SPELLINGS = [
        'per1M' => ['per1m', 'per1mtokens'],
        'perChar' => ['perchar'],
    ];

    /**
     * The `json.mode_prices` key a row of that unit repeats its input price
     * under (the drift check reads it there). It follows the step together
     * with `priceIn`.
     */
    private const MODE_PRICE_OF_PRICE_IN = [
        'perChar' => 'input_cost_per_character',
    ];

    private const GOOGLE_PRICING_URL = 'https://aistudio.google.com/docs/pricing';

    /** @var array<string, \DateTimeImmutable> 00:00 UTC of each `effectiveFrom` */
    private static array $startsAt = [];

    /**
     * @var array<string, array{
     *     effectiveFrom: string,
     *     unit: 'per1M'|'perChar',
     *     before: array{priceIn: float, priceOut: float, cacheRead: ?float},
     *     after: array{priceIn: float, priceOut: float, cacheRead: ?float},
     *     source: string,
     *     verifiedOn: string
     * }>
     */
    private const STEPS = [
        'google:gemini-4-carbon' => [
            'effectiveFrom' => '2026-12-01',
            'unit' => 'per1M',
            'before' => ['priceIn' => 2.0, 'priceOut' => 10.0, 'cacheRead' => 0.10],
            'after' => ['priceIn' => 4.0, 'priceOut' => 20.0, 'cacheRead' => 0.20],
            'source' => self::GOOGLE_PRICING_URL,
            'verifiedOn' => '2026-11-30',
        ],
        'google:gemini-3.8-flash' => [
            'effectiveFrom' => '2027-01-01',
            'unit' => 'per1M',
            'before' => ['priceIn' => 0.75, 'priceOut' => 3.75, 'cacheRead' => 0.075],
            'after' => ['priceIn' => 1.50, 'priceOut' => 7.50, 'cacheRead' => 0.15],
            'source' => self::GOOGLE_PRICING_URL,
            'verifiedOn' => '2026-11-30',
        ],
        'google:gemini-3.6-flash' => [
            'effectiveFrom' => '2027-01-01',
            'unit' => 'per1M',
            'before' => ['priceIn' => 0.75, 'priceOut' => 3.75, 'cacheRead' => 0.075],
            'after' => ['priceIn' => 1.50, 'priceOut' => 7.50, 'cacheRead' => 0.15],
            'source' => self::GOOGLE_PRICING_URL,
            'verifiedOn' => '2026-11-30',
        ],
        // Google bills TTS per 1M audio-output tokens ($9 -> $18 for Flash,
        // $6 -> $12 for Flash-Lite) and per 1M text-input tokens ($0.50 ->
        // $1.00); both double, so the per-character rate doubles as well.
        'google:gemini-3.8-flash-tts' => [
            'effectiveFrom' => '2027-01-01',
            'unit' => 'perChar',
            'before' => ['priceIn' => 0.000015, 'priceOut' => 0.0, 'cacheRead' => null],
            'after' => ['priceIn' => 0.00003, 'priceOut' => 0.0, 'cacheRead' => null],
            'source' => self::GOOGLE_PRICING_URL,
            'verifiedOn' => '2026-12-10',
        ],
        'google:gemini-3.8-flash-lite-tts' => [
            'effectiveFrom' => '2027-01-01',
            'unit' => 'perChar',
            'before' => ['priceIn' => 0.00001, 'priceOut' => 0.0, 'cacheRead' => null],
            'after' => ['priceIn' => 0.00002, 'priceOut' => 0.0, 'cacheRead' => null],
            'source' => self::GOOGLE_PRICING_URL,
            'verifiedOn' => '2026-12-10',
        ],
    ];

    /**
     * Every recorded step, keyed by {@see ModelCatalog::litellmDeviationKey()}.
     *
     * @return array<string, array{
     *     effectiveFrom: string,
     *     unit: 'per1M'|'perChar',
     *     before: array{priceIn: float, priceOut: float, cacheRead: ?float},
     *     after: array{priceIn: float, priceOut: float, cacheRead: ?float},
     *     source: string,
     *     verifiedOn: string
     * }>
     */
    public static function all(): array
    {
        return self::STEPS;
    }

    /**
     * The price in force at $at for a stored price.
     *
     * Null means "leave the stored price as it is": the model has no step, the
     * price is not authored in the step's unit, or the stored input/output
     * pair is neither side of the step. The cached-input rate follows the step
     * only when it is the stored side's own rate; any other value is kept.
     *
     * @param array{priceIn: float, priceOut: float, cacheRead: ?float, inUnit: string, outUnit: string} $stored
     *
     * @return array{priceIn: float, priceOut: float, cacheRead: ?float, effectiveFrom: string, unit: string}|null
     */
    public static function priceAt(string $service, string $providerId, array $stored, \DateTimeInterface $at): ?array
    {
        $step = self::STEPS[ModelCatalog::litellmDeviationKey($service, $providerId)] ?? null;
        if (null === $step || !self::isUnit($step['unit'], $stored['inUnit']) || !self::isUnit($step['unit'], $stored['outUnit'])) {
            return null;
        }

        $storedSide = self::sideOf($step, $stored['priceIn'], $stored['priceOut']);
        if (null === $storedSide) {
            return null;
        }

        $inForce = $step[self::isInForce($step['effectiveFrom'], $at) ? 'after' : 'before'];
        $cacheRead = $stored['cacheRead'];
        $storedSideCacheRead = $step[$storedSide]['cacheRead'];
        if (null !== $cacheRead && null !== $storedSideCacheRead && self::same($cacheRead, $storedSideCacheRead)) {
            $cacheRead = $inForce['cacheRead'];
        }

        return [
            'priceIn' => $inForce['priceIn'],
            'priceOut' => $inForce['priceOut'],
            'cacheRead' => $cacheRead,
            'effectiveFrom' => $step['effectiveFrom'],
            'unit' => $step['unit'],
        ];
    }

    /**
     * Catalog rows with every step applied as of $at.
     *
     * @param array[] $rows
     *
     * @return array[]
     */
    public static function applyToCatalogRows(array $rows, \DateTimeInterface $at): array
    {
        foreach ($rows as $index => $row) {
            $json = is_array($row['json'] ?? null) ? $row['json'] : [];
            $cacheRead = $json['cache_read_price_per_1M'] ?? null;

            $inForce = self::priceAt(
                (string) ($row['service'] ?? ''),
                (string) ($row['providerId'] ?? ''),
                [
                    'priceIn' => (float) ($row['priceIn'] ?? 0.0),
                    'priceOut' => (float) ($row['priceOut'] ?? 0.0),
                    'cacheRead' => is_numeric($cacheRead) ? (float) $cacheRead : null,
                    'inUnit' => (string) ($row['inUnit'] ?? ''),
                    'outUnit' => (string) ($row['outUnit'] ?? ''),
                ],
                $at,
            );
            if (null === $inForce) {
                continue;
            }

            // The repeated input price follows only while it is the row's own.
            $modePriceKey = self::MODE_PRICE_OF_PRICE_IN[$inForce['unit']] ?? null;
            $modePrices = is_array($json['mode_prices'] ?? null) ? $json['mode_prices'] : [];
            $modePrice = null !== $modePriceKey ? ($modePrices[$modePriceKey] ?? null) : null;
            if (null !== $modePriceKey && is_numeric($modePrice) && self::same((float) $modePrice, (float) ($row['priceIn'] ?? 0.0))) {
                $rows[$index]['json']['mode_prices'][$modePriceKey] = $inForce['priceIn'];
            }

            $rows[$index]['priceIn'] = $inForce['priceIn'];
            $rows[$index]['priceOut'] = $inForce['priceOut'];
            if (null !== $inForce['cacheRead']) {
                $rows[$index]['json']['cache_read_price_per_1M'] = $inForce['cacheRead'];
            }
        }

        return $rows;
    }

    /**
     * Identifies the set of steps in force at $at. Two instants with the same
     * signature yield the same catalog rows, so it is safe as a memo key.
     */
    public static function signature(\DateTimeInterface $at): string
    {
        $inForce = [];
        foreach (self::STEPS as $key => $step) {
            if (self::isInForce($step['effectiveFrom'], $at)) {
                $inForce[] = $key;
            }
        }

        return implode('|', $inForce);
    }

    private static function isInForce(string $effectiveFrom, \DateTimeInterface $at): bool
    {
        // ModelCatalog::all() asks on every call, so each date is parsed once.
        self::$startsAt[$effectiveFrom] ??= new \DateTimeImmutable($effectiveFrom.' 00:00:00', new \DateTimeZone('UTC'));

        return $at >= self::$startsAt[$effectiveFrom];
    }

    /**
     * @param array{before: array{priceIn: float, priceOut: float, cacheRead: ?float}, after: array{priceIn: float, priceOut: float, cacheRead: ?float}} $step
     */
    private static function sideOf(array $step, float $priceIn, float $priceOut): ?string
    {
        foreach (['before', 'after'] as $side) {
            if (self::same($priceIn, $step[$side]['priceIn']) && self::same($priceOut, $step[$side]['priceOut'])) {
                return $side;
            }
        }

        return null;
    }

    private static function isUnit(string $stepUnit, string $storedUnit): bool
    {
        return in_array(strtolower($storedUnit), self::UNIT_SPELLINGS[$stepUnit] ?? [], true);
    }

    private static function same(float $a, float $b): bool
    {
        return abs($a - $b) < self::PRICE_EPSILON;
    }
}
