<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

use App\Entity\Agent;
use App\Entity\Message;
use App\Entity\Prompt;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Repository\AgentRepository;
use App\Repository\PromptRepository;
use App\Service\Agent\AgentPinResolver;
use App\Service\Agent\Exception\AgentArchivedException;
use App\Service\Agent\Exception\AgentDefinitionException;
use App\Service\Agent\Exception\AgentNotAccessibleException;
use App\Service\Agent\Exception\AgentNotPublishedException;
use App\Service\Agent\Exception\AgentPausedException;
use App\Service\Message\Classification\AgentPinRoute;
use App\Service\Message\Processing\TurnClassificationResolver;
use App\Service\Message\Processing\TurnDispatcher;
use App\Service\Runtime\RuntimeProfile;

/**
 * The agent a Saved Task runs with.
 *
 * A run that starts hands `agentId` to the message processor. A chat
 * instruction is sorted, and the classifier pins the turn to the agent
 * ({@see AgentPinRoute::pin()}). A run on the agent's own Task Prompt skips
 * the classifier and gets the agent's profile with the pin
 * ({@see TurnClassificationResolver::pinAgent()}). The steps after a pause
 * never pass either. They get the same pin from here: the agent is resolved
 * again, and its profile and fields go into the options and the
 * classification of the continued run (#4095).
 *
 * The profile is resolved again and not stored with the run. The API returns
 * a run's plan snapshot as it is, and an agent that was paused or withdrawn
 * while the run waited must not act. What the run does keep is the id of the
 * agent its first steps ran with, or that they ran with none
 * ({@see RUN_AGENT}): the task may be edited and Agents may be turned on or
 * off while the run waits, and the steps after the pause belong to the agent
 * of the steps before it.
 */
