<?php

declare(strict_types=1);

namespace App\Service\Agent;

use App\Entity\Agent;
use App\Entity\SavedTask;
use App\Repository\AgentRepository;

/**
 * An agent owns its schedules and mail rules, and a saved task only carries
 * one out. What a person changes about such a task on the tasks page is
 * written to the agent too. Otherwise the next publish would undo it: bring a
 * deleted task back, or send the result where it went before.
 */
final readonly class AgentTriggerDraft
{
    public function __construct(
        private AgentRepository $agents,
    ) {
    }

    /** The task is deleted: its schedule or mail rule is off on the agent, and stays there to be turned on again. */
    public function turnOff(SavedTask $task): void
    {
        $this->change($task, ['schedules', 'events'], ['enabled' => false]);
    }

    /** Where the result goes. Only a schedule has that choice on the agent; a mail rule keeps it on its task. */
    public function deliver(SavedTask $task, string $delivery): void
    {
        $this->change($task, ['schedules'], ['delivery' => $delivery]);
    }

    /**
     * @param list<string>         $lists  where the draft may hold the trigger
     * @param array<string, mixed> $change
     */
    private function change(SavedTask $task, array $lists, array $change): void
    {
        $agent = $this->agents->findByPromptIdAndOwner($task->getPromptId(), $task->getOwnerId());
        $triggerId = $agent instanceof Agent ? AgentTriggerTasks::triggerId($agent, $task) : null;
        if (!$agent instanceof Agent || null === $triggerId) {
            return;
        }

        $draft = $agent->getDraft();
        foreach ($lists as $list) {
            foreach ($draft['triggers'][$list] ?? [] as $i => $trigger) {
                if (is_array($trigger) && $triggerId === (string) ($trigger['id'] ?? '')) {
                    $draft['triggers'][$list][$i] = [...$trigger, ...$change];
                }
            }
        }
        if ($draft !== $agent->getDraft()) {
            $agent->setDraft($draft);
            $this->agents->save($agent);
        }
    }
}
