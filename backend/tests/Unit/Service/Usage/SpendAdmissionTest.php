<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Usage;

use App\Entity\User;
use App\Service\Exception\BudgetExhaustedException;
use App\Service\Exception\RateLimitExceededException;
use App\Service\RateLimitService;
use App\Service\Usage\SpendAdmission;
use PHPUnit\Framework\TestCase;

final class SpendAdmissionTest extends TestCase
{
    /**
     * @param array<string, mixed> $limit
     */
    private function limits(array $limit, bool $budget): RateLimitService
    {
        $limits = $this->createStub(RateLimitService::class);
        $limits->method('checkLimit')->willReturn($limit);
        $limits->method('checkCostBudget')->willReturn(['allowed' => $budget]);

        return $limits;
    }

    public function testACallWithinLimitAndBudgetIsAdmitted(): void
    {
        $this->expectNotToPerformAssertions();

        SpendAdmission::admit($this->limits(['allowed' => true], true), new User(), 'AUDIOS');
    }

    public function testTheRateLimitRefusalSaysWhenToRetry(): void
    {
        $resetAt = time() + 90;

        try {
            SpendAdmission::admit($this->limits(['allowed' => false, 'used' => 5, 'limit' => 5, 'reset_at' => $resetAt], true), new User(), 'AUDIOS');
            self::fail('The rate limit must refuse the call.');
        } catch (RateLimitExceededException $e) {
            $headers = $e->headers($resetAt - 90);
            self::assertSame('90', $headers['Retry-After']);
            self::assertSame('5', $headers['x-ratelimit-limit-requests']);
            self::assertSame('0', $headers['x-ratelimit-remaining-requests']);
        }
    }

    public function testALifetimeLimitHasNoRetryAfter(): void
    {
        try {
            SpendAdmission::admit($this->limits(['allowed' => false, 'used' => 3, 'limit' => 3, 'reset_at' => null], true), new User(), 'IMAGES');
            self::fail('The rate limit must refuse the call.');
        } catch (RateLimitExceededException $e) {
            self::assertArrayNotHasKey('Retry-After', $e->headers());
        }
    }

    public function testAUsedUpBudgetRefusesAfterThePassedRateLimit(): void
    {
        $this->expectException(BudgetExhaustedException::class);

        SpendAdmission::admit($this->limits(['allowed' => true], false), new User(), 'TRANSCRIPTION');
    }

    public function testTheBudgetCheckAloneSkipsTheRateLimit(): void
    {
        $limits = $this->createMock(RateLimitService::class);
        $limits->expects(self::never())->method('checkLimit');
        $limits->method('checkCostBudget')->willReturn(['allowed' => false]);

        $this->expectException(BudgetExhaustedException::class);

        SpendAdmission::budget($limits, new User());
    }
}
