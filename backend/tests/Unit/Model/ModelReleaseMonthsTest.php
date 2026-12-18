<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Model\ModelCatalog;
use App\Model\ModelReleaseMonths;
use PHPUnit\Framework\TestCase;

/**
 * Every model picker shows the release month next to the provider. A model
 * added to the catalog without a month would show the provider alone, so a
 * new active entry needs a month in ModelReleaseMonths, or a place in its
 * UNKNOWN list when no reliable source names one.
 */
final class ModelReleaseMonthsTest extends TestCase
{
    public function testEveryActiveCatalogModelHasAMonthOrIsListedAsUnknown(): void
    {
        $missing = [];
        foreach (self::activeKeys() as $key) {
            if (!isset(ModelReleaseMonths::all()[$key]) && !\in_array($key, ModelReleaseMonths::UNKNOWN, true)) {
                $missing[] = $key;
            }
        }

        self::assertSame([], $missing, 'Add the release month of these catalog models to ModelReleaseMonths, or list them in UNKNOWN.');
    }

    public function testMonthsAreRealPastMonthsOfCatalogModels(): void
    {
        $catalog = ModelCatalog::keys();
        $thisMonth = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m');
        foreach (ModelReleaseMonths::all() as $key => $month) {
            self::assertContains($key, $catalog, "$key is not a catalog model.");
            self::assertMatchesRegularExpression('/^(19|20)\d{2}-(0[1-9]|1[0-2])$/', $month, "$key has no YYYY-MM month.");
            self::assertLessThanOrEqual($thisMonth, $month, "$key is dated in the future.");
        }
    }

    public function testUnknownListsOnlyActiveModelsWithoutAMonth(): void
    {
        $active = self::activeKeys();
        foreach (ModelReleaseMonths::UNKNOWN as $key) {
            self::assertContains($key, $active, "$key is not an active catalog model.");
            self::assertArrayNotHasKey($key, ModelReleaseMonths::all(), "$key has a month and is listed as unknown.");
        }
    }

    public function testLooksUpByServiceAndProviderIdInAnyCase(): void
    {
        $key = array_key_first(ModelReleaseMonths::all());
        self::assertNotNull($key);
        $catalogRow = ModelCatalog::find($key)[0];

        self::assertSame(
            ModelReleaseMonths::all()[$key],
            ModelReleaseMonths::of(strtoupper((string) $catalogRow['service']), (string) $catalogRow['providerId']),
        );
        self::assertNull(ModelReleaseMonths::of('Nobody', 'no-such-model'));
    }

    /**
     * @return list<string>
     */
    private static function activeKeys(): array
    {
        $active = [];
        foreach (ModelCatalog::keys() as $key) {
            foreach (ModelCatalog::find($key) as $row) {
                if (1 === (int) ($row['active'] ?? 1)) {
                    $active[] = $key;
                    break;
                }
            }
        }

        return $active;
    }
}
