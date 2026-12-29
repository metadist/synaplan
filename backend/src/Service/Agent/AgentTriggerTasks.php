<?php

declare(strict_types=1);

namespace App\Service\Agent;

use App\Entity\Agent;
use App\Entity\SavedTask;
use App\Service\SavedTask\SavedTaskConfig;
use App\Service\SavedTask\SavedTaskService;

/**
 * The saved tasks that carry out an agent's schedules and mail rules, and
 * how each one is right now. The agent's page and its gallery card both ask
 * here, so they never say different things about the same task.
 */
final readonly class AgentTriggerTasks
{
    public const ON = 'on';
    public const OFF = 'off';
    public const PAUSED_AUTO = 'paused_auto';

    public function __construct(
        private SavedTaskService $savedTasks,
        private SavedTaskConfig $config,
    ) {
    }

    /** The task of one schedule or mail rule, or null when it has none. */
    public function find(Agent $agent, string $triggerId): ?SavedTask
    {
        return $this->savedTasks->findAgentTrigger($agent->getOwnerId(), $agent->getPromptId(), self::key($agent, $triggerId));
    }

    public static function status(SavedTask $task): string
    {
        if ($task->isAutoPaused()) {
            return self::PAUSED_AUTO;
        }

        return $task->isEnabled() ? self::ON : self::OFF;
    }

    /**
     * The status of every task of the agent, by the id of its trigger. Empty
     * while the owner may not use saved tasks: then none of them runs.
     *
     * @return array<string, string>
     */
    public function statuses(Agent $agent): array
    {
        if (!$this->config->isEnabled($agent->getOwnerId())) {
            return [];
        }
        $prefix = self::key($agent, '');
        $out = [];
        foreach ($this->savedTasks->listAgentTriggers($agent->getOwnerId(), $agent->getPromptId()) as $task) {
            $key = (string) ($task->getTriggerConfig()['agentTrigger'] ?? '');
            if (str_starts_with($key, $prefix)) {
                $out[substr($key, \strlen($prefix))] ??= self::status($task);
            }
        }

        return $out;
    }

    /**
     * The triggers of a definition that a task carries out, as far as they are
     * on: its schedules, and its mail events with a rule. One with a
     * department is a matter of the mailbox.
     *
     * @param array<array-key, mixed> $events
     * @param array<array-key, mixed> $schedules
     *
     * @return array<array-key, string> the name of the task by the id of its trigger
     */
    public static function carriedOut(array $events, array $schedules): array
    {
        $names = [];
        foreach ($schedules as $schedule) {
            if (is_array($schedule) && ($schedule['enabled'] ?? true)) {
                $names[(string) ($schedule['id'] ?? '')] = (string) ($schedule['name'] ?? '');
            }
        }
        foreach ($events as $event) {
            if (is_array($event) && 'mail' === ($event['kind'] ?? '') && isset($event['rule']) && ($event['enabled'] ?? true)) {
                $names[(string) ($event['id'] ?? '')] = self::mailName((string) ($event['mailbox'] ?? ''));
            }
        }
        unset($names['']);

        return $names;
    }

    /** What the task of a mail rule is called on the tasks page. */
    public static function mailName(string $mailbox): string
    {
        return 'Mail · '.$mailbox;
    }

    private static function key(Agent $agent, string $triggerId): string
    {
        return $agent->getSlug().':'.$triggerId;
    }
}
