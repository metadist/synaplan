<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\AI\Provider\Google\Gemini4Models;
use App\Model\ModelCatalog;
use App\Model\ScheduledPriceSteps;
use App\Model\SpeechTokenUsage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

final class ScheduledPriceStepsTest extends TestCase
{
    private const INTRO = ['priceIn' => 0.75, 'priceOut' => 3.75, 'cacheRead' => 0.075, 'inUnit' => 'per1M', 'outUnit' => 'per1M'];
    private const REGULAR = ['priceIn' => 1.50, 'priceOut' => 7.50, 'cacheRead' => 0.15, 'inUnit' => 'per1M', 'outUnit' => 'per1M'];

    /**
     * Google's TTS rates per 1M tokens through 2026-12-31 and from
     * 2027-01-01: the text it reads (input), the audio it returns (output).
     */
    private const TTS = [
        'gemini-3.8-flash-tts' => [[0.50, 9.00], [1.00, 18.00]],
        'gemini-3.8-flash-lite-tts' => [[0.50, 6.00], [1.00, 12.00]],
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
        yield 'last second of the intro price' => ['2026-12-31 23:59:59', 0.75, 3.75, 0.075];
        yield 'first second of the regular price' => ['2027-01-01 00:00:00', 1.50, 7.50, 0.15];
        yield 'well after the date' => ['2027-06-01 12:00:00', 1.50, 7.50, 0.15];
    }

    #[DataProvider('boundaryProvider')]
    public function testStoredIntroPriceFollowsTheDate(string $at, float $in, float $out, float $cache): void
    {
        foreach (['gemini-3.8-flash', 'gemini-3.6-flash'] as $providerId) {
            $price = ScheduledPriceSteps::priceAt('Google', $providerId, self::INTRO, self::utc($at));

            self::assertNotNull($price, $providerId);
            self::assertEqualsWithDelta($in, $price['priceIn'], 1e-9);
            self::assertEqualsWithDelta($out, $price['priceOut'], 1e-9);
            self::assertEqualsWithDelta($cache, (float) $price['cacheRead'], 1e-9);
            self::assertSame('2027-01-01', $price['effectiveFrom']);
        }
    }

    public function testStoredRegularPriceIsBilledAsIntroBeforeTheDate(): void
    {
        $price = ScheduledPriceSteps::priceAt('Google', 'gemini-3.8-flash', self::REGULAR, self::utc('2026-12-31 12:00:00'));

        self::assertNotNull($price);
        self::assertEqualsWithDelta(0.75, $price['priceIn'], 1e-9);
        self::assertEqualsWithDelta(3.75, $price['priceOut'], 1e-9);
        self::assertEqualsWithDelta(0.075, (float) $price['cacheRead'], 1e-9);
    }

    public function testTheDateIsReadInUtcWhateverZoneTheRequestTimeCarries(): void
    {
        // 2026-12-31 20:00 in New York is 2027-01-01 01:00 UTC.
        $at = new \DateTimeImmutable('2026-12-31 20:00:00', new \DateTimeZone('America/New_York'));

        $price = ScheduledPriceSteps::priceAt('Google', 'gemini-3.8-flash', self::INTRO, $at);

        self::assertNotNull($price);
        self::assertEqualsWithDelta(1.50, $price['priceIn'], 1e-9);
    }

