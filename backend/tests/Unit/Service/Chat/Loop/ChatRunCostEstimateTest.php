<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\AI\Interface\ChatProviderInterface;
use App\Entity\Model;
use App\Service\Chat\Loop\ChatRunAllowance;
use App\Service\Chat\Loop\ChatRunCostEstimate;
use App\Service\Chat\Loop\ChatRunCostGuard;
use App\Service\Chat\Loop\ChatRunRates;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Usage\PromptSoFar;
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
    private const TOOLS = [['type' => 'function', 'function' => ['name' => 'web_search']]];

    public function testTheWrapUpCostsTheTranscriptNowPlusAFullAnswer(): void
    {
        $state = $this->state(str_repeat('a', 1_000));
        $state->rates = new ChatRunRates(2.0, 30_000);
        // A long tool result arrived: the transcript is three times as large, and so is its part.
        $state->messages[] = ['role' => 'tool', 'tool_call_id' => 'c1', 'name' => 'web_search', 'content' => str_repeat('b', 2_000)];

        self::assertSame(6_000 + 30_000, ChatRunCostEstimate::wrapUp($state));
    }

    public function testTheNextPromptIsTheLastOnePlusWhatJoinedIt(): void
    {
        $state = $this->stateAfterACall();

        self::assertEquals(new PromptSoFar(700, 100), ChatRunCostEstimate::promptSoFar($state, self::TOOLS));
        self::assertNull(ChatRunCostEstimate::promptSoFar($state, []), 'a call without tools sends another prompt');
    }

    public function testNothingIsKnownOfTheNextPromptBeforeACallOrAfterAWait(): void
    {
        self::assertNull(ChatRunCostEstimate::promptSoFar($this->state('What changed?'), self::TOOLS));

        $waited = $this->stateAfterACall();
        $waited->waitForApproval();
        $waited->resume();
        self::assertNull(ChatRunCostEstimate::promptSoFar($waited, self::TOOLS), 'nobody knows how long the wait was');
    }

    public function testTheNextWorkingCallCostsTheTranscriptNowPlusWhatTheLastCallWrote(): void
    {
        $state = $this->state(str_repeat('a', 1_000));
        $state->rates = new ChatRunRates(2.0, 30_000);
        self::assertSame(0, ChatRunCostEstimate::next($state));

        // The last call sent 1,000 characters ($0.002) and wrote for $0.008.
        $state->lastCallMicro = 10_000;
        $state->lastCallChars = 1_000;
        $state->messages[] = ['role' => 'tool', 'tool_call_id' => 'c1', 'name' => 'web_search', 'content' => str_repeat('b', 2_000)];

        // Only the input grows with the transcript: 3,000 characters, then the same writing.
        self::assertSame(6_000 + 8_000, ChatRunCostEstimate::next($state));
    }

    public function testACallThatPassesTheLongContextLimitIsPricedAtTheRatesAboveIt(): void
    {
        $state = $this->state(str_repeat('a', 1_000));
        // From 2,500 characters on a character costs 4 instead of 2, and a full answer 45,000 instead of 30,000.
        $state->rates = new ChatRunRates(2.0, 30_000, 2_500, 4.0, 45_000);
        // The last call sent 1,000 characters ($0.002) and wrote for $0.008.
        $state->lastCallMicro = 10_000;
        $state->lastCallChars = 1_000;
        $state->messages[] = ['role' => 'tool', 'tool_call_id' => 'c1', 'name' => 'web_search', 'content' => str_repeat('b', 1_000)];

        self::assertSame(4_000 + 8_000, ChatRunCostEstimate::next($state), 'still below the limit');
        self::assertSame(4_000 + 30_000, ChatRunCostEstimate::wrapUp($state));

        $state->messages[] = ['role' => 'tool', 'tool_call_id' => 'c2', 'name' => 'web_search', 'content' => str_repeat('c', 1_000)];

        // 3,000 characters at 4, and the same writing at one and a half times its price.
        self::assertSame(12_000 + 12_000, ChatRunCostEstimate::next($state));
        self::assertSame(12_000 + 45_000, ChatRunCostEstimate::wrapUp($state));

        // The last call was above the limit itself: its input and its writing were billed at the higher rates.
        $state->lastCallMicro = 12_000 + 9_000;
        $state->lastCallChars = 3_000;
        self::assertSame(12_000 + 9_000, ChatRunCostEstimate::next($state));
    }

    /**
     * The input is estimated at the dearest rate the model knows. A call
     * billed for less (its prompt came from the cache) leaves nothing for
     * what it wrote when that input is taken off its charge. The text the
     * model wrote is in the transcript: the next call is assumed to write
     * at least that much.
     */
    public function testACallBilledBelowTheEstimatedInputStillLeavesItsAnswerInTheNextEstimate(): void
    {
        $state = $this->state(str_repeat('a', 1_000));
        // 2 a character sent; a full answer of 4,096 tokens costs 40,960: 10 a token.
        $state->rates = new ChatRunRates(2.0, 40_960);
        // 1,000 characters read from the cache for 200 instead of 2,000, and an answer for 1,000.
        $state->lastCallMicro = 1_200;
        $state->lastCallChars = 1_000;
        $state->messages[] = ['role' => 'assistant', 'content' => str_repeat('w', 400)];

        // 1,400 characters at 2, and the 400 characters the model wrote: 100 tokens at 10.
        self::assertSame(2_800 + 1_000, ChatRunCostEstimate::next($state));

        // A tool call counts as written too, and what came after the answer does not.
        $state->messages[] = ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'web_search', 'arguments' => '{"q":"x"}']]]];
        $state->messages[] = ['role' => 'tool', 'tool_call_id' => 'c1', 'name' => 'web_search', 'content' => str_repeat('b', 600)];
        $call = ChatRunCostEstimate::chars([$state->messages[2]]);
        self::assertGreaterThan(40, $call);
        $size = 1_000 + 400 + $call + 600;
        self::assertSame((int) ceil($size * 2.0 + $call / 4 * 10), ChatRunCostEstimate::next($state));

        // What the charge leaves for the answer counts when it is more than the text.
        $state->lastCallMicro = 2_000 + 9_000;
        self::assertSame((int) ceil($size * 2.0 + 9_000), ChatRunCostEstimate::next($state));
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
        // 40,000 characters are 10,000 tokens in ($0.03) and 4,096 out ($0.06144), plus 10 %.
        self::assertSame(100_584, $rates->call(40_000));
        self::assertEquals($rates, ChatRunRates::decode($rates->encode()));
        self::assertNull(ChatRunRates::of(null, 10.0));
        self::assertNull(ChatRunRates::of(new Model(), 10.0));
        self::assertNull(ChatRunRates::decode(['in' => 'x', 'answer' => 1]));
    }

    public function testTheFeeOfTheServiceComesWithTheMarkup(): void
    {
        $model = (new Model())->setPriceIn(3.0)->setInUnit('per1M')->setPriceOut(15.0)->setOutUnit('per1M');
        $rates = ChatRunRates::of($model, 10.0, 5.0);

        self::assertNotNull($rates);
        // The 100,584 of the price with 10 % markup, plus 5 % on top.
        self::assertSame(105_614, $rates->call(40_000));
    }

    public function testAWrapUpThatThinksAndWritesLongStaysWithinItsEstimate(): void
    {
        $rates = ChatRunRates::of((new Model())->setPriceIn(3.0)->setInUnit('per1M')->setPriceOut(15.0)->setOutUnit('per1M'), 0.0);

        self::assertNotNull($rates);
        // The walk of PJ80: a wrap-up wrote 3,300 tokens, thinking included, against 2,000 estimated.
        self::assertGreaterThanOrEqual((int) ceil(3_300 * 15.0), $rates->answerMicro);
        // The most a provider writes when the call names no limit.
        self::assertSame(ChatProviderInterface::DEFAULT_MAX_COMPLETION_TOKENS, ChatRunRates::ANSWER_TOKENS);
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
        // The row still holds Gemini 3.8 Flash's intro price ($0.75 / $3.75),
        // as it does until the first seed after 2027-01-01.
        $flash = (new Model())->setService('Google')->setProviderId('gemini-3.8-flash')
            ->setPriceIn(0.75)->setInUnit('per1M')->setPriceOut(3.75)->setOutUnit('per1M');

        try {
            Clock::set(new MockClock(new \DateTimeImmutable('2026-12-31 23:59:59', new \DateTimeZone('UTC'))));
            $before = ChatRunRates::of($flash, 0.0);
            Clock::set(new MockClock(new \DateTimeImmutable('2027-01-01 00:00:00', new \DateTimeZone('UTC'))));
            $after = ChatRunRates::of($flash, 0.0);
        } finally {
            Clock::set(new NativeClock());
        }

        self::assertNotNull($before);
        self::assertNotNull($after);
        // 4,096 answer tokens at $3.75 and at $7.50 per 1M.
        self::assertSame(15_360, $before->answerMicro);
        self::assertSame(30_720, $after->answerMicro);
        self::assertEqualsWithDelta(2 * $before->inMicroPerChar, $after->inMicroPerChar, 1e-9);
    }

    public function testTheRunMaySpendWhatIsLeftOfTheMonth(): void
    {
        self::assertSame(200_000, ChatRunCostGuard::room(new ChatRunAllowance(true, 200_000)));
        self::assertSame(0, ChatRunCostGuard::room(new ChatRunAllowance(true, -5)));
        self::assertNull(ChatRunCostGuard::room(new ChatRunAllowance(true, null)));
    }

    /** The last call sent 700 tokens; since then its tool result of 400 characters joined. */
    private function stateAfterACall(): ChatRunState
    {
        $state = $this->state(str_repeat('a', 1_000));
        $state->lastCallChars = ChatRunCostEstimate::size($state);
        $state->lastPromptTokens = 700;
        $state->messages[] = ['role' => 'tool', 'tool_call_id' => 'c1', 'name' => 'web_search', 'content' => str_repeat('b', 400)];

        return $state;
    }

    private function state(string $question): ChatRunState
    {
        return new ChatRunState('r1', 7, 11, 5, 'test', 'test-model', 'de', '', [['role' => 'user', 'content' => $question]], 0);
    }
}
