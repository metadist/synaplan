<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Stream;

use App\Service\Chat\Stream\ContinuationSeam;
use App\Service\Chat\Stream\StreamChunkRelay;
use App\Service\Chat\Stream\StreamCompletion;
use App\Service\Media\MediaCancellationStore;
use App\Service\Realtime\SseWriter;
use PHPUnit\Framework\TestCase;

final class StreamChunkRelayTest extends TestCase
{
    private int $now = 0;

    private function relay(): StreamChunkRelay
    {
        return new StreamChunkRelay(
            $this->createStub(SseWriter::class),
            $this->createStub(MediaCancellationStore::class),
            7,
            '',
            fn (): int => $this->now,
        );
    }

    public function testReasoningUntilTheFirstAnswerIsRoundedToSeconds(): void
    {
        $relay = $this->relay();
        $relay->onChunk(['type' => 'reasoning', 'content' => 'hmm']);
        $this->now += 4_600_000_000;
        $relay->onChunk(['type' => 'content', 'content' => 'Hi']);

        self::assertSame(5, $relay->reasoningSeconds());
    }

    public function testReasoningWithoutTextLeavesNoEmptyBlockInTheAnswer(): void
    {
        $relay = $this->relay();
        $relay->onChunk(['type' => 'reasoning', 'content' => '']);
        $relay->onChunk(['type' => 'content', 'content' => 'Hi']);
        $relay->finish();

        self::assertSame('Hi', $relay->responseText);
    }

    public function testReasoningWithTextStaysInFrontOfTheAnswer(): void
    {
        $relay = $this->relay();
        $relay->onChunk(['type' => 'reasoning', 'content' => 'hmm']);
        $relay->onChunk(['type' => 'content', 'content' => 'Hi']);
        $relay->finish();

        self::assertSame('<think>hmm</think>Hi', $relay->responseText);
    }

    public function testNoReasoningStoresNoDuration(): void
    {
        $relay = $this->relay();
        $relay->onChunk(['type' => 'content', 'content' => 'Hi']);
        $relay->finish();

        self::assertNull($relay->reasoningSeconds());
    }

    public function testReasoningClosedByFinishIsMeasuredToFinish(): void
    {
        $relay = $this->relay();
        $relay->onChunk(['type' => 'reasoning', 'content' => 'hmm']);
        $this->now += 2_400_000_000;
        $relay->finish();

        self::assertSame(2, $relay->reasoningSeconds());
    }

    public function testInlineThinkTagsAreMeasuredEvenWhenSplitAcrossChunks(): void
    {
        $relay = $this->relay();
        $relay->onChunk('<thi');
        $relay->onChunk('nk>hmm');
        $this->now += 4_600_000_000;
        $relay->onChunk('</think>Answer');

        self::assertSame(5, $relay->reasoningSeconds());
    }

    public function testReasoningThatStartsAfterTheAnswerIsNotMeasured(): void
    {
        $relay = $this->relay();
        $relay->onChunk(['type' => 'content', 'content' => 'Already answering']);
        $this->now += 1_000_000_000;
        $relay->onChunk(['type' => 'reasoning', 'content' => 'too late']);
        $this->now += 4_000_000_000;
        $relay->finish();

        self::assertNull($relay->reasoningSeconds());
    }

    public function testAnEmptyDeltaOrAToolCallDoesNotStopTheClock(): void
    {
        $relay = $this->relay();
        $relay->onChunk(['type' => 'reasoning', 'content' => 'hmm']);
        $this->now += 1_000_000_000;
        $relay->onChunk(['type' => 'content', 'content' => '']);
        $relay->onChunk(['type' => 'tool_call_delta', 'content' => '{"name":"search"}']);
        $this->now += 4_000_000_000;
        $relay->onChunk(['type' => 'content', 'content' => 'Answer']);

        self::assertSame(5, $relay->reasoningSeconds());
    }

    /**
     * The rest of a cut-off answer joins it in the middle. A thinking block
     * there would stand inside the answer, in front of the seam.
     */
    public function testTheRestOfACutOffAnswerKeepsNoThinking(): void
    {
        [$relay, $sent] = $this->continuing('The quick ');
        $relay->onChunk(['type' => 'reasoning', 'content' => 'secret plan']);
        $relay->onChunk(['type' => 'content', 'content' => 'brown ']);
        $relay->onChunk(['type' => 'reasoning', 'content' => 'more plan']);
        $relay->onChunk(['type' => 'content', 'content' => 'fox']);
        $relay->finish();

        self::assertSame(['data', 'data'], array_column($sent->getArrayCopy(), 0));
        self::assertSame('brown fox', implode('', array_column($sent->getArrayCopy(), 1)));
    }

    public function testInlineThinkingOfTheRestIsLeftOutEvenWhenATagIsSplit(): void
    {
        [$relay, $sent] = $this->continuing('The quick ');
        foreach (['<thi', 'nk>secret', ' plan</th', 'ink>brown ', '<think>again</think>', 'fox < 3'] as $chunk) {
            $relay->onChunk($chunk);
        }
        $relay->finish();

        self::assertSame('brown fox < 3', implode('', array_column($sent->getArrayCopy(), 1)));
    }

    public function testAHeldBracketThatNeverBecameATagIsAnswerText(): void
    {
        [$relay, $sent] = $this->continuing('The quick ');
        $relay->onChunk('a <');
        $relay->finish();

        self::assertSame('a <', implode('', array_column($sent->getArrayCopy(), 1)));
    }

    /**
     * The page takes the last word off when the first text of the rest
     * arrives. A rest of only thinking sends nothing, so the answer on the
     * page keeps that word, as the stored answer does.
     */
    public function testARestOfOnlyThinkingLeavesTheAnswerOnThePageAsItIs(): void
    {
        [$relay, $sent] = $this->continuing('The quick bro');
        $relay->onChunk(['type' => 'reasoning', 'content' => 'thinking about it']);
        $relay->finish();

        self::assertSame([], $sent->getArrayCopy());
    }

    /**
     * @return array{StreamChunkRelay, \ArrayObject<int, array{string, string|null}>} the relay and the events it sent
     */
    private function continuing(string $written): array
    {
        $sent = new \ArrayObject();
        $sse = $this->createStub(SseWriter::class);
        $sse->method('send')->willReturnCallback(static function (string $status, array $data) use ($sent): void {
            $sent->append([$status, $data['chunk'] ?? null]);
        });

        return [new StreamChunkRelay($sse, $this->createStub(MediaCancellationStore::class), 7, '', fn (): int => $this->now, new ContinuationSeam($written)), $sent];
    }

    public function testAContinuationKeepsTheDurationAlreadyStored(): void
    {
        self::assertSame(7, StreamCompletion::measuredDuration(7, false, false));
        self::assertNull(StreamCompletion::measuredDuration(2, true, false));
        self::assertNull(StreamCompletion::measuredDuration(null, false, false));
    }

    public function testARunKeepsTheTimeOfItsThoughtsItself(): void
    {
        self::assertNull(StreamCompletion::measuredDuration(225, false, true));
    }
}
