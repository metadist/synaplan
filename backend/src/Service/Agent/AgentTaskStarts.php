<?php

declare(strict_types=1);

namespace App\Service\Agent;

use App\Entity\Agent;
use App\Service\Agent\Definition\AgentDefinitionValidator;
use App\Service\SavedTask\SavedTaskConfig;

/**
 * The saved tasks a publish or a restore turns on again although they do not
 * run now, for the person to read before they confirm. Both write the
 * agent's own triggers into its tasks ({@see AgentTriggerMaterializer}), so
 * a task its owner turned off on the tasks page comes back. One they deleted
 * there comes back only with a publish of a trigger they turned on again.
 */
final readonly class AgentTaskStarts
{
    public function __construct(
        private AgentDefinitionValidator $validator,
        private AgentTriggerMaterializer $materializer,
        private AgentTriggerTasks $tasks,
        private SavedTaskConfig $config,
    ) {
    }

    /**
     * A trigger that is new in the draft is not named: its author just added
     * it. The publish itself is refused while nothing changed
     * ({@see AgentPublisher::wouldChange()}).
     *
     * @return list<string> the names of the tasks
     */
    public function onPublish(Agent $agent): array
    {
        $triggers = $this->validator->validate($agent->getDraft())->toArray()['triggers'] ?? [];

        return $this->notRunning($agent, AgentTriggerTasks::carriedOut($triggers['events'] ?? [], $triggers['schedules'] ?? []));
    }

    /** @return list<string> the names of the tasks; none for an agent that is not archived */
    public function onRestore(Agent $agent): array
    {
        return $agent->isArchived() ? $this->notRunning($agent, AgentTriggerTasks::carriedOut(...$this->materializer->triggersInEffect($agent))) : [];
    }

    /**
     * The schedules and mail rules that are on in the version people use now.
     *
     * @return array<array-key, string> the name of the task by the id of its trigger
     */
    public function live(Agent $agent): array
    {
        return null === $agent->getPublishedVersionId() ? [] : AgentTriggerTasks::carriedOut(...$this->materializer->triggers($agent));
    }

    /**
     * @param array<array-key, string> $wanted the name of the task by the id of its trigger
     *
     * @return list<string>
     */
    private function notRunning(Agent $agent, array $wanted): array
    {
        if (!$this->config->isEnabled($agent->getOwnerId())) {
            return [];
        }
        $live = $this->live($agent);
        $names = [];
        foreach ($wanted as $id => $name) {
            $task = $this->tasks->find($agent, (string) $id);
            if (null === $task ? isset($live[$id]) : AgentTriggerTasks::ON !== AgentTriggerTasks::status($task)) {
                $names[] = $task?->getName() ?? $name;
            }
        }

        return $names;
    }
}
