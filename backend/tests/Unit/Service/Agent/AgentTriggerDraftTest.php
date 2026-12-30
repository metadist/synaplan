<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Agent;

use App\Entity\Agent;
use App\Entity\SavedTask;
use App\Repository\AgentRepository;
use App\Service\Agent\AgentTriggerDraft;
use PHPUnit\Framework\TestCase;

final class AgentTriggerDraftTest extends TestCase
{
    private const DRAFT = [
        'behaviour' => ['greeting' => 'Hello'],
        'triggers' => [
            'events' => [['id' => 'inbox', 'kind' => 'mail', 'enabled' => true]],
            'schedules' => [
                ['id' => 'morning', 'delivery' => 'chat', 'enabled' => true],
                ['id' => 'evening', 'delivery' => 'chat', 'enabled' => true],
            ],
        ],
    ];

    public function testOnlyTheScheduleOfTheTaskIsTurnedOff(): void
    {
        $agent = $this->agent();
        $this->draft($agent, saves: 1)->turnOff($this->task('news:morning'));

        $expected = self::DRAFT;
        $expected['triggers']['schedules'][0]['enabled'] = false;
        self::assertSame($expected, $agent->getDraft());
    }

    public function testAMailRuleIsTurnedOffAndHasNoDelivery(): void
    {
        $agent = $this->agent();
        $draft = $this->draft($agent, saves: 1);

        $draft->deliver($this->task('news:inbox'), 'email');
        self::assertSame(self::DRAFT, $agent->getDraft());

        $draft->turnOff($this->task('news:inbox'));
        self::assertSame([false], array_column($agent->getDraft()['triggers']['events'], 'enabled'));
    }

    public function testATaskThatIsNotTheAgentsChangesNothing(): void
    {
        $agent = $this->agent();
        $draft = $this->draft($agent, saves: 0);

        foreach ([null, 'other:morning', 'news:removed'] as $key) {
            $draft->turnOff($this->task($key));
            $draft->deliver($this->task($key), 'email');
        }
        $draft->deliver($this->task('news:morning'), 'chat');

        self::assertSame(self::DRAFT, $agent->getDraft());
    }

    public function testATaskWithoutAnAgentIsLeftAlone(): void
    {
        $this->expectNotToPerformAssertions();
        (new AgentTriggerDraft($this->createStub(AgentRepository::class)))->turnOff($this->task('news:morning'));
    }

    private function draft(Agent $agent, int $saves): AgentTriggerDraft
    {
        $agents = $this->createMock(AgentRepository::class);
        $agents->method('findByPromptIdAndOwner')->willReturnCallback(
            static fn (int $promptId, int $ownerId): ?Agent => 20 === $promptId && 4 === $ownerId ? $agent : null,
        );
        $agents->expects(self::exactly($saves))->method('save')->with($agent);

        return new AgentTriggerDraft($agents);
    }

    private function agent(): Agent
    {
        return new Agent(4, 20, 'news', 'News', self::DRAFT);
    }

    private function task(?string $key): SavedTask
    {
        $task = new SavedTask(4, 20, 'Morning news');
        $task->setTrigger(SavedTask::TRIGGER_SCHEDULE, null === $key ? [] : ['kind' => 'cron', 'agentTrigger' => $key]);

        return $task;
    }
}
