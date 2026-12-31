<?php

declare(strict_types=1);

namespace App\Service\Agent;

use App\Entity\Agent;
use App\Entity\SavedTask;
use App\Service\SavedTask\SavedTaskConfig;
use App\Service\SavedTask\SavedTaskDelivery;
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
        $out = [];
        foreach ($this->savedTasks->listAgentTriggers($agent->getOwnerId(), $agent->getPromptId()) as $task) {
            $triggerId = self::triggerId($agent, $task);
            if (null !== $triggerId) {
                $out[$triggerId] ??= self::status($task);
            }
        }

        return $out;
    }

    /** Which schedule or mail rule of the agent the task was made for. Null for any other task. */
    public static function triggerId(Agent $agent, SavedTask $task): ?string
    {
        $key = $task->getTriggerConfig()['agentTrigger'] ?? null;
        $prefix = self::key($agent, '');

        return is_string($key) && str_starts_with($key, $prefix) ? substr($key, \strlen($prefix)) : null;
    }

    /**
     * The schedule or event as the page of the agent shows it now. Null when
     * the person removed it there.
     *
     * @return array<string, mixed>|null
     */
    public static function inDraft(Agent $agent, string $triggerId): ?array
    {
        $triggers = $agent->getDraft()['triggers'] ?? [];
        foreach ([...($triggers['schedules'] ?? []), ...($triggers['events'] ?? [])] as $trigger) {
            if (is_array($trigger) && $triggerId === (string) ($trigger['id'] ?? '')) {
                return $trigger;
            }
        }

        return null;
    }

    /**
     * A definition of the agent as its tasks carry it out now. A publish wrote
     * it into them, and on the tasks page a person may since have deleted one,
     * or chosen where its result goes. Those two are theirs to change there,
     * so they count as part of what runs: a trigger without its task is off.
     * Where the results of one that is off would go changes nothing that runs.
     *
     * @param array<string, mixed> $definition
     *
     * @return array<string, mixed>
     */
    public function inEffect(Agent $agent, array $definition): array
    {
        if (!$this->config->isEnabled($agent->getOwnerId())) {
            return $definition;
        }
        $tasks = [];
        foreach ($this->savedTasks->listAgentTriggers($agent->getOwnerId(), $agent->getPromptId()) as $task) {
            $tasks[self::triggerId($agent, $task) ?? ''] ??= $task;
        }
        $triggers = $definition['triggers'] ?? [];
        $on = self::carriedOut($triggers['events'] ?? [], $triggers['schedules'] ?? []);
        foreach (['events', 'schedules'] as $list) {
            foreach ($triggers[$list] ?? [] as $i => $trigger) {
                $id = is_array($trigger) ? (string) ($trigger['id'] ?? '') : '';
                if ('' === $id) {
                    continue;
                }
                $task = isset($on[$id]) ? $tasks[$id] ?? null : null;
                if (isset($on[$id]) && null === $task) {
                    $definition['triggers'][$list][$i]['enabled'] = false;
                }
                $delivery = null !== $task ? (new SavedTaskDelivery())->choice($task) : (self::inDraft($agent, $id)['delivery'] ?? null);
                if ('schedules' === $list && null !== $delivery) {
                    $definition['triggers'][$list][$i]['delivery'] = $delivery;
                }
            }
        }

        return $definition;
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