    public function testTheTtsTokenRatesDoubleWithTheNewYear(): void
    {
        foreach (self::TTS as $providerId => [$before, $after]) {
            $stored = ['priceIn' => $before[0], 'priceOut' => $before[1], 'cacheRead' => null, 'inUnit' => 'per1M', 'outUnit' => 'per1M'];

            $december = ScheduledPriceSteps::priceAt('Google', $providerId, $stored, self::utc('2026-12-31 23:59:59'));
            $january = ScheduledPriceSteps::priceAt('Google', $providerId, $stored, self::utc('2027-01-01 00:00:00'));

            self::assertNotNull($december, $providerId);
            self::assertNotNull($january, $providerId);
            self::assertEqualsWithDelta($before[0], $december['priceIn'], 1e-9, $providerId);
            self::assertEqualsWithDelta($before[1], $december['priceOut'], 1e-9, $providerId);
            self::assertEqualsWithDelta($after[0], $january['priceIn'], 1e-9, $providerId);
            self::assertEqualsWithDelta($after[1], $january['priceOut'], 1e-9, $providerId);
            self::assertNull($january['cacheRead'], $providerId);
            self::assertSame('2027-01-01', $january['effectiveFrom']);
        }
    }

    public function testATtsRowStoredAtTheNewRatesIsBilledAtTheOldOnesBeforeTheDate(): void
    {
        $stored = ['priceIn' => 1.00, 'priceOut' => 18.00, 'cacheRead' => null, 'inUnit' => 'per1M', 'outUnit' => 'per1M'];

        $price = ScheduledPriceSteps::priceAt('Google', 'gemini-3.8-flash-tts', $stored, self::utc('2026-12-31 12:00:00'));

        self::assertNotNull($price);
        self::assertEqualsWithDelta(0.50, $price['priceIn'], 1e-9);
        self::assertEqualsWithDelta(9.00, $price['priceOut'], 1e-9);
    }

    /**
     * A row an install still bills per character (an operator's price, kept
     * by the migration of #4034) has no step: its price stays as stored.
     */
    public function testATtsRowStillBilledPerCharacterOrAtAnOperatorRateIsLeftAlone(): void
    {
        $january = self::utc('2027-01-02 00:00:00');
        $perCharacter = ['priceIn' => 0.000015, 'priceOut' => 0.0, 'cacheRead' => null, 'inUnit' => 'perChar', 'outUnit' => 'perChar'];
        $perThousand = ['priceIn' => 0.50, 'priceOut' => 9.00, 'cacheRead' => null, 'inUnit' => 'per1K', 'outUnit' => 'per1K'];
        $operator = ['priceIn' => 0.50, 'priceOut' => 10.00, 'cacheRead' => null, 'inUnit' => 'per1M', 'outUnit' => 'per1M'];

        self::assertNull(ScheduledPriceSteps::priceAt('Google', 'gemini-3.8-flash-tts', $perCharacter, $january));
        self::assertNull(ScheduledPriceSteps::priceAt('Google', 'gemini-3.8-flash-tts', $perThousand, $january));
        self::assertNull(ScheduledPriceSteps::priceAt('Google', 'gemini-3.8-flash-tts', $operator, $january));
    }

    public function testAPerCharacterPriceIsNotMovedByAPerTokenStep(): void
    {
        $perChar = ['priceIn' => 0.75, 'priceOut' => 3.75, 'cacheRead' => 0.075, 'inUnit' => 'perChar', 'outUnit' => 'perChar'];

        self::assertNull(ScheduledPriceSteps::priceAt('Google', 'gemini-3.8-flash', $perChar, self::utc('2027-01-02 00:00:00')));
    }

    public function testAPriceThatIsNeitherSideOfTheStepIsLeftAlone(): void
    {
        $operator = ['priceIn' => 1.0, 'priceOut' => 3.75, 'cacheRead' => 0.075, 'inUnit' => 'per1M', 'outUnit' => 'per1M'];

        self::assertNull(ScheduledPriceSteps::priceAt('Google', 'gemini-3.8-flash', $operator, self::utc('2027-01-02 00:00:00')));
    }

    public function testAnOperatorCacheRateSurvivesTheStep(): void
    {
        $stored = ['priceIn' => 0.75, 'priceOut' => 3.75, 'cacheRead' => 0.5, 'inUnit' => 'per1M', 'outUnit' => 'per1M'];

        $price = ScheduledPriceSteps::priceAt('Google', 'gemini-3.8-flash', $stored, self::utc('2027-01-02 00:00:00'));

        self::assertNotNull($price);
        self::assertEqualsWithDelta(1.50, $price['priceIn'], 1e-9);
        self::assertEqualsWithDelta(0.5, (float) $price['cacheRead'], 1e-9);
    }

