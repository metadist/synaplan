<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Service\Chat\Loop\ChatRunCodeStop;
use App\Service\Chat\Loop\ChatRunMediaWait;
use App\Service\Chat\Loop\ChatRunReapPolicy;
use App\Service\Chat\Loop\ChatRunStarter;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStop;
use App\Service\Chat\Loop\ChatRunStore;
use App\Service\Run\RunIds;
use App\Tests\Unit\Service\Run\MemoryRunKeys;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Stop does not wait for the run's next step to stop what it started in
 * the background: a picture or film still being made is stopped at once,
 * so it never lands in the chat after the run ended.
 */
final class ChatRunStopTest extends TestCase
{
    private MockClock $clock;
    private ChatRunStore $store;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-17 10:00:00');
        $this->store = new ChatRunStore(new MemoryRunKeys($this->clock), $this->clock);
    }

    public function testStopAsksTheRunToStopAndStopsItsMediaAtOnce(): void
    {
        $state = $this->chatRun();
        $state->media[] = ['job' => 'job-1', 'kind' => 'video', 'label' => 'The sea'];
        $this->store->runs()->open($state);

        $starter = $this->createMock(ChatRunStarter::class);
        $starter->expects(self::once())->method('stop')->with($state->runId);
        $policy = $this->createMock(ChatRunReapPolicy::class);
        $policy->expects(self::once())->method('stopWaiting')->with(self::callback(static fn (ChatRunState $s): bool => $s->runId === $state->runId));
        $scripts = $this->createMock(ChatRunCodeStop::class);
        $scripts->expects(self::once())->method('stop');
        $media = $this->createMock(ChatRunMediaWait::class);
        $media->expects(self::once())->method('cancelOpen')->with(self::callback(static fn (ChatRunState $s): bool => [['job' => 'job-1', 'kind' => 'video', 'label' => 'The sea']] === $s->media));

        (new ChatRunStop($starter, $this->store, $policy, $scripts, $media))->stop($state->runId);
    }

    public function testARunWithoutACheckpointIsOnlyAskedToStop(): void
    {
        $starter = $this->createMock(ChatRunStarter::class);
        $starter->expects(self::once())->method('stop')->with('gone');
        $media = $this->createMock(ChatRunMediaWait::class);
        $media->expects(self::never())->method('cancelOpen');

        (new ChatRunStop($starter, $this->store, $this->createStub(ChatRunReapPolicy::class), $this->createStub(ChatRunCodeStop::class), $media))->stop('gone');
    }

    public function testARunIsStoppingFromTheStopUntilItEnds(): void
    {
        $state = $this->chatRun();
        $this->store->runs()->open($state);
        $stop = new ChatRunStop($this->createStub(ChatRunStarter::class), $this->store, $this->createStub(ChatRunReapPolicy::class), $this->createStub(ChatRunCodeStop::class), $this->createStub(ChatRunMediaWait::class));

        self::assertFalse($stop->requested($state->runId, false), 'Nobody asked it to stop.');

        $this->store->runs()->requestCancel($state->runId);
        self::assertTrue($stop->requested($state->runId, false));
        self::assertFalse($stop->requested($state->runId, true), 'A run that ended is not stopping any more.');
    }

    private function chatRun(): ChatRunState
    {
        return new ChatRunState(RunIds::newId($this->clock), 7, 11, 5, 'test', 'test-model', 'de', 'prompt', [['role' => 'user', 'content' => 'Make a picture and a film']], $this->clock->now()->getTimestamp());
    }
}
