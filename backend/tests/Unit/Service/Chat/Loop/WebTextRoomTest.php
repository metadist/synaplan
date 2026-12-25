<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Service\Chat\Loop\ChatRunAllowance;
use App\Service\Chat\Loop\ChatRunLoopLimits;
use App\Service\Chat\Loop\ChatRunRates;
use App\Service\Chat\Loop\WebTextRoom;
use App\Service\Tool\Execution\ToolLimits;
use PHPUnit\Framework\TestCase;

final class WebTextRoomTest extends TestCase
{
    private const FOLD = ChatRunLoopLimits::COMPACT_AT_PERCENT;

    public function testALargeWindowGetsATenthOfItsCharacters(): void
    {
        self::assertSame(80_000, WebTextRoom::chars(200_000, 2_000, self::FOLD, null, null));
        self::assertSame(400_000, WebTextRoom::chars(1_000_000, 2_000, self::FOLD, null, null));
    }

    public function testASmallWindowGetsLittleMoreThanTheStandardRoom(): void
    {
        self::assertSame(12_800, WebTextRoom::chars(32_000, 2_000, self::FOLD, null, null));
        self::assertSame(ToolLimits::RESULT_CHARS, WebTextRoom::chars(8_000, 2_000, self::FOLD, null, null), 'never below the standard room');
    }

    public function testAnUnknownWindowGetsTheStandardRoom(): void
    {
        self::assertSame(ToolLimits::RESULT_CHARS, WebTextRoom::chars(null, 2_000, self::FOLD, new ChatRunRates(0.01, 1), new ChatRunAllowance(true, \PHP_INT_MAX)));
        self::assertSame(ToolLimits::RESULT_CHARS, WebTextRoom::chars(0, 2_000, self::FOLD, null, null));
    }

    /** Several results of one step: each is sized against the transcript after the ones before it. */
    public function testTheRoomShrinksAsTheTranscriptFillsTowardsTheFold(): void
    {
        // 200k tokens: the run folds at 560,000 characters.
        self::assertSame(80_000, WebTextRoom::chars(200_000, 400_000, self::FOLD, null, null));
        self::assertSame(60_000, WebTextRoom::chars(200_000, 500_000, self::FOLD, null, null));
        self::assertSame(ToolLimits::RESULT_CHARS, WebTextRoom::chars(200_000, 600_000, self::FOLD, null, null), 'past the fold the standard room, and the run folds next');
    }

    public function testTheRoomShrinksWhenLittleBudgetIsLeft(): void
    {
        $rates = new ChatRunRates(0.75, 10_000);

        self::assertSame(80_000, WebTextRoom::chars(200_000, 2_000, self::FOLD, $rates, new ChatRunAllowance(true, 50_000_000)), '$50 left: the window decides');
        self::assertSame(26_666, WebTextRoom::chars(200_000, 2_000, self::FOLD, $rates, new ChatRunAllowance(true, 1_000_000)), '$1 left: 2 % of it');
        self::assertSame(ToolLimits::RESULT_CHARS, WebTextRoom::chars(200_000, 2_000, self::FOLD, $rates, new ChatRunAllowance(true, 100_000)));
        self::assertSame(ToolLimits::RESULT_CHARS, WebTextRoom::chars(200_000, 2_000, self::FOLD, $rates, new ChatRunAllowance(false, 0)), 'a used budget');
    }

    public function testTheRoomCountsTheLongContextRateOnceItPassesTheLimit(): void
    {
        // From 20,000 characters on a character costs 1.5 instead of 0.75.
        $rates = new ChatRunRates(0.75, 10_000, 20_000, 1.5, 15_000);

        self::assertSame(26_666, WebTextRoom::chars(200_000, 2_000, self::FOLD, new ChatRunRates(0.75, 10_000), new ChatRunAllowance(true, 1_000_000)), 'without a limit: 2 % of $1 at the base rate');
        self::assertSame(17_999, WebTextRoom::chars(200_000, 2_000, self::FOLD, $rates, new ChatRunAllowance(true, 1_000_000)), '2 % of $1 does not pay the higher rate for more: the room is what stays under the limit with the 2,000 already sent');
        self::assertSame(39_000, WebTextRoom::chars(200_000, 2_000, self::FOLD, $rates, new ChatRunAllowance(true, 3_000_000)), '2 % of $3 at the higher rate, less what the 2,000 already sent cost more there');
        self::assertSame(13_333, WebTextRoom::chars(200_000, 30_000, self::FOLD, $rates, new ChatRunAllowance(true, 1_000_000)), 'a call already past the limit: 2 % of $1 at the higher rate');
    }

    public function testNoMonthlyBudgetOrNoPriceLeavesTheWindowToDecide(): void
    {
        self::assertSame(80_000, WebTextRoom::chars(200_000, 2_000, self::FOLD, new ChatRunRates(0.75, 10_000), new ChatRunAllowance(true, null)));
        self::assertSame(80_000, WebTextRoom::chars(200_000, 2_000, self::FOLD, null, new ChatRunAllowance(true, 1_000)));
        self::assertSame(80_000, WebTextRoom::chars(200_000, 2_000, self::FOLD, new ChatRunRates(0.0, 0), new ChatRunAllowance(true, 1_000)));
    }
}
