<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Scheduler;

use App\Service\Scheduler\ScheduledJobs;
use PHPUnit\Framework\TestCase;

final class ScheduledJobsTest extends TestCase
{
    public function testLanesMatchTheSchedulerContract(): void
    {
        self::assertSame([
            'tick' => [
                'app:cloud-deliveries:sweep',
                'app:media:reap-jobs',
                'app:chat:reap-stuck',
                'app:research:reap',
                'app:desktop:reap-jobs',
                'app:voice:reap-sessions',
                'app:compute:reap-runs',
                'app:process-mail-handlers',
                'app:process-emails',
                'app:cloud-watches:sweep',
                'app:runs:reap',
                'app:reloads:sweep',
            ],
            'tasks' => [
                'app:saved-tasks:tick',
                'app:notion-watches:poll',
            ],
            'hourly' => [
                'app:files:reap-ephemeral',
                'app:cloud-files:reap',
                'app:approvals:expire',
                'app:models:discover',
                'app:freeapi:maintain',
                'app:signup:reap-pending',
                'app:widget:reap-tests',
            ],
            'daily' => [
                'app:updates:check',
                'app:models:check-availability',
                'app:digest:run',
                'app:selfaware:sync-docs',
                'app:approvals:digest',
                'app:compute:expire-workspaces',
                'app:runs:prune',
                'app:sync-model-prices',
            ],
            'health' => [
                'app:model:health-check',
            ],
        ], ScheduledJobs::LANES);
    }

    public function testAllFollowsLaneOrderAndLaneOfResolvesEachCommand(): void
    {
        $flat = [];
        foreach (ScheduledJobs::LANES as $lane => $commands) {
            foreach ($commands as $command) {
                $flat[] = $command;
                self::assertSame($lane, ScheduledJobs::laneOf($command));
            }
        }

        self::assertSame($flat, ScheduledJobs::all());
        self::assertSame($flat, array_values(array_unique($flat)));
        self::assertNull(ScheduledJobs::laneOf('app:scheduler:claim'));
        self::assertNull(ScheduledJobs::laneOf('app:scheduler:status'));
    }
}
