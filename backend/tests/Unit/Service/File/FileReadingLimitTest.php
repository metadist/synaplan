<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Entity\User;
use App\Service\File\FileReadingLimit;
use App\Service\RateLimitService;
use PHPUnit\Framework\TestCase;

final class FileReadingLimitTest extends TestCase
{
    public function testNothingIsRefusedWithinTheLimit(): void
    {
        self::assertNull(FileReadingLimit::refusal($this->rates(['allowed' => true, 'used' => 1, 'limit' => 10]), new User()));
    }

    public function testAMonthlyLimitNamesTheDate(): void
    {
        $refusal = FileReadingLimit::refusal(
            $this->rates(['allowed' => false, 'used' => 200, 'limit' => 200, 'reset_at' => 1_800_000_000]),
            new User(),
        );

        self::assertSame([
            'error' => 'Rate limit exceeded for FILE_ANALYSIS. Used: 200/200',
            'rate_limit_exceeded' => true,
            'action' => 'FILE_ANALYSIS',
            'used' => 200,
            'limit' => 200,
            'code' => 'rate_limited',
            'resetAt' => 1_800_000_000,
        ], $refusal);
    }

    public function testALimitForGoodNamesNoDate(): void
    {
        $refusal = FileReadingLimit::refusal(
            $this->rates(['allowed' => false, 'used' => 10, 'limit' => 10, 'reset_at' => null]),
            new User(),
        );

        self::assertSame('rate_limited', $refusal['code'] ?? null);
        self::assertArrayNotHasKey('resetAt', (array) $refusal);
    }

    /** The app would say that files cannot be read, which is wrong for a dictation. */
    public function testAnotherLimitHasNoCode(): void
    {
        $answer = FileReadingLimit::answer('TRANSCRIPTION', ['used' => 5, 'limit' => 5, 'reset_at' => 1_800_000_000]);

        self::assertSame(['error', 'rate_limit_exceeded', 'action', 'used', 'limit'], array_keys($answer));
        self::assertSame('Rate limit exceeded for TRANSCRIPTION', $answer['error']);
    }

    /**
     * @param array<string, mixed> $check
     */
    private function rates(array $check): RateLimitService
    {
        $rates = $this->createStub(RateLimitService::class);
        $rates->method('checkLimit')->willReturn($check);

        return $rates;
    }
}
