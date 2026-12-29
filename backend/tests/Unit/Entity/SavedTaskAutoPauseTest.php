<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\SavedTask;
use PHPUnit\Framework\TestCase;

/**
 * "Paused automatically" is read from the count of failures in a row. It must
 * be true only when the system turned the task off (#4132).
 */
final class SavedTaskAutoPauseTest extends TestCase
{
    public function testThreeFailuresInARowPauseATaskThatIsOn(): void
    {
        $task = new SavedTask(1, 42, 'Weekly report');

        for ($i = 0; $i < SavedTask::AUTO_PAUSE_AFTER; ++$i) {
            self::assertTrue($task->isEnabled());
            $task->recordFailure();
        }

        self::assertFalse($task->isEnabled());
        self::assertTrue($task->isAutoPaused());
    }

    public function testATaskItsOwnerTurnedOffIsNotPausedAutomaticallyByFailedTriesByHand(): void
    {
        $task = new SavedTask(1, 42, 'Weekly report');
        $task->setEnabled(false);

        for ($i = 0; $i < SavedTask::AUTO_PAUSE_AFTER; ++$i) {
            $task->recordFailure();
        }

        self::assertFalse($task->isAutoPaused(), 'The card says "paused automatically" for a task its owner turned off.');
        self::assertSame(0, $task->getConsecutiveFailures());
        self::assertNotNull($task->getLastRunAt(), 'The try still counts as the last run.');
    }

    public function testEarlierFailuresDoNotMakeOneTryByHandAnAutomaticPause(): void
    {
        $task = new SavedTask(1, 42, 'Weekly report');
        $task->recordFailure();
        $task->recordFailure();
        $task->setEnabled(false);

        $task->recordFailure();

        self::assertFalse($task->isAutoPaused());
        self::assertSame(2, $task->getConsecutiveFailures());
    }

    public function testATaskTurnedOnAgainAndThenOffByItsOwnerIsNotPausedAutomatically(): void
    {
        $task = new SavedTask(1, 42, 'Weekly report');
        for ($i = 0; $i < SavedTask::AUTO_PAUSE_AFTER; ++$i) {
            $task->recordFailure();
        }
        self::assertTrue($task->isAutoPaused());

        // The switch on the card, not "Resume".
        $task->setEnabled(true);
        self::assertSame(0, $task->getConsecutiveFailures(), 'A task that is turned on again starts with a clean count.');
        $task->setEnabled(false);

        self::assertFalse($task->isAutoPaused());
    }

    public function testTurningOnATaskThatIsOnKeepsItsCount(): void
    {
        $task = new SavedTask(1, 42, 'Weekly report');
        $task->recordFailure();

        $task->setEnabled(true);

        self::assertSame(1, $task->getConsecutiveFailures());
    }
}
