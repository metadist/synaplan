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

    /** Per-character TTS rates through 2026-12-31 and from 2027-01-01. */
    private const TTS = [
        'gemini-3.8-flash-tts' => [0.000015, 0.00003],
        'gemini-3.8-flash-lite-tts' => [0.00001, 0.00002],
    ];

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
        foreach (['gemini-4-carbon'] as $providerId) {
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

        $price = ScheduledPriceSteps::priceAt('Google', 'gemini-4-carbon', self::INTRO, $at);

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

    public function testTtsCharacterRateDoublesWithTheNewYear(): void
    {
        foreach (self::TTS as $providerId => [$before, $after]) {
            $stored = ['priceIn' => $before, 'priceOut' => 0.0, 'cacheRead' => null, 'inUnit' => 'perChar', 'outUnit' => 'perChar'];

            $december = ScheduledPriceSteps::priceAt('Google', $providerId, $stored, self::utc('2026-12-31 23:59:59'));
            $january = ScheduledPriceSteps::priceAt('Google', $providerId, $stored, self::utc('2027-01-01 00:00:00'));

            self::assertNotNull($december, $providerId);
            self::assertNotNull($january, $providerId);
            self::assertEqualsWithDelta($before, $december['priceIn'], 1e-12, $providerId);
            self::assertEqualsWithDelta($after, $january['priceIn'], 1e-12, $providerId);
            self::assertEqualsWithDelta(0.0, $january['priceOut'], 1e-12, $providerId);
            self::assertNull($january['cacheRead'], $providerId);
            self::assertSame('2027-01-01', $january['effectiveFrom']);
        }
    }

    public function testATtsRowStoredAtTheNewRateIsBilledAtTheOldOneBeforeTheDate(): void
    {
        $stored = ['priceIn' => 0.00003, 'priceOut' => 0.0, 'cacheRead' => null, 'inUnit' => 'perChar', 'outUnit' => 'perChar'];

        $price = ScheduledPriceSteps::priceAt('Google', 'gemini-3.8-flash-tts', $stored, self::utc('2026-12-31 12:00:00'));

        self::assertNotNull($price);
        self::assertEqualsWithDelta(0.000015, $price['priceIn'], 1e-12);
    }

    public function testATtsRateInAnotherUnitOrAnOperatorRateIsLeftAlone(): void
    {
        $january = self::utc('2027-01-02 00:00:00');
        $perThousand = ['priceIn' => 0.015, 'priceOut' => 0.0, 'cacheRead' => null, 'inUnit' => 'per1000chars', 'outUnit' => 'per1000chars'];
        $perToken = ['priceIn' => 0.000015, 'priceOut' => 0.0, 'cacheRead' => null, 'inUnit' => 'per1M', 'outUnit' => 'per1M'];
        $operator = ['priceIn' => 0.00002, 'priceOut' => 0.0, 'cacheRead' => null, 'inUnit' => 'perChar', 'outUnit' => 'perChar'];

        self::assertNull(ScheduledPriceSteps::priceAt('Google', 'gemini-3.8-flash-tts', $perThousand, $january));
        self::assertNull(ScheduledPriceSteps::priceAt('Google', 'gemini-3.8-flash-tts', $perToken, $january));
        self::assertNull(ScheduledPriceSteps::priceAt('Google', 'gemini-3.8-flash-tts', $operator, $january));
    }

    public function testAPerCharacterPriceIsNotMovedByAPerTokenStep(): void
    {
        $perChar = ['priceIn' => 2.0, 'priceOut' => 10.0, 'cacheRead' => 0.10, 'inUnit' => 'perChar', 'outUnit' => 'perChar'];

        self::assertNull(ScheduledPriceSteps::priceAt('Google', 'gemini-4-carbon', $perChar, self::utc('2026-12-02 00:00:00')));
    }

    public function testAPriceThatIsNeitherSideOfTheStepIsLeftAlone(): void
    {
        $operator = ['priceIn' => 3.0, 'priceOut' => 10.0, 'cacheRead' => 0.10, 'inUnit' => 'per1M', 'outUnit' => 'per1M'];

        self::assertNull(ScheduledPriceSteps::priceAt('Google', 'gemini-4-carbon', $operator, self::utc('2026-12-02 00:00:00')));
    }

    public function testAnOperatorCacheRateSurvivesTheStep(): void
    {
        $stored = ['priceIn' => 2.0, 'priceOut' => 10.0, 'cacheRead' => 0.5, 'inUnit' => 'per1M', 'outUnit' => 'per1M'];

        $price = ScheduledPriceSteps::priceAt('Google', 'gemini-4-carbon', $stored, self::utc('2026-12-02 00:00:00'));

        self::assertNotNull($price);
        self::assertEqualsWithDelta(4.0, $price['priceIn'], 1e-9);
        self::assertEqualsWithDelta(0.5, (float) $price['cacheRead'], 1e-9);
    }

    public function testAMissingCacheRateStaysMissing(): void
    {
        $stored = ['priceIn' => 2.0, 'priceOut' => 10.0, 'cacheRead' => null, 'inUnit' => 'per1M', 'outUnit' => 'per1M'];

        $price = ScheduledPriceSteps::priceAt('Google', 'gemini-4-carbon', $stored, self::utc('2026-12-02 00:00:00'));

        self::assertNotNull($price);
        self::assertNull($price['cacheRead']);
    }

    public function testAnotherProviderSellingTheSameIdIsNotTouched(): void
    {
        self::assertNull(ScheduledPriceSteps::priceAt('OpenRouter', 'gemini-4-carbon', self::INTRO, self::utc('2026-12-02 00:00:00')));
        self::assertNull(ScheduledPriceSteps::priceAt('Google', 'gemini-4-neon', self::INTRO, self::utc('2026-12-02 00:00:00')));
    }

    public function testAPriceInAnotherUnitIsNotTouched(): void
    {
        $perThousand = ['priceIn' => 2.0, 'priceOut' => 10.0, 'cacheRead' => 0.10, 'inUnit' => 'per1K', 'outUnit' => 'per1K'];

        self::assertNull(ScheduledPriceSteps::priceAt('Google', 'gemini-4-carbon', $perThousand, self::utc('2026-12-02 00:00:00')));
    }

    public function testCatalogHandsOutThePriceInForce(): void
    {
        Clock::set(new MockClock(self::utc('2026-11-30 23:59:59')));
        foreach (['gemini-4-carbon'] as $providerId) {
            foreach (ModelCatalog::find('google:'.$providerId) as $row) {
                self::assertEqualsWithDelta(2.0, (float) $row['priceIn'], 1e-9);
                self::assertEqualsWithDelta(10.0, (float) $row['priceOut'], 1e-9);
                self::assertEqualsWithDelta(0.10, (float) $row['json']['cache_read_price_per_1M'], 1e-9);
            }
        }

        Clock::set(new MockClock(self::utc('2026-12-01 00:00:00')));
        foreach (['gemini-4-carbon'] as $providerId) {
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

    public function testCatalogHandsOutTheTtsRateInForceWithItsModePrice(): void
    {
        foreach (['2026-12-31 23:59:59' => 0, '2027-01-01 00:00:00' => 1] as $at => $side) {
            Clock::set(new MockClock(self::utc($at)));
            foreach (self::TTS as $providerId => $rates) {
                $rows = ModelCatalog::find('google:'.$providerId.':text2sound');
                self::assertCount(1, $rows, $providerId);
                self::assertEqualsWithDelta($rates[$side], (float) $rows[0]['priceIn'], 1e-12, $providerId.' at '.$at);
                self::assertEqualsWithDelta($rates[$side], (float) $rows[0]['json']['mode_prices']['input_cost_per_character'], 1e-12, $providerId.' at '.$at);
                self::assertSame('perChar', $rows[0]['inUnit']);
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

        Clock::set(new MockClock(self::utc('2026-12-31 23:59:59')));
        $before = ModelCatalog::fingerprint(ModelCatalog::find('google:gemini-3.8-flash-tts:text2sound')[0]);

        Clock::set(new MockClock(self::utc('2027-01-01 00:00:00')));
        $after = ModelCatalog::fingerprint(ModelCatalog::find('google:gemini-3.8-flash-tts:text2sound')[0]);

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
                self::assertSame(strtolower($step['unit']), strtolower((string) $row['inUnit']), $label);
                self::assertSame(strtolower($step['unit']), strtolower((string) $row['outUnit']), $label);
                self::assertEqualsWithDelta($step['before']['priceIn'], (float) $row['priceIn'], 1e-12, $label);
                self::assertEqualsWithDelta($step['before']['priceOut'], (float) $row['priceOut'], 1e-12, $label);
                if (null === $step['before']['cacheRead']) {
                    self::assertArrayNotHasKey('cache_read_price_per_1M', $row['json'], $label);
                    self::assertNull($step['after']['cacheRead'], $label);
                } else {
                    self::assertEqualsWithDelta($step['before']['cacheRead'], (float) ($row['json']['cache_read_price_per_1M'] ?? -1.0), 1e-9, $label);
                }
                if ('perChar' === $step['unit']) {
                    self::assertEqualsWithDelta($step['before']['priceIn'], (float) ($row['json']['mode_prices']['input_cost_per_character'] ?? -1.0), 1e-12, $label);
                }
            }
        }
    }

    private static function utc(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('UTC'));
    }
}
