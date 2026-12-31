<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Model\WatchTry;
use App\Service\CloudWatch\WatchPromoter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WatchTryTest extends TestCase
{
    /** @return iterable<string, array{?string, int, bool}> */
    public static function reasons(): iterable
    {
        yield 'a new file' => [null, 1, false];
        yield 'its worker ended' => ['interrupted', 1, true];
        yield 'an outage' => ['retry_3', 3, false];
        yield 'both' => ['interrupted_3', 3, true];
    }

    #[DataProvider('reasons')]
    public function testAReasonSaysWhichTryIsNext(?string $reason, int $number, bool $interrupted): void
    {
        $try = WatchTry::of($reason);

        self::assertSame([$number, $interrupted], [$try->number, $try->interrupted]);
        self::assertSame($reason, $try->reason());
    }

    public function testAnyOtherReasonIsTheFirstTry(): void
    {
        self::assertEquals(new WatchTry(), WatchTry::of('limit_waiting'));
        self::assertSame(WatchTry::GIVE_UP, WatchTry::of('retry_99')->number);
    }

    public function testASecondInterruptionGivesTheFileUp(): void
    {
        $once = WatchTry::of('retry_2')->afterAnInterruption();

        self::assertSame('interrupted_2', $once->reason());
        self::assertSame(WatchTry::GIVE_UP, $once->afterAnInterruption()->number);
    }

    public function testEveryPauseIsShorterThanTheTimeAfterWhichAFileCountsAsLost(): void
    {
        for ($number = 1; $number < WatchTry::LAST; ++$number) {
            self::assertGreaterThan(0, WatchTry::pauseAfter($number));
            self::assertLessThan(WatchPromoter::LOST_SECONDS, WatchTry::pauseAfter($number));
        }
    }
}
