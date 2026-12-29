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

    private static function key(Agent $agent, string $triggerId): string
    {
        return $agent->getSlug().':'.$triggerId;
    }
}
