<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\DTO\CostResult;
use App\Model\FeeOnProviderCost;
use App\Repository\ConfigRepository;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\BillingSettings;
use App\Service\Billing\ProviderFee;
use App\Tests\Support\BillingSettingsDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

final class ProviderFeeTest extends TestCase
{
    use BillingSettingsDoubles;

    public function testNoServiceHasAFeeByDefault(): void
    {
        $fee = $this->fee(logger: $this->loggerNeverWarned());
        $cost = self::cost('1.000000', '0.250000');

        self::assertSame(0.0, $fee->percent('openrouter'));
        self::assertSame($cost, $fee->apply($cost, 'OpenRouter'), 'without a fee the cost is the same object');
    }

    public function testTheFeeOfANamedServiceAndNoOther(): void
    {
        $fee = $this->fee(env: [BillingSetting::PROVIDER_FEE_PERCENT->envVar() => '{"OpenRouter": 5.5}'], logger: $this->loggerNeverWarned());

        self::assertSame(5.5, $fee->percent('openrouter'));
        self::assertSame(5.5, $fee->percent(' OpenRouter '), 'upper and lower case and spaces around are the same');
        self::assertSame(0.0, $fee->percent('anthropic'));
    }

    public function testANameTheCatalogDoesNotKnowCountsAndIsLogged(): void
    {
        $fee = $this->fee(env: [BillingSetting::PROVIDER_FEE_PERCENT->envVar() => '{"open-router":5.5}'], logger: $this->loggerWarnedOnce());

        self::assertSame(5.5, $fee->percent('open-router'), 'a service added by hand may be missing from the catalog');
        self::assertSame(0.0, $fee->percent('openrouter'));
    }

    public function testThePinWinsOverTheStoredValueAndTheStoredValueCounts(): void
    {
        $stored = [BillingSetting::PROVIDER_FEE_PERCENT->value => '{"openrouter":3}'];

        self::assertSame(3.0, $this->fee(stored: $stored)->percent('openrouter'));
        self::assertSame(
            6.0,
            $this->fee(env: [BillingSetting::PROVIDER_FEE_PERCENT->envVar() => '{"openrouter":6}'], stored: $stored)->percent('openrouter'),
        );
    }

    public function testTheFeeGoesIntoEveryFigureAndTheSnapshot(): void
    {
        $fee = $this->fee(env: [BillingSetting::PROVIDER_FEE_PERCENT->envVar() => '{"openrouter":5.5}']);

        $charged = $fee->apply(self::cost('1.000000', '0.333333', '0.100000'), 'OpenRouter');

        self::assertSame('1.055000', $charged->totalCost);
        self::assertSame('0.351666', $charged->inputCost);
        self::assertSame('0.703334', $charged->outputCost, 'output is the rest, so the two still add up');
        self::assertSame('0.105500', $charged->cacheSavings);
        self::assertSame(5.5, $charged->priceSnapshot[FeeOnProviderCost::SNAPSHOT_KEY]);
        self::assertSame('1.40000000', $charged->priceSnapshot['price_in'], 'the rest of the snapshot stays');
        self::assertSame(5.5, FeeOnProviderCost::percentOf($charged));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function brokenValues(): iterable
    {
        yield 'a list' => ['[]'];
        yield 'a percent as text' => ['{"openrouter":"5.5"}'];
        yield 'a negative percent' => ['{"openrouter":-1}'];
        yield 'a percent above the highest' => ['{"openrouter":100.5}'];
        yield 'no service name' => ['{"open router!":5}'];
        yield 'one service twice' => ['{"openrouter":5,"OpenRouter":6}'];
        yield 'a good entry beside a broken one' => ['{"openrouter":5.5,"anthropic":null}'];
    }

    #[DataProvider('brokenValues')]
    public function testAValueThatBreaksTheRulesGivesNoServiceAFee(string $value): void
    {
        $fee = $this->fee(env: [BillingSetting::PROVIDER_FEE_PERCENT->envVar() => $value], logger: $this->loggerWarnedOnce());

        self::assertSame(0.0, $fee->percent('openrouter'));
        self::assertSame(0.0, $fee->percent('anthropic'), 'read once, warned once');
    }

    public function testTheValueIsKeptForAFewSecondsAndUntilAReset(): void
    {
        $value = '{"openrouter":5}';
        $repository = $this->createStub(ConfigRepository::class);
        $repository->method('pinned')->willReturn(null);
        $repository->method('ownValues')->willReturnCallback(
            static function () use (&$value): array {
                return [BillingSetting::PROVIDER_FEE_PERCENT->value => $value];
            }
        );
        $clock = new MockClock();
        $fee = new ProviderFee(new BillingSettings($repository, new NullLogger()), new NullLogger(), $clock);
        self::assertSame(5.0, $fee->percent('openrouter'));

        $value = '{"openrouter":7}';
        $clock->sleep(ProviderFee::KEEP_SECONDS - 1);
        self::assertSame(5.0, $fee->percent('openrouter'), 'kept');
        $clock->sleep(1);
        self::assertSame(7.0, $fee->percent('openrouter'), 'read again after the time');

        $value = '{"openrouter":9}';
        $fee->reset();
        self::assertSame(9.0, $fee->percent('openrouter'), 'read again after a reset');
    }

    /**
     * @param array<string, string> $env
     * @param array<string, string> $stored
     */
    private function fee(array $env = [], array $stored = [], ?LoggerInterface $logger = null): ProviderFee
    {
        $logger ??= new NullLogger();

        return new ProviderFee($this->billingSettings($env, $stored, $logger), $logger);
    }

    private static function cost(string $total, string $input, string $savings = '0.000000'): CostResult
    {
        return new CostResult(
            totalCost: $total,
            inputCost: $input,
            outputCost: number_format((float) $total - (float) $input, 6, '.', ''),
            cacheSavings: $savings,
            priceSnapshot: ['price_in' => '1.40000000'],
            billedInputTokens: 700,
        );
    }

    private function loggerWarnedOnce(): LoggerInterface
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');

        return $logger;
    }

    private function loggerNeverWarned(): LoggerInterface
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');

        return $logger;
    }
}
