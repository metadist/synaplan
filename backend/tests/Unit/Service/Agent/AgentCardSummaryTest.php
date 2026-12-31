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
        ], []);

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
        ], ['briefing' => 'on']);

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
        ], []);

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
        ], ['brief' => 'on']);

        self::assertSame('daily', $result['params']['when']);
        self::assertSame('07:00', $result['params']['at']);
        self::assertSame('Europe/Berlin', $result['params']['tz']);
        self::assertSame('mailbox', $result['params']['reads']);
        self::assertSame('email', $result['params']['saves']);
    }

    /**
     * @param array<string, mixed>  $schedule
     * @param array<string, string> $expected
     */
    #[DataProvider('times')]
    public function testTheCardSaysWhenAScheduleRuns(array $schedule, array $expected): void
    {
        $result = $this->summary->describe(Agent::STATUS_PUBLISHED, [
            'triggers' => ['events' => [], 'schedules' => [['id' => 'news', 'enabled' => true, 'tz' => 'Europe/Berlin'] + $schedule]],
        ], ['news' => 'on']);

        self::assertSame($expected, array_intersect_key($result['params'], ['when' => 0, 'day' => 0, 'at' => 0, 'minutes' => 0]));
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, string>}> */
    public static function times(): iterable
    {
        yield 'the cron line of a template, every day' => [['cron' => '0 7 * * *'], ['when' => 'daily', 'at' => '07:00']];
        yield 'on weekdays' => [['cron' => '30 7 * * 1-5'], ['when' => 'weekly', 'at' => '07:30']];
        yield 'on Sundays, written either way' => [['cron' => '5 18 * * 7'], ['when' => 'onDay', 'day' => 'sunday', 'at' => '18:05']];
        yield 'once a month' => [['cron' => '0 8 15 * *'], ['when' => 'monthly', 'day' => '15', 'at' => '08:00']];
        yield 'every hour' => [['cron' => '10 * * * *'], ['when' => 'interval', 'minutes' => '60']];
        yield 'the choice of the form, before it has a cron line' => [['every' => ['unit' => 'week', 'on' => 'friday', 'at' => '09:00']], ['when' => 'onDay', 'day' => 'friday', 'at' => '09:00']];
        yield 'the cron line wins over the choice' => [['cron' => '0 6 * * *', 'every' => ['unit' => 'week', 'on' => 'friday', 'at' => '09:00']], ['when' => 'daily', 'at' => '06:00']];
        yield 'a cron line the form has no words for' => [['cron' => '*/20 8-17 * * *'], ['when' => 'schedule']];
        yield 'on a day in one hour of every day' => [['cron' => '0 * 1 * *'], ['when' => 'schedule']];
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
        ], ['inbox' => 'on', 'daily' => 'on']);

        self::assertSame('several', $result['params']['when']);
        self::assertSame('mailbox', $result['params']['reads']);
    }

    /**
     * @param array<string, string> $taskStatus
     */
    #[DataProvider('taskStates')]
    public function testTheSavedTaskDecidesWhetherAScheduleRuns(bool $asked, array $taskStatus, string $when, ?string $task): void
    {
        $result = $this->summary->describe(Agent::STATUS_PUBLISHED, [
            'triggers' => ['events' => [], 'schedules' => [self::briefing($asked)]],
        ], $taskStatus);

        self::assertSame($when, $result['params']['when']);
        self::assertSame($task, $result['params']['task'] ?? null);
        self::assertSame('weekly' === $when ? 'email' : 'reply', $result['params']['saves']);
    }

    /** @return iterable<string, array{bool, array<string, string>, string, ?string}> */
    public static function taskStates(): iterable
    {
        yield 'task on' => [true, ['briefing' => 'on'], 'weekly', null];
        yield 'task off' => [true, ['briefing' => 'off'], 'chat', 'off'];
        yield 'task paused by the app' => [true, ['briefing' => 'paused_auto'], 'chat', 'paused_auto'];
        yield 'no task: deleted, or not published yet' => [true, ['another' => 'off'], 'chat', null];
        yield 'turned off on the agent itself' => [false, ['briefing' => 'off'], 'chat', null];
        yield 'turned off in a draft that is not published yet' => [false, ['briefing' => 'on'], 'weekly', null];
    }

    public function testAMailRuleWhoseTaskIsOffLeavesTheScheduleThatRuns(): void
    {
        $definition = ['triggers' => [
            'events' => [['id' => 'inbox', 'kind' => 'mail', 'enabled' => true, 'rule' => ['from' => []]]],
            'schedules' => [self::briefing(true)],
        ]];

        $one = $this->summary->describe(Agent::STATUS_PUBLISHED, $definition, ['inbox' => 'off', 'briefing' => 'on']);
        self::assertSame('weekly', $one['params']['when']);
        self::assertSame('knowledge', $one['params']['reads']);
        self::assertArrayNotHasKey('task', $one['params']);

        $none = $this->summary->describe(Agent::STATUS_PUBLISHED, $definition, ['inbox' => 'paused_auto', 'briefing' => 'off']);
        self::assertSame('chat', $none['params']['when']);
        self::assertSame('paused_auto', $none['params']['task']);
    }

    /** @return array<string, mixed> */
    private static function briefing(bool $enabled): array
    {
        return [
            'id' => 'briefing',
            'enabled' => $enabled,
            'every' => ['unit' => 'weekday', 'at' => '07:30'],
            'tz' => 'Europe/Berlin',
            'delivery' => 'email',
            'instruction' => 'Write the briefing',
        ];
    }
}
