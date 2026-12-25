<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\SavedTask;

use App\Entity\Agent;
use App\Entity\CloudWatch;
use App\Entity\Prompt;
use App\Entity\SavedTask;
use App\Entity\User;
use App\Repository\AgentRepository;
use App\Repository\AgentVersionRepository;
use App\Repository\ConfigRepository;
use App\Repository\InboundEmailHandlerRepository;
use App\Repository\PromptRepository;
use App\Repository\SavedTaskRepository;
use App\Repository\SavedTaskRunRepository;
use App\Repository\WidgetRepository;
use App\Service\Agent\AgentTriggerMaterializer;
use App\Service\Agent\Definition\AgentDefinition;
use App\Service\Agent\Definition\AgentDefinitionValidator;
use App\Service\CloudWatch\WatchTasks;
use App\Service\Iam\AccessGate;
use App\Service\SavedTask\Graph\SavedTaskGraphCapture;
use App\Service\SavedTask\Graph\SavedTaskGraphValidator;
use App\Service\SavedTask\SavedTaskAgentPin;
use App\Service\SavedTask\SavedTaskConfig;
use App\Service\SavedTask\SavedTaskDelivery;
use App\Service\SavedTask\SavedTaskService;
use App\Service\SavedTask\Schedule\ScheduleParser;
use App\Service\SavedTask\WorkflowsConfig;
use App\Service\WhatsApp\WhatsAppAgentBinding;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A task an agent made stays the agent's task when its owner changes when it
 * runs (#4119). The link is two keys of the trigger config, `agentId` and
 * `agentTrigger`, and a new trigger replaces that config.
 *
 * The service and the materializer are the real ones, over a repository that
 * keeps the tasks in memory.
 */
final class SavedTaskAgentLinkTest extends TestCase
{
    private const OWNER = 4;
    private const PROMPT = 20;
    private const AGENT = 7;
    private const KEY = 'daily-briefing:morning';

    /** @var list<SavedTask> */
    private array $stored = [];

    /**
     * What the tasks page sends for each choice of "when it runs"
     * (SavedTaskCard.vue, onSchedule).
     *
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function scheduleChanges(): iterable
    {
        yield 'every day at another time' => [
            ['triggerType' => 'schedule', 'triggerConfig' => ['kind' => 'daily', 'at' => '08:00', 'tz' => 'Europe/Berlin'], 'allowUnattended' => true],
            SavedTask::TRIGGER_SCHEDULE,
        ];
        yield 'on weekdays' => [
            ['triggerType' => 'schedule', 'triggerConfig' => ['kind' => 'weekly', 'at' => '08:00', 'tz' => 'Europe/Berlin', 'days' => [1, 2, 3, 4, 5]], 'allowUnattended' => true],
            SavedTask::TRIGGER_SCHEDULE,
        ];
        yield 'every hour' => [
            ['triggerType' => 'schedule', 'triggerConfig' => ['kind' => 'interval', 'every_minutes' => 60], 'allowUnattended' => true],
            SavedTask::TRIGGER_SCHEDULE,
        ];
        yield 'another system starts it' => [['triggerType' => 'webhook'], SavedTask::TRIGGER_WEBHOOK];
        yield 'off' => [['triggerType' => 'manual', 'triggerConfig' => null], SavedTask::TRIGGER_MANUAL];
        yield 'off, with an empty config' => [['triggerType' => 'manual', 'triggerConfig' => []], SavedTask::TRIGGER_MANUAL];
        yield 'a new config for the trigger it has' => [['triggerConfig' => ['kind' => 'daily', 'at' => '09:30', 'tz' => 'UTC']], SavedTask::TRIGGER_SCHEDULE];
    }

    /**
     * @param array<string, mixed> $change
     */
    #[DataProvider('scheduleChanges')]
    public function testChangingWhenATaskRunsKeepsItsAgent(array $change, string $expectedTrigger): void
    {
        $service = $this->service();
        $task = $this->publishedTask($service);

        $service->update($task, $change);

        $config = $task->getTriggerConfig() ?? [];
        self::assertSame($expectedTrigger, $task->getTriggerType());
        self::assertSame(self::AGENT, $config['agentId'] ?? null);
        self::assertSame(self::KEY, $config['agentTrigger'] ?? null);
        // The run still names its agent, and the agent still finds its task.
        self::assertSame(self::AGENT, SavedTaskAgentPin::startOptions($task, $this->prompt())['agentId'] ?? null);
        self::assertSame($task, $service->findAgentTrigger(self::OWNER, self::PROMPT, self::KEY));
    }

    /**
     * What the tasks page sends for "No schedule": the new trigger with a
     * null config. The task keeps its agent and where its result goes, and
     * nothing of the schedule it had (#4132).
     */
    public function testNoScheduleLeavesNoScheduleFieldsAndNoNextRun(): void
    {
        $service = $this->service();
        $task = $this->publishedTask($service);
        $service->update($task, ['triggerType' => 'schedule', 'triggerConfig' => ['kind' => 'weekly', 'at' => '08:00', 'tz' => 'Europe/Berlin', 'days' => [1, 2, 3, 4, 5]], 'allowUnattended' => true, 'delivery' => 'email']);
        self::assertNotNull($task->getNextRunAt());

        $service->update($task, ['triggerType' => 'manual', 'triggerConfig' => null]);

        self::assertSame(SavedTask::TRIGGER_MANUAL, $task->getTriggerType());
        self::assertEqualsCanonicalizing(
            ['agentId' => self::AGENT, 'agentTrigger' => self::KEY, 'delivery' => SavedTaskDelivery::EMAIL],
            $task->getTriggerConfig(),
            'A task its owner starts still holds fields of the schedule it had.',
        );
        self::assertNull($task->getNextRunAt(), 'The card would announce a first run that nothing starts.');
    }

    public function testATriggerSentWithoutAConfigKeepsTheStoredOne(): void
    {
        $service = $this->service();
        $task = $this->publishedTask($service);
        $before = $task->getTriggerConfig();

        // What the card sends to mint a new webhook address or to save "runs on its own".
        $service->update($task, ['triggerType' => 'schedule', 'allowUnattended' => true]);

        self::assertSame($before, $task->getTriggerConfig());
        self::assertNotNull($task->getNextRunAt());
    }

    public function testTheNewTimeIsTheOneThatIsStored(): void
    {
        $service = $this->service();
        $task = $this->publishedTask($service);

        $service->update($task, ['triggerType' => 'schedule', 'triggerConfig' => ['kind' => 'daily', 'at' => '08:00', 'tz' => 'Europe/Berlin'], 'allowUnattended' => true]);

        self::assertSame(
            ['kind' => 'daily', 'at' => '08:00', 'tz' => 'Europe/Berlin', 'agentId' => self::AGENT, 'agentTrigger' => self::KEY],
            $task->getTriggerConfig(),
        );
    }

    public function testATaskWithoutAnAgentGetsNeitherKey(): void
    {
        $service = $this->service();
        $task = new SavedTask(self::OWNER, self::PROMPT, 'My own report');
        $task->setTrigger(SavedTask::TRIGGER_SCHEDULE, ['kind' => 'daily', 'at' => '07:00', 'tz' => 'UTC', 'delivery' => SavedTaskDelivery::EMAIL]);
        $this->stored[] = $task;

        $service->update($task, ['triggerType' => 'schedule', 'triggerConfig' => ['kind' => 'interval', 'every_minutes' => 60], 'allowUnattended' => true]);

        // The delivery choice is carried over as before; nothing about an agent appears.
        self::assertSame(['kind' => 'interval', 'every_minutes' => 60, 'delivery' => SavedTaskDelivery::EMAIL], $task->getTriggerConfig());
        self::assertNull($service->findAgentTrigger(self::OWNER, self::PROMPT, self::KEY));
    }

    public function testPublishingAgainAfterTheChangeWritesTheSameTaskAndNoSecondOne(): void
    {
        $service = $this->service();
        $materializer = $this->materializer($service);
        $agent = $this->agent(cron: '0 7 * * *');
        $materializer->sync($agent);
        self::assertCount(1, $this->stored);
        $task = $this->stored[0];

        $service->update($task, ['triggerType' => 'schedule', 'triggerConfig' => ['kind' => 'daily', 'at' => '08:00', 'tz' => 'Europe/Berlin'], 'allowUnattended' => true]);
        $materializer->sync($this->agent(cron: '30 6 * * *'));

        self::assertCount(1, $this->stored, 'The publish did not find the task and wrote a second one for the same schedule.');
        // Publishing writes the schedule of the agent, as before.
        $config = $task->getTriggerConfig() ?? [];
        self::assertSame('cron', $config['kind'] ?? null);
        self::assertSame('30 6 * * *', $config['expression'] ?? null);
        self::assertSame(self::AGENT, $config['agentId'] ?? null);
        self::assertSame(self::KEY, $config['agentTrigger'] ?? null);
    }

    public function testArchivingTheAgentTurnsTheChangedTaskOff(): void
    {
        $service = $this->service();
        $materializer = $this->materializer($service);
        $materializer->sync($this->agent(cron: '0 7 * * *'));
        $task = $this->stored[0];
        $service->update($task, ['triggerType' => 'schedule', 'triggerConfig' => ['kind' => 'interval', 'every_minutes' => 60], 'allowUnattended' => true]);
        self::assertTrue($task->isEnabled());

        // What AgentService::archive() calls.
        $materializer->disable($this->agent(cron: '0 7 * * *'));

        self::assertFalse($task->isEnabled());
    }

    public function testAScheduleTheAgentNoLongerHasTurnsTheChangedTaskOff(): void
    {
        $service = $this->service();
        $materializer = $this->materializer($service);
        $materializer->sync($this->agent(cron: '0 7 * * *'));
        $task = $this->stored[0];
        $service->update($task, ['triggerType' => 'schedule', 'triggerConfig' => ['kind' => 'daily', 'at' => '08:00', 'tz' => 'UTC'], 'allowUnattended' => true]);

        $materializer->sync($this->agent(cron: null));

        self::assertCount(1, $this->stored);
        self::assertFalse($task->isEnabled());
    }

    public function testAMailRuleOfAnAgentKeepsItsAgentWhenItsFilterChanges(): void
    {
        $service = $this->service();
        $task = $service->upsertAgentTrigger(self::OWNER, self::PROMPT, 'Mail · handler:3', 'daily-briefing:inbox', [
            'enabled' => true,
            'allowUnattended' => true,
            'triggerType' => SavedTask::TRIGGER_INBOUND_EMAIL,
            'triggerConfig' => ['accountId' => 3, 'filter' => ['from' => 'billing@'], 'agentId' => self::AGENT],
        ]);

        $service->update($task, ['triggerConfig' => ['accountId' => 3, 'filter' => ['subject' => 'Invoice']]]);

        self::assertSame(
            ['accountId' => 3, 'filter' => ['subject' => 'Invoice'], 'agentId' => self::AGENT, 'agentTrigger' => 'daily-briefing:inbox'],
            $task->getTriggerConfig(),
        );
    }

    public function testAConfigThatNamesTheKeysItselfWins(): void
    {
        $service = $this->service();
        $task = $this->publishedTask($service);

        // A publish of another schedule of the agent writes its own keys through update().
        $service->update($task, ['triggerConfig' => ['kind' => 'cron', 'expression' => '0 9 * * *', 'tz' => 'UTC', 'agentId' => 8, 'agentTrigger' => 'other:evening']]);

        $config = $task->getTriggerConfig() ?? [];
        self::assertSame(8, $config['agentId'] ?? null);
        self::assertSame('other:evening', $config['agentTrigger'] ?? null);
    }

    public function testACopyOfTheTaskIsNotTheScheduleOfTheAgent(): void
    {
        $agents = $this->createStub(AgentRepository::class);
        $agents->method('findByPromptIdAndOwner')->willReturn($this->agent(cron: '0 7 * * *'));
        $service = $this->service($agents);
        $task = $this->publishedTask($service);
        (new \ReflectionProperty(SavedTask::class, 'id'))->setValue($task, 31);
        $service->update($task, ['triggerType' => 'schedule', 'triggerConfig' => ['kind' => 'daily', 'at' => '08:00', 'tz' => 'UTC'], 'allowUnattended' => true]);
        $taker = $this->createStub(User::class);
        $taker->method('getId')->willReturn(self::OWNER);

        $copy = $service->copyForOwner($task, $taker)->task;

        // The copy runs with the agent its taker may use, as before. It is a
        // task of its own: a publish does not find it, an archive leaves it.
        self::assertNotSame($task, $copy);
        self::assertSame(['kind' => 'daily', 'at' => '08:00', 'tz' => 'UTC', 'agentId' => self::AGENT], $copy->getTriggerConfig());
        self::assertFalse($copy->isEnabled());
        self::assertSame([$task], $service->listAgentTriggers(self::OWNER, self::PROMPT));
    }

    public function testACopyWithoutAnAgentBehindItsPromptHasNeitherKey(): void
    {
        $service = $this->service();
        $task = $this->publishedTask($service);
        (new \ReflectionProperty(SavedTask::class, 'id'))->setValue($task, 31);
        $taker = $this->createStub(User::class);
        $taker->method('getId')->willReturn(self::OWNER);

        $config = $service->copyForOwner($task, $taker)->task->getTriggerConfig() ?? [];

        self::assertArrayNotHasKey('agentId', $config);
        self::assertArrayNotHasKey('agentTrigger', $config);
    }

    public function testBindingAndReleasingAWatchKeepsTheAgentOfTheTask(): void
    {
        $service = $this->service();
        $task = $this->publishedTask($service);
        (new \ReflectionProperty(SavedTask::class, 'id'))->setValue($task, 31);
        // The owner set the agent's task to "off", then lets a watched folder start it.
        $service->update($task, ['triggerType' => 'manual', 'triggerConfig' => []]);
        $watchTasks = new WatchTasks($this->repository());

        $watchTasks->bind($task, 55);

        // The runs still belong to the agent. The task is no longer the agent's schedule.
        self::assertSame(SavedTask::TRIGGER_FILE_EVENT, $task->getTriggerType());
        self::assertSame(['watch_id' => 55, 'agentId' => self::AGENT], $task->getTriggerConfig());
        self::assertSame(self::AGENT, SavedTaskAgentPin::startOptions($task, $this->prompt())['agentId'] ?? null);

        $watchTasks->release($this->watch(55, 31));

        self::assertSame(SavedTask::TRIGGER_MANUAL, $task->getTriggerType());
        self::assertSame(['agentId' => self::AGENT], $task->getTriggerConfig());
    }

    public function testReleasingAWatchDoesNotMakeItsTaskTheScheduleOfTheAgentAgain(): void
    {
        $service = $this->service();
        $task = $this->publishedTask($service);
        (new \ReflectionProperty(SavedTask::class, 'id'))->setValue($task, 31);
        // A task that a watch holds and that still carries the key of the schedule.
        $task->setTrigger(SavedTask::TRIGGER_FILE_EVENT, ['watch_id' => 55, 'agentId' => self::AGENT, 'agentTrigger' => self::KEY]);
        $watchTasks = new WatchTasks($this->repository());

        $watchTasks->release($this->watch(55, 31));

        self::assertSame(SavedTask::TRIGGER_MANUAL, $task->getTriggerType());
        self::assertSame(['agentId' => self::AGENT], $task->getTriggerConfig());
    }

    public function testArchivingTheAgentTurnsOffTheTaskAWatchTookOver(): void
    {
        $service = $this->service();
        $materializer = $this->materializer($service);
        $materializer->sync($this->agent(cron: '0 7 * * *'));
        $task = $this->stored[0];
        (new \ReflectionProperty(SavedTask::class, 'id'))->setValue($task, 31);
        $service->update($task, ['triggerType' => 'manual', 'triggerConfig' => []]);
        (new WatchTasks($this->repository()))->bind($task, 55);
        self::assertTrue($task->isEnabled());
        // On the same prompt: a task of the owner that names no agent, and one that names another.
        $own = new SavedTask(self::OWNER, self::PROMPT, 'My own');
        $own->setEnabled(true);
        $other = new SavedTask(self::OWNER, self::PROMPT, 'Of another agent');
        $other->setEnabled(true);
        $other->setTrigger(SavedTask::TRIGGER_MANUAL, ['agentId' => self::AGENT + 1]);
        array_push($this->stored, $own, $other);

        $materializer->disable($this->agent(cron: '0 7 * * *'));

        self::assertFalse($task->isEnabled(), 'A watched folder still starts a task of an archived agent.');
        self::assertTrue($own->isEnabled());
        self::assertTrue($other->isEnabled());
    }

    public function testAPublishLeavesTheTaskOfAWatchAloneAndWritesTheScheduleAnew(): void
    {
        $service = $this->service();
        $materializer = $this->materializer($service);
        $materializer->sync($this->agent(cron: '0 7 * * *'));
        $task = $this->stored[0];
        (new \ReflectionProperty(SavedTask::class, 'id'))->setValue($task, 31);
        $service->update($task, ['triggerType' => 'manual', 'triggerConfig' => []]);
        $watchTasks = new WatchTasks($this->repository());
        $watchTasks->bind($task, 55);

        $materializer->sync($this->agent(cron: '30 6 * * *'));

        // The watch still has its task: a publish that took it back would stop the watch.
        self::assertSame(SavedTask::TRIGGER_FILE_EVENT, $task->getTriggerType());
        self::assertSame(['watch_id' => 55, 'agentId' => self::AGENT], $task->getTriggerConfig());
        self::assertNull($watchTasks->lostReason($this->watch(55, 31)));
        // The schedule of the agent got a task of its own.
        self::assertCount(2, $this->stored);
        $schedule = $this->stored[1];
        self::assertSame(SavedTask::TRIGGER_SCHEDULE, $schedule->getTriggerType());
        self::assertSame('30 6 * * *', $schedule->getTriggerConfig()['expression'] ?? null);
        self::assertSame(self::KEY, $schedule->getTriggerConfig()['agentTrigger'] ?? null);
        self::assertTrue($schedule->isEnabled());
    }

    /**
     * Two states in which SavedTaskService::update() refuses every change.
     *
     * @return iterable<string, array{\Closure(SavedTask): void}>
     */
    public static function tasksThatCanNoLongerBeSaved(): iterable
    {
        yield 'a step that sends, and "runs on its own" no longer confirmed' => [static function (SavedTask $task): void {
            $task->setAllowUnattended(false);
            $task->setGraph(['trigger' => ['type' => SavedTask::TRIGGER_SCHEDULE], 'nodes' => [['id' => 'n1', 'capability' => 'outbound_webhook', 'params' => []]]]);
        }];
        yield 'a schedule that cannot be read' => [static function (SavedTask $task): void {
            $task->setTrigger(SavedTask::TRIGGER_SCHEDULE, ['kind' => 'cron', 'expression' => 'not a schedule', 'tz' => 'UTC'] + ($task->getTriggerConfig() ?? []));
        }];
    }

    /**
     * @param \Closure(SavedTask): void $break
     */
    #[DataProvider('tasksThatCanNoLongerBeSaved')]
    public function testArchivingTurnsOffEveryTaskAlsoOneThatCanNoLongerBeSaved(\Closure $break): void
    {
        $service = $this->service();
        $materializer = $this->materializer($service);
        $materializer->sync($this->agent(cron: '0 7 * * *'));
        $broken = $this->stored[0];
        $break($broken);
        $later = $service->upsertAgentTrigger(self::OWNER, self::PROMPT, 'Evening', 'daily-briefing:evening', [
            'enabled' => true,
            'allowUnattended' => true,
            'triggerType' => SavedTask::TRIGGER_SCHEDULE,
            'triggerConfig' => ['kind' => 'cron', 'expression' => '0 19 * * *', 'tz' => 'UTC', 'agentId' => self::AGENT],
        ]);
        try {
            $service->update($broken, ['enabled' => true]);
            self::fail('The task is not in a state that update() refuses.');
        } catch (\InvalidArgumentException) {
        }

        $materializer->disable($this->agent(cron: '0 7 * * *'));

        self::assertFalse($broken->isEnabled(), 'A task of an archived agent stayed on.');
        self::assertFalse($later->isEnabled(), 'The task after it stayed on.');
    }

    /**
     * What the switch on the task card sends. The task goes off, and a later
     * change that leaves it off is not refused either (#4131).
     *
     * @param \Closure(SavedTask): void $break
     */
    #[DataProvider('tasksThatCanNoLongerBeSaved')]
    public function testTheSwitchTurnsOffATaskThatCanNoLongerBeSaved(\Closure $break): void
    {
        $service = $this->service();
        $this->materializer($service)->sync($this->agent(cron: '0 7 * * *'));
        $broken = $this->stored[0];
        $break($broken);

        $service->update($broken, ['enabled' => false]);

        self::assertFalse($broken->isEnabled());
        $service->update($broken, ['name' => 'Morning briefing, stopped']);
        self::assertSame('Morning briefing, stopped', $broken->getName());

        $this->expectException(\InvalidArgumentException::class);
        $service->update($broken, ['enabled' => true]);
    }

    /**
     * @param \Closure(SavedTask): void $break
     */
    #[DataProvider('tasksThatCanNoLongerBeSaved')]
    public function testAScheduleTheAgentNoLongerHasTurnsOffATaskThatCanNoLongerBeSaved(\Closure $break): void
    {
        $service = $this->service();
        $materializer = $this->materializer($service);
        $materializer->sync($this->agent(cron: '0 7 * * *'));
        $broken = $this->stored[0];
        $break($broken);

        $materializer->sync($this->agent(cron: null));

        self::assertFalse($broken->isEnabled());
    }

    public function testKeepLinkLeavesAConfigWithoutALinkAlone(): void
    {
        $task = new SavedTask(self::OWNER, self::PROMPT, 'Plain');

        self::assertNull(SavedTaskAgentPin::keepLink($task, null));
        self::assertSame(['kind' => 'daily'], SavedTaskAgentPin::keepLink($task, ['kind' => 'daily']));

        $task->setTrigger(SavedTask::TRIGGER_SCHEDULE, ['kind' => 'cron', 'agentId' => self::AGENT]);

        // A task an agent's copy pinned carries the agent only, and keeps that.
        self::assertSame(['agentId' => self::AGENT], SavedTaskAgentPin::keepLink($task, null));
        self::assertSame(['kind' => 'daily', 'agentId' => self::AGENT], SavedTaskAgentPin::keepLink($task, ['kind' => 'daily']));
    }

    /** The task a publish makes for the daily schedule of the agent. */
    private function publishedTask(SavedTaskService $service): SavedTask
    {
        return $service->upsertAgentTrigger(self::OWNER, self::PROMPT, 'Weekday morning briefing', self::KEY, [
            'enabled' => true,
            'allowUnattended' => true,
            'delivery' => 'chat',
            'triggerType' => SavedTask::TRIGGER_SCHEDULE,
            'triggerConfig' => ['kind' => 'cron', 'expression' => '0 7 * * *', 'tz' => 'Europe/Berlin', 'agentId' => self::AGENT],
        ]);
    }

    private function agent(?string $cron): Agent
    {
        $draft = AgentDefinition::defaults()->toArray();
        $draft['triggers'] = [
            'events' => [],
            'schedules' => null === $cron ? [] : [[
                'id' => 'morning',
                'name' => 'Weekday morning briefing',
                'cron' => $cron,
                'tz' => 'Europe/Berlin',
                'instruction' => 'Prepare the briefing of the day.',
                'allowUnattended' => true,
                'enabled' => true,
            ]],
        ];
        $agent = new Agent(self::OWNER, self::PROMPT, 'daily-briefing', 'Daily briefing', $draft);
        (new \ReflectionProperty(Agent::class, 'id'))->setValue($agent, self::AGENT);

        return $agent;
    }

    private function watch(int $id, int $taskId): CloudWatch
    {
        $watch = $this->createStub(CloudWatch::class);
        $watch->method('getId')->willReturn($id);
        $watch->method('getTaskId')->willReturn($taskId);
        $watch->method('getOwnerId')->willReturn(self::OWNER);
        $watch->method('getPreset')->willReturn(CloudWatch::PRESET_TASK);

        return $watch;
    }

    private function prompt(): Prompt
    {
        $prompt = new Prompt();
        (new \ReflectionProperty(Prompt::class, 'id'))->setValue($prompt, self::PROMPT);
        $prompt->setOwnerId(self::OWNER);
        $prompt->setTopic('agent:daily-briefing');
        $prompt->setShortDescription('Daily briefing');
        $prompt->setPrompt('Prepare the briefing of the day.');

        return $prompt;
    }

    private function repository(): SavedTaskRepository
    {
        $tasks = $this->createStub(SavedTaskRepository::class);
        $tasks->method('save')->willReturnCallback(function (SavedTask $task): void {
            if (!in_array($task, $this->stored, true)) {
                $this->stored[] = $task;
            }
        });
        $tasks->method('findAllByPromptAndOwner')->willReturnCallback(fn (int $promptId, int $ownerId): array => array_values(array_filter(
            $this->stored,
            static fn (SavedTask $task): bool => $task->getPromptId() === $promptId && $task->getOwnerId() === $ownerId,
        )));
        $tasks->method('findByIdAndOwner')->willReturnCallback(function (int $id, int $ownerId): ?SavedTask {
            foreach ($this->stored as $task) {
                if ($task->getId() === $id && $task->getOwnerId() === $ownerId) {
                    return $task;
                }
            }

            return null;
        });

        return $tasks;
    }

    private function service(?AgentRepository $agents = null): SavedTaskService
    {
        $prompts = $this->createStub(PromptRepository::class);
        $prompts->method('find')->willReturn($this->prompt());
        $on = $this->createStub(ConfigRepository::class);
        $on->method('getValue')->willReturn('1');
        $gate = $this->createStub(AccessGate::class);
        $gate->method('decide')->willReturn(true);

        return new SavedTaskService(
            $this->repository(),
            $this->createStub(SavedTaskRunRepository::class),
            $prompts,
            $this->createStub(SavedTaskGraphValidator::class),
            new ScheduleParser(),
            $gate,
            $this->createStub(SavedTaskGraphCapture::class),
            workflowsConfig: new WorkflowsConfig($on),
            agents: $agents,
        );
    }

    private function materializer(SavedTaskService $service): AgentTriggerMaterializer
    {
        $savedTasksOn = $this->createStub(SavedTaskConfig::class);
        $savedTasksOn->method('isEnabled')->willReturn(true);

        return new AgentTriggerMaterializer(
            new AgentDefinitionValidator(),
            $this->createStub(AgentVersionRepository::class),
            $service,
            $savedTasksOn,
            $this->createStub(WidgetRepository::class),
            $this->createStub(InboundEmailHandlerRepository::class),
            new WhatsAppAgentBinding($this->createStub(ConfigRepository::class)),
            $this->createStub(EntityManagerInterface::class),
            new NullLogger(),
        );
    }
}