    public function testAMissingCacheRateStaysMissing(): void
    {
        $stored = ['priceIn' => 0.75, 'priceOut' => 3.75, 'cacheRead' => null, 'inUnit' => 'per1M', 'outUnit' => 'per1M'];

        $price = ScheduledPriceSteps::priceAt('Google', 'gemini-3.8-flash', $stored, self::utc('2027-01-02 00:00:00'));

        self::assertNotNull($price);
        self::assertNull($price['cacheRead']);
    }

    public function testAnotherProviderSellingTheSameIdIsNotTouched(): void
    {
        self::assertNull(ScheduledPriceSteps::priceAt('OpenRouter', 'gemini-3.8-flash', self::INTRO, self::utc('2027-01-02 00:00:00')));
        self::assertNull(ScheduledPriceSteps::priceAt('Google', 'gemini-4-neon', self::INTRO, self::utc('2027-01-02 00:00:00')));
    }

    public function testAPriceInAnotherUnitIsNotTouched(): void
    {
        $perThousand = ['priceIn' => 0.75, 'priceOut' => 3.75, 'cacheRead' => 0.075, 'inUnit' => 'per1K', 'outUnit' => 'per1K'];

        self::assertNull(ScheduledPriceSteps::priceAt('Google', 'gemini-3.8-flash', $perThousand, self::utc('2027-01-02 00:00:00')));
    }

    public function testCatalogHandsOutThePriceInForce(): void
    {
        foreach (['2026-12-31 23:59:59' => self::INTRO, '2027-01-01 00:00:00' => self::REGULAR] as $at => $inForce) {
            Clock::set(new MockClock(self::utc($at)));
            foreach (['gemini-3.8-flash', 'gemini-3.6-flash'] as $providerId) {
                $rows = ModelCatalog::find('google:'.$providerId);
                self::assertCount(2, $rows, $providerId.' chat and vision');
                foreach ($rows as $row) {
                    self::assertEqualsWithDelta($inForce['priceIn'], (float) $row['priceIn'], 1e-9, $providerId.' at '.$at);
                    self::assertEqualsWithDelta($inForce['priceOut'], (float) $row['priceOut'], 1e-9, $providerId.' at '.$at);
                    self::assertEqualsWithDelta($inForce['cacheRead'], (float) $row['json']['cache_read_price_per_1M'], 1e-9, $providerId.' at '.$at);
                }
            }
        }
    }

    public function testCatalogHandsOutTheTtsTokenRatesInForce(): void
    {
        foreach (['2026-12-31 23:59:59' => 0, '2027-01-01 00:00:00' => 1] as $at => $side) {
            Clock::set(new MockClock(self::utc($at)));
            foreach (self::TTS as $providerId => $rates) {
                $rows = ModelCatalog::find('google:'.$providerId.':text2sound');
                self::assertCount(1, $rows, $providerId);
                self::assertEqualsWithDelta($rates[$side][0], (float) $rows[0]['priceIn'], 1e-9, $providerId.' at '.$at);
                self::assertEqualsWithDelta($rates[$side][1], (float) $rows[0]['priceOut'], 1e-9, $providerId.' at '.$at);
                self::assertSame('per1M', $rows[0]['inUnit']);
                self::assertSame('per1M', $rows[0]['outUnit']);
                // A per-token row: no pricing mode, and the audio rate an answer without usage is billed by.
                self::assertArrayNotHasKey('pricing_mode', $rows[0]['json'], $providerId);
                self::assertArrayNotHasKey('mode_prices', $rows[0]['json'], $providerId);
                self::assertSame(25, $rows[0]['json'][SpeechTokenUsage::RATE_KEY], $providerId);
            }
        }
    }

