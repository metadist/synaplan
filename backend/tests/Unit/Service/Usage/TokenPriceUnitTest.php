<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Usage;

use App\Entity\Model;
use App\Entity\ModelPriceHistory;
use App\Model\ProviderReportedCost;
use App\Repository\ModelPriceHistoryRepository;
use App\Repository\ModelRepository;
use App\Service\Usage\CostCalculationService;
use App\Service\Usage\TokenRates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;

/**
 * Tokens are billed only at a price whose unit counts tokens. A price per
 * character, image, second or request bills no token: the row costs
 * nothing, says its price is unknown, and is logged.
 */
final class TokenPriceUnitTest extends TestCase
{
    private BufferingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new BufferingLogger();
    }

    protected function tearDown(): void
    {
        $this->logger->cleanLogs();
    }

    #[TestWith(['per1M', 0.000003])]
    #[TestWith(['per1m', 0.000003])]
    #[TestWith(['per1Mtokens', 0.000003])]
    #[TestWith(['per1K', 0.003])]
    #[TestWith(['per1000', 0.003])]
    #[TestWith(['per1', 3.0])]
    public function testAUnitThatCountsTokensGivesThePriceOfOne(string $unit, float $perToken): void
    {
        self::assertEqualsWithDelta($perToken, TokenRates::perToken(3.0, $unit), 1e-12);
    }

    #[TestWith(['perChar'])]
    #[TestWith(['per1000chars'])]
    #[TestWith(['per1Mchars'])]
    #[TestWith(['perImage'])]
    #[TestWith(['perpic'])]
    #[TestWith(['persec'])]
    #[TestWith(['permin'])]
    #[TestWith(['perhour'])]
    #[TestWith(['per_generation'])]
    #[TestWith(['per_request'])]
    #[TestWith(['-'])]
    #[TestWith(['free'])]
    #[TestWith([''])]
    #[TestWith(['something new'])]
    public function testAnyOtherUnitGivesNoTokenPrice(string $unit): void
    {
        self::assertNull(TokenRates::perToken(3.0, $unit));
    }

    /**
     * @return iterable<string, array{float, string, float, string, int, int, list<string>}>
     */
    public static function mediaRows(): iterable
    {
        yield 'an image model, tokens on both sides' => [0.0, '-', 0.04, 'perImage', 1200, 300, [TokenRates::OUTPUT]];
        yield 'a speech model priced per character' => [15.0, 'perChar', 0.0, 'perChar', 900, 0, [TokenRates::INPUT]];
        yield 'a transcription model priced per minute' => [0.006, 'permin', 0.0, '-', 400, 80, [TokenRates::INPUT]];
        yield 'both sides priced per second' => [0.05, 'persec', 0.4, 'persec', 10, 10, [TokenRates::INPUT, TokenRates::OUTPUT]];
        yield 'a unit nobody knows' => [2.0, 'perThing', 2.0, 'perThing', 10, 10, [TokenRates::INPUT, TokenRates::OUTPUT]];
    }

    /**
     * @param list<string> $refused
     */
    #[DataProvider('mediaRows')]
    public function testTokensOnAModelThatIsNotPricedPerTokenCostNothingAndSaySo(float $priceIn, string $inUnit, float $priceOut, string $outUnit, int $prompt, int $completion, array $refused): void
    {
        $cost = $this->costs($this->model($priceIn, $priceOut, $inUnit, $outUnit))->calculateCost($prompt, $completion, 0, 0, 7);

        self::assertSame('0.000000', $cost->totalCost);
        self::assertFalse($cost->priceSnapshot['price_known']);
        self::assertSame($refused, $cost->priceSnapshot['unit_refused']);

        $warnings = $this->warnings();
        self::assertCount(1, $warnings);
        self::assertSame(7, $warnings[0]['model_id']);
        self::assertSame($inUnit, $warnings[0]['in_unit']);
        self::assertSame($outUnit, $warnings[0]['out_unit']);
        self::assertSame($refused, $warnings[0]['refused']);
    }

    public function testTheSidePricedPerTokenIsStillBilled(): void
    {
        $cost = $this->costs($this->model(3.0, 0.04, 'per1M', 'perImage'))->calculateCost(1_000_000, 500, 0, 0, 7);

        self::assertSame('3.000000', $cost->inputCost);
        self::assertSame('0.000000', $cost->outputCost);
        self::assertSame('3.000000', $cost->totalCost);
        self::assertFalse($cost->priceSnapshot['price_known'], 'the output of this call has no price');
        self::assertSame([TokenRates::OUTPUT], $cost->priceSnapshot['unit_refused']);
    }

    public function testCachedTokensWithoutAPriceOfTheirOwnFollowTheRefusedInputPrice(): void
    {
        $cost = $this->costs($this->model(15.0, 0.0, 'perChar', 'perChar'))->calculateCost(4000, 0, 4000, 0, 7);

        self::assertSame('0.000000', $cost->totalCost);
        self::assertFalse($cost->priceSnapshot['price_known']);
        self::assertSame([TokenRates::INPUT], $cost->priceSnapshot['unit_refused']);
        self::assertCount(1, $this->warnings());
    }

    /**
     * `cache_read_price_per_1M` is per million tokens by its name. A row
     * priced per thousand or per single token must not shift it: $0.30 per
     * million would become $300 per million.
     */
    #[TestWith(['per1M', 3.0])]
    #[TestWith(['per1K', 0.003])]
    #[TestWith(['per1000', 0.003])]
    #[TestWith(['per1', 0.000003])]
    public function testTheCacheReadPriceIsPerMillionWhateverTheInputUnitIs(string $inUnit, float $priceIn): void
    {
        $model = $this->model($priceIn, 15.0, $inUnit, 'per1M', cacheReadPerMillion: 0.30);

        $cost = $this->costs($model)->calculateCost(1_000_000, 0, 1_000_000, 0, 7);

        self::assertSame('0.300000', $cost->inputCost);
        self::assertSame('2.700000', $cost->cacheSavings, 'against $3.00 per million at the full input price');
        self::assertTrue($cost->priceSnapshot['price_known']);
        self::assertSame([], $this->warnings());
    }

    public function testACacheReadPriceFromThePriceHistoryIsReadTheSameWay(): void
    {
        $history = (new ModelPriceHistory())
            ->setPriceIn('0.00300000')
            ->setInUnit('per1K')
            ->setPriceOut('15.00000000')
            ->setOutUnit('per1M')
            ->setCachePriceIn('0.30000000');

        $cost = $this->costs($this->model(0.003, 15.0, 'per1K', 'per1M'), $history)->calculateCost(1_000_000, 0, 1_000_000, 0, 7);

        self::assertSame('history', $cost->priceSnapshot['source']);
        self::assertSame('0.300000', $cost->inputCost);
    }

    /**
     * Cached tokens with a price of their own are billed at it even when the
     * row's input price is no token price: nothing about them is unknown.
     */
    public function testCachedTokensWithAPriceOfTheirOwnAreBilledOnAnyRow(): void
    {
        $model = $this->model(0.0, 10.0, 'perChar', 'per1M', cacheReadPerMillion: 1.5);

        $cost = $this->costs($model)->calculateCost(4000, 100, 4000, 0, 7);

        self::assertSame('0.006000', $cost->inputCost);
        self::assertSame('0.001000', $cost->outputCost);
        self::assertTrue($cost->priceSnapshot['price_known']);
        self::assertArrayNotHasKey('unit_refused', $cost->priceSnapshot);
        self::assertSame([], $this->warnings());
    }

    public function testCachedTokensAloneDoNotRefuseAnInputPriceTheyDoNotUse(): void
    {
        $model = $this->model(15.0, 0.0, 'perChar', 'perChar', cacheReadPerMillion: 1.5);

        $cost = $this->costs($model)->calculateCost(4000, 0, 4000, 0, 7);

        self::assertSame('0.006000', $cost->totalCost);
        self::assertTrue($cost->priceSnapshot['price_known']);
        self::assertSame([], $this->warnings());
    }

    /**
     * @param int $prompt        all input tokens, 4000 of them read from the cache
     * @param int $cacheCreation tokens written to the cache, which pay a multiple of the input price
     */
    #[TestWith([5000, 0])]
    #[TestWith([4000, 600])]
    public function testTokensThatNeedARefusedInputPriceStayUnbilledNextToPricedCachedOnes(int $prompt, int $cacheCreation): void
    {
        $model = $this->model(15.0, 0.0, 'perChar', 'perChar', cacheReadPerMillion: 1.5);

        $cost = $this->costs($model)->calculateCost($prompt, 0, 4000, $cacheCreation, 7);

        self::assertSame('0.006000', $cost->totalCost, 'only the cached tokens have a price');
        self::assertFalse($cost->priceSnapshot['price_known']);
        self::assertSame([TokenRates::INPUT], $cost->priceSnapshot['unit_refused']);
        self::assertCount(1, $this->warnings());
    }

    /**
     * The usage summary shows what the cache saved. It reads a stored price
     * snapshot the way billing read it, so the two figures agree.
     *
     * @param array<string, mixed> $snapshot
     */
    #[DataProvider('storedSnapshots')]
    public function testTheSavingsOfAStoredRowUseTheUnitsBillingUses(array $snapshot, float $saved): void
    {
        self::assertEqualsWithDelta($saved, TokenRates::savedByCache($snapshot, 1_000_000), 1e-9);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, float}>
     */
    public static function storedSnapshots(): iterable
    {
        yield 'per million, own cache price' => [['price_in' => '3.00000000', 'in_unit' => 'per1M', 'cache_price_in' => '0.30000000'], 2.70];
        yield 'per thousand, own cache price' => [['price_in' => '0.00300000', 'in_unit' => 'per1000', 'cache_price_in' => '0.30000000'], 2.70];
        yield 'per thousand in lower case' => [['price_in' => '0.00300000', 'in_unit' => 'per1k', 'cache_price_in' => '0.30000000'], 2.70];
        yield 'no cache price: half the input price' => [['price_in' => '3.00000000', 'in_unit' => 'per1M', 'cache_price_in' => null], 1.50];
        yield 'an old row without a unit is per million' => [['price_in' => '3.00000000'], 1.50];
        yield 'a unit that counts no tokens saved nothing' => [['price_in' => '15.00000000', 'in_unit' => 'perChar', 'cache_price_in' => '1.50000000'], 0.0];
        yield 'a free input price saved nothing' => [['price_in' => '0.00000000', 'in_unit' => 'per1M', 'cache_price_in' => '0.30000000'], 0.0];
        yield 'a cache price above the input price saved nothing' => [['price_in' => '0.10000000', 'in_unit' => 'per1M', 'cache_price_in' => '0.30000000'], 0.0];
        yield 'a snapshot that is no snapshot' => [[], 0.0];
    }

    public function testNoCachedTokensSavedNothing(): void
    {
        self::assertSame(0.0, TokenRates::savedByCache(['price_in' => '3.00000000', 'in_unit' => 'per1M'], 0));
    }

    /**
     * A media call written without tokens (a failed generation, a row whose
     * media usage is priced elsewhere) is not a refusal: nothing was billed
     * per token.
     */
    public function testAMediaModelWithoutTokensIsNotRefused(): void
    {
        $cost = $this->costs($this->model(0.0, 0.04, '-', 'perImage'))->calculateCost(0, 0, 0, 0, 7);

        self::assertSame('0.000000', $cost->totalCost);
        self::assertTrue($cost->priceSnapshot['price_known']);
        self::assertArrayNotHasKey('unit_refused', $cost->priceSnapshot);
        self::assertSame([], $this->warnings());
    }

    public function testATokenModelWithAFreeSideIsBilledAsBefore(): void
    {
        $cost = $this->costs($this->model(0.13, 0.0, 'per1M', '-'))->calculateCost(2_000_000, 40, 0, 0, 7);

        self::assertSame('0.260000', $cost->totalCost);
        self::assertTrue($cost->priceSnapshot['price_known']);
        self::assertSame([], $this->warnings());
    }

    public function testAnAmountTheProviderReportsIsStillTheCost(): void
    {
        $estimate = $this->costs($this->model(0.0, 0.04, '-', 'perImage'))->calculateCost(1200, 300, 0, 0, 7);
        $settled = ProviderReportedCost::settle($estimate, ['total_tokens' => 1500, 'provider_cost' => 0.002]);

        self::assertSame('0.002000', $settled->totalCost);
        self::assertTrue($settled->priceSnapshot['price_known']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function warnings(): array
    {
        $contexts = [];
        foreach ($this->logger->cleanLogs() as [$level, $message, $context]) {
            if ('warning' === $level && str_contains((string) $message, 'the price unit counts no tokens')) {
                $contexts[] = $context;
            }
        }

        return $contexts;
    }

    private function costs(Model $model, ?ModelPriceHistory $priceAtTheTime = null): CostCalculationService
    {
        $models = $this->createStub(ModelRepository::class);
        $models->method('find')->willReturn($model);
        $history = $this->createStub(ModelPriceHistoryRepository::class);
        $history->method('findPriceAtTimestamp')->willReturn($priceAtTheTime);

        return new CostCalculationService($models, $history, $this->logger);
    }

    private function model(float $priceIn, float $priceOut, string $inUnit, string $outUnit, ?float $cacheReadPerMillion = null): Model
    {
        $model = $this->createStub(Model::class);
        $model->method('getId')->willReturn(7);
        $model->method('getService')->willReturn('Example');
        $model->method('getProviderId')->willReturn('example-model');
        $model->method('getPriceIn')->willReturn($priceIn);
        $model->method('getPriceOut')->willReturn($priceOut);
        $model->method('getInUnit')->willReturn($inUnit);
        $model->method('getOutUnit')->willReturn($outUnit);
        $model->method('getJson')->willReturn(null === $cacheReadPerMillion ? [] : ['cache_read_price_per_1M' => $cacheReadPerMillion]);
        $model->method('isPriceKnown')->willReturn(true);

        return $model;
    }
}
