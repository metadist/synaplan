<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Usage;

use App\AI\Pipeline\AiCall;
use App\AI\Pipeline\AiCallContext;
use App\AI\Pipeline\AiCallOptions;
use App\AI\Pipeline\AiCallPayload;
use App\AI\Pipeline\AiCallSource;
use App\AI\Pipeline\AiCapability;
use App\AI\Provider\Google\GoogleUsage;
use App\Entity\Model;
use App\Model\ModelCatalog;
use App\Repository\ModelPriceHistoryRepository;
use App\Repository\ModelRepository;
use App\Service\Usage\CachePriceResolver;
use App\Service\Usage\CostCalculationService;
use App\Service\Usage\StoppedStreamUsage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/**
 * From 2027-01-12 Google bills what a Gemini 4 request writes to its prompt
 * cache at 1.25 times the input rate (#4053). Until then a write costs the
 * input rate. The charge follows the time of the request, whatever the stored
 * row says.
 */
final class Gemini4CacheWriteCostTest extends TestCase
{
    private const BEFORE = '2027-01-11 23:59:59';
    private const FROM = '2027-01-12 00:00:00';

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
    }

    /** @return iterable<string, array{0: string, 1: float}> */
    public static function bothSidesOfTheDate(): iterable
    {
        yield 'the last second without a surcharge' => [self::BEFORE, 1.0];
        yield 'the first second of the surcharge' => [self::FROM, 1.25];
        yield 'well after the date' => ['2027-06-01 12:00:00', 1.25];
    }

    #[DataProvider('bothSidesOfTheDate')]
    public function testACountTheResponseReportsIsBilledAtTheRateOfTheRequestsDay(string $at, float $multiple): void
    {
        $row = self::row('gemini-4-neon');
        $cost = $this->costs($row)->calculateCost(10_000, 0, 0, 10_000, 1, self::utc($at)->getTimestamp());

        self::assertSame(self::dollars(10_000 * $row['priceIn'] * $multiple), $cost->totalCost);
        self::assertSame(10_000, $cost->billedInputTokens);
    }

    #[DataProvider('bothSidesOfTheDate')]
    public function testAPromptAtTheMinimumIsBilledAsWritten(string $at, float $multiple): void
    {
        $row = self::row('gemini-4-carbon');
        $usage = GoogleUsage::fromMetadata(['promptTokenCount' => 4096, 'candidatesTokenCount' => 0], 'gemini-4-carbon');

        $cost = $this->costs($row)->calculateCost($usage['prompt_tokens'], 0, $usage['cached_tokens'], $usage['cache_creation_tokens'], 1, self::utc($at)->getTimestamp());

        self::assertSame(self::dollars(4096 * $row['priceIn'] * $multiple), $cost->totalCost);
    }

    /** A stopped stream has no usage from Google: its row is estimated, written tokens included (#4142). */
    #[DataProvider('bothSidesOfTheDate')]
    public function testAStoppedStreamOfAPromptAtTheMinimumIsBilledAsWritten(string $at, float $multiple): void
    {
        $row = self::row('gemini-4-carbon');
        $call = new AiCall(
            AiCapability::ChatStream,
            'google',
            'gemini-4-carbon',
            new AiCallContext(userId: 3, source: AiCallSource::ChatStream),
            AiCallPayload::chat([['role' => 'user', 'content' => 'a long prompt']]),
            AiCallOptions::fromArray([], stream: true),
        );
        // 16,384 bytes of prompt are 4,096 tokens, 4,000 bytes of answer 1,000.
        $usage = StoppedStreamUsage::of($call, str_repeat('p', 16_384), '', str_repeat('a', 4_000));

        $cost = $this->costs($row)->calculateCost($usage['prompt_tokens'], $usage['completion_tokens'], 0, $usage['cache_creation_tokens'], 1, self::utc($at)->getTimestamp());

        self::assertSame(4_096, $usage['cache_creation_tokens']);
        self::assertSame(self::dollars(4_096 * $row['priceIn'] * $multiple + 1_000 * $row['priceOut']), $cost->totalCost);
    }

    public function testAStoppedStreamOfAPromptBelowTheMinimumKeepsTheByteEstimate(): void
    {
        $call = new AiCall(
            AiCapability::ChatStream,
            'google',
            'gemini-4-carbon',
            new AiCallContext(userId: 3, source: AiCallSource::ChatStream),
            AiCallPayload::chat([['role' => 'user', 'content' => 'a short prompt']]),
            AiCallOptions::fromArray([], stream: true),
        );

        self::assertSame([], StoppedStreamUsage::of($call, str_repeat('p', 16_380), '', str_repeat('a', 4_000)));
    }

    public function testAPromptBelowTheMinimumIsNeverWritten(): void
    {
        $row = self::row('gemini-4-carbon');
        $usage = GoogleUsage::fromMetadata(['promptTokenCount' => 4095, 'candidatesTokenCount' => 0], 'gemini-4-carbon');

        foreach ([self::BEFORE, self::FROM] as $at) {
            $cost = $this->costs($row)->calculateCost($usage['prompt_tokens'], 0, $usage['cached_tokens'], $usage['cache_creation_tokens'], 1, self::utc($at)->getTimestamp());
            self::assertSame(self::dollars(4095 * $row['priceIn']), $cost->totalCost, $at);
        }
    }

    #[DataProvider('bothSidesOfTheDate')]
    public function testAPromptPartlyReadFromTheCacheWritesTheRest(string $at, float $multiple): void
    {
        $row = self::row('gemini-4-hydrogen');
        $usage = GoogleUsage::fromMetadata(['promptTokenCount' => 10_000, 'candidatesTokenCount' => 100, 'cachedContentTokenCount' => 6_000], 'gemini-4-hydrogen');

        $cost = $this->costs($row)->calculateCost($usage['prompt_tokens'], $usage['completion_tokens'], $usage['cached_tokens'], $usage['cache_creation_tokens'], 1, self::utc($at)->getTimestamp());

        $expected = 4_000 * $row['priceIn'] * $multiple + 6_000 * $row['json']['cache_read_price_per_1M'] + 100 * $row['priceOut'];
        self::assertSame(self::dollars($expected), $cost->totalCost);
        self::assertSame(10_000, $cost->billedInputTokens);
    }

    /** A request without a time of its own is billed by the clock. */
    public function testARequestWithoutATimestampIsBilledByTheClock(): void
    {
        $row = self::row('gemini-4-neon');

        Clock::set(new MockClock(self::utc(self::BEFORE)));
        $before = $this->costs($row)->calculateCost(10_000, 0, 0, 10_000, 1);
        Clock::set(new MockClock(self::utc(self::FROM)));
        $from = $this->costs($row)->calculateCost(10_000, 0, 0, 10_000, 1);

        self::assertSame(self::dollars(10_000 * $row['priceIn']), $before->totalCost);
        self::assertSame(self::dollars(10_000 * $row['priceIn'] * 1.25), $from->totalCost);
    }

    /** The row a seed run wrote after the date holds 1.25; a request from before the date is not billed at it. */
    public function testARowSeededAfterTheDateDoesNotSurchargeAnEarlierRequest(): void
    {
        $row = self::row('gemini-4-neon');
        $row['json']['cache_write_multiplier'] = 1.25;

        $cost = $this->costs($row)->calculateCost(10_000, 0, 0, 10_000, 1, self::utc(self::BEFORE)->getTimestamp());

        self::assertSame(self::dollars(10_000 * $row['priceIn']), $cost->totalCost);
    }

    public function testAnOperatorsOwnRateIsBilledAsStored(): void
    {
        $row = self::row('gemini-4-neon');
        $row['json']['cache_write_multiplier'] = 1.1;

        foreach ([self::BEFORE, self::FROM] as $at) {
            $cost = $this->costs($row)->calculateCost(10_000, 0, 0, 10_000, 1, self::utc($at)->getTimestamp());
            self::assertSame(self::dollars(10_000 * $row['priceIn'] * 1.1), $cost->totalCost, $at);
        }
    }

    /** Google's change names Gemini 4 only. */
    public function testAGemini3RowKeepsItsFreeWrites(): void
    {
        $row = self::row('gemini-3.8-flash');
        $usage = GoogleUsage::fromMetadata(['promptTokenCount' => 10_000, 'candidatesTokenCount' => 0], 'gemini-3.8-flash');
        self::assertSame(0, $usage['cache_creation_tokens']);

        // Even a count from elsewhere costs what ordinary input costs there.
        $at = self::utc('2027-06-01 12:00:00')->getTimestamp();
        $written = $this->costs($row)->calculateCost(10_000, 0, 0, 10_000, 1, $at);
        $ordinary = $this->costs($row)->calculateCost(10_000, 0, 0, 0, 1, $at);

        self::assertGreaterThan(0.0, (float) $ordinary->totalCost);
        self::assertSame($ordinary->totalCost, $written->totalCost);
    }

    /** The drift check compares the rate billing charges today. */
    public function testTheEffectiveWriteRateFollowsTheClock(): void
    {
        $row = self::row('gemini-4-neon');
        $model = $this->model($row);
        $resolver = new CachePriceResolver();

        Clock::set(new MockClock(self::utc(self::BEFORE)));
        self::assertEqualsWithDelta($row['priceIn'], $resolver->effectiveCacheWritePer1M($model), 1e-9);
        Clock::set(new MockClock(self::utc(self::FROM)));
        self::assertEqualsWithDelta($row['priceIn'] * 1.25, $resolver->effectiveCacheWritePer1M($model), 1e-9);
    }

    /**
     * The chat row of a Google model as the catalog authors it before the date.
     *
     * @return array{priceIn: float, priceOut: float, inUnit: string, outUnit: string, providerId: string, json: array<string, mixed>}
     */
    private static function row(string $providerId): array
    {
        Clock::set(new MockClock(self::utc('2026-12-24 12:00:00')));
        $rows = ModelCatalog::find('google:'.$providerId.':chat');
        self::assertCount(1, $rows, $providerId);
        self::assertArrayNotHasKey('cache_write_multiplier', $rows[0]['json'], $providerId.' authors no write rate before the date');

        return [
            'priceIn' => (float) $rows[0]['priceIn'],
            'priceOut' => (float) $rows[0]['priceOut'],
            'inUnit' => (string) $rows[0]['inUnit'],
            'outUnit' => (string) $rows[0]['outUnit'],
            'providerId' => $providerId,
            'json' => $rows[0]['json'],
        ];
    }

    /** @param array{priceIn: float, priceOut: float, inUnit: string, outUnit: string, providerId: string, json: array<string, mixed>} $row */
    private function model(array $row): Model
    {
        $model = $this->createStub(Model::class);
        $model->method('getService')->willReturn('Google');
        $model->method('getProviderId')->willReturn($row['providerId']);
        $model->method('getPriceIn')->willReturn($row['priceIn']);
        $model->method('getPriceOut')->willReturn($row['priceOut']);
        $model->method('getInUnit')->willReturn($row['inUnit']);
        $model->method('getOutUnit')->willReturn($row['outUnit']);
        $model->method('getJson')->willReturn($row['json']);
        $model->method('isPriceKnown')->willReturn(true);

        return $model;
    }

    /** @param array{priceIn: float, priceOut: float, inUnit: string, outUnit: string, providerId: string, json: array<string, mixed>} $row */
    private function costs(array $row): CostCalculationService
    {
        $models = $this->createStub(ModelRepository::class);
        $models->method('find')->willReturn($this->model($row));
        $history = $this->createStub(ModelPriceHistoryRepository::class);
        $history->method('findPriceAtTimestamp')->willReturn(null);

        return new CostCalculationService($models, $history, new NullLogger());
    }

    /** Dollars for a sum of tokens times a price per 1M, as billing formats it. */
    private static function dollars(float $tokensTimesPricePer1M): string
    {
        return number_format($tokensTimesPricePer1M / 1_000_000, 6, '.', '');
    }

    private static function utc(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('UTC'));
    }
}
