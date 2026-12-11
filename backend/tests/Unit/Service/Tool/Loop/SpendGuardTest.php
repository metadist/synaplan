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

    public function testWithoutAConnectionCheckItAsksPhp(): void
    {
        // The CLI has no client connection, so PHP never reports it gone.
        self::assertNull((new SpendGuard($this->limits(true), new User()))->stopBefore(1));
    }
}
