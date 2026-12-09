<?php

declare(strict_types=1);

namespace App\Model;

/**
 * Which BMODELS ids belong to the catalog and which to rows made at runtime.
 *
 * Catalog rows carry ids written by hand in {@see ModelCatalog}. Rows made
 * at runtime (an administrator's "Add model", an endpoint import) take the
 * table's auto-increment id. Both used to count from the same place, so a
 * model an administrator added could take the id the next catalog row was
 * given, and the seeder then kept the administrator's row and never wrote
 * the catalog model on that install.
 *
 * | Ids                                     | Owner |
 * | --------------------------------------- | ----- |
 * | below 1                                 | Test models ({@see \App\Seed\ModelSeeder::TEST_MODELS}) |
 * | 1 to LEGACY_CATALOG_MAX                 | Catalog rows from before the split; no new row goes here |
 * | LEGACY_CATALOG_MAX + 1 to CATALOG_MIN - 1 | Never a catalog row: runtime rows an install made before the split live here |
 * | CATALOG_MIN to CATALOG_MAX              | Every new catalog row |
 * | CATALOG_MAX + 1 to RUNTIME_FLOOR - 1    | Test rows of the test environment ({@see \App\Seed\ModelSeeder::RESEARCH_TEST_MODEL}) |
 * | RUNTIME_FLOOR and up                    | Rows made at runtime (migration Version20261209180000 sets the counter) |
 */
final class ModelIdRange
{
    /** The highest catalog id on the day the bands were split (2026-12-09). */
    public const LEGACY_CATALOG_MAX = 460;

    public const CATALOG_MIN = 10_000;

    public const CATALOG_MAX = 99_999;

    /** BMODELS' auto-increment floor: the first id a row made at runtime gets. */
    public const RUNTIME_FLOOR = 1_000_000;

    public static function isCatalogId(int $id): bool
    {
        return ($id >= 1 && $id <= self::LEGACY_CATALOG_MAX)
            || ($id >= self::CATALOG_MIN && $id <= self::CATALOG_MAX);
    }

    /**
     * The id the next catalog row gets: one above the highest id of the
     * catalog band, or CATALOG_MIN while the band is empty. Legacy ids do not
     * count, so the gap after them is never handed out.
     *
     * @param iterable<int> $catalogIds
     *
     * @throws \OverflowException when the catalog band is full
     */
    public static function nextCatalogId(iterable $catalogIds): int
    {
        $next = self::CATALOG_MIN;
        foreach ($catalogIds as $id) {
            if ($id >= $next && $id <= self::CATALOG_MAX) {
                $next = $id + 1;
            }
        }

        if ($next > self::CATALOG_MAX) {
            throw new \OverflowException(sprintf('The catalog id band %d–%d is full.', self::CATALOG_MIN, self::CATALOG_MAX));
        }

        return $next;
    }
}
