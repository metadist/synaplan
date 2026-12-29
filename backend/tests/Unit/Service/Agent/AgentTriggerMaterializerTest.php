<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Agent;

use App\Entity\Agent;
use App\Entity\SavedTask;
use App\Entity\Widget;
use App\Repository\AgentVersionRepository;
use App\Repository\ConfigRepository;
use App\Repository\InboundEmailHandlerRepository;
use App\Repository\WidgetRepository;
use App\Service\Agent\AgentTriggerMaterializer;
use App\Service\Agent\Definition\AgentDefinition;
use App\Service\Agent\Definition\AgentDefinitionValidator;
use App\Service\SavedTask\SavedTaskConfig;
use App\Service\SavedTask\SavedTaskService;
use App\Service\WhatsApp\WhatsAppAgentBinding;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Channel bindings converge from both sides: a widget attached on the widget
 * page and one attached in the builder must end in the same state, and a
 * publish must never touch bindings the definition does not mention.
 */
final class AgentTriggerMaterializerTest extends TestCase
{
    private const OWNER = 4;
    private const AGENT = 7;
    private const OTHER_AGENT = 9;

    private WidgetRepository&MockObject $widgets;
    private ConfigRepository&MockObject $config;
    private SavedTaskService&MockObject $savedTasks;
    private LoggerInterface&MockObject $logger;
    private AgentTriggerMaterializer $materializer;
    private bool $savedTasksOn = false;

    protected function setUp(): void
    {
        $this->widgets = $this->createMock(WidgetRepository::class);
        $this->config = $this->createMock(ConfigRepository::class);
        $this->savedTasks = $this->createMock(SavedTaskService::class);
        $this->savedTasks->method('listAgentTriggers')->willReturn([]);
        $this->logger = $this->createMock(LoggerInterface::class);
        $savedTaskConfig = $this->createMock(SavedTaskConfig::class);
        $savedTaskConfig->method('isEnabled')->willReturnCallback(fn (): bool => $this->savedTasksOn);

        $this->materializer = new AgentTriggerMaterializer(
            new AgentDefinitionValidator(),
            $this->createMock(AgentVersionRepository::class),
            $this->savedTasks,
            $savedTaskConfig,
            $this->widgets,
            $this->createMock(InboundEmailHandlerRepository::class),
            new WhatsAppAgentBinding($this->config),
            $this->createMock(EntityManagerInterface::class),
            $this->logger,
        );
    }

    public function testEnabledWidgetEventBindsTheWidget(): void
    {
        $widget = $this->widget('abc', null);
        $this->widgets->method('findByWidgetId')->willReturnMap([['abc', $widget]]);
        $this->widgets->expects(self::once())->method('save')->with($widget, true);

        $this->materializer->sync($this->agent([
            ['id' => 'w1', 'kind' => 'widget', 'widget' => self::OWNER.':abc'],
        ]));

        self::assertSame(self::AGENT, $widget->getAgentId());
    }

    public function testARestoreNamesTheTasksItStarts(): void
    {
        $agent = $this->agent(
            [
                ['id' => 'm1', 'kind' => 'mail', 'mailbox' => '4:7', 'rule' => ['from' => ['@example.com']]],
                ['id' => 'm2', 'kind' => 'mail', 'mailbox' => '4:8', 'department' => 'Sales'],
                ['id' => 'w1', 'kind' => 'widget', 'widget' => self::OWNER.':abc'],
            ],
            [
                ['id' => 's1', 'name' => 'Weekly report', 'cron' => '0 8 * * 1', 'tz' => 'UTC', 'instruction' => 'Report'],
                ['id' => 's2', 'name' => 'Switched off', 'cron' => '0 9 * * 1', 'tz' => 'UTC', 'instruction' => 'Report', 'enabled' => false],
            ],
        );
        self::assertSame([], $this->materializer->startsOnRestore($agent->setStatus(Agent::STATUS_ARCHIVED)), 'saved tasks are off for the owner');

        $this->savedTasksOn = true;
        self::assertSame(
            [['kind' => 'schedule', 'name' => 'Weekly report'], ['kind' => 'mail', 'name' => '4:7']],
            $this->materializer->startsOnRestore($agent),
        );
        $started = [];
        $this->savedTasks->method('upsertAgentTrigger')->willReturnCallback(function (int $owner, int $prompt, string $name) use (&$started): SavedTask {
            $started[] = $name;

            return new SavedTask($owner, $prompt, $name);
        });
        $this->materializer->restore($agent);
        self::assertSame(['Weekly report', 'Mail · 4:7'], $started, 'the restore starts what was named');

        self::assertSame([], $this->materializer->startsOnRestore($agent->setStatus(Agent::STATUS_PUBLISHED)));
    }

