<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Agent;

use App\Entity\Agent;
use App\Entity\AgentVersion;
use App\Entity\SavedTask;
use App\Repository\AgentVersionRepository;
use App\Repository\ConfigRepository;
use App\Repository\InboundEmailHandlerRepository;
use App\Repository\WidgetRepository;
use App\Service\Agent\AgentService;
use App\Service\Agent\AgentTaskStarts;
use App\Service\Agent\AgentTriggerMaterializer;
use App\Service\Agent\AgentTriggerTasks;
use App\Service\Agent\Definition\AgentDefinition;
use App\Service\Agent\Definition\AgentDefinitionValidator;
use App\Service\SavedTask\SavedTaskConfig;
use App\Service\SavedTask\SavedTaskService;
use App\Service\WhatsApp\WhatsAppAgentBinding;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class AgentTaskStartsTest extends TestCase
{
    private const OWNER = 4;
    private const WEEKLY = ['id' => 's1', 'name' => 'Weekly report', 'cron' => '0 8 * * 1', 'tz' => 'UTC', 'instruction' => 'Report'];
    private const MAIL = ['id' => 'm1', 'kind' => 'mail', 'mailbox' => '4:7', 'rule' => ['from' => ['@example.com']]];

    /** @var array<string, bool> whether the task of a trigger is on; a trigger without a task is not listed */
    private array $tasks = [];
    private bool $allowed = true;

    public function testAPublishNamesTheTasksThatDoNotRunNow(): void
    {
        $this->tasks = ['s1' => false, 'm1' => false, 's2' => true];
        $evening = ['id' => 's2', 'name' => 'Evening news'] + self::WEEKLY;
        $agent = $this->agent([self::MAIL], [self::WEEKLY, $evening], [self::MAIL], [['cron' => '0 9 * * 1'] + self::WEEKLY, $evening]);

        self::assertSame(['Weekly report', 'Mail · 4:7'], $this->starts($agent)->onPublish($agent));
        self::assertSame([], $this->starts($agent)->onRestore($agent), 'it is not archived');

        $this->allowed = false;
        self::assertSame([], $this->starts($agent)->onPublish($agent), 'the owner may not use saved tasks');
    }

    public function testATriggerThatIsOffInTheDraftOrNoTaskCarriesOutStartsNothing(): void
    {
        $this->tasks = ['s1' => false, 'm1' => false];
        $department = ['id' => 'm1', 'kind' => 'mail', 'mailbox' => '4:7', 'department' => 'Sales'];
        $agent = $this->agent([self::MAIL], [self::WEEKLY], [$department], [['enabled' => false] + self::WEEKLY]);

        self::assertSame([], $this->starts($agent)->onPublish($agent));
    }

    /** Its owner deleted the task; a trigger new in the draft has none yet. */
    public function testATaskThatWasDeletedComesBackAndANewOneIsNoReturn(): void
    {
        $new = ['id' => 's2', 'name' => 'Evening news'] + self::WEEKLY;
        $agent = $this->agent([], [self::WEEKLY], [], [self::WEEKLY, $new]);

        self::assertSame(['Weekly report'], $this->starts($agent)->onPublish($agent));
    }

    public function testTheFirstPublishStartsNothingAgain(): void
    {
        $agent = $this->agent([], [], [], [self::WEEKLY]);
        (new \ReflectionProperty(Agent::class, 'publishedVersionId'))->setValue($agent, null);

        self::assertSame([], $this->starts($agent)->onPublish($agent));
        self::assertSame([], $this->starts($agent)->live($agent));
    }

    /** It goes by the published version, not by the draft. */
    public function testARestoreNamesWhatThePublishedVersionHasOn(): void
    {
        $this->tasks = ['s1' => false, 'm1' => false];
        $agent = $this->agent([self::MAIL], [['enabled' => false] + self::WEEKLY], [], [self::WEEKLY]);
        $agent->setStatus(Agent::STATUS_ARCHIVED);

        self::assertSame(['Mail · 4:7'], $this->starts($agent)->onRestore($agent));
        self::assertSame(['m1' => 'Mail · 4:7'], $this->starts($agent)->live($agent));
    }

    /** Also when its schedule was removed on the page of the agent before the task was deleted. */
    public function testARestoreLeavesADeletedTaskDeleted(): void
    {
        $agent = $this->agent([self::MAIL], [self::WEEKLY], [], []);
        $agent->setStatus(Agent::STATUS_ARCHIVED);

        self::assertSame([], $this->starts($agent)->onRestore($agent));
    }

    private AgentVersion $published;

    private function starts(Agent $agent): AgentTaskStarts
    {
        $validator = new AgentDefinitionValidator();
        $versions = $this->createStub(AgentVersionRepository::class);
        $versions->method('find')->willReturn($this->published);
        $versions->method('findLatest')->willReturn($this->published);
        $config = $this->createStub(SavedTaskConfig::class);
        $config->method('isEnabled')->willReturnCallback(fn (int $user): bool => self::OWNER === $user && $this->allowed);
        $savedTasks = $this->createStub(SavedTaskService::class);
        $savedTasks->method('findAgentTrigger')->willReturnCallback(function (int $owner, int $prompt, string $key) use ($agent): ?SavedTask {
            $id = substr($key, \strlen($agent->getSlug()) + 1);
            $name = ['s1' => 'Weekly report', 's2' => 'Evening news', 'm1' => 'Mail · 4:7'][$id];

            return isset($this->tasks[$id]) ? (new SavedTask($owner, $prompt, $name))->setEnabled($this->tasks[$id]) : null;
        });
        $savedTasks->method('listAgentTriggers')->willReturnCallback(fn (int $owner, int $prompt): array => array_map(
            static fn (string $id): SavedTask => (new SavedTask($owner, $prompt, $id))->setTrigger(SavedTask::TRIGGER_SCHEDULE, ['agentTrigger' => $agent->getSlug().':'.$id]),
            array_keys($this->tasks),
        ));
        $tasks = new AgentTriggerTasks($savedTasks, $config);
        $em = $this->createStub(EntityManagerInterface::class);

        return new AgentTaskStarts(
            $validator,
            new AgentTriggerMaterializer(
                $validator,
                $versions,
                $savedTasks,
                $config,
                $this->createStub(WidgetRepository::class),
                $this->createStub(InboundEmailHandlerRepository::class),
                new WhatsAppAgentBinding($this->createStub(ConfigRepository::class)),
                $em,
                new NullLogger(),
                $tasks,
            ),
            $tasks,
            $config,
        );
    }

    /**
     * @param list<array<string, mixed>> $events         of the published version
     * @param list<array<string, mixed>> $schedules      of the published version
     * @param list<array<string, mixed>> $draftEvents
     * @param list<array<string, mixed>> $draftSchedules
     */
    private function agent(array $events, array $schedules, array $draftEvents, array $draftSchedules): Agent
    {
        $definition = static fn (array $e, array $s): array => (new AgentDefinitionValidator())
            ->validate(['triggers' => ['events' => $e, 'schedules' => $s]] + AgentDefinition::defaults()->toArray())
            ->toArray();
        $this->published = new AgentVersion(5, 1, $definition($events, $schedules), AgentService::DEFAULT_INSTRUCTION, self::OWNER, null);
        $agent = new Agent(self::OWNER, 20, 'news', 'News', $definition($draftEvents, $draftSchedules));
        (new \ReflectionProperty(Agent::class, 'id'))->setValue($agent, 5);
        $agent->setPublishedVersionId(33);

        return $agent;
    }
}
