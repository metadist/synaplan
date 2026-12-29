<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Usage;

use App\Entity\Model;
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

    public function testCachedTokensOnARefusedSideCostNothingEither(): void
    {
        $cost = $this->costs($this->model(15.0, 0.0, 'perChar', 'perChar', cachePriceIn: 1.5))->calculateCost(0, 0, 4000, 0, 7);

        self::assertSame('0.000000', $cost->totalCost);
        self::assertSame([TokenRates::INPUT], $cost->priceSnapshot['unit_refused']);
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

    private function costs(Model $model): CostCalculationService
    {
        $models = $this->createStub(ModelRepository::class);
        $models->method('find')->willReturn($model);
        $history = $this->createStub(ModelPriceHistoryRepository::class);
        $history->method('findPriceAtTimestamp')->willReturn(null);

        return new CostCalculationService($models, $history, $this->logger);
    }

    private function model(float $priceIn, float $priceOut, string $inUnit, string $outUnit, ?float $cachePriceIn = null): Model
    {
        $model = $this->createStub(Model::class);
        $model->method('getId')->willReturn(7);
        $model->method('getService')->willReturn('Example');
        $model->method('getProviderId')->willReturn('example-model');
        $model->method('getPriceIn')->willReturn($priceIn);
        $model->method('getPriceOut')->willReturn($priceOut);
        $model->method('getInUnit')->willReturn($inUnit);
        $model->method('getOutUnit')->willReturn($outUnit);
        $model->method('getJson')->willReturn(null === $cachePriceIn ? [] : ['cache_price_in' => $cachePriceIn]);
        $model->method('isPriceKnown')->willReturn(true);

        return $model;
    }
}