    public function testAStepChangesTheSeedFingerprintSoTheSeederWritesIt(): void
    {
        foreach (['google:gemini-3.8-flash:chat', 'google:gemini-3.8-flash-tts:text2sound'] as $key) {
            Clock::set(new MockClock(self::utc('2026-12-31 23:59:59')));
            $before = ModelCatalog::fingerprint(ModelCatalog::find($key)[0]);

            Clock::set(new MockClock(self::utc('2027-01-01 00:00:00')));
            $after = ModelCatalog::fingerprint(ModelCatalog::find($key)[0]);

            self::assertNotSame($before, $after, $key);
        }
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
            }
        }
    }

    /** @return iterable<string, array{0: string, 1: float}> */
    public static function cacheWriteBoundary(): iterable
    {
        yield 'the last second without a surcharge' => ['2027-01-11 23:59:59', 1.0];
        yield 'the first second of the surcharge' => ['2027-01-12 00:00:00', 1.25];
        yield 'well after the date' => ['2027-06-01 12:00:00', 1.25];
    }

    #[DataProvider('cacheWriteBoundary')]
    public function testAGemini4CacheWriteCostsMoreFromItsDate(string $at, float $multiple): void
    {
        foreach (['gemini-4-argon', 'gemini-4-carbon', 'gemini-4-hydrogen', 'gemini-4-neon'] as $providerId) {
            // A row without a multiple, and a row holding either side, follow the date.
            foreach ([null, 1.0, 1.25] as $stored) {
                self::assertSame($multiple, ScheduledPriceSteps::cacheWriteMultiplierAt('Google', $providerId, $stored, self::utc($at)), $providerId);
            }
        }
    }

    public function testTheCacheWriteDateIsReadInUtc(): void
    {
        // 2027-01-11 20:00 in New York is 2027-01-12 01:00 UTC.
        $newYork = new \DateTimeImmutable('2027-01-11 20:00:00', new \DateTimeZone('America/New_York'));

        self::assertSame(1.25, ScheduledPriceSteps::cacheWriteMultiplierAt('Google', 'gemini-4-neon', null, $newYork));
    }

    public function testACacheWriteMultipleThatIsNeitherSideIsLeftAlone(): void
    {
        self::assertNull(ScheduledPriceSteps::cacheWriteMultiplierAt('Google', 'gemini-4-neon', 1.1, self::utc('2027-02-01 00:00:00')));
        self::assertNull(ScheduledPriceSteps::cacheWriteMultiplierAt('Google', 'gemini-4-neon', 2.0, self::utc('2026-12-24 00:00:00')));
    }

    public function testACacheWriteStepTouchesNoOtherModelAndNoOtherSeller(): void
    {
        $after = self::utc('2027-02-01 00:00:00');

        self::assertNull(ScheduledPriceSteps::cacheWriteMultiplierAt('Google', 'gemini-3.8-flash', null, $after), 'Gemini 3 does not change.');
        self::assertNull(ScheduledPriceSteps::cacheWriteMultiplierAt('OpenRouter', 'gemini-4-neon', null, $after));
        self::assertNull(ScheduledPriceSteps::cacheWriteMultiplierAt('Anthropic', 'claude-sonnet-5', 1.25, $after));
    }

    public function testCatalogHandsOutTheCacheWriteMultipleInForce(): void
    {
        foreach (['gemini-4-argon', 'gemini-4-carbon', 'gemini-4-hydrogen', 'gemini-4-neon'] as $providerId) {
            Clock::set(new MockClock(self::utc('2027-01-11 23:59:59')));
            $before = ModelCatalog::find('google:'.$providerId);
            self::assertCount(2, $before, $providerId.' chat and vision');

            Clock::set(new MockClock(self::utc('2027-01-12 00:00:00')));
            $from = ModelCatalog::find('google:'.$providerId);
            self::assertCount(2, $from, $providerId.' chat and vision');

            foreach ($before as $index => $row) {
                $label = sprintf('%s BID %d', $providerId, $row['id']);
                self::assertArrayNotHasKey('cache_write_multiplier', $row['json'], $label.': no multiple means no surcharge');
                self::assertSame(1.25, $from[$index]['json']['cache_write_multiplier'], $label);
                // Nothing else moves on that day.
                self::assertSame($row['priceIn'], $from[$index]['priceIn'], $label);
                self::assertSame($row['priceOut'], $from[$index]['priceOut'], $label);
                self::assertSame($row['json']['cache_read_price_per_1M'], $from[$index]['json']['cache_read_price_per_1M'], $label);
                self::assertNotSame(ModelCatalog::fingerprint($row), ModelCatalog::fingerprint($from[$index]), $label.': the seeder writes the new multiple');
            }
        }
    }

    public function testACacheWriteStepLeavesEveryOtherRowAsItIs(): void
    {
        Clock::set(new MockClock(self::utc('2027-01-11 23:59:59')));
        $before = array_column(ModelCatalog::all(), null, 'id');
        Clock::set(new MockClock(self::utc('2027-01-12 00:00:00')));
        $from = array_column(ModelCatalog::all(), null, 'id');

        $moved = [];
        foreach ($before as $id => $row) {
            if (ModelCatalog::fingerprint($row) !== ModelCatalog::fingerprint($from[$id])) {
                $moved[] = $id;
            }
        }

        self::assertSame([400, 401, 433, 434, 435, 436, 446, 447], $moved);
    }

    /**
     * The provider counts written tokens for every public Gemini 4 id
     * ({@see Gemini4Models}). A row of such an id that neither a step nor
     * its own JSON gives the multiple would bill them at the input rate.
     */
    public function testEveryGemini4RowIsChargedForCacheWritesFromTheDate(): void
    {
        Clock::set(new MockClock(self::utc('2027-01-12 00:00:00')));

        $checked = 0;
        foreach (ModelCatalog::all() as $row) {
            if ('Google' !== $row['service'] || !Gemini4Models::usesThinkingLevel((string) $row['providerId']) || !in_array($row['tag'], ['chat', 'pic2text'], true)) {
                continue;
            }
            ++$checked;
            self::assertEqualsWithDelta(1.25, (float) ($row['json']['cache_write_multiplier'] ?? 0.0), 1e-9, sprintf('%s BID %d', $row['providerId'], $row['id']));
        }

        self::assertSame(8, $checked);
    }

    /** A step for a model the catalog does not hold is dead config that reads like a scheduled change. */
    public function testEveryCacheWriteStepMatchesCatalogRowsThatAuthorNoOtherMultiple(): void
    {
        Clock::set(new MockClock(self::utc('2000-01-01 00:00:00')));

        foreach (ScheduledPriceSteps::cacheWriteSteps() as $key => $step) {
            self::assertNotFalse(\DateTimeImmutable::createFromFormat('!Y-m-d', $step['effectiveFrom']), $key);
            self::assertNotFalse(\DateTimeImmutable::createFromFormat('!Y-m-d', $step['verifiedOn']), $key);
            self::assertStringStartsWith('https://', $step['source'], $key);
            self::assertGreaterThan($step['before'], $step['after'], $key);

            $rows = ModelCatalog::find($key);
            self::assertNotEmpty($rows, $key.' has no catalog row; delete the step');
            foreach ($rows as $row) {
                $authored = $row['json']['cache_write_multiplier'] ?? $step['before'];
                self::assertEqualsWithDelta($step['before'], (float) $authored, 1e-9, sprintf('%s BID %d authors another multiple than the step starts from', $key, $row['id']));
            }
        }
    }

    private static function utc(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('UTC'));
    }
}
