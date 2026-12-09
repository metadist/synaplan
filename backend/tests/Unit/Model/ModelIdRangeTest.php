<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Model\ModelCatalog;
use App\Model\ModelIdRange;
use App\Seed\ModelSeeder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Catalog ids and runtime ids never meet: every catalog row stays in the
 * legacy band or the catalog band, and the test rows stay out of both.
 */
final class ModelIdRangeTest extends TestCase
{
    public function testEveryCatalogIdIsInTheLegacyBandOrTheCatalogBand(): void
    {
        $outside = [];
        foreach (ModelCatalog::all() as $row) {
            if (!ModelIdRange::isCatalogId((int) $row['id'])) {
                $outside[] = sprintf('%d (%s:%s:%s)', $row['id'], $row['service'], $row['providerId'], $row['tag']);
            }
        }

        self::assertSame([], $outside, sprintf(
            'A new catalog row takes the next id from %d (php bin/console app:provider:scaffold prints it). Ids %d–%d may already hold rows an install made at runtime.',
            ModelIdRange::CATALOG_MIN,
            ModelIdRange::LEGACY_CATALOG_MAX + 1,
            ModelIdRange::CATALOG_MIN - 1,
        ));
    }

    public function testTheBandsAreOrderedAndLeaveTheTestRowsOutside(): void
    {
        self::assertLessThan(ModelIdRange::CATALOG_MIN, ModelIdRange::LEGACY_CATALOG_MAX);
        self::assertLessThan(ModelIdRange::CATALOG_MAX, ModelIdRange::CATALOG_MIN);
        self::assertLessThan(ModelIdRange::RUNTIME_FLOOR, ModelIdRange::CATALOG_MAX);

        $research = ModelSeeder::RESEARCH_TEST_MODEL['id'];
        self::assertFalse(ModelIdRange::isCatalogId($research));
        self::assertLessThan(ModelIdRange::RUNTIME_FLOOR, $research, 'a runtime row could otherwise take the research test row\'s id');
        foreach (ModelSeeder::TEST_MODELS as $row) {
            self::assertFalse(ModelIdRange::isCatalogId($row['id']));
        }
    }

    /**
     * @return iterable<string, array{int, bool}>
     */
    public static function ids(): iterable
    {
        yield 'zero' => [0, false];
        yield 'first legacy id' => [1, true];
        yield 'last legacy id' => [ModelIdRange::LEGACY_CATALOG_MAX, true];
        yield 'the id a runtime row took before the split' => [ModelIdRange::LEGACY_CATALOG_MAX + 1, false];
        yield 'last id of the gap' => [ModelIdRange::CATALOG_MIN - 1, false];
        yield 'first catalog id' => [ModelIdRange::CATALOG_MIN, true];
        yield 'last catalog id' => [ModelIdRange::CATALOG_MAX, true];
        yield 'above the band' => [ModelIdRange::CATALOG_MAX + 1, false];
        yield 'first runtime id' => [ModelIdRange::RUNTIME_FLOOR, false];
    }

    #[DataProvider('ids')]
    public function testIsCatalogId(int $id, bool $expected): void
    {
        self::assertSame($expected, ModelIdRange::isCatalogId($id));
    }

    public function testTheNextCatalogIdStartsTheBandAndIgnoresLegacyIds(): void
    {
        self::assertSame(ModelIdRange::CATALOG_MIN, ModelIdRange::nextCatalogId([]));
        self::assertSame(ModelIdRange::CATALOG_MIN, ModelIdRange::nextCatalogId([13, 200, ModelIdRange::LEGACY_CATALOG_MAX]));
        self::assertSame(10_003, ModelIdRange::nextCatalogId([13, 10_002, 10_000]));
        self::assertSame(10_001, ModelIdRange::nextCatalogId([10_000, ModelSeeder::RESEARCH_TEST_MODEL['id'], -1]));
    }

    public function testAFullBandIsRefused(): void
    {
        $this->expectException(\OverflowException::class);

        ModelIdRange::nextCatalogId([ModelIdRange::CATALOG_MAX]);
    }
}
