<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\Model;
use App\Service\Chat\Loop\ChatRunAllowance;
use App\Service\Chat\Loop\ChatRunCostEstimate;
use App\Service\Chat\Loop\ChatRunCostGuard;
use App\Service\Chat\Loop\ChatRunRates;
use App\Service\Chat\Loop\ChatRunState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/**
 * The cost estimate behind the wrap-up reserve (03 §1.3): from what the
 * run's calls cost, or from the model's price before the first call.
 */
final class ChatRunCostEstimateTest extends TestCase
{
    public function testTheWrapUpCostsTheTranscriptNowPlusAFullAnswer(): void
    {
        $state = $this->state(str_repeat('a', 1_000));
        $state->rates = new ChatRunRates(2.0, 30_000);
        // A long tool result arrived: the transcript is three times as large, and so is its part.
        $state->messages[] = ['role' => 'tool', 'tool_call_id' => 'c1', 'name' => 'web_search', 'content' => str_repeat('b', 2_000)];

        self::assertSame(6_000 + 30_000, ChatRunCostEstimate::wrapUp($state));
    }

    public function testTheWrapUpCostsAtLeastTheDearestCallSoFar(): void
    {
        $state = $this->state('short');
        $state->rates = new ChatRunRates(1.0, 1_000);
        $state->dearestMicro = 40_000;

        self::assertSame(40_000, ChatRunCostEstimate::wrapUp($state));
    }

    public function testWithoutAPriceTheLastCallIsScaledToTheTranscriptNow(): void
    {
        $state = $this->state(str_repeat('a', 1_000));
        $state->lastCallMicro = 10_000;
        $state->lastCallChars = 1_000;
        $state->messages[] = ['role' => 'tool', 'tool_call_id' => 'c1', 'name' => 'web_search', 'content' => str_repeat('b', 2_000)];

        self::assertSame(30_000, ChatRunCostEstimate::wrapUp($state));
    }

    public function testCallsThatCostNothingNeedNoReserve(): void
    {
        self::assertSame(0, ChatRunCostEstimate::wrapUp($this->state('anything')));
    }

    public function testTheRatesComeFromThePriceWithTheMarkup(): void
    {
        $model = (new Model())->setPriceIn(3.0)->setInUnit('per1M')->setPriceOut(15.0)->setOutUnit('per1M');
        $rates = ChatRunRates::of($model, 10.0);

        self::assertNotNull($rates);
        // 40,000 characters are 10,000 tokens in ($0.03) and 2,000 out ($0.03), plus 10 %.
        self::assertSame(66_000, $rates->call(40_000));
        self::assertEquals($rates, ChatRunRates::decode($rates->encode()));
        self::assertNull(ChatRunRates::of(null, 10.0));
        self::assertNull(ChatRunRates::of(new Model(), 10.0));
        self::assertNull(ChatRunRates::decode(['in' => 'x', 'answer' => 1]));
    }

    public function testTheRatesReadThePriceUnitLikeBilling(): void
    {
        $perMillion = ChatRunRates::of((new Model())->setPriceIn(3.0)->setInUnit('per1M')->setPriceOut(15.0)->setOutUnit('per1M'), 0.0);
        $perThousand = ChatRunRates::of((new Model())->setPriceIn(0.003)->setInUnit('per1000')->setPriceOut(0.015)->setOutUnit('per1k'), 0.0);

        self::assertNotNull($perMillion);
        self::assertNotNull($perThousand);
        self::assertSame($perMillion->answerMicro, $perThousand->answerMicro);
        self::assertEqualsWithDelta($perMillion->inMicroPerChar, $perThousand->inMicroPerChar, 1e-9);
    }

    public function testTheRatesFollowADatedPriceStepLikeBilling(): void
    {
        // The row still holds Gemini 4 Carbon's intro price ($2 / $10), as it
        // does until the first seed after 2026-12-01.
        $carbon = (new Model())->setService('Google')->setProviderId('gemini-4-carbon')
            ->setPriceIn(2.0)->setInUnit('per1M')->setPriceOut(10.0)->setOutUnit('per1M');

        try {
            Clock::set(new MockClock(new \DateTimeImmutable('2026-11-30 23:59:59', new \DateTimeZone('UTC'))));
            $before = ChatRunRates::of($carbon, 0.0);
            Clock::set(new MockClock(new \DateTimeImmutable('2026-12-01 00:00:00', new \DateTimeZone('UTC'))));
            $after = ChatRunRates::of($carbon, 0.0);
        } finally {
            Clock::set(new NativeClock());
        }

        self::assertNotNull($before);
        self::assertNotNull($after);
        // 2,000 answer tokens at $10 and at $20 per 1M.
        self::assertSame(20_000, $before->answerMicro);
        self::assertSame(40_000, $after->answerMicro);
        self::assertEqualsWithDelta(2 * $before->inMicroPerChar, $after->inMicroPerChar, 1e-9);
    }

    public function testTheRunMaySpendTheSmallerOfItsShareAndWhatIsLeft(): void
    {
        self::assertSame(200_000, ChatRunCostGuard::room(0, new ChatRunAllowance(true, 200_000, 5_000_000)));
        self::assertSame(950_000, ChatRunCostGuard::room(50_000, new ChatRunAllowance(true, 3_000_000, 1_000_000)));
        self::assertSame(0, ChatRunCostGuard::room(2_000_000, new ChatRunAllowance(true, 3_000_000, 1_000_000)));
        self::assertNull(ChatRunCostGuard::room(0, new ChatRunAllowance(true, null, null)));
    }

    private function state(string $question): ChatRunState
    {
        return new ChatRunState('r1', 7, 11, 5, 'test', 'test-model', 'de', '', [['role' => 'user', 'content' => $question]], 0);
    }
}
