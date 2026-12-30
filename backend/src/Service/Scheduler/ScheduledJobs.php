<?php

declare(strict_types=1);

namespace App\Service\Scheduler;

/**
 * Commands the scheduler runs, one list per lane, in run order.
 *
 * The container scheduler greps this file for the command names it starts,
 * so each name stays a single-quoted literal.
 */
final class ScheduledJobs
{
    public const LANE_TICK = 'tick';
    public const LANE_TASKS = 'tasks';
    public const LANE_HOURLY = 'hourly';
    public const LANE_DAILY = 'daily';
    public const LANE_HEALTH = 'health';

    /**
     * @var array<string, list<string>>
     */
    public const LANES = [
        self::LANE_TICK => [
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
        self::LANE_TASKS => [
            'app:saved-tasks:tick',
            'app:notion-watches:poll',
        ],
        self::LANE_HOURLY => [
            'app:files:reap-ephemeral',
            'app:cloud-files:reap',
            'app:approvals:expire',
            'app:models:discover',
            'app:freeapi:maintain',
            'app:signup:reap-pending',
            'app:widget:reap-tests',
        ],
        self::LANE_DAILY => [
            'app:updates:check',
            'app:models:check-availability',
            'app:digest:run',
            'app:selfaware:sync-docs',
            'app:approvals:digest',
            'app:compute:expire-workspaces',
            'app:runs:prune',
            'app:sync-model-prices',
        ],
        self::LANE_HEALTH => [
            'app:model:health-check',
        ],
    ];

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        $commands = [];
        foreach (self::LANES as $lane) {
            foreach ($lane as $command) {
                $commands[] = $command;
            }
        }

        return $commands;
    }

    public static function laneOf(string $command): ?string
    {
        foreach (self::LANES as $lane => $commands) {
            if (in_array($command, $commands, true)) {
                return $lane;
            }
        }

        return null;
    }
}
