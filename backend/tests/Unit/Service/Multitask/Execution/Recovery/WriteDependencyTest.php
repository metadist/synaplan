<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution\Recovery;

use App\Service\Multitask\Execution\Recovery\WriteDependency;
use App\Service\Multitask\Plan\TaskPlan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WriteDependencyTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function nextSteps(): iterable
    {
        yield 'a connection write' => ['mcp_action', true];
        yield 'a page saved to Notion' => ['save_to_notion', true];
        yield 'a tool call of a Saved Task' => ['tool_call', true];
        yield 'a webhook of a Saved Task' => ['outbound_webhook', true];
        yield 'a summary' => ['summarize', false];
    }

    #[DataProvider('nextSteps')]
    public function testAReadFeedsAWriteThroughTheStepsInBetween(string $capability, bool $feeds): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1,
            'language' => 'en',
            'reply_node' => 'n4',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'mcp_fetch', 'depends_on' => [], 'inputs' => [], 'params' => ['server_id' => 95, 'tool' => 'search']],
                ['id' => 'n2', 'capability' => 'chat', 'depends_on' => ['n1'], 'inputs' => [], 'params' => []],
                ['id' => 'n3', 'capability' => $capability, 'depends_on' => ['n2'], 'inputs' => [], 'params' => []],
                ['id' => 'n4', 'capability' => 'chat', 'depends_on' => [], 'inputs' => [], 'params' => []],
            ],
        ]);

        self::assertSame($feeds, WriteDependency::feedsWrite($plan, 'n1'));
        self::assertFalse(WriteDependency::feedsWrite($plan, 'n4'), 'a step nothing depends on feeds nothing');
    }
}
