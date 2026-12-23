<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;

/**
 * The options the steps after a pause run with. The approval rules are those
 * of the steps before it: nobody is watching, whatever the run waited for.
 */
final class SavedTaskContinuationOptions
{
    /**
     * @return array<string, mixed>
     */
    public static function of(SavedTaskRun $run, SavedTask $task): array
    {
        $options = [
            'saved_task' => true,
            'saved_task_id' => (int) $task->getId(),
            'saved_task_run_id' => (int) $run->getId(),
            'allow_unattended' => $task->allowsUnattended(),
            'saved_task_name' => $task->getName(),
        ];
        $triggerPayload = $run->getPlanSnapshot()['trigger_payload'] ?? null;
        if (is_array($triggerPayload) && [] !== $triggerPayload) {
            $options['trigger_payload'] = $triggerPayload;
        }

        return $options;
    }
}
