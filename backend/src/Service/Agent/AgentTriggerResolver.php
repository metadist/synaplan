<?php

declare(strict_types=1);

namespace App\Service\Agent;

use App\Entity\Agent;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Entity\User;
use App\Entity\Widget;
use App\Repository\SavedTaskRunRepository;
use App\Repository\WidgetRepository;
use App\Service\Agent\Definition\AgentDefinitionValidator;
use App\Service\SavedTask\SavedTaskConfig;

/**
 * Resolved trigger rows for GET /api/v1/agents/{id}/triggers.
 *
 * @phpstan-type TriggerRow array{
 *   id: string,
 *   kind: string,
 *   group: string,
 *   what: string,
 *   when: string,
 *   does: string,
 *   runsAs: string,
 *   status: string,
 *   lastRun: array{at: int|null, status: string}|null,
 *   savedTaskId: int|null,
 *   nextRunAt?: string|null,
 *   target: array{kind: string, name: string, id: string},
 *   implicit?: bool,
 *   live?: bool
 * }
 */
final readonly class AgentTriggerResolver
{
    public function __construct(
        private AgentDefinitionValidator $validator,
        private AgentTriggerTasks $tasks,
        private SavedTaskConfig $savedTaskConfig,
        private WidgetRepository $widgets,
        private SavedTaskRunRepository $runs,
        private AgentTaskStarts $starts,
        private AgentPublisher $publisher,
        private AgentEventNames $names,
    ) {
    }

    /**
     * @return array{rows: list<array<string, mixed>>, availableKinds: list<string>, savedTasksEnabled: bool, unpublishedChanges: bool, startsOnPublish: list<string>, startsOnRestore: list<string>}
     */
    public function resolve(Agent $agent, User $actor): array
    {
        $definition = $this->validator->validate($agent->getDraft());
        $triggers = $definition->toArray()['triggers'] ?? ['events' => [], 'schedules' => []];
        $events = is_array($triggers['events'] ?? null) ? $triggers['events'] : [];
        $schedules = is_array($triggers['schedules'] ?? null) ? $triggers['schedules'] : [];
        $savedOn = $this->savedTaskConfig->isEnabled((int) $actor->getId());
        $live = $this->starts->live($agent);

        $rows = [$this->chatRow()];
        $seenWidgets = [];
        foreach ($events as $event) {
            if (!is_array($event)) {
                continue;
            }
            $kind = (string) ($event['kind'] ?? '');
            if ('webhook' === $kind) {
                continue;
            }
            if ('mail' === $kind && isset($event['rule']) && !$savedOn) {
                continue;
            }
            $row = $this->eventRow($agent, $event);
            $row['live'] = isset($live[$row['id']]);
            $rows[] = $row;
            if ('widget' === $kind) {
                $seenWidgets[(string) ($event['widget'] ?? '')] = true;
            }
        }
        if ($savedOn) {
            foreach ($schedules as $schedule) {
                if (is_array($schedule)) {
                    $row = $this->scheduleRow($agent, $schedule);
                    $row['live'] = isset($live[$row['id']]);
                    $rows[] = $row;
                }
            }
        }

        foreach ($this->widgets->findBy(['agentId' => $agent->getId(), 'ownerId' => $agent->getOwnerId()]) as $widget) {
            $ref = $widget->getOwnerId().':'.$widget->getWidgetId();
            if (isset($seenWidgets[$ref])) {
                continue;
            }
            $rows[] = $this->channelWidgetRow($widget);
        }

        $kinds = ['mail', 'widget', 'whatsapp', 'api', 'mcp', 'desktop'];
        if (!$savedOn) {
            $kinds = ['widget', 'whatsapp', 'api', 'mcp', 'desktop'];
        }

        return [
            'rows' => $rows,
            'availableKinds' => $kinds,
            'savedTasksEnabled' => $savedOn,
            'unpublishedChanges' => $this->publisher->wouldChange($agent),
            'startsOnPublish' => $this->starts->onPublish($agent),
            'startsOnRestore' => $this->starts->onRestore($agent),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function chatRow(): array
    {
        return [
            'id' => 'chat',
            'kind' => 'chat',
            'group' => 'always',
            'what' => 'chat',
            'when' => 'always',
            'does' => 'answers',
            'runsAs' => 'person_talking',
            'status' => 'on',
            'lastRun' => null,
            'savedTaskId' => null,
            'target' => ['kind' => 'chat', 'name' => '', 'id' => ''],
            'implicit' => true,
        ];
    }

    /**
     * @param array<string, mixed> $event
     *
     * @return array<string, mixed>
     */
    private function eventRow(Agent $agent, array $event): array
    {
        $kind = (string) ($event['kind'] ?? '');
        $id = (string) ($event['id'] ?? '');
        // Only a mail rule is carried out by a Saved Task. An event that was
        // a mail rule once and is a widget or a department now keeps its id,
        // and the task of the old rule is turned off but still stored: it
        // says nothing about the channel.
        $task = 'mail' === $kind && isset($event['rule'])
            ? $this->tasks->find($agent, $id)
            : null;
        $status = $this->status($event, $task);
        $target = $this->eventTarget($agent, $event);

        return [
            'id' => $id,
            'kind' => $kind,
            'group' => 'event',
            'what' => $kind,
            'when' => $target['name'],
            'does' => isset($event['instruction']) && is_string($event['instruction']) && '' !== trim($event['instruction'])
                ? 'instruction'
                : 'answers',
            'runsAs' => in_array($kind, ['mail', 'webhook'], true) ? 'owner_unattended' : 'person_talking',
            'status' => $status,
            'lastRun' => $this->lastRun($task),
            'savedTaskId' => $task?->getId(),
            'target' => $target,
        ];
    }

    /**
     * @param array<string, mixed> $schedule
     *
     * @return array<string, mixed>
     */
    private function scheduleRow(Agent $agent, array $schedule): array
    {
        $id = (string) ($schedule['id'] ?? '');
        $task = $this->tasks->find($agent, $id);
        $status = $this->status($schedule, $task);

        return [
            'id' => $id,
            'kind' => 'schedule',
            'group' => 'schedule',
            'what' => 'schedule',
            'when' => (string) ($schedule['cron'] ?? ''),
            'does' => 'instruction',
            'runsAs' => 'owner_unattended',
            'status' => $status,
            'lastRun' => $this->lastRun($task),
            'savedTaskId' => $task?->getId(),
            'nextRunAt' => AgentTriggerTasks::ON === $status && !$agent->isStopped() ? $task?->getNextRunAt()?->format(\DateTimeInterface::ATOM) : null,
            'target' => [
                'kind' => 'schedule',
                'name' => (string) ($schedule['name'] ?? ''),
                'id' => $id,
            ],
        ];
    }

    /**
     * What will happen, not what the draft asks for. The task does the work:
     * a schedule or mail rule reads as its task is, also while the draft
     * holds a change that is not published yet. The draft speaks only for a
     * trigger that has no task.
     *
     * @param array<string, mixed> $trigger the schedule or event of the draft
     */
    private function status(array $trigger, ?SavedTask $task): string
    {
        if ($task instanceof SavedTask) {
            return AgentTriggerTasks::status($task);
        }

        return false === ($trigger['enabled'] ?? true) ? AgentTriggerTasks::OFF : AgentTriggerTasks::ON;
    }

    /**
     * @return array<string, mixed>
     */
    private function channelWidgetRow(Widget $widget): array
    {
        return [
            'id' => 'widget-'.$widget->getWidgetId(),
            'kind' => 'widget',
            'group' => 'event',
            'what' => 'widget',
            'when' => $widget->getName(),
            'does' => 'answers',
            'runsAs' => 'visitor',
            'status' => $widget->isActive() ? 'on' : 'off',
            'lastRun' => null,
            'savedTaskId' => null,
            'target' => [
                'kind' => 'widget',
                'name' => $widget->getName(),
                'id' => $widget->getOwnerId().':'.$widget->getWidgetId(),
            ],
            'adopted' => true,
        ];
    }

    /**
     * @param array<string, mixed> $event
     */
    private function eventWhen(array $event): string
    {
        return match ($event['kind'] ?? '') {
            'mail' => (string) ($event['mailbox'] ?? ''),
            'widget' => (string) ($event['widget'] ?? ''),
            'whatsapp' => (string) ($event['number'] ?? ''),
            'api' => 'api',
            'mcp' => 'mcp',
            'desktop' => 'desktop',
            default => '',
        };
    }

    /**
     * @param array<string, mixed> $event
     *
     * @return array{kind: string, name: string, id: string}
     */
    private function eventTarget(Agent $agent, array $event): array
    {
        $kind = (string) ($event['kind'] ?? '');

        return [
            'kind' => $kind,
            'name' => in_array($kind, ['mail', 'widget'], true) ? $this->names->of($agent, $event) : $this->eventWhen($event),
            'id' => $this->eventWhen($event),
        ];
    }

    /**
     * @return array{at: int|null, status: string}|null
     */
    private function lastRun(?SavedTask $task): ?array
    {
        if (!$task instanceof SavedTask || null === $task->getId()) {
            return null;
        }
        $last = $task->getLastRunAt();
        if (null === $last) {
            return null;
        }
        $ended = $this->runs->findLastEndedForTask((int) $task->getId());
        if (!$ended instanceof SavedTaskRun) {
            // The runs were removed: the failure count is all that is left.
            return ['at' => $last->getTimestamp(), 'status' => $task->getConsecutiveFailures() > 0 ? 'failed' : 'ok'];
        }

        // The run that ended last says how the last run went, and when. The
        // failure count does not: a run of a task that is turned off is not
        // counted, and turning a task on starts the count anew.
        return [
            'at' => ($ended->getFinished() ?? $last)->getTimestamp(),
            'status' => SavedTaskRun::STATUS_FAILED === $ended->getStatus() ? 'failed' : 'ok',
        ];
    }
}