final readonly class SavedTaskAgentPin
{
    /**
     * Key of a waiting run's plan snapshot: the id of the agent the run
     * started with, or null for a run that started without one. A snapshot
     * without the key was written before the run kept it.
     */
    public const RUN_AGENT = 'agent_id';

    /**
     * Key of a task's trigger config: the agent the runs of the task belong to.
     */
    private const AGENT_KEY = 'agentId';

    /**
     * Key of a task's trigger config: the schedule or mail rule of the agent
     * the task was made for. A publish finds the task by it.
     */
    private const TRIGGER_KEY = 'agentTrigger';

    public function __construct(
        private AgentPinResolver $resolver,
        private PromptRepository $prompts,
        private AgentRepository $agents,
    ) {
    }

    /**
     * The link between a task and its agent lives in the trigger config, and
     * a new trigger (another time, a webhook, no schedule) replaces that
     * config. Carries the link into the new config unless that names the key
     * itself, so changing when a task runs never takes it from its agent
     * (#4119): its runs still count for the agent, a publish finds the task
     * again and writes no second one, and archiving the agent turns it off.
     * A copy, an export and an import build their config elsewhere. None of
     * them carries `agentTrigger`; a copy names the agent again where its
     * taker may use that agent.
     *
     * @param array<string, mixed>|null $config the config the new trigger brings
     *
     * @return array<string, mixed>|null
     */
    public static function keepLink(SavedTask $task, ?array $config): ?array
    {
        return self::keep($task, $config, [self::AGENT_KEY, self::TRIGGER_KEY]);
    }

    /**
     * The config of a task that a watch takes over or gives back. `agentId`
     * stays, so the runs of the task still belong to the agent. `agentTrigger`
     * goes: a task that a watch starts is no longer the schedule or mail rule
     * the agent made it for. With the key left on it, the agent's next publish
     * would find the task, turn it back into that schedule and leave the watch
     * without its task. Without it the publish writes a task of its own.
     *
     * @param array<string, mixed>|null $config the config the watch brings
     *
     * @return array<string, mixed>|null
     */
    public static function keepAgent(SavedTask $task, ?array $config): ?array
    {
        return self::keep($task, $config, [self::AGENT_KEY]);
    }

    /**
     * @param array<string, mixed>|null $config
     * @param list<string>              $keys
     *
     * @return array<string, mixed>|null
     */
    private static function keep(SavedTask $task, ?array $config, array $keys): ?array
    {
        $stored = $task->getTriggerConfig() ?? [];
        foreach ($keys as $key) {
            if (!array_key_exists($key, $stored) || (null !== $config && array_key_exists($key, $config))) {
                continue;
            }
            $config ??= [];
            $config[$key] = $stored[$key];
        }

        return $config;
    }

    /**
     * What a run tells the classifier about its prompt and its agent.
     *
     * A task built on a Task Prompt keeps that prompt as the fixed topic; a
     * chat instruction saved by "Schedule this" (`saved-*`) is sorted like the
     * turn the person typed. The agent comes from the trigger the agent made.
     *
     * @return array{fixed_task_prompt?: string, agentId?: int}
     */
    public static function startOptions(SavedTask $task, Prompt $prompt): array
    {
        $options = [];
        if (!str_starts_with($prompt->getTopic(), SavedTaskRunner::CHAT_INSTRUCTION_TOPIC_PREFIX)) {
            $options['fixed_task_prompt'] = $prompt->getTopic();
        }
        $agentId = (int) ($task->getTriggerConfig()['agentId'] ?? 0);
        if ($agentId > 0) {
            $options['agentId'] = $agentId;
        }

        return $options;
    }

    /**
     * What a run that pauses keeps about its agent: the id the classifier
     * pinned the turn to, or the id the turn on the agent's own Task Prompt
     * ran for ({@see TurnDispatcher::tagSavedTaskRun()}), or null for a turn
     * without an agent. The null is kept too: it tells the steps after the
     * pause that the steps before it had no agent, whatever the task and the
     * account say by then.
     *
     * @param array<string, mixed> $classification the classification of the turn that paused
     *
     * @return array{agent_id: ?int}
     */
    public static function runAgent(array $classification): array
    {
        foreach (['agent_id', TurnDispatcher::SAVED_TASK_AGENT] as $key) {
            $agentId = $classification[$key] ?? null;
            if (is_int($agentId) && $agentId > 0) {
                return [self::RUN_AGENT => $agentId];
            }
        }

        return [self::RUN_AGENT => null];
    }

    /**
     * The pin of the steps after a pause, as the classifier set it for the
     * steps before it.
     *
     * A run that kept its agent ({@see runAgent()}) goes on with that agent
     * or not at all: an agent that is archived, withdrawn, or turned off for
     * the account ends the run, so that no step runs without the agent's
     * instructions and tool settings. A run that kept that it had no agent
     * goes on without one: both lists are empty, also when the task got an
     * agent or Agents was turned on while the run waited. Only a run that
     * started before any of this was kept is pinned as a start of the task
     * would be today: both lists are empty for a task without an agent, for
     * one whose own Task Prompt owns the turn, and while agents are turned
     * off for the account.
     *
     * @param Message $message the message the run's steps are stored under
     *
     * @return array{options: array{agentId?: int, runtime_profile?: RuntimeProfile}, classification: array<string, mixed>}
     *
     * @throws SavedTaskAgentUnavailableException when the agent is paused or can no longer be used
     */
    public function forContinuation(SavedTask $task, SavedTaskRun $run, Message $message): array
    {
        $owner = $this->ownerOfThePrompt($task);

        $snapshot = $run->getPlanSnapshot() ?? [];
        $kept = $snapshot[self::RUN_AGENT] ?? null;
        $startedWith = is_int($kept) && $kept > 0 ? $kept : 0;
        $agentId = array_key_exists(self::RUN_AGENT, $snapshot) ? $startedWith : $this->agentOfTheTask($task);
        if ($agentId < 1) {
            return ['options' => [], 'classification' => []];
        }
        // A run on an agent's own Task Prompt ran that agent's instructions.
        // The id it kept comes from the trigger, which can be edited to name
        // another agent: the steps after the pause stay with the prompt's.
        if (null !== $owner && null !== $owner->getId()) {
            $agentId = $owner->getId();
        }

        // An archived agent may finish a chat it already answered in. A run
        // nobody watches is no such chat: archiving the agent stops it.
        $agent = $this->agents->find($agentId);
        if ($agent instanceof Agent && $agent->isArchived()) {
            throw SavedTaskAgentUnavailableException::gone();
        }

        try {
            $profile = $this->resolver->resolve($message, ['agentId' => $agentId]);
        } catch (AgentPausedException $e) {
            throw SavedTaskAgentUnavailableException::paused($e);
        } catch (AgentNotAccessibleException|AgentArchivedException|AgentNotPublishedException|AgentDefinitionException $e) {
            throw SavedTaskAgentUnavailableException::gone($e);
        }
        if (null === $profile) {
            if ($startedWith > 0) {
                throw SavedTaskAgentUnavailableException::gone();
            }

            return ['options' => [], 'classification' => []];
        }

        return [
            'options' => ['agentId' => $agentId, 'runtime_profile' => $profile],
            'classification' => AgentPinRoute::profileFields($profile),
        ];
    }

    /**
     * The agent a start of the task would pin today, or 0: the agent of its
     * trigger, unless the task's own Task Prompt owns the turn.
     */
    private function agentOfTheTask(SavedTask $task): int
    {
        $prompt = $this->prompts->find($task->getPromptId());
        $pin = $prompt instanceof Prompt ? self::startOptions($task, $prompt) : ['agentId' => (int) ($task->getTriggerConfig()['agentId'] ?? 0)];
        $agentId = $pin['agentId'] ?? 0;

        return $agentId < 1 || TurnClassificationResolver::fixedPromptOwnsTheTurn($pin) ? 0 : $agentId;
    }

    /**
     * The agent that owns the task's prompt, if one does. A run does not
     * start while that agent is paused or archived ({@see SavedTaskRunner}),
     * whether or not the task names it, and it does not go on either.
     *
     * @throws SavedTaskAgentUnavailableException
     */
    private function ownerOfThePrompt(SavedTask $task): ?Agent
    {
        $agent = $this->agents->findOneBy(['promptId' => $task->getPromptId(), 'ownerId' => $task->getOwnerId()]);
        if (!$agent instanceof Agent) {
            return null;
        }
        if ($agent->isPaused()) {
            throw SavedTaskAgentUnavailableException::paused();
        }
        if ($agent->isArchived()) {
            throw SavedTaskAgentUnavailableException::gone();
        }

        return $agent;
    }
}
