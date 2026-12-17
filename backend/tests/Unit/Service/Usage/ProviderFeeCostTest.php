<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Usage;

use App\Entity\Model;
use App\Model\FeeOnProviderCost;
use App\Model\ProviderReportedCost;
use App\Repository\ModelPriceHistoryRepository;
use App\Repository\ModelRepository;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\ProviderFee;
use App\Service\Usage\CachePriceResolver;
use App\Service\Usage\CostCalculationService;
use App\Service\Voice\VoiceLiveMeter;
use App\Tests\Support\BillingSettingsDoubles;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The fee the installation pays on a service's price is part of the cost of
 * every call of that service, whichever way the cost is computed.
 */
final class ProviderFeeCostTest extends TestCase
{
    use BillingSettingsDoubles;

    public function testATokenCallOfTheServiceCostsItsPricePlusTheFee(): void
    {
        $cost = $this->costs($this->model('OpenRouter', 3.0, 15.0, 'per1M', 'per1M'))->calculateCost(1000, 500, 0, 0, 1);

        // $0.003 in and $0.0075 out, plus 10 %.
        self::assertSame('0.011550', $cost->totalCost);
        self::assertSame('0.003300', $cost->inputCost);
        self::assertSame('0.008250', $cost->outputCost);
        self::assertSame(10.0, $cost->priceSnapshot[FeeOnProviderCost::SNAPSHOT_KEY]);
    }

    public function testAServiceWithoutAFeeCostsItsPrice(): void
    {
        $cost = $this->costs($this->model('Anthropic', 3.0, 15.0, 'per1M', 'per1M'))->calculateCost(1000, 500, 0, 0, 1);

        self::assertSame('0.010500', $cost->totalCost);
        self::assertArrayNotHasKey(FeeOnProviderCost::SNAPSHOT_KEY, $cost->priceSnapshot);
    }

    public function testAnAmountTheProviderReportsGetsTheFeeAlsoWithoutACatalogPrice(): void
    {
        $estimate = $this->costs($this->model('OpenRouter', 0.0, 0.0, 'per1M', 'per1M'))->calculateCost(1000, 500, 0, 0, 1);
        $settled = ProviderReportedCost::settle($estimate, ['total_tokens' => 1500, 'provider_cost' => 0.002]);

        self::assertSame('0.002200', $settled->totalCost);
        self::assertSame('0.002000', $settled->priceSnapshot['reported_cost'], 'the amount as reported stays beside the cost');
        self::assertSame(ProviderReportedCost::SOURCE_PROVIDER, $settled->priceSnapshot['cost_source']);
    }

    public function testAReportedAmountWithoutAFeeIsTheCost(): void
    {
        $estimate = $this->costs($this->model('Anthropic', 3.0, 15.0, 'per1M', 'per1M'))->calculateCost(1000, 500, 0, 0, 1);
        $settled = ProviderReportedCost::settle($estimate, ['total_tokens' => 1500, 'provider_cost' => 0.002]);

        self::assertSame('0.002000', $settled->totalCost);
        self::assertArrayNotHasKey('reported_cost', $settled->priceSnapshot);
    }

    public function testAMediaCallGetsTheFee(): void
    {
        $model = $this->model('OpenRouter', 0.0, 0.05, '-', 'perpic', ['pricing_mode' => 'per_image']);

        self::assertSame('0.220000', $this->costs($model)->calculateMediaCost(1, 0, 4.0)->totalCost);
    }

    public function testEveryPartOfALiveVoiceSessionGetsTheFee(): void
    {
        $model = $this->model('OpenRouter', 0.05, 0.0, 'permin', '-', [
            'pricing_mode' => 'per_second',
            'standby_price_in' => 0.02,
        ]);

        // 60 s active at $0.05/min and 120 s standby at $0.02/min are $0.09, plus 10 %.
        $cost = $this->costs($model)->calculateVoiceLiveCost(1, new VoiceLiveMeter(seconds: 60, standbySeconds: 120));

        self::assertSame('0.099000', $cost->totalCost);
    }

    private function costs(Model $model): CostCalculationService
    {
        $models = $this->createStub(ModelRepository::class);
        $models->method('find')->willReturn($model);
        $history = $this->createStub(ModelPriceHistoryRepository::class);
        $history->method('findPriceAtTimestamp')->willReturn(null);
        $fee = new ProviderFee(
            $this->billingSettings(env: [BillingSetting::PROVIDER_FEE_PERCENT->envVar() => '{"openrouter":10}']),
            new NullLogger(),
        );

        return new CostCalculationService($models, $history, new NullLogger(), new CachePriceResolver(), $fee);
    }

    /**
     * @param array<string, mixed> $json
     */
    private function model(string $service, float $priceIn, float $priceOut, string $inUnit, string $outUnit, array $json = []): Model
    {
        $model = $this->createStub(Model::class);
        $model->method('getService')->willReturn($service);
        $model->method('getPriceIn')->willReturn($priceIn);
        $model->method('getPriceOut')->willReturn($priceOut);
        $model->method('getInUnit')->willReturn($inUnit);
        $model->method('getOutUnit')->willReturn($outUnit);
        $model->method('getJson')->willReturn($json);
        $model->method('getProviderId')->willReturn('');

        return $model;
    }
}
