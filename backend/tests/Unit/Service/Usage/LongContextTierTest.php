<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Usage;

use App\AI\Messages\MessagesUsage;
use App\AI\Messages\Tools\MessagesToolTurn;
use App\Entity\Model;
use App\Model\ModelCatalog;
use App\Repository\ModelPriceHistoryRepository;
use App\Repository\ModelRepository;
use App\Service\Usage\CostCalculationService;
use App\Service\Usage\LongContextTier;
use App\Service\Usage\TurnUsageLedger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A provider charges its long-context rates for one request whose prompt
 * passes the limit. A usage row that sums several requests is judged on the
 * largest of them, not on the sum (#4137).
 */
final class LongContextTierTest extends TestCase
{
    /** A row of `ModelCatalog::CONTEXT_PRICING`: 2 / 10 per 1M, cached 0.10; above 272,000 tokens 4 / 15, cached 0.20. */
    private const MODEL = 'gpt-6.2-sol';
    private const LIMIT = 272_000;

    public function testTheCatalogRowTheseTestsCountWithIsStillThere(): void
    {
        self::assertSame(
            ['threshold_tokens' => self::LIMIT, 'price_in_above' => 4.0, 'price_out_above' => 15.0, 'cache_price_in_above' => 0.20],
            ModelCatalog::contextPricing(self::MODEL),
            'Pick another row of CONTEXT_PRICING for these tests when this one goes.',
        );
    }

    public function testTenRoundsOfThirtyThousandTokensPayTheStandardRates(): void
    {
        // 300,000 prompt tokens in the row, 30,000 in its largest request:
        //   input  300000 *  2/1M = 0.600000
        //   output  10000 * 10/1M = 0.100000
        $cost = $this->costs()->calculateCost(300_000, 10_000, 0, 0, 1, null, 0, 30_000);

        self::assertSame('0.600000', $cost->inputCost);
        self::assertSame('0.100000', $cost->outputCost);
        self::assertSame('2.00000000', $cost->priceSnapshot['price_in']);
        self::assertSame('10.00000000', $cost->priceSnapshot['price_out']);
    }

    public function testOneRequestOfThreeHundredThousandTokensPaysTheLongContextRates(): void
    {
        //   input  300000 *  4/1M = 1.200000
        //   output  10000 * 15/1M = 0.150000
        $cost = $this->costs()->calculateCost(300_000, 10_000, 0, 0, 1);

        self::assertSame('1.200000', $cost->inputCost);
        self::assertSame('0.150000', $cost->outputCost);
        self::assertSame('4.00000000', $cost->priceSnapshot['price_in']);
        self::assertSame('15.00000000', $cost->priceSnapshot['price_out']);
    }

    /** A row has one set of rates: one round above the limit puts the whole row on the long-context rates. */
    public function testARunWithOneRoundAboveTheLimitPaysTheLongContextRatesForAllOfIt(): void
    {
        // Nine rounds of 30,000 and one of 280,000: 550,000 prompt tokens.
        //   input  550000 *  4/1M = 2.200000
        //   output  10000 * 15/1M = 0.150000
        $cost = $this->costs()->calculateCost(550_000, 10_000, 0, 0, 1, null, 0, 280_000);

        self::assertSame('2.200000', $cost->inputCost);
        self::assertSame('0.150000', $cost->outputCost);
    }

    public function testCacheReadsOfRoundsBelowTheLimitKeepTheStandardCacheRate(): void
    {
        // 300,000 prompt tokens, 200,000 of them read from the cache:
        //   regular 100000 * 2.00/1M = 0.200000
        //   cached  200000 * 0.10/1M = 0.020000
        $summed = $this->costs()->calculateCost(300_000, 0, 200_000, 0, 1, null, 0, 30_000);
        $oneRequest = $this->costs()->calculateCost(300_000, 0, 200_000, 0, 1);

        self::assertSame('0.220000', $summed->inputCost);
        self::assertSame('0.10000000', $summed->priceSnapshot['cache_price_in']);
        self::assertSame('0.440000', $oneRequest->inputCost, 'The same tokens in one request: 100000 * 4/1M + 200000 * 0.20/1M.');
        self::assertSame('0.20000000', $oneRequest->priceSnapshot['cache_price_in']);
    }

    public function testARequestOfExactlyTheLimitStaysOnTheStandardRates(): void
    {
        self::assertSame([], LongContextTier::rates(self::MODEL, self::LIMIT));
        self::assertSame(
            ['price_in' => '4.00000000', 'price_out' => '15.00000000', 'cache_price_in' => '0.20000000'],
            LongContextTier::rates(self::MODEL, self::LIMIT + 1),
        );
    }

    public function testAModelWithoutLongContextRatesIsLeftAlone(): void
    {
        self::assertSame([], LongContextTier::rates('no-such-model', 5_000_000));
        self::assertSame([], LongContextTier::ratesOf(['in_unit' => 'per1000', 'out_unit' => 'per1000'], 'no-such-model', 5_000_000));
        self::assertSame(['per1M', 'per1M', 'per1M', 'persec', '-'], array_map(LongContextTier::unitOf(...), ['per1M', 'per1k', 'per1', 'persec', '-']));
        self::assertSame([], LongContextTier::ratesOf(['in_unit' => 'per1000', 'out_unit' => 'per1000'], self::MODEL, self::LIMIT), 'below the limit a row keeps its own unit');
    }

    /**
     * The long-context rates of the catalog are per million tokens. A row an
     * operator priced per thousand or per token is billed at those rates
     * above the limit, not a thousand or a million times over.
     */
    #[DataProvider('tokenUnits')]
    public function testTheLongContextRatesArePerMillionWhateverTheUnitOfTheRow(string $unit, float $priceIn, float $priceOut): void
    {
        //   input  300000 *  4/1M = 1.200000
        //   output  10000 * 15/1M = 0.150000
        $above = $this->costs($unit, $priceIn, $priceOut)->calculateCost(300_000, 10_000, 0, 0, 1);
        //   input  100000 *  2/1M = 0.200000, in the unit of the row
        //   output  10000 * 10/1M = 0.100000
        $below = $this->costs($unit, $priceIn, $priceOut)->calculateCost(100_000, 10_000, 0, 0, 1);

        self::assertSame(['1.200000', '0.150000'], [$above->inputCost, $above->outputCost]);
        self::assertSame(['4.00000000', LongContextTier::RATE_UNIT, '15.00000000', LongContextTier::RATE_UNIT], [
            $above->priceSnapshot['price_in'], $above->priceSnapshot['in_unit'], $above->priceSnapshot['price_out'], $above->priceSnapshot['out_unit'],
        ], 'the stored row names the unit its rates are in');
        self::assertSame(['0.200000', '0.100000'], [$below->inputCost, $below->outputCost]);
        self::assertSame([$unit, $unit], [$below->priceSnapshot['in_unit'], $below->priceSnapshot['out_unit']]);
    }

    /**
     * @return iterable<string, array{string, float, float}>
     */
    public static function tokenUnits(): iterable
    {
        yield 'per million' => ['per1M', 2.0, 10.0];
        yield 'per thousand' => ['per1000', 0.002, 0.01];
        yield 'per thousand, the short name' => ['per1K', 0.002, 0.01];
        yield 'per token' => ['per1', 0.000002, 0.00001];
    }

    public function testARowThatIsNotPricedPerTokenIsStillRefusedAboveTheLimit(): void
    {
        $cost = $this->costs('persec', 2.0, 10.0)->calculateCost(300_000, 10_000, 0, 0, 1);

        self::assertSame(['0.000000', '0.000000'], [$cost->inputCost, $cost->outputCost]);
        self::assertSame(['persec', 'persec'], [$cost->priceSnapshot['in_unit'], $cost->priceSnapshot['out_unit']]);
        self::assertSame(
            ['price_in' => '4.00000000', 'price_out' => '15.00000000', 'cache_price_in' => '0.20000000', 'out_unit' => LongContextTier::RATE_UNIT],
            LongContextTier::ratesOf(['in_unit' => 'persec', 'out_unit' => 'per1000'], self::MODEL, self::LIMIT + 1),
            'each side by its own unit',
        );
    }

    #[DataProvider('promptsToJudge')]
    public function testTheLimitIsComparedWithTheLargestRequestOfTheRow(int $expected, int $promptTokens, ?int $largest): void
    {
        self::assertSame($expected, LongContextTier::requestPrompt($promptTokens, $largest));
    }

    /**
     * @return iterable<string, array{int, int, int|null}>
     */
    public static function promptsToJudge(): iterable
    {
        yield 'a row of one request names no largest request' => [300_000, 300_000, null];
        yield 'a summed row is judged on its largest request' => [30_000, 300_000, 30_000];
        yield 'zero is not a request' => [300_000, 300_000, 0];
        yield 'a negative value is not a request' => [300_000, 300_000, -5];
        yield 'a request cannot be larger than the row that holds it' => [300_000, 300_000, 400_000];
    }

    public function testAUsageArrayNamesItsLargestRequestOnlyWithANumberAboveZero(): void
    {
        self::assertNull(LongContextTier::largestRequest(['prompt_tokens' => 300_000]));
        self::assertNull(LongContextTier::largestRequest([LongContextTier::USAGE_KEY => 0]));
        self::assertNull(LongContextTier::largestRequest([LongContextTier::USAGE_KEY => 'many']));
        self::assertSame(30_000, LongContextTier::largestRequest([LongContextTier::USAGE_KEY => 30_000]));
        self::assertSame(30_000, LongContextTier::largestRequest([LongContextTier::USAGE_KEY => '30000']));
    }

    public function testTheSumOfTheRoundsKeepsThePromptOfTheLargestRound(): void
    {
        $run = new MessagesUsage();
        foreach ([20_000, 30_000, 25_000] as $prompt) {
            // 5,000 of each round are cache reads and 1,000 cache writes: all three are the prompt.
            $run = MessagesToolTurn::sumUsage($run, new MessagesUsage(
                inputTokens: $prompt - 6_000,
                outputTokens: 100,
                cacheCreationTokens: 1_000,
                cacheReadTokens: 5_000,
            ));
        }

        self::assertSame(75_000, $run->promptTokens());
        self::assertSame(30_000, $run->largestPromptTokens);
        self::assertSame(30_000, $run->withStopReason('end_turn')->largestPromptTokens, 'The copy with the stop reason is the one the row is written from.');
        self::assertSame(30_000, $run->toRateLimitUsage()[LongContextTier::USAGE_KEY]);
        self::assertSame(75_000, $run->toRateLimitUsage()['prompt_tokens']);
    }

    public function testTheUsageOfOneRequestNamesNoLargestRequest(): void
    {
        $usage = new MessagesUsage(inputTokens: 300_000, outputTokens: 10);

        self::assertArrayNotHasKey(LongContextTier::USAGE_KEY, $usage->toRateLimitUsage());
        self::assertSame(300_000, $usage->largestPrompt());
    }

    public function testATurnSummedFromTheLedgerKeepsThePromptOfItsLargestCall(): void
    {
        $ledger = new TurnUsageLedger();
        $ledger->addContribution('turn', 'call-1', ['prompt_tokens' => 150_000, 'completion_tokens' => 10, 'total_tokens' => 150_010]);
        // A gateway run inside the turn: 200,000 tokens over rounds of at most 90,000.
        $ledger->addContribution('turn', 'call-2', ['prompt_tokens' => 200_000, 'completion_tokens' => 10, 'total_tokens' => 200_010, LongContextTier::USAGE_KEY => 90_000]);

        $closed = $ledger->close('turn');
        self::assertNotNull($closed);
        $billed = $ledger->billedUsage('turn', $closed);

        self::assertSame(350_000, $billed['prompt_tokens']);
        self::assertSame(150_000, $billed[LongContextTier::USAGE_KEY] ?? null);
    }

    /**
     * The close freezes the tokens of the row. A call that reports after it
     * is no part of the row, so its size must not put the row on the
     * long-context rates either.
     */
    public function testACallThatArrivesAfterTheCloseDoesNotChangeTheLargestPromptOfTheRow(): void
    {
        $ledger = new TurnUsageLedger();
        $ledger->addContribution('turn', 'call-1', ['prompt_tokens' => 150_000, 'completion_tokens' => 10, 'total_tokens' => 150_010]);

        $closed = $ledger->close('turn');
        self::assertNotNull($closed);
        $ledger->addContribution('turn', 'late', ['prompt_tokens' => 280_000, 'completion_tokens' => 10, 'total_tokens' => 280_010]);
        $billed = $ledger->billedUsage('turn', $closed);

        self::assertSame(150_000, $billed['prompt_tokens']);
        self::assertSame(150_000, $billed[LongContextTier::USAGE_KEY] ?? null);
    }

    private function costs(string $unit = 'per1M', float $priceIn = 2.0, float $priceOut = 10.0): CostCalculationService
    {
        $model = $this->createStub(Model::class);
        $model->method('getService')->willReturn('OpenAI');
        $model->method('getProviderId')->willReturn(self::MODEL);
        $model->method('getPriceIn')->willReturn($priceIn);
        $model->method('getPriceOut')->willReturn($priceOut);
        $model->method('getInUnit')->willReturn($unit);
        $model->method('getOutUnit')->willReturn($unit);
        $model->method('getJson')->willReturn(['cache_read_price_per_1M' => 0.10]);

        $models = $this->createStub(ModelRepository::class);
        $models->method('find')->willReturn($model);
        $history = $this->createStub(ModelPriceHistoryRepository::class);
        $history->method('findPriceAtTimestamp')->willReturn(null);

        return new CostCalculationService($models, $history, new NullLogger());
    }
}
