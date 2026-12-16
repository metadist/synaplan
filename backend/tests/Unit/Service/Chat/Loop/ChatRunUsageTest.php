<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\Message;
use App\Service\Chat\Loop\ChatRunRates;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunUsage;
use App\Service\Chat\Loop\FacadeChatRunModel;
use App\Service\Usage\TurnUsageRows;
use PHPUnit\Framework\TestCase;

final class ChatRunUsageTest extends TestCase
{
    public function testTheAnswerShowsWhatTheRunSpentAfterTheStreamedCall(): void
    {
        $message = (new Message())->setMeta(TurnUsageRows::KEY, (string) json_encode([['kind' => 'SORT', 'cost' => '0.002000', 'totalTokens' => 900]]));

        ChatRunUsage::attach($message, $this->state(costMicro: 114_587, tokens: 120_000, streamedMicro: 12_749, streamedTokens: 14_793));

        $rows = TurnUsageRows::all($message);
        self::assertSame(['SORT', 'LLM'], array_column($rows, 'kind'));
        self::assertSame('0.101838', $rows[1]['cost']);
        self::assertSame(105_207, $rows[1]['totalTokens']);
        self::assertSame('anthropic:claude-sonnet-5', $rows[1]['modelKey']);
        self::assertTrue($rows[1]['priceKnown']);
    }

    public function testDeliveringTheSameRunAgainReplacesItsRowAndKeepsTheOthers(): void
    {
        $message = new Message();
        TurnUsageRows::put($message, 'job:job-1', ['kind' => 'IMAGE', 'cost' => '0.040000']);

        ChatRunUsage::attach($message, $this->state(costMicro: 30_000, tokens: 3_000));
        ChatRunUsage::attach($message, $this->state(costMicro: 50_000, tokens: 5_000));

        $rows = TurnUsageRows::all($message);
        self::assertSame(['IMAGE', 'LLM'], array_column($rows, 'kind'));
        self::assertSame('0.050000', $rows[1]['cost']);
    }

    public function testTheStreamWritingTheTurnsRowsKeepsTheRunsRow(): void
    {
        $message = new Message();
        ChatRunUsage::attach($message, $this->state(costMicro: 30_000, tokens: 3_000));

        $message->setMeta(TurnUsageRows::KEY, (string) json_encode([['kind' => 'SORT', 'cost' => '0.002000']]));

        self::assertSame(['SORT', 'LLM'], array_column(TurnUsageRows::all($message), 'kind'));
    }

    public function testARunThatSpentNothingAfterTheStreamedCallAddsNoRow(): void
    {
        $message = new Message();

        ChatRunUsage::attach($message, $this->state(costMicro: 12_749, tokens: 14_793, streamedMicro: 12_749, streamedTokens: 14_793));

        self::assertSame([], TurnUsageRows::all($message));
    }

    public function testAModelWithoutAPriceSaysItsCostIsUnknown(): void
    {
        $message = new Message();

        ChatRunUsage::attach($message, $this->state(costMicro: 0, tokens: 4_000, rates: false));

        self::assertFalse(TurnUsageRows::all($message)[0]['priceKnown']);
    }

    public function testAnOwnersKeyFitsTheMetaColumn(): void
    {
        self::assertSame('ai_usage_extra:run:01M9X435SCGBY9HTVSWDNSQEXG', TurnUsageRows::key('run:01M9X435SCGBY9HTVSWDNSQEXG'));
        self::assertLessThanOrEqual(64, \strlen(TurnUsageRows::key('job:'.str_repeat('a', 80))));
    }

    public function testACallWritesUpToTheRunsCeilingAndNeverAboveIt(): void
    {
        $state = $this->state(0, 0);
        self::assertNull(FacadeChatRunModel::limit($state, null), 'no ceiling known: the provider decides');
        self::assertSame(4_000, FacadeChatRunModel::limit($state, 4_000));

        $state->maxOutput = 64_000;
        self::assertSame(64_000, FacadeChatRunModel::limit($state, null), 'a step writes up to the model\'s ceiling');
        self::assertSame(4_000, FacadeChatRunModel::limit($state, 4_000));
        $state->maxOutput = 2_048;
        self::assertSame(2_048, FacadeChatRunModel::limit($state, 4_000), 'the plan\'s ceiling holds for every call');
    }

    public function testACallsTokensComeFromItsTotalOrItsParts(): void
    {
        self::assertSame(120, FacadeChatRunModel::tokens(['total_tokens' => 120, 'prompt_tokens' => 1]));
        self::assertSame(30, FacadeChatRunModel::tokens(['prompt_tokens' => 20, 'completion_tokens' => 10]));
        self::assertSame(0, FacadeChatRunModel::tokens(null));
        self::assertSame(0, FacadeChatRunModel::tokens(['total_tokens' => -5]));
    }

    private function state(int $costMicro, int $tokens, int $streamedMicro = 0, int $streamedTokens = 0, bool $rates = true): ChatRunState
    {
        $state = new ChatRunState('run-1', 7, 3, 5, 'anthropic', 'claude-sonnet-5', 'de', 'system', [], 0);
        $state->costMicro = $costMicro;
        $state->tokens = $tokens;
        $state->streamedMicro = $streamedMicro;
        $state->streamedTokens = $streamedTokens;
        $state->rates = $rates ? new ChatRunRates(0.75, 60_000) : null;

        return $state;
    }
}
