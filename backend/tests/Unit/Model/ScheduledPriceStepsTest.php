<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Model\ModelCatalog;
use App\Model\ScheduledPriceSteps;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

final class ScheduledPriceStepsTest extends TestCase
{
    private const INTRO = ['priceIn' => 2.0, 'priceOut' => 10.0, 'cacheRead' => 0.10, 'inUnit' => 'per1M', 'outUnit' => 'per1M'];
    private const REGULAR = ['priceIn' => 4.0, 'priceOut' => 20.0, 'cacheRead' => 0.20, 'inUnit' => 'per1M', 'outUnit' => 'per1M'];

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
    }

    /**
     * @return iterable<string, array{string, float, float, float}>
     */
    public static function boundaryProvider(): iterable
    {
        yield 'last second of the intro price' => ['2026-11-30 23:59:59', 2.0, 10.0, 0.10];
        yield 'first second of the regular price' => ['2026-12-01 00:00:00', 4.0, 20.0, 0.20];
        yield 'well after the date' => ['2027-06-01 12:00:00', 4.0, 20.0, 0.20];
    }

    #[DataProvider('boundaryProvider')]
    public function testStoredIntroPriceFollowsTheDate(string $at, float $in, float $out, float $cache): void
    {
        foreach (['gemini-4-argon', 'gemini-4-carbon'] as $providerId) {
            $price = ScheduledPriceSteps::priceAt('Google', $providerId, self::INTRO, self::utc($at));

            self::assertNotNull($price, $providerId);
            self::assertEqualsWithDelta($in, $price['priceIn'], 1e-9);
            self::assertEqualsWithDelta($out, $price['priceOut'], 1e-9);
            self::assertEqualsWithDelta($cache, (float) $price['cacheRead'], 1e-9);
            self::assertSame('2026-12-01', $price['effectiveFrom']);
        }
    }

    public function testStoredRegularPriceIsBilledAsIntroBeforeTheDate(): void
    {
        $price = ScheduledPriceSteps::priceAt('Google', 'gemini-4-carbon', self::REGULAR, self::utc('2026-11-30 12:00:00'));

        self::assertNotNull($price);
        self::assertEqualsWithDelta(2.0, $price['priceIn'], 1e-9);
        self::assertEqualsWithDelta(10.0, $price['priceOut'], 1e-9);
        self::assertEqualsWithDelta(0.10, (float) $price['cacheRead'], 1e-9);
    }

    public function testTheDateIsReadInUtcWhateverZoneTheRequestTimeCarries(): void
    {
        // 2026-11-30 20:00 in New York is 2026-12-01 01:00 UTC.
        $at = new \DateTimeImmutable('2026-11-30 20:00:00', new \DateTimeZone('America/New_York'));

        $price = ScheduledPriceSteps::priceAt('Google', 'gemini-4-argon', self::INTRO, $at);

        self::assertNotNull($price);
        self::assertEqualsWithDelta(4.0, $price['priceIn'], 1e-9);
    }

    public function testFlashStepStartsWithTheNewYear(): void
    {
        $promo = ['priceIn' => 0.75, 'priceOut' => 3.75, 'cacheRead' => 0.075, 'inUnit' => 'per1M', 'outUnit' => 'per1M'];

        foreach (['gemini-3.8-flash', 'gemini-3.6-flash'] as $providerId) {
            $before = ScheduledPriceSteps::priceAt('Google', $providerId, $promo, self::utc('2026-12-31 23:59:59'));
            $after = ScheduledPriceSteps::priceAt('Google', $providerId, $promo, self::utc('2027-01-01 00:00:00'));

            self::assertNotNull($before);
            self::assertNotNull($after);
            self::assertEqualsWithDelta(0.75, $before['priceIn'], 1e-9);
            self::assertEqualsWithDelta(1.50, $after['priceIn'], 1e-9);
            self::assertEqualsWithDelta(7.50, $after['priceOut'], 1e-9);
            self::assertEqualsWithDelta(0.15, (float) $after['cacheRead'], 1e-9);
        }
    }

    public function testAPriceThatIsNeitherSideOfTheStepIsLeftAlone(): void
    {
        $operator = ['priceIn' => 3.0, 'priceOut' => 10.0, 'cacheRead' => 0.10, 'inUnit' => 'per1M', 'outUnit' => 'per1M'];

        self::assertNull(ScheduledPriceSteps::priceAt('Google', 'gemini-4-argon', $operator, self::utc('2026-12-02 00:00:00')));
    }

    public function testAnOperatorCacheRateSurvivesTheStep(): void
    {
        $stored = ['priceIn' => 2.0, 'priceOut' => 10.0, 'cacheRead' => 0.5, 'inUnit' => 'per1M', 'outUnit' => 'per1M'];

        $price = ScheduledPriceSteps::priceAt('Google', 'gemini-4-argon', $stored, self::utc('2026-12-02 00:00:00'));

        self::assertNotNull($price);
        self::assertEqualsWithDelta(4.0, $price['priceIn'], 1e-9);
        self::assertEqualsWithDelta(0.5, (float) $price['cacheRead'], 1e-9);
    }

    public function testAMissingCacheRateStaysMissing(): void
    {
        $stored = ['priceIn' => 2.0, 'priceOut' => 10.0, 'cacheRead' => null, 'inUnit' => 'per1M', 'outUnit' => 'per1M'];

        $price = ScheduledPriceSteps::priceAt('Google', 'gemini-4-argon', $stored, self::utc('2026-12-02 00:00:00'));

        self::assertNotNull($price);
        self::assertNull($price['cacheRead']);
    }

    public function testAnotherProviderSellingTheSameIdIsNotTouched(): void
    {
        self::assertNull(ScheduledPriceSteps::priceAt('OpenRouter', 'gemini-4-argon', self::INTRO, self::utc('2026-12-02 00:00:00')));
        self::assertNull(ScheduledPriceSteps::priceAt('Google', 'gemini-4-neon', self::INTRO, self::utc('2026-12-02 00:00:00')));
    }

    public function testAPriceInAnotherUnitIsNotTouched(): void
    {
        $perThousand = ['priceIn' => 2.0, 'priceOut' => 10.0, 'cacheRead' => 0.10, 'inUnit' => 'per1K', 'outUnit' => 'per1K'];

        self::assertNull(ScheduledPriceSteps::priceAt('Google', 'gemini-4-argon', $perThousand, self::utc('2026-12-02 00:00:00')));
    }

    public function testCatalogHandsOutThePriceInForce(): void
    {
        Clock::set(new MockClock(self::utc('2026-11-30 23:59:59')));
        foreach (['gemini-4-argon', 'gemini-4-carbon'] as $providerId) {
            foreach (ModelCatalog::find('google:'.$providerId) as $row) {
                self::assertEqualsWithDelta(2.0, (float) $row['priceIn'], 1e-9);
                self::assertEqualsWithDelta(10.0, (float) $row['priceOut'], 1e-9);
                self::assertEqualsWithDelta(0.10, (float) $row['json']['cache_read_price_per_1M'], 1e-9);
            }
        }

        Clock::set(new MockClock(self::utc('2026-12-01 00:00:00')));
        foreach (['gemini-4-argon', 'gemini-4-carbon'] as $providerId) {
            $rows = ModelCatalog::find('google:'.$providerId);
            self::assertCount(2, $rows, $providerId.' chat and vision');
            foreach ($rows as $row) {
                self::assertEqualsWithDelta(4.0, (float) $row['priceIn'], 1e-9);
                self::assertEqualsWithDelta(20.0, (float) $row['priceOut'], 1e-9);
                self::assertEqualsWithDelta(0.20, (float) $row['json']['cache_read_price_per_1M'], 1e-9);
            }
        }
        foreach (ModelCatalog::find('google:gemini-3.8-flash') as $row) {
            self::assertEqualsWithDelta(0.75, (float) $row['priceIn'], 1e-9, 'the Flash step is not due yet');
        }

        Clock::set(new MockClock(self::utc('2027-01-01 00:00:00')));
        foreach (['gemini-3.8-flash', 'gemini-3.6-flash'] as $providerId) {
            foreach (ModelCatalog::find('google:'.$providerId) as $row) {
                self::assertEqualsWithDelta(1.50, (float) $row['priceIn'], 1e-9);
                self::assertEqualsWithDelta(7.50, (float) $row['priceOut'], 1e-9);
                self::assertEqualsWithDelta(0.15, (float) $row['json']['cache_read_price_per_1M'], 1e-9);
            }
        }
    }

    public function testAStepChangesTheSeedFingerprintSoTheSeederWritesIt(): void
    {
        Clock::set(new MockClock(self::utc('2026-11-30 23:59:59')));
        $before = ModelCatalog::fingerprint(ModelCatalog::find('google:gemini-4-carbon:chat')[0]);

        Clock::set(new MockClock(self::utc('2026-12-01 00:00:00')));
        $after = ModelCatalog::fingerprint(ModelCatalog::find('google:gemini-4-carbon:chat')[0]);

        self::assertNotSame($before, $after);
    }

    /**
     * A step is only live while the catalog row still authors its earlier
     * price. A row moved to another price turns the step into dead config
     * that reads like a scheduled change.
     */
    public function testEveryStepMatchesALiveCatalogRowAtItsEarlierPrice(): void
    {
        Clock::set(new MockClock(self::utc('2000-01-01 00:00:00')));

        foreach (ScheduledPriceSteps::all() as $key => $step) {
            self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $step['effectiveFrom'], $key);
            self::assertNotFalse(\DateTimeImmutable::createFromFormat('!Y-m-d', $step['effectiveFrom']), $key);
            self::assertStringStartsWith('https://', $step['source'], $key);

            $live = array_filter(ModelCatalog::find($key), static fn (array $row): bool => 1 === (int) $row['active']);
            self::assertNotEmpty($live, $key.' has no live catalog row; delete the step');

            foreach ($live as $row) {
                $label = sprintf('%s BID %d', $key, $row['id']);
                self::assertSame('per1m', strtolower((string) $row['inUnit']), $label);
                self::assertSame('per1m', strtolower((string) $row['outUnit']), $label);
                self::assertEqualsWithDelta($step['before']['priceIn'], (float) $row['priceIn'], 1e-9, $label);
                self::assertEqualsWithDelta($step['before']['priceOut'], (float) $row['priceOut'], 1e-9, $label);
                self::assertEqualsWithDelta($step['before']['cacheRead'], (float) ($row['json']['cache_read_price_per_1M'] ?? -1.0), 1e-9, $label);
            }
        }
    }

    private static function utc(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('UTC'));
    }
}
