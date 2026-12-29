<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Agent;

use App\Entity\Agent;
use App\Service\Agent\AgentCardSummary;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AgentCardSummaryTest extends TestCase
{
    private AgentCardSummary $summary;

    protected function setUp(): void
    {
        $this->summary = new AgentCardSummary();
    }

    public function testDraftSaysItIsNotActiveYet(): void
    {
        $result = $this->summary->describe(Agent::STATUS_DRAFT, [
            'triggers' => [
                'schedules' => [[
                    'id' => 'daily',
                    'enabled' => true,
                    'every' => ['unit' => 'day', 'at' => '07:00'],
                    'tz' => 'Europe/Berlin',
                    'delivery' => 'email',
                    'instruction' => 'Read the mailbox',
                ]],
            ],
        ]);

        self::assertSame(AgentCardSummary::KEY_DRAFT, $result['key']);
        self::assertSame([], $result['params']);
    }

    #[DataProvider('stoppedStates')]
    public function testAStoppedAgentNamesNoTimeEvenWithALiveSchedule(string $status, string $key): void
    {
        $result = $this->summary->describe($status, [
            'triggers' => [
                'schedules' => [[
                    'id' => 'briefing',
                    'enabled' => true,
                    'every' => ['unit' => 'weekday', 'at' => '07:30'],
                    'tz' => 'Europe/Berlin',
                ]],
            ],
        ]);

        self::assertSame(['key' => $key, 'params' => []], $result);
    }

    /** @return iterable<string, array{string, string}> */
    public static function stoppedStates(): iterable
    {
        yield 'paused' => [Agent::STATUS_PAUSED, AgentCardSummary::KEY_PAUSED];
        yield 'archived' => [Agent::STATUS_ARCHIVED, AgentCardSummary::KEY_ARCHIVED];
    }

    public function testPublishedChatAgentReadsItsKnowledge(): void
    {
        $result = $this->summary->describe(Agent::STATUS_PUBLISHED, [
            'knowledge' => ['ownFolder' => true, 'folders' => [], 'fileIds' => []],
            'triggers' => ['events' => [], 'schedules' => []],
        ]);

        self::assertSame(AgentCardSummary::KEY_SENTENCE, $result['key']);
        self::assertSame('chat', $result['params']['when']);
        self::assertSame('knowledge', $result['params']['reads']);
        self::assertSame('reply', $result['params']['saves']);
    }

    public function testDailyMailScheduleDeliversByEmail(): void
    {
        $result = $this->summary->describe(Agent::STATUS_PUBLISHED, [
            'knowledge' => ['ownFolder' => false],
            'triggers' => [
                'events' => [],
                'schedules' => [[
                    'id' => 'brief',
                    'enabled' => true,
                    'every' => ['unit' => 'day', 'at' => '07:00'],
                    'tz' => 'Europe/Berlin',
                    'delivery' => 'email',
                    'instruction' => 'Summarise the mailbox',
                ]],
            ],
        ]);

        self::assertSame('daily', $result['params']['when']);
        self::assertSame('07:00', $result['params']['at']);
        self::assertSame('Europe/Berlin', $result['params']['tz']);
        self::assertSame('mailbox', $result['params']['reads']);
        self::assertSame('email', $result['params']['saves']);
    }

    public function testTwoLiveTriggersSaySeveral(): void
    {
        $result = $this->summary->describe(Agent::STATUS_PUBLISHED, [
            'triggers' => [
                'events' => [[
                    'id' => 'inbox',
                    'kind' => 'mail',
                    'enabled' => true,
                    'rule' => ['from' => [], 'contains' => [], 'match' => 'any'],
                ]],
                'schedules' => [[
                    'id' => 'daily',
                    'enabled' => true,
                    'every' => ['unit' => 'weekday', 'at' => '08:00'],
                    'tz' => 'UTC',
                    'delivery' => 'chat',
                    'instruction' => 'Write the briefing',
                ]],
            ],
        ]);

        self::assertSame('several', $result['params']['when']);
        self::assertSame('mailbox', $result['params']['reads']);
    }
}
