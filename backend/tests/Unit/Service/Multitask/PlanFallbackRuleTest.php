<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask;

use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Plan\TaskPlan;
use App\Service\Multitask\PlanFallbackRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlanFallbackRuleTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function capabilitiesChatCannotPerform(): iterable
    {
        yield 'code' => ['code_run'];
        yield 'a connected system, read' => ['mcp_fetch'];
        yield 'a connected system, write' => ['mcp_action'];
        yield 'a folder' => ['folder_fetch'];
        yield 'research' => ['research'];
    }

    #[DataProvider('capabilitiesChatCannotPerform')]
    public function testAPlanChatCannotPerformKeepsItsOwnFailure(string $capability): void
    {
        self::assertTrue(PlanFallbackRule::keepsOwnFailure($this->plan($capability), ['metadata' => []]));
    }

    public function testAPlanThatExplainedItsFailureKeepsIt(): void
    {
        $assembled = ['metadata' => [NodeResult::META_EXPLAINED => true]];

        self::assertTrue(PlanFallbackRule::keepsOwnFailure($this->plan('document_generation'), $assembled));
    }

    public function testAnyOtherFailedPlanIsAnsweredByTheRouter(): void
    {
        self::assertFalse(PlanFallbackRule::keepsOwnFailure($this->plan('document_generation'), ['metadata' => []]));
        self::assertFalse(PlanFallbackRule::keepsOwnFailure($this->plan('summarize'), []));
        self::assertFalse(PlanFallbackRule::keepsOwnFailure($this->plan('summarize'), ['metadata' => [NodeResult::META_EXPLAINED => false]]));
    }

    private function plan(string $capability): TaskPlan
    {
        return TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => $capability],
                ['id' => 'n2', 'capability' => 'summarize', 'depends_on' => ['n1']],
            ],
        ]);
    }
}
