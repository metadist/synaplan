<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\CloudWatch;

use App\Service\CloudWatch\RefusedStart;
use App\Service\SavedTask\SavedTaskDisabledException;
use App\Service\SavedTask\SavedTaskNotFoundException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RefusedStartTest extends TestCase
{
    /**
     * @return iterable<string, array{\Throwable, bool, bool}>
     */
    public static function starts(): iterable
    {
        yield 'the owner turned the task off' => [new SavedTaskDisabledException(SavedTaskDisabledException::TASK_OFF), false, false];
        yield 'failed runs turned the task off' => [new SavedTaskDisabledException(SavedTaskDisabledException::TASK_OFF), true, true];
        yield 'Saved Tasks are off for the account' => [new SavedTaskDisabledException(SavedTaskDisabledException::FEATURE_OFF), false, false];
        yield 'Saved Tasks are off after failed runs paused the task' => [new SavedTaskDisabledException(SavedTaskDisabledException::FEATURE_OFF), true, false];
        yield 'the agent is paused' => [new SavedTaskDisabledException(SavedTaskDisabledException::AGENT_PAUSED), true, false];
        yield 'the agent is archived' => [new SavedTaskDisabledException(SavedTaskDisabledException::AGENT_ARCHIVED), false, false];
        // No refusal: an outage or a bug must not look like a task its owner turned off.
        yield 'the database is gone' => [new \RuntimeException('SQLSTATE[HY000] [2002] Connection refused'), false, true];
        yield 'a bug in a step' => [new \TypeError('Argument #1 must be of type string, null given'), false, true];
        yield 'the task is gone in the middle of the sweep' => [new SavedTaskNotFoundException(), false, true];
    }

    #[DataProvider('starts')]
    public function testOnlyARefusalLeavesAFileUnstarted(\Throwable $error, bool $pausedByFailures, bool $failedRun): void
    {
        self::assertSame($failedRun, RefusedStart::isAFailedRun($error, $pausedByFailures));
    }
}
