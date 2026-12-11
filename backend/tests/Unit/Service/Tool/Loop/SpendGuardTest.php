<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool\Loop;

use App\Entity\User;
use App\Service\RateLimitService;
use App\Service\Tool\Loop\SpendGuard;
use App\Service\Tool\Loop\ToolLoopStop;
use PHPUnit\Framework\TestCase;

final class SpendGuardTest extends TestCase
{
    private function limits(bool $budget): RateLimitService
    {
        $limits = $this->createStub(RateLimitService::class);
        $limits->method('checkCostBudget')->willReturn(['allowed' => $budget]);

        return $limits;
    }

    public function testARunWithBudgetAndAClientTakesTheNextRound(): void
    {
        self::assertNull((new SpendGuard($this->limits(true), new User(), static fn (): bool => false))->stopBefore(1));
    }

    public function testAUsedUpBudgetEndsTheRun(): void
    {
        self::assertSame(ToolLoopStop::Budget, (new SpendGuard($this->limits(false), new User(), static fn (): bool => false))->stopBefore(1));
    }

    public function testAGoneClientEndsTheRunWithoutAskingForTheBudget(): void
    {
        $limits = $this->createMock(RateLimitService::class);
        $limits->expects(self::never())->method('checkCostBudget');

        self::assertSame(ToolLoopStop::Disconnected, (new SpendGuard($limits, new User(), static fn (): bool => true))->stopBefore(3));
    }

    public function testUnbilledRoundsThatUseUpWhatIsLeftEndTheRun(): void
    {
        $limits = $this->createStub(RateLimitService::class);
        $limits->method('checkCostBudget')->willReturn(['allowed' => true, 'budget' => '10.00', 'remaining' => '1.00', 'markup_percent' => 20.0]);
        $guard = static fn (float $unbilled): SpendGuard => new SpendGuard($limits, new User(), static fn (): bool => false, static fn (): float => $unbilled);

        self::assertNull($guard(0.80)->stopBefore(1), '0.80 raw is 0.96 charged, less than the 1.00 left.');
        self::assertSame(ToolLoopStop::Budget, $guard(0.85)->stopBefore(1), '0.85 raw is 1.02 charged, more than the 1.00 left.');
    }

    public function testAPlanWithoutAMonthlyBudgetIgnoresUnbilledRounds(): void
    {
        $limits = $this->createStub(RateLimitService::class);
        $limits->method('checkCostBudget')->willReturn(['allowed' => true, 'budget' => '0.00', 'remaining' => '0.00', 'markup_percent' => 0.0]);

        self::assertNull((new SpendGuard($limits, new User(), static fn (): bool => false, static fn (): float => 50.0))->stopBefore(1));
    }

    public function testARunTheBudgetDoesNotApplyToOnlyStopsForAGoneClient(): void
    {
        $limits = $this->createMock(RateLimitService::class);
        $limits->expects(self::never())->method('checkCostBudget');

        self::assertNull((new SpendGuard($limits, new User(), static fn (): bool => false, budgetApplies: false))->stopBefore(1));
        self::assertSame(ToolLoopStop::Disconnected, (new SpendGuard($limits, new User(), static fn (): bool => true, budgetApplies: false))->stopBefore(1));
    }

    public function testWithoutAConnectionCheckItAsksPhp(): void
    {
        // The CLI has no client connection, so PHP never reports it gone.
        self::assertNull((new SpendGuard($this->limits(true), new User()))->stopBefore(1));
    }
}
