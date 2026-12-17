<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Plan;

use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\PlanEligibility;
use App\Service\Multitask\Plan\TaskPlan;
use App\Service\RAG\ChatKnowledgeContextLoader;
use PHPUnit\Framework\TestCase;

final class PlanEligibilityTest extends TestCase
{
    public function testAOneNodePlanGoesToTheRouterWhenTheRouterPerformsTheSameStep(): void
    {
        self::assertTrue(PlanEligibility::useLegacyRouter(false, Capability::Chat, Capability::Chat));
        self::assertTrue(PlanEligibility::useLegacyRouter(true, Capability::RagQuery, Capability::Chat), 'planning gave up');
        self::assertTrue(PlanEligibility::useLegacyRouter(false, Capability::Chat, Capability::FileAnalysis));
    }

    public function testAChatTurnWithAnotherPlannedStepStaysOnTheGraph(): void
    {
        self::assertFalse(PlanEligibility::useLegacyRouter(false, Capability::DocumentGeneration, Capability::Chat));
        self::assertFalse(PlanEligibility::useLegacyRouter(false, Capability::WebSearch, Capability::Chat));
    }

    public function testAChatTurnAnswersALoneKnowledgeQueryItself(): void
    {
        // The chat loads the thread and the memories; the graph step does not.
        self::assertTrue(PlanEligibility::useLegacyRouter(false, Capability::RagQuery, Capability::Chat));
    }

    public function testTheRouterTurnOfALoneKnowledgeQuerySearchesTheUsersKnowledge(): void
    {
        $options = PlanEligibility::routerOptions(self::plan(['rag_query']), Capability::Chat, ['channel' => 'web']);

        self::assertTrue($options[ChatKnowledgeContextLoader::SEARCH_USER_KNOWLEDGE] ?? false);
        self::assertSame('web', $options['channel']);
    }

    public function testOtherRouterTurnsKeepTheirOptions(): void
    {
        self::assertSame(['channel' => 'web'], PlanEligibility::routerOptions(self::plan(['chat']), Capability::Chat, ['channel' => 'web']));
        self::assertSame([], PlanEligibility::routerOptions(self::plan(['rag_query', 'summarize']), Capability::Chat, []));
        self::assertSame([], PlanEligibility::routerOptions(self::plan(['rag_query']), Capability::FileAnalysis, []), 'a file question keeps its own handler');
    }

    /**
     * @param list<string> $capabilities
     */
    private static function plan(array $capabilities): TaskPlan
    {
        $tasks = [];
        foreach ($capabilities as $i => $capability) {
            $tasks[] = ['id' => 'n'.($i + 1), 'capability' => $capability, 'params' => []];
        }

        return TaskPlan::fromArray(['version' => 1, 'language' => 'en', 'reply_node' => 'n'.count($tasks), 'tasks' => $tasks]);
    }
}
