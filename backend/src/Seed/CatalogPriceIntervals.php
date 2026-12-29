<?php

declare(strict_types=1);

namespace App\Seed;

use Doctrine\DBAL\Connection;

/**
 * The open price intervals (BMODEL_PRICE_HISTORY) of catalog models.
 *
 * Billing reads the newest open interval of a model before its BMODELS row.
 * `app:sync-model-prices` opens one and writes the row in the same step.
 * {@see ModelSeeder} writes the row alone, so an interval from before would go
 * on being billed next to the price the row shows. The seeder therefore closes
 * an open interval that says another price than the row it manages. Billing
 * then reads the row.
 *
 * An administrator's interval is never closed: it is the price they set.
 * Closed intervals stay: they are what earlier requests cost.
 */
final readonly class CatalogPriceIntervals
{
    private const ADMIN = 'admin';

    /** BMODEL_PRICE_HISTORY holds prices as DECIMAL(10,8). */
    private const PRICE_DECIMALS = 8;

    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return array<int, array<string, mixed>> the interval billing reads, indexed by model id
     */
    public function open(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT BID, BMODEL_ID, BSOURCE, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BCACHEPRICEIN FROM BMODEL_PRICE_HISTORY '
            .'WHERE BVALID_TO IS NULL ORDER BY BVALID_FROM, BID'
        );

        $byModel = [];
        foreach ($rows as $row) {
            $byModel[(int) $row['BMODEL_ID']] = $row;
        }

        return $byModel;
    }

    /**
     * Whether the interval bills another price than the row says. An interval
     * without a cached-input rate is billed at the provider's default discount,
     * not at the rate the row names, so the two differ then.
     *
     * @param array<string, mixed> $interval a row of {@see open()}
     * @param array<string, mixed> $row      the model as the seeder leaves it, in catalog shape
     */
    public static function isStale(array $interval, array $row): bool
    {
        if (self::ADMIN === $interval['BSOURCE']) {
            return false;
        }

        return self::price($interval['BPRICEIN']) !== self::price($row['priceIn'])
            || self::price($interval['BPRICEOUT']) !== self::price($row['priceOut'])
            || (string) $interval['BINUNIT'] !== (string) $row['inUnit']
            || (string) $interval['BOUTUNIT'] !== (string) $row['outUnit']
            || self::price($interval['BCACHEPRICEIN']) !== self::price($row['json']['cache_read_price_per_1M'] ?? null);
    }

    /**
     * Ends the interval and every older one of the model that was left open,
     * which would otherwise take its place. One that was opened since the read
     * stays.
     *
     * @param array<string, mixed> $interval a row of {@see open()}
     */
    public function close(array $interval): void
    {
        $this->connection->executeStatement(
            'UPDATE BMODEL_PRICE_HISTORY SET BVALID_TO = ? WHERE BMODEL_ID = ? AND BID <= ? AND BVALID_TO IS NULL',
            // The clock the app writes and bills price history with.
            [date('Y-m-d H:i:s'), (int) $interval['BMODEL_ID'], (int) $interval['BID']],
        );
    }

    private static function price(mixed $price): ?string
    {
        return is_numeric($price) ? number_format((float) $price, self::PRICE_DECIMALS, '.', '') : null;
    }
}
