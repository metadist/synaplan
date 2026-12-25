<?php

declare(strict_types=1);

namespace App\Service\CloudWatch;

use App\Entity\CloudWatch;
use App\Entity\SavedTask;
use App\Repository\SavedTaskRepository;
use App\Service\SavedTask\SavedTaskAgentPin;
use App\Service\SavedTask\SavedTaskDelivery;

/**
 * The task a watch runs, and putting it back when the watch stops.
 */
final readonly class WatchTasks
{
    private SavedTaskDelivery $delivery;

    public function __construct(private SavedTaskRepository $tasks)
    {
        $this->delivery = new SavedTaskDelivery();
    }

    /** @return list<array{id: int, name: string}> */
    public function manual(int $ownerId): array
    {
        $out = [];
        foreach ($this->tasks->findManual($ownerId) as $task) {
            $out[] = ['id' => (int) $task->getId(), 'name' => $task->getName()];
        }

        return $out;
    }

    public function requireManual(int $ownerId, int $taskId): SavedTask
    {
        $task = $this->tasks->findByIdAndOwner($taskId, $ownerId);
        if (!$task instanceof SavedTask || SavedTask::TRIGGER_MANUAL !== $task->getTriggerType()) {
            throw new CloudWatchException(422, 'That task cannot be used. Pick a task you start yourself.');
        }

        return $task;
    }

    public function bind(SavedTask $task, int $watchId): void
    {
        $task->setTrigger(SavedTask::TRIGGER_FILE_EVENT, SavedTaskAgentPin::keepAgent($task, $this->delivery->keepChoice($task, ['watch_id' => $watchId])));
    }

    /**
     * Why a watch can no longer start its task: the task was deleted
     * (`task_gone`), or its owner gave it a schedule or another trigger, so
     * it no longer runs for this watch (`by_owner`). Null while it still can.
     */
    public function lostReason(CloudWatch $watch): ?string
    {
        $taskId = $watch->getTaskId();
        if (null === $taskId) {
            return null;
        }
        $task = $this->tasks->findByIdAndOwner($taskId, $watch->getOwnerId());
        if (!$task instanceof SavedTask) {
            return CloudWatch::REASON_TASK_GONE;
        }
        if (CloudWatch::PRESET_TASK !== $watch->getPreset()) {
            return null;
        }

        return $this->holds($watch, $task) ? null : CloudWatch::REASON_BY_OWNER;
    }

    /**
     * Whether the system turned the task of the watch off after failed runs.
     * A file that arrives then fails because the task keeps failing, not
     * because its owner stopped it.
     */
    public function pausedAutomatically(CloudWatch $watch): bool
    {
        $taskId = $watch->getTaskId();
        $task = null !== $taskId ? $this->tasks->findByIdAndOwner($taskId, $watch->getOwnerId()) : null;

        return $task instanceof SavedTask && $task->isAutoPaused();
    }

    public function release(CloudWatch $watch): void
    {
        $taskId = $watch->getTaskId();
        if (null === $taskId) {
            return;
        }
        $task = $this->tasks->findByIdAndOwner($taskId, $watch->getOwnerId());
        if (!$task instanceof SavedTask) {
            return;
        }
        if (CloudWatch::PRESET_TASK === $watch->getPreset()) {
            // Only the task this watch still holds goes back to "start
            // yourself". One that another watch took over, or that its owner
            // gave a schedule in the meantime, is no longer this watch's.
            if ($this->holds($watch, $task)) {
                $task->setTrigger(SavedTask::TRIGGER_MANUAL, SavedTaskAgentPin::keepAgent($task, $this->delivery->keepChoice($task, null)));
            }

            return;
        }
        $task->setEnabled(false);
    }

    private function holds(CloudWatch $watch, SavedTask $task): bool
    {
        $boundTo = $task->getTriggerConfig()['watch_id'] ?? null;

        return SavedTask::TRIGGER_FILE_EVENT === $task->getTriggerType() && is_numeric($boundTo) && (int) $boundTo === $watch->getId();
    }

    public function name(CloudWatch $watch): ?string
    {
        $taskId = $watch->getTaskId();
        if (null === $taskId) {
            return null;
        }
        $task = $this->tasks->findByIdAndOwner($taskId, $watch->getOwnerId());

        return $task instanceof SavedTask ? $task->getName() : null;
    }
}
