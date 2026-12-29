<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\Model;
use App\Model\ModelCatalog;
use App\Repository\ModelPriceHistoryRepository;
use App\Repository\ModelRepository;
use App\Service\Chat\Loop\ChatRunRates;
use App\Service\Usage\CostCalculationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/**
 * The budget estimate of a chat run is not lower than what the run can be
 * billed (#4142). Each case prices the same tokens twice: with the rates of
 * the run, and with {@see CostCalculationService} as the usage row is priced,
 * every prompt token written to the provider's cache.
 */
final class ChatRunRatesTest extends TestCase
{
    private const CHARS_PER_TOKEN = 4;
    private const BEFORE_THE_GEMINI_4_STEP = '2027-01-11 23:59:59';
    private const FROM_THE_GEMINI_4_STEP = '2027-01-12 00:00:00';

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
    }

    /** @return iterable<string, array{0: string, 1: string, 2: int}> */
    public static function billedAtMost(): iterable
    {
        yield 'Gemini 4 before its cache writes are charged' => ['google:gemini-4-carbon:chat', self::BEFORE_THE_GEMINI_4_STEP, 10_000];
        yield 'Gemini 4 from the day its cache writes cost 1.25 times' => ['google:gemini-4-carbon:chat', self::FROM_THE_GEMINI_4_STEP, 10_000];
        yield 'Claude, whose cache writes cost 1.25 times' => ['anthropic:claude-sonnet-5:chat', '2026-12-25 12:00:00', 10_000];
        yield 'an OpenAI model that authors its write multiple' => ['openai:gpt-6.2-sol:chat', '2026-12-25 12:00:00', 10_000];
        yield 'a context above the long-context limit' => ['openai:gpt-6.2-sol:chat', '2026-12-25 12:00:00', 300_000];
        yield 'a context one token above the limit' => ['openai:gpt-6.2-sol:chat', '2026-12-25 12:00:00', 272_001];
    }

    #[DataProvider('billedAtMost')]
    public function testACallIsEstimatedAtNoLessThanItCanBeBilled(string $catalogKey, string $at, int $promptTokens): void
    {
        $now = new \DateTimeImmutable($at, new \DateTimeZone('UTC'));
        Clock::set(new MockClock($now));
        $model = self::catalogModel($catalogKey);

        $rates = ChatRunRates::of($model, 0.0);
        self::assertNotNull($rates);

        $billed = $this->costs($model)->calculateCost($promptTokens, ChatRunRates::ANSWER_TOKENS, 0, $promptTokens, 1, $now->getTimestamp());
        $billedMicro = (int) round((float) $billed->totalCost * 1_000_000);

        self::assertGreaterThan(0, $billedMicro);
        self::assertGreaterThanOrEqual($billedMicro, $rates->call($promptTokens * self::CHARS_PER_TOKEN));
    }

    public function testTheInputOfAGemini4ModelCostsAQuarterMoreFromTheDate(): void
    {
        $model = self::catalogModel('google:gemini-4-carbon:chat');

        Clock::set(new MockClock(new \DateTimeImmutable(self::BEFORE_THE_GEMINI_4_STEP, new \DateTimeZone('UTC'))));
        $before = ChatRunRates::of($model, 0.0);
        Clock::set(new MockClock(new \DateTimeImmutable(self::FROM_THE_GEMINI_4_STEP, new \DateTimeZone('UTC'))));
        $from = ChatRunRates::of($model, 0.0);

        self::assertNotNull($before);
        self::assertNotNull($from);
        // $4 per 1M tokens, 4 characters a token: 1 micro-dollar a character.
        self::assertEqualsWithDelta(1.0, $before->inMicroPerChar, 1e-9);
        self::assertEqualsWithDelta(1.25, $from->inMicroPerChar, 1e-9);
        self::assertSame($before->answerMicro, $from->answerMicro, 'the answer is not written to the cache');
    }

    public function testAModelWithoutAWriteChargeKeepsItsInputRate(): void
    {
        $rates = ChatRunRates::of((new Model())->setService('Mistral')->setProviderId('mistral-large-latest')
            ->setPriceIn(4.0)->setInUnit('per1M')->setPriceOut(20.0)->setOutUnit('per1M'), 0.0);

        self::assertNotNull($rates);
        self::assertEqualsWithDelta(1.0, $rates->inMicroPerChar, 1e-9);
        self::assertSame(0, $rates->tierChars);
        self::assertArrayNotHasKey('tier', $rates->encode());
    }

    /**
     * The long-context rates are per million tokens whatever the unit of
     * the row. Read with the row's unit, a row priced per thousand was
     * estimated at a thousand times its bill above the limit, and a run
     * the month could pay for was refused.
     *
     * @return iterable<string, array{0: string, 1: float, 2: float}>
     */
    public static function tokenUnits(): iterable
    {
        yield 'per million' => ['per1M', 2.0, 10.0];
        yield 'per thousand' => ['per1000', 0.002, 0.01];
        yield 'per thousand, short' => ['per1K', 0.002, 0.01];
        yield 'per token' => ['per1', 0.000002, 0.00001];
    }

    #[DataProvider('tokenUnits')]
    public function testTheLongContextRatesAreEstimatedPerMillionWhateverTheRowsUnit(string $unit, float $priceIn, float $priceOut): void
    {
        Clock::set(new MockClock(new \DateTimeImmutable('2026-12-25 12:00:00', new \DateTimeZone('UTC'))));
        $catalog = ChatRunRates::of(self::catalogModel('openai:gpt-6.2-sol:chat'), 0.0);
        $row = self::catalogModel('openai:gpt-6.2-sol:chat')->setPriceIn($priceIn)->setInUnit($unit)->setPriceOut($priceOut)->setOutUnit($unit);

        $rates = ChatRunRates::of($row, 0.0);

        self::assertNotNull($catalog);
        self::assertNotNull($rates);
        self::assertEqualsWithDelta($catalog->inMicroPerChar, $rates->inMicroPerChar, 1e-9);
        self::assertEqualsWithDelta($catalog->tierInMicroPerChar, $rates->tierInMicroPerChar, 1e-9, 'the same model costs the same above the limit');
        self::assertSame($catalog->tierAnswerMicro, $rates->tierAnswerMicro);
        self::assertSame($catalog->call(900_000), $rates->call(900_000));
    }

    public function testAWriteMultipleBelowOneNeverLowersTheEstimate(): void
    {
        $rates = ChatRunRates::of((new Model())->setService('OpenAI')->setProviderId('some-model')
            ->setPriceIn(4.0)->setInUnit('per1M')->setPriceOut(20.0)->setOutUnit('per1M')
            ->setJson(['cache_write_multiplier' => 0.5]), 0.0);

        self::assertNotNull($rates);
        self::assertEqualsWithDelta(1.0, $rates->inMicroPerChar, 1e-9);
    }

    public function testTheLongContextRatesCountFromThreeCharactersAToken(): void
    {
        Clock::set(new MockClock(new \DateTimeImmutable('2026-12-25 12:00:00', new \DateTimeZone('UTC'))));
        $rates = ChatRunRates::of(self::catalogModel('openai:gpt-6.2-sol:chat'), 0.0);

        self::assertNotNull($rates);
        // 272,000 tokens at 3 characters a token.
        self::assertSame(816_000, $rates->tierChars);
        // $2 and $4 per 1M tokens, written at 1.25 times, 4 characters a token.
        self::assertEqualsWithDelta(0.625, $rates->inRate(815_999), 1e-9);
        self::assertEqualsWithDelta(1.25, $rates->inRate(816_000), 1e-9);
        // 4,096 answer tokens at $10 and at $15 per 1M.
        self::assertSame(40_960, $rates->answerMicro);
        self::assertSame(61_440, $rates->tierAnswerMicro);
        self::assertSame((int) ceil(815_999 * 0.625) + 40_960, $rates->call(815_999));
        self::assertSame(1_020_000 + 61_440, $rates->call(816_000));
    }

    public function testAnAnswerCostsMoreOnceTheCallPassesTheLimit(): void
    {
        $rates = new ChatRunRates(1.0, 40_000, 1_000, 2.0, 60_000);

        self::assertSame(500.0, $rates->answerIn(999, 500.0, 900), 'both calls below the limit');
        self::assertSame(750.0, $rates->answerIn(1_000, 500.0, 900), 'the new call passes it');
        self::assertSame(500.0, $rates->answerIn(1_200, 500.0, 1_000), 'the answer was already written above it');
        self::assertSame(500.0, (new ChatRunRates(1.0, 40_000))->answerIn(5_000, 500.0, 900), 'a model without a limit');
    }

    public function testTheTextOfAnAnswerHasAPriceOfItsOwn(): void
    {
        // A full answer of 4,096 tokens costs 40,960 below the limit and 61,440 above it: 10 and 15 a token.
        $rates = new ChatRunRates(1.0, 40_960, 1_000, 2.0, 61_440);

        self::assertSame(1_000.0, $rates->answerOf(400, 999), '400 characters are 100 tokens');
        self::assertSame(1_500.0, $rates->answerOf(400, 1_000), 'in a call past the limit');
        self::assertSame(0.0, $rates->answerOf(0, 999));
        self::assertSame(0.0, $rates->answerOf(-5, 999));
        self::assertSame(1_000.0, (new ChatRunRates(1.0, 40_960))->answerOf(400, 50_000), 'a model without a limit');
    }

    public function testTheCharactersABudgetPaysForStopAtTheLimitUnlessTheHigherRateIsPaidToo(): void
    {
        $rates = new ChatRunRates(1.0, 40_000, 1_000, 2.0, 60_000);

        self::assertSame(600, $rates->charsFor(600.0), 'below the limit at the base rate');
        self::assertSame(999, $rates->charsFor(1_500.0), 'not enough for the limit at the higher rate: all that stays under it');
        self::assertSame(1_250, $rates->charsFor(2_500.0), 'above the limit every character costs the higher rate');
        self::assertSame(0, $rates->charsFor(-5.0));
        self::assertNull((new ChatRunRates(0.0, 0))->charsFor(1_000.0), 'no input price');
        self::assertSame(5_000, (new ChatRunRates(1.0, 40_000))->charsFor(5_000.0), 'a model without a limit');
        // The call already sends 700 characters: 299 more stay under the limit.
        self::assertSame(200, $rates->charsFor(200.0, 700));
        self::assertSame(299, $rates->charsFor(400.0, 700), 'the higher rate would pay for 200');
        // Past the limit the 700 already sent cost the higher rate too: that rise comes off first.
        self::assertSame(299, $rates->charsFor(800.0, 700), '800 pays for the rise of 700 and 50 more: less than what stays under the limit');
        self::assertSame(299, $rates->charsFor(1_299.0, 700));
        self::assertSame(300, $rates->charsFor(1_300.0, 700), '(700 + 300) at 2.0 is 1,300 more than 700 at 1.0');
        self::assertSame(400, $rates->charsFor(1_500.0, 700));
        self::assertSame(300, $rates->charsFor(600.0, 1_500), 'a call already past the limit pays the higher rate for every character');
    }

    public function testARunKeepsItsLongContextRatesAcrossAStoredState(): void
    {
        $rates = new ChatRunRates(0.625, 40_960, 816_000, 1.25, 61_440);

        self::assertEquals($rates, ChatRunRates::decode($rates->encode()));
    }

    public function testARunStoredBeforeTheRatesKnewALimitStillDecodes(): void
    {
        self::assertEquals(new ChatRunRates(0.625, 40_960), ChatRunRates::decode(['in' => 0.625, 'answer' => 40_960]));
        self::assertEquals(new ChatRunRates(0.625, 40_960), ChatRunRates::decode(['in' => 0.625, 'answer' => 40_960, 'tier' => ['chars' => 'many', 'in' => 1.25, 'answer' => 61_440]]));
        self::assertEquals(new ChatRunRates(0.625, 40_960), ChatRunRates::decode(['in' => 0.625, 'answer' => 40_960, 'tier' => ['chars' => 0, 'in' => 1.25, 'answer' => 61_440]]));
    }

    public function testStoredLongContextRatesAreNeverBelowTheBaseRates(): void
    {
        $decoded = ChatRunRates::decode(['in' => 0.625, 'answer' => 40_960, 'tier' => ['chars' => 816_000, 'in' => 0.1, 'answer' => 5]]);

        self::assertEquals(new ChatRunRates(0.625, 40_960, 816_000, 0.625, 40_960), $decoded);
    }

    /** The chat row of a model as the catalog authors it at the mocked time. */
    private static function catalogModel(string $key): Model
    {
        $rows = ModelCatalog::find($key);
        self::assertCount(1, $rows, $key);
        $row = $rows[0];

        return (new Model())->setService((string) $row['service'])->setProviderId((string) $row['providerId'])
            ->setPriceIn((float) $row['priceIn'])->setInUnit((string) $row['inUnit'])
            ->setPriceOut((float) $row['priceOut'])->setOutUnit((string) $row['outUnit'])
            ->setJson($row['json']);
    }

    private function costs(Model $model): CostCalculationService
    {
        $models = $this->createStub(ModelRepository::class);
        $models->method('find')->willReturn($model);
        $history = $this->createStub(ModelPriceHistoryRepository::class);
        $history->method('findPriceAtTimestamp')->willReturn(null);

        return new CostCalculationService($models, $history, new NullLogger());
    }
}