    public function testAlreadyBoundWidgetIsNotRewritten(): void
    {
        $widget = $this->widget('abc', self::AGENT);
        $this->widgets->method('findByWidgetId')->willReturn($widget);
        $this->widgets->expects(self::never())->method('save');

        $this->materializer->sync($this->agent([
            ['id' => 'w1', 'kind' => 'widget', 'widget' => self::OWNER.':abc'],
        ]));
    }

    public function testDisabledWidgetEventUnbindsOnlyThisAgent(): void
    {
        $mine = $this->widget('mine', self::AGENT);
        $theirs = $this->widget('theirs', self::OTHER_AGENT);
        $this->widgets->method('findByWidgetId')->willReturnMap([
            ['mine', $mine],
            ['theirs', $theirs],
        ]);
        $this->widgets->expects(self::once())->method('save')->with($mine, true);

        $this->materializer->sync($this->agent([
            ['id' => 'w1', 'kind' => 'widget', 'widget' => self::OWNER.':mine', 'enabled' => false],
            ['id' => 'w2', 'kind' => 'widget', 'widget' => self::OWNER.':theirs', 'enabled' => false],
        ]));

        self::assertNull($mine->getAgentId());
        self::assertSame(self::OTHER_AGENT, $theirs->getAgentId());
    }

    public function testPublishWithoutWidgetEventsLeavesChannelSideBindingsAlone(): void
    {
        // A widget bound on the widget page is not part of the definition —
        // the old "unbind everything not listed" sweep must not run.
        $this->widgets->expects(self::never())->method('findBy');
        $this->widgets->expects(self::never())->method('save');

        $this->materializer->sync($this->agent([]));
    }

    public function testForeignWidgetIsIgnored(): void
    {
        $foreign = $this->widget('abc', null, ownerId: 99);
        $this->widgets->method('findByWidgetId')->willReturn($foreign);
        $this->widgets->expects(self::never())->method('save');

        $this->materializer->sync($this->agent([
            ['id' => 'w1', 'kind' => 'widget', 'widget' => self::OWNER.':abc'],
        ]));

        self::assertNull($foreign->getAgentId());
    }

    /**
     * Archiving left the channels alone, and their owner may have given one
     * to another agent since. A restore does not take it back.
     */
    public function testARestoreLeavesTheChannelsWithWhoeverHoldsThemNow(): void
    {
        $widget = $this->widget('abc', self::OTHER_AGENT);
        $this->widgets->method('findByWidgetId')->willReturn($widget);
        $this->widgets->expects(self::never())->method('save');
        $this->whatsAppBoundTo(self::OTHER_AGENT);
        $this->config->expects(self::never())->method('setValue');

        $this->materializer->restore($this->agent([
            ['id' => 'w1', 'kind' => 'widget', 'widget' => self::OWNER.':abc'],
            ['id' => 'wa', 'kind' => 'whatsapp'],
        ]));

        self::assertSame(self::OTHER_AGENT, $widget->getAgentId());
    }

    public function testEnabledWhatsAppEventClaimsTheBinding(): void
    {
        $this->whatsAppBoundTo(null);
        $this->config->expects(self::once())->method('setValue')->with(self::OWNER, 'WHATSAPP', 'AGENTID', (string) self::AGENT);

        $this->materializer->sync($this->agent([
            ['id' => 'wa', 'kind' => 'whatsapp'],
        ]));
    }

    public function testDisabledWhatsAppEventReleasesOnlyOwnBinding(): void
    {
        $this->whatsAppBoundTo(self::AGENT);
        $this->config->expects(self::once())->method('setValue')->with(self::OWNER, 'WHATSAPP', 'AGENTID', '');

        $this->materializer->sync($this->agent([
            ['id' => 'wa', 'kind' => 'whatsapp', 'enabled' => false],
        ]));
    }

    public function testDisabledWhatsAppEventDoesNotReleaseAnotherAgentsBinding(): void
    {
        $this->whatsAppBoundTo(self::OTHER_AGENT);
        $this->config->expects(self::never())->method('setValue');

        $this->materializer->sync($this->agent([
            ['id' => 'wa', 'kind' => 'whatsapp', 'enabled' => false],
        ]));
    }

