<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\DTO\CostResult;
use App\Model\ProviderReportedCost;
use PHPUnit\Framework\TestCase;

final class ProviderReportedCostTest extends TestCase
{
    private static function estimate(string $total = '0.004000', string $input = '0.001000', string $output = '0.003000'): CostResult
    {
        return new CostResult(
            totalCost: $total,
            inputCost: $input,
            outputCost: $output,
            cacheSavings: '0.000500',
            priceSnapshot: ['price_in' => '1.40000000', 'price_known' => true],
            billedInputTokens: 700,
        );
    }

    public function testAProviderThatReportsNoCostKeepsTheCatalogPriceUntouched(): void
    {
        $estimate = self::estimate();

        self::assertSame($estimate, ProviderReportedCost::settle($estimate, ['prompt_tokens' => 700, 'total_tokens' => 900]));
    }

    public function testTheReportedAmountIsTheCostAndTheEstimateIsKeptBesideIt(): void
    {
        $settled = ProviderReportedCost::settle(self::estimate(), ['total_tokens' => 900, 'provider_cost' => 0.0008068]);

        self::assertSame('0.000807', $settled->totalCost);
        self::assertSame('0.000202', $settled->inputCost, 'a quarter, as in the estimate');
        self::assertSame('0.000605', $settled->outputCost);
        self::assertSame('0.000000', $settled->cacheSavings, 'the amount is one figure: no saving can be told from it');
        self::assertSame(700, $settled->billedInputTokens);
        self::assertSame('provider', $settled->priceSnapshot['cost_source']);
        self::assertSame('0.004000', $settled->priceSnapshot['catalog_cost']);
        self::assertSame('1.40000000', $settled->priceSnapshot['price_in']);
    }

    public function testADearerHostThanTheCatalogPriceIsBilledInFull(): void
    {
        $settled = ProviderReportedCost::settle(self::estimate(), ['total_tokens' => 900, 'provider_cost' => 0.02]);

        self::assertSame('0.020000', $settled->totalCost);
    }

    /**
     * A model added from the library may have no catalog price, or none we
     * know: the reported amount is still what the call cost.
     */
    public function testAModelWithoutACatalogPriceIsBilledAtTheReportedAmount(): void
    {
        $unpriced = new CostResult('0.000000', '0.000000', '0.000000', '0.000000', ['price_known' => false], 700);

        $settled = ProviderReportedCost::settle($unpriced, ['total_tokens' => 900, 'provider_cost' => 0.003]);

        self::assertSame('0.003000', $settled->totalCost);
        self::assertSame('0.000000', $settled->inputCost);
        self::assertSame('0.003000', $settled->outputCost);
        self::assertTrue($settled->priceSnapshot['price_known']);
    }

    /**
     * @param array<string, mixed> $usage
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unusableAmounts')]
    public function testAMissingOrUnusableAmountFallsBackToTheCatalogPriceAndSaysSo(array $usage): void
    {
        $settled = ProviderReportedCost::settle(self::estimate(), $usage);

        self::assertSame('0.004000', $settled->totalCost);
        self::assertSame('0.001000', $settled->inputCost);
        self::assertSame('0.003000', $settled->outputCost);
        self::assertSame('0.000500', $settled->cacheSavings);
        self::assertSame('catalog', $settled->priceSnapshot['cost_source']);
        self::assertArrayNotHasKey('catalog_cost', $settled->priceSnapshot);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unusableAmounts(): iterable
    {
        yield 'none named' => [['total_tokens' => 900, 'provider_cost' => null]];
        yield 'zero for a call that spent tokens' => [['total_tokens' => 900, 'provider_cost' => 0.0]];
        yield 'zero with the directions named and no total' => [['prompt_tokens' => 700, 'completion_tokens' => 200, 'provider_cost' => 0.0]];
        yield 'zero with only the answer counted' => [['completion_tokens' => 200, 'provider_cost' => 0]];
        yield 'zero with no count at all, the tokens estimated from the text' => [['provider_cost' => 0.0]];
        yield 'negative' => [['total_tokens' => 900, 'provider_cost' => -0.5]];
        yield 'not a number' => [['total_tokens' => 900, 'provider_cost' => '0.5']];
    }

    public function testZeroForACallThatSpentNoTokensIsZero(): void
    {
        $nothingSpent = new CostResult('0.000000', '0.000000', '0.000000', '0.000000', ['price_known' => true], 0);

        $settled = ProviderReportedCost::settle($nothingSpent, ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0, 'provider_cost' => 0.0]);

        self::assertSame('0.000000', $settled->totalCost);
        self::assertSame('provider', $settled->priceSnapshot['cost_source']);
    }
}
