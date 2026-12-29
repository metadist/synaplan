<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\SavedTask;

use App\Entity\Agent;
use App\Entity\Message;
use App\Entity\Prompt;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Entity\User;
use App\Repository\AgentRepository;
use App\Repository\MessageRepository;
use App\Repository\PromptRepository;
use App\Service\Agent\AgentConfig;
use App\Service\Agent\AgentPinResolver;
use App\Service\Agent\Exception\AgentArchivedException;
use App\Service\Agent\Exception\AgentNotAccessibleException;
use App\Service\Agent\Exception\AgentNotPublishedException;
use App\Service\Agent\Exception\AgentPausedException;
use App\Service\Message\Capability\SystemCapabilityRegistry;
use App\Service\Message\Capability\TopicIntentRule;
use App\Service\Message\Classification\AgentPinRoute;
use App\Service\Message\Classification\SorterInput;
use App\Service\Message\MessageClassifier;
use App\Service\Message\MessageSorter;
use App\Service\Message\Processing\TurnClassificationResolver;
use App\Service\Message\Processing\TurnDispatcher;
use App\Service\Message\Processing\TurnStatus;
use App\Service\ModelConfigService;
use App\Service\Multitask\Execution\DagExecutor;
use App\Service\Multitask\Execution\NodeContextRehydrator;
use App\Service\Multitask\TaskPlanStore;
use App\Service\Prompt\PromptService;
use App\Service\Runtime\RuntimeProfile;
use App\Service\SavedTask\SavedTaskAgentPin;
use App\Service\SavedTask\SavedTaskAgentUnavailableException;
use App\Service\SavedTask\SavedTaskContinuation;
use App\Tests\Support\ChatOfOnePerson;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The steps of a Saved Task that continue after a pause run with the agent
 * the steps before it ran with (#4095).
 */
final class SavedTaskAgentPinTest extends TestCase
{
    private const OWNER_ID = 9;
    private const PROMPT_ID = 12;
    private const AGENT_ID = 4;

    /** @var array<string, mixed>|null the options the agent was resolved with */
    private ?array $resolvedWith = null;

    public function testARunOnTheAgentsOwnPromptStartsWithWhatItGoesOnWith(): void
    {
        $profile = self::profile();
        $task = self::agentTask();
        $message = self::message();
        $prompt = self::prompt('agent:reporter');

        // The first part of the run: the agent's own Task Prompt is the fixed
        // prompt of the turn, so the classifier is never asked.
        $turns = $this->turns($profile);
        $options = $turns->pinAgent($message, ['saved_task' => true] + SavedTaskAgentPin::startOptions($task, $prompt));
        $started = $turns->fixedPromptForBufferedTurn($message, $options, new TurnStatus(null, new NullLogger()));

        $pin = $this->pin($profile, $prompt)->forContinuation($task, self::waitingRun(), $message);

        // A step reads the profile from the options first, then from the classification.
        self::assertSame($pin['options']['agentId'], $options['agentId']);
        self::assertSame($pin['options']['runtime_profile'], $options['runtime_profile']);
        foreach (['runtime_profile', 'model_id', 'prompt_id', 'agent_id', 'agent_version_id'] as $field) {
            self::assertSame($pin['classification'][$field], $started[$field], $field);
        }
        self::assertSame('agent:reporter', $started['topic']);
        self::assertSame('saved_task', $started['source']);
        // What the run keeps when it pauses is the agent of its first steps.
        self::assertSame([SavedTaskAgentPin::RUN_AGENT => self::AGENT_ID], SavedTaskAgentPin::runAgent($started));
    }

    public function testAContinuedChatInstructionCarriesWhatTheClassifierPinnedWhenItStarted(): void
    {
        $profile = self::profile();
        $task = self::agentTask();
        $message = self::message();
        $prompt = self::prompt('saved-morning-report');

        // The first part of the run: no fixed prompt, the classifier pins the turn.
        $startOptions = SavedTaskAgentPin::startOptions($task, $prompt);
        self::assertArrayNotHasKey('fixed_task_prompt', $startOptions);
        $started = (new AgentPinRoute($this->resolver($profile), $this->createStub(MessageSorter::class), $this->createStub(SorterInput::class), new NullLogger()))
            ->pin($message, $startOptions);
        self::assertNotNull($started);

        $pin = $this->pin($profile, $prompt)->forContinuation($task, self::waitingRun(), $message);

        self::assertSame(['agentId' => self::AGENT_ID, 'runtime_profile' => $profile], $pin['options']);
        foreach (['runtime_profile', 'model_id', 'prompt_id', 'agent_id', 'agent_version_id'] as $field) {
            self::assertSame($started[$field], $pin['classification'][$field], $field);
        }
        self::assertSame(['agentId' => self::AGENT_ID], $this->resolvedWith);
    }

    public function testTheContextOfAContinuedRunHoldsTheAgent(): void
    {
        $profile = self::profile();
        $run = self::waitingRun();
        $task = self::agentTask();
        (new \ReflectionProperty(SavedTask::class, 'id'))->setValue($task, 5);

        $context = $this->continuation($this->pin($profile, self::prompt('agent:reporter')))->context($run, $task, (new User())->setUserDetails(['language' => 'de']));

        self::assertSame(self::AGENT_ID, $context->options['agentId']);
        self::assertSame($profile, $context->options['runtime_profile']);
        // The options of an unattended run stay as they were.
        self::assertTrue($context->options['saved_task']);
        self::assertSame(5, $context->options['saved_task_id']);
        self::assertSame('de', $context->options['account_language']);
        self::assertSame($profile, $context->classification['runtime_profile']);
        self::assertSame(31, $context->classification['model_id']);
        self::assertSame(self::PROMPT_ID, $context->classification['prompt_id']);
        self::assertSame(self::AGENT_ID, $context->classification['agent_id']);
        self::assertSame(8, $context->classification['agent_version_id']);
        // The topic the run was sorted into still comes from its message.
        self::assertSame('agent:reporter', $context->classification['topic']);
    }

    public function testATaskWithoutAnAgentCarriesNoneOfIt(): void
    {
        $task = new SavedTask(self::OWNER_ID, self::PROMPT_ID, 'Weekly report');

        $context = $this->continuation($this->pin(self::profile(), self::prompt('saved-1')))->context(self::waitingRun(), $task, new User());

        self::assertNull($this->resolvedWith, 'No agent is resolved for a task that names none.');
        foreach (['agentId', 'runtime_profile'] as $key) {
            self::assertArrayNotHasKey($key, $context->options);
        }
        self::assertSame(['topic' => 'agent:reporter'], $context->classification);
    }

    public function testATaskPromptOfItsOwnOwnsTheTurnAsItDoesWhenTheRunStarts(): void
    {
        $pin = $this->pin(self::profile(), self::prompt('meetings'))->forContinuation(self::agentTask(), self::waitingRun(), self::message());

        self::assertSame(['options' => [], 'classification' => []], $pin);
        self::assertNull($this->resolvedWith);
    }

    public function testAChatInstructionSavedWithAnAgentKeepsThePin(): void
    {
        $pin = $this->pin(self::profile(), self::prompt('saved-7'))->forContinuation(self::agentTask(), self::waitingRun(), self::message());

        self::assertSame(self::AGENT_ID, $pin['options']['agentId'] ?? null);
    }

    public function testNoPinWhileAgentsAreTurnedOffForTheAccount(): void
    {
        $pin = $this->pin(null, self::prompt('agent:reporter'))->forContinuation(self::agentTask(), self::waitingRun(), self::message());

        self::assertSame(['options' => [], 'classification' => []], $pin);
        self::assertSame(['agentId' => self::AGENT_ID], $this->resolvedWith);
    }

    /**
     * The run keeps the agent its first steps ran with. Saving a new schedule
     * while the run waits writes a trigger without the agent: the steps after
     * the pause still belong to the agent of the steps before it.
     */
    public function testARunGoesOnWithTheAgentItStartedWithWhateverTheTaskSaysNow(): void
    {
        $profile = self::profile();
        $task = new SavedTask(self::OWNER_ID, self::PROMPT_ID, 'Morning report');
        $task->setTrigger(SavedTask::TRIGGER_SCHEDULE, ['kind' => 'cron', 'expression' => '0 9 * * *', 'tz' => 'UTC']);

        $pin = $this->pin($profile, self::prompt('agent:reporter'))->forContinuation($task, self::waitingRun(self::AGENT_ID), self::message());

        self::assertSame(['agentId' => self::AGENT_ID, 'runtime_profile' => $profile], $pin['options']);
        self::assertSame(['agentId' => self::AGENT_ID], $this->resolvedWith);
    }

    /**
     * A run that started with an agent took its tool settings with it (no
     * internet, say). When agents are turned off for the account while it
     * waits, the remaining steps must not run without those settings.
     */
    public function testARunThatStartedWithAnAgentEndsWhenAgentsAreTurnedOffMeanwhile(): void
    {
        $pin = $this->pin(null, self::prompt('agent:reporter'));

        try {
            $pin->forContinuation(self::agentTask(), self::waitingRun(self::AGENT_ID), self::message());
            self::fail('The run must not go on without its agent.');
        } catch (SavedTaskAgentUnavailableException $e) {
            self::assertSame(SavedTaskAgentUnavailableException::GONE, $e->reasonKey);
        }
    }

    /**
     * An archived agent may finish a chat it already answered in, and the
     * resolver allows that. A paused run is no such chat.
     */
    public function testAnArchivedAgentEndsTheRunEvenWhereAChatMayStillUseIt(): void
    {
        $agent = $this->createStub(Agent::class);
        $agent->method('isArchived')->willReturn(true);
        $agents = $this->createStub(AgentRepository::class);
        $agents->method('find')->willReturn($agent);
        $prompts = $this->createStub(PromptRepository::class);
        $prompts->method('find')->willReturn(self::prompt('agent:reporter'));
        // The resolver would let the archived agent answer in this chat.
        $pin = new SavedTaskAgentPin($this->resolver(self::profile()), $prompts, $agents);

        foreach ([self::waitingRun(), self::waitingRun(self::AGENT_ID)] as $run) {
            try {
                $pin->forContinuation(self::agentTask(), $run, self::message());
                self::fail('An archived agent must not act in a run nobody watches.');
            } catch (SavedTaskAgentUnavailableException $e) {
                self::assertSame(SavedTaskAgentUnavailableException::GONE, $e->reasonKey);
            }
        }
        self::assertNull($this->resolvedWith);
    }

    public function testAPausingRunKeepsTheAgentOfItsTurn(): void
    {
        self::assertSame(['agent_id' => self::AGENT_ID], SavedTaskAgentPin::runAgent(AgentPinRoute::profileFields(self::profile())));
        // A turn on the agent's own Task Prompt skips the classifier and is tagged with its agent.
        self::assertSame(
            ['agent_id' => self::AGENT_ID],
            SavedTaskAgentPin::runAgent(TurnDispatcher::tagSavedTaskRun(['topic' => 'agent:reporter'], ['saved_task_id' => 5, 'agentId' => self::AGENT_ID])),
        );
    }

    /** The run keeps that it had no agent, so that a later look at the task cannot give it one. */
    public function testAPausingRunWithoutAnAgentKeepsThatItHadNone(): void
    {
        self::assertSame(['agent_id' => null], SavedTaskAgentPin::runAgent(['topic' => 'general', 'agent_id' => null]));
        self::assertSame(['agent_id' => null], SavedTaskAgentPin::runAgent([]));
        self::assertSame(['agent_id' => null], SavedTaskAgentPin::runAgent(['agent_id' => 0, TurnDispatcher::SAVED_TASK_AGENT => 0]));
    }

    /**
     * Agents is turned on, or the task gets an agent, while a run that
     * started without one waits. The steps before the pause had no agent, so
     * the steps after it get none: no other instructions, model, or tool
     * settings in the middle of a run.
     *
     * @return iterable<string, array{string}>
     */
    public static function promptsOfATaskThatNamesAnAgent(): iterable
    {
        yield 'a chat instruction' => ['saved-7'];
        yield "the agent's own Task Prompt" => ['agent:reporter'];
    }

    #[DataProvider('promptsOfATaskThatNamesAnAgent')]
    public function testARunThatStartedWithoutAnAgentGoesOnWithoutOne(string $topic): void
    {
        // The task names an agent now, and the agent could be resolved.
        $pin = $this->pin(self::profile(), self::prompt($topic))->forContinuation(self::agentTask(), self::waitingRunWithoutAnAgent(), self::message());

        self::assertSame(['options' => [], 'classification' => []], $pin);
        self::assertNull($this->resolvedWith, 'The agent of the task is not even looked at.');
    }

    /** Only a snapshot from before the run kept its agent asks the task. */
    public function testARunFromBeforeTheAgentWasKeptIsPinnedAsAStartOfTheTaskWouldBe(): void
    {
        $profile = self::profile();
        $run = new SavedTaskRun(5, SavedTask::TRIGGER_SCHEDULE);
        $run->markWaitingApproval('n2', 70, ['cards' => []]);

        $pin = $this->pin($profile, self::prompt('agent:reporter'))->forContinuation(self::agentTask(), $run, self::message());

        self::assertSame(['agentId' => self::AGENT_ID, 'runtime_profile' => $profile], $pin['options']);
    }

    /**
     * @return iterable<string, array{\Throwable, string}>
     */
    public static function refusals(): iterable
    {
        yield 'paused' => [AgentPausedException::forId(self::AGENT_ID), SavedTaskAgentUnavailableException::PAUSED];
        yield 'no longer accessible' => [AgentNotAccessibleException::forId(self::AGENT_ID), SavedTaskAgentUnavailableException::GONE];
        yield 'archived' => [AgentArchivedException::forId(self::AGENT_ID), SavedTaskAgentUnavailableException::GONE];
        yield 'its published version is gone' => [AgentNotPublishedException::forId(self::AGENT_ID), SavedTaskAgentUnavailableException::GONE];
    }

    #[DataProvider('refusals')]
    public function testAnAgentThatCannotActIsNamedWithItsReason(\Throwable $refusal, string $reasonKey): void
    {
        $resolver = $this->createStub(AgentPinResolver::class);
        $resolver->method('resolve')->willThrowException($refusal);
        $prompts = $this->createStub(PromptRepository::class);
        $prompts->method('find')->willReturn(self::prompt('agent:reporter'));
        $pin = new SavedTaskAgentPin($resolver, $prompts, $this->createStub(AgentRepository::class));

        try {
            $pin->forContinuation(self::agentTask(), self::waitingRun(), self::message());
            self::fail('The run must not go on without its agent.');
        } catch (SavedTaskAgentUnavailableException $e) {
            self::assertSame($reasonKey, $e->reasonKey);
            self::assertSame($refusal, $e->getPrevious());
        }
    }

    /** A run does not start while the agent that owns the task's prompt is paused; neither does it go on. */
    public function testAPausedOwnerOfThePromptEndsARunThatNamesNoAgent(): void
    {
        $agent = $this->createStub(Agent::class);
        $agent->method('isPaused')->willReturn(true);
        $agents = $this->createMock(AgentRepository::class);
        $agents->expects(self::once())->method('findOneBy')
            ->with(['promptId' => self::PROMPT_ID, 'ownerId' => self::OWNER_ID])
            ->willReturn($agent);
        $pin = new SavedTaskAgentPin($this->createStub(AgentPinResolver::class), $this->createStub(PromptRepository::class), $agents);

        $this->expectException(SavedTaskAgentUnavailableException::class);

        $pin->forContinuation(new SavedTask(self::OWNER_ID, self::PROMPT_ID, 'Weekly report'), self::waitingRun(), self::message());
    }

    /** Neither does a run on the prompt of an archived agent, also one that names no agent (#4129). */
    public function testAnArchivedOwnerOfThePromptEndsARunThatNamesNoAgent(): void
    {
        $agent = $this->createStub(Agent::class);
        $agent->method('isArchived')->willReturn(true);
        $agents = $this->createStub(AgentRepository::class);
        $agents->method('findOneBy')->willReturn($agent);
        $pin = new SavedTaskAgentPin($this->createStub(AgentPinResolver::class), $this->createStub(PromptRepository::class), $agents);

        try {
            $pin->forContinuation(new SavedTask(self::OWNER_ID, self::PROMPT_ID, 'Weekly report'), self::waitingRunWithoutAnAgent(), self::message());
            self::fail('The run went on although the agent of its prompt is archived.');
        } catch (SavedTaskAgentUnavailableException $e) {
            self::assertSame(SavedTaskAgentUnavailableException::GONE, $e->reasonKey);
        }
    }

    /**
     * A run on an agent's own Task Prompt ran that agent's instructions. Its
     * trigger can be edited to name another agent of the owner; the steps
     * after the pause do not switch to it.
     */
    public function testARunOnAnAgentsOwnPromptGoesOnWithThatAgentWhateverTheTriggerNamed(): void
    {
        $profile = self::profile();
        $owner = $this->createStub(Agent::class);
        $owner->method('getId')->willReturn(77);
        $agents = $this->createStub(AgentRepository::class);
        $agents->method('findOneBy')->willReturn($owner);
        $agents->method('find')->willReturn($owner);
        $prompts = $this->createStub(PromptRepository::class);
        $prompts->method('find')->willReturn(self::prompt('agent:reporter'));
        $pin = new SavedTaskAgentPin($this->resolver($profile), $prompts, $agents);

        $continued = $pin->forContinuation(self::agentTask(), self::waitingRun(self::AGENT_ID), self::message());

        self::assertNotSame(77, self::AGENT_ID);
        self::assertSame(['agentId' => 77], $this->resolvedWith);
        self::assertSame(['agentId' => 77, 'runtime_profile' => $profile], $continued['options']);
    }

    /** A run that started without an agent stays without one on an agent's prompt too. */
    public function testARunWithoutAnAgentOnAnAgentsOwnPromptStaysWithoutOne(): void
    {
        $owner = $this->createStub(Agent::class);
        $owner->method('getId')->willReturn(77);
        $agents = $this->createStub(AgentRepository::class);
        $agents->method('findOneBy')->willReturn($owner);
        $pin = new SavedTaskAgentPin($this->createStub(AgentPinResolver::class), $this->createStub(PromptRepository::class), $agents);

        $continued = $pin->forContinuation(self::agentTask(), self::waitingRunWithoutAnAgent(), self::message());

        self::assertSame(['options' => [], 'classification' => []], $continued);
    }

    private function pin(?RuntimeProfile $profile, Prompt $prompt): SavedTaskAgentPin
    {
        $prompts = $this->createStub(PromptRepository::class);
        $prompts->method('find')->willReturn($prompt);

        return new SavedTaskAgentPin($this->resolver($profile), $prompts, $this->createStub(AgentRepository::class));
    }

    /**
     * The part of the message processor that decides the pin and the fixed
     * prompt of a turn, with agents turned on for the account.
     */
    private function turns(?RuntimeProfile $profile): TurnClassificationResolver
    {
        $agents = $this->createStub(AgentConfig::class);
        $agents->method('isEnabled')->willReturn(true);

        return new TurnClassificationResolver(
            $this->createStub(MessageClassifier::class),
            $this->createStub(ModelConfigService::class),
            $agents,
            $this->createStub(PromptService::class),
            new TopicIntentRule(new SystemCapabilityRegistry()),
            new NullLogger(),
            $this->resolver($profile),
        );
    }

    private function resolver(?RuntimeProfile $profile): AgentPinResolver
    {
        $resolver = $this->createStub(AgentPinResolver::class);
        $resolver->method('resolve')->willReturnCallback(function (Message $message, array $options) use ($profile): ?RuntimeProfile {
            $this->resolvedWith = $options;

            return $profile;
        });

        return $resolver;
    }

    private function continuation(SavedTaskAgentPin $pin): SavedTaskContinuation
    {
        $messages = $this->createStub(MessageRepository::class);
        $messages->method('find')->willReturn(self::message());
        $store = $this->createStub(TaskPlanStore::class);
        $store->method('loadRows')->willReturn([]);

        return new SavedTaskContinuation(new NodeContextRehydrator($store, $messages, ChatOfOnePerson::shared()), $this->createStub(DagExecutor::class), $store, $pin);
    }

    private static function agentTask(): SavedTask
    {
        $task = new SavedTask(self::OWNER_ID, self::PROMPT_ID, 'Morning report');
        $task->setTrigger(SavedTask::TRIGGER_SCHEDULE, ['kind' => 'cron', 'expression' => '0 7 * * *', 'tz' => 'UTC', 'agentId' => self::AGENT_ID]);

        return $task;
    }

    /**
     * @param int|null $startedWith the agent the run kept when it paused; null for a run that kept none
     */
    private static function waitingRun(?int $startedWith = null): SavedTaskRun
    {
        $run = new SavedTaskRun(5, SavedTask::TRIGGER_SCHEDULE);
        $run->markWaitingApproval('n2', 70, null === $startedWith ? null : [SavedTaskAgentPin::RUN_AGENT => $startedWith]);
        (new \ReflectionProperty(SavedTaskRun::class, 'id'))->setValue($run, 8);

        return $run;
    }

    private static function waitingRunWithoutAnAgent(): SavedTaskRun
    {
        $run = new SavedTaskRun(5, SavedTask::TRIGGER_SCHEDULE);
        $run->markWaitingApproval('n2', 70, SavedTaskAgentPin::runAgent(['topic' => 'general']));

        return $run;
    }

    private static function message(): Message
    {
        $message = new Message();
        (new \ReflectionProperty(Message::class, 'id'))->setValue($message, 70);
        $message->setUserId(self::OWNER_ID);
        $message->setTopic('agent:reporter');
        $message->setText('Send the morning report');

        return $message;
    }

    private static function prompt(string $topic): Prompt
    {
        $prompt = new Prompt();
        $prompt->setTopic($topic);

        return $prompt;
    }

    private static function profile(): RuntimeProfile
    {
        return new RuntimeProfile(
            promptId: self::PROMPT_ID,
            promptTopic: 'agent:reporter',
            systemPrompt: 'Start every answer with the word REPORT.',
            modelIds: ['chat' => 31],
            ragScopes: [],
            toolFlags: ['tool_internet' => false],
            skillAllow: null,
            skillDeny: null,
            parameters: [],
            agentId: self::AGENT_ID,
            agentVersionId: 8,
        );
    }
}