    public function testNoWhatsAppEventLeavesChannelSideBindingAlone(): void
    {
        $this->whatsAppBoundTo(self::OTHER_AGENT);
        $this->config->expects(self::never())->method('setValue');

        $this->materializer->sync($this->agent([
            ['id' => 'w1', 'kind' => 'widget', 'widget' => self::OWNER.':abc'],
        ]));
    }

    public function testOneFailingTriggerIsLoggedAndTheRestStillRuns(): void
    {
        $this->widgets->method('findByWidgetId')->willThrowException(new \RuntimeException('db gone'));
        $this->logger->expects(self::once())->method('error')->with(
            'Agent trigger materialization failed',
            self::callback(static fn (array $ctx): bool => 'widget' === $ctx['trigger'] && 'db gone' === $ctx['error']),
        );
        $this->whatsAppBoundTo(null);
        $this->config->expects(self::once())->method('setValue')->with(self::OWNER, 'WHATSAPP', 'AGENTID', (string) self::AGENT);

        $this->materializer->sync($this->agent([
            ['id' => 'w1', 'kind' => 'widget', 'widget' => self::OWNER.':abc'],
            ['id' => 'wa', 'kind' => 'whatsapp'],
        ]));
    }

    public function testMailboxScheduleMaterializesWithEmailSearchNode(): void
    {
        $savedTaskConfig = $this->createMock(SavedTaskConfig::class);
        $savedTaskConfig->method('isEnabled')->willReturn(true);
        $materializer = new AgentTriggerMaterializer(
            new AgentDefinitionValidator(),
            $this->createMock(AgentVersionRepository::class),
            $this->savedTasks,
            $savedTaskConfig,
            $this->widgets,
            $this->createMock(InboundEmailHandlerRepository::class),
            new WhatsAppAgentBinding($this->config),
            $this->createMock(EntityManagerInterface::class),
            $this->logger,
        );

        $this->savedTasks->expects(self::once())->method('upsertAgentTrigger')->with(
            self::OWNER,
            20,
            'Weekday morning briefing',
            'daily-briefing:morning',
            self::callback(static function (array $data): bool {
                $nodes = $data['graph']['nodes'] ?? [];

                return 2 === count($nodes)
                    && 'email_search' === ($nodes[0]['capability'] ?? null)
                    && 'chat' === ($nodes[1]['capability'] ?? null)
                    && ['n1'] === ($nodes[1]['depends_on'] ?? []);
            }),
        );

        $draft = AgentDefinition::defaults()->toArray();
        $draft['triggers'] = [
            'events' => [],
            'schedules' => [[
                'id' => 'morning',
                'name' => 'Weekday morning briefing',
                'cron' => '30 7 * * 1-5',
                'tz' => 'Europe/Berlin',
                'instruction' => 'Prepare today\'s briefing from the mailbox.',
                'allowUnattended' => true,
                'enabled' => true,
            ]],
        ];
        $agent = new Agent(self::OWNER, 20, 'daily-briefing', 'Daily briefing', $draft);
        (new \ReflectionProperty(Agent::class, 'id'))->setValue($agent, self::AGENT);

        $materializer->sync($agent);
    }

    /**
     * @param list<array<string, mixed>> $events
     * @param list<array<string, mixed>> $schedules
     */
    private function agent(array $events, array $schedules = []): Agent
    {
        $draft = AgentDefinition::defaults()->toArray();
        $draft['triggers'] = ['events' => $events, 'schedules' => $schedules];
        $agent = new Agent(self::OWNER, 20, 'contract-review', 'Contract review', $draft);
        (new \ReflectionProperty(Agent::class, 'id'))->setValue($agent, self::AGENT);

        return $agent;
    }

    private function whatsAppBoundTo(?int $agentId): void
    {
        $this->config->method('getValue')->willReturnCallback(
            static function (int $ownerId, string $group, string $setting) use ($agentId): ?string {
                self::assertSame([self::OWNER, 'WHATSAPP', 'AGENTID'], [$ownerId, $group, $setting]);

                return null === $agentId ? null : (string) $agentId;
            }
        );
    }

    private function widget(string $widgetId, ?int $agentId, int $ownerId = self::OWNER): Widget
    {
        $widget = new Widget();
        $widget->setOwnerId($ownerId);
        $widget->setWidgetId($widgetId);
        $widget->setAgentId($agentId);

        return $widget;
    }
}
