<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventListener;

use App\EventListener\WakeChatRunOnMediaListener;
use App\Service\Chat\Loop\ChatRunMediaWake;
use App\Service\Media\MediaJob;
use App\Service\Media\MediaJobTerminalEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class WakeChatRunOnMediaListenerTest extends TestCase
{
    public function testAJobOfARunWakesThatRunForItsAccount(): void
    {
        $wake = $this->createMock(ChatRunMediaWake::class);
        $wake->expects(self::once())->method('jobEnded')->with('run-1', 7)->willReturn(true);

        (new WakeChatRunOnMediaListener($wake, new NullLogger()))(new MediaJobTerminalEvent($this->job([MediaJob::OPT_CHAT_RUN => ['run' => 'run-1', 'message' => 9]]), 9));
    }

    public function testAnyOtherJobAndABrokenMarkWakeNothing(): void
    {
        $wake = $this->createMock(ChatRunMediaWake::class);
        $wake->expects(self::never())->method('jobEnded');
        $listener = new WakeChatRunOnMediaListener($wake, new NullLogger());

        $listener(new MediaJobTerminalEvent($this->job([]), 9));
        $listener(new MediaJobTerminalEvent($this->job([MediaJob::OPT_CHAT_RUN => ['run' => 'run-1', 'message' => '9']]), 9));
        $listener(new MediaJobTerminalEvent($this->job([MediaJob::OPT_CHAT_RUN => ['run' => 'run-1', 'message' => 0]]), 9));
        $listener(new MediaJobTerminalEvent($this->job([MediaJob::OPT_CHAT_RUN => 'run-1']), 9));
    }

    public function testAFailedWakeNeverBreaksTheJobsDelivery(): void
    {
        $wake = $this->createStub(ChatRunMediaWake::class);
        $wake->method('jobEnded')->willThrowException(new \RuntimeException('redis down'));

        (new WakeChatRunOnMediaListener($wake, new NullLogger()))(new MediaJobTerminalEvent($this->job([MediaJob::OPT_CHAT_RUN => ['run' => 'run-1', 'message' => 9]]), 9));
        $this->addToAssertionCount(1);
    }

    /** @param array<string, mixed> $options */
    private function job(array $options): MediaJob
    {
        return (new MediaJob('k'))->setUserId(7)->setType(MediaJob::TYPE_IMAGE)->setStatus(MediaJob::STATUS_COMPLETED)->setOptions($options);
    }
}
