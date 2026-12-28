<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\File;

use App\Entity\User;
use App\Service\Project\File\FileReadingAdmission;
use App\Service\Project\ProjectException;
use App\Service\RateLimitService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A person whose file cannot be read now hears whether the limit or the
 * budget stops it, and when the limit frees again if it ever does.
 */
final class FileReadingAdmissionTest extends TestCase
{
    public function testAFileWithinLimitAndBudgetIsRead(): void
    {
        $this->expectNotToPerformAssertions();

        FileReadingAdmission::admit($this->rates(['allowed' => true, 'reset_at' => 1_800_000_000], true), new User());
    }

    /**
     * @param array<string, mixed> $check
     */
    #[DataProvider('usedUpLimits')]
    public function testAUsedUpLimitSaysWhenItIsFreeAgain(array $check, ?int $resetAt): void
    {
        $rates = $this->rates($check, true);
        $refusal = $this->refusal($rates);

        self::assertSame(ProjectException::RATE_LIMITED, $refusal->getCode());
        self::assertSame('rate_limited', $refusal->reason);
        self::assertSame($resetAt, $refusal->resetAt);
        self::assertSame($resetAt, FileReadingAdmission::freeAgainAt($rates, new User()));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: ?int}>
     */
    public static function usedUpLimits(): iterable
    {
        yield 'for good' => [
            ['allowed' => false, 'limit' => 10, 'used' => 10, 'reset_at' => null, 'limit_type' => 'lifetime'],
            null,
        ];
        yield 'for a month' => [
            ['allowed' => false, 'limit' => 200, 'used' => 200, 'reset_at' => 1_800_000_000, 'limit_type' => 'monthly'],
            1_800_000_000,
        ];
        yield 'an answer that says no more' => [['allowed' => false], null];
        yield 'no answer' => [[], null];
    }

    public function testAUsedUpBudgetSaysThatItIsTheBudget(): void
    {
        $refusal = $this->refusal($this->rates(['allowed' => true], false));

        self::assertSame(ProjectException::RATE_LIMITED, $refusal->getCode());
        self::assertSame('budget_used_up', $refusal->reason);
        self::assertNull($refusal->resetAt);
    }

    /** Nobody pays for budget and only then learns that no file may be read at all. */
    public function testTheLimitIsNamedBeforeTheBudget(): void
    {
        $refusal = $this->refusal($this->rates(['allowed' => false], false));

        self::assertSame('rate_limited', $refusal->reason);
    }

    private function refusal(RateLimitService $rates): ProjectException
    {
        try {
            FileReadingAdmission::admit($rates, new User());
        } catch (ProjectException $e) {
            return $e;
        }
        self::fail('The file must not be read');
    }

    /**
     * @param array<string, mixed> $limit
     */
    private function rates(array $limit, bool $budget): RateLimitService
    {
        $rates = $this->createStub(RateLimitService::class);
        $rates->method('checkLimit')->willReturn($limit);
        $rates->method('checkCostBudget')->willReturn(['allowed' => $budget]);

        return $rates;
    }
}
