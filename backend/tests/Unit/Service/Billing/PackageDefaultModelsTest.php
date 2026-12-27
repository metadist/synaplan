<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Model\AccountLevel;
use App\Model\ModelCatalog;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\SeatModelRules;
use App\Service\Model\PickerCapabilities;
use App\Tests\Support\SeatModelDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The models EDU, CORE and PRO start on, as the code ships them
 * ({@see BillingSetting::SEAT_DEFAULT_MODELS}), checked against the
 * catalog in code.
 *
 * The catalog changes every week. A starting model that was retired or
 * renamed, or that no longer serves its capability, would be passed over
 * without a word to the account: the level would silently start on the
 * default of the installation. This test fails instead, and the set is
 * fixed in the pull request that changes the catalog.
 */
final class PackageDefaultModelsTest extends TestCase
{
    use SeatModelDoubles;

    /** The capabilities whose models have a plan while the model rule limits the seats: chat rows and the rows that read a picture. */
    private const PLANNED = ['CHAT', 'ANALYZE', 'PIC2TEXT'];

    /** @return iterable<string, array{string, string, string}> */
    public static function startingModels(): iterable
    {
        foreach (self::sets() as $level => $models) {
            foreach ($models as $capability => $key) {
                yield $level.' '.$capability => [$level, $capability, $key];
            }
        }
    }

    public function testEachPackageHasASetAndNoOtherLevelHasOne(): void
    {
        $sets = self::sets();

        self::assertSame(AccountLevel::SEATS, array_keys($sets));
        foreach ($sets as $level => $models) {
            self::assertSame(array_keys($sets['EDU']), array_keys($models), $level.' names the same capabilities as EDU');
            self::assertSame([], array_diff(array_keys($models), SeatModelRules::startingCapabilities()), $level);
        }
        self::assertSame('groq:openai/gpt-oss-120b:chat', $sets['EDU']['CHAT']);
    }

    #[DataProvider('startingModels')]
    public function testAStartingModelIsOneRowOfTheCatalogThatServesItsCapability(string $level, string $capability, string $key): void
    {
        $rows = ModelCatalog::find($key);
        self::assertCount(1, $rows, $key.' names one row');
        $row = $rows[0];

        self::assertSame($key, ModelCatalog::key($row), 'the key is written as the catalog writes it, with its tag');
        self::assertSame(ModelCatalog::CAPABILITY_TAGS[$capability], strtolower((string) $row['tag']));
        self::assertContains($capability, PickerCapabilities::forTag(strtoupper((string) $row['tag']), $row['json']['features'] ?? []), 'the AI Models page offers the row for '.$capability);
        self::assertSame(1, (int) $row['active'], $key.' is retired or switched off');
        self::assertSame(1, (int) $row['selectable'], $key.' is a row a person can pick');
    }

    #[DataProvider('startingModels')]
    public function testAStartingModelIsInThePlanOfItsLevelWhileTheModelRuleLimitsTheSeats(string $level, string $capability, string $key): void
    {
        if (!in_array($capability, self::PLANNED, true)) {
            self::assertNotContains(ModelCatalog::CAPABILITY_TAGS[$capability], ['chat', 'pic2text'], 'a row of this tag has no plan');

            return;
        }
        $row = ModelCatalog::find($key)[0];
        // The frontier services and the plans of their models as the code ships them.
        $rules = $this->seatModelRules(stored: [
            BillingSetting::FRONTIER_SERVICES->value => BillingSetting::FRONTIER_SERVICES->default(),
            BillingSetting::PLAN_MODELS->value => BillingSetting::PLAN_MODELS->default(),
        ]);

        $plan = $rules->planOf((string) $row['service'], (string) $row['providerId']);

        self::assertNotSame(SeatModelRules::NOT_OFFERED, $plan);
        self::assertTrue(null === $plan || AccountLevel::rank($plan) <= AccountLevel::rank($level), sprintf('%s is a model of %s, above %s', $key, (string) $plan, $level));
    }

    public function testTheChatModelsCostMoreFromPackageToPackage(): void
    {
        $price = static fn (string $level): float => (float) ModelCatalog::find(self::sets()[$level]['CHAT'])[0]['priceOut'];

        self::assertLessThan($price('CORE'), $price('EDU'));
        self::assertLessThan($price('PRO'), $price('CORE'));
    }

    /** @return array<string, array<string, string>> level → capability → catalog key */
    private static function sets(): array
    {
        return json_decode(BillingSetting::SEAT_DEFAULT_MODELS->default(), true, flags: \JSON_THROW_ON_ERROR);
    }
}
