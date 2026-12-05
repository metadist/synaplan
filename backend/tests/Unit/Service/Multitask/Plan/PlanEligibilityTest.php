<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Plan;

use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\PlanEligibility;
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
        self::assertFalse(PlanEligibility::useLegacyRouter(false, Capability::RagQuery, Capability::Chat));
        self::assertFalse(PlanEligibility::useLegacyRouter(false, Capability::DocumentGeneration, Capability::Chat));
    }

    public function testAChatTurnThatSearchesTheUsersKnowledgeAnswersALoneKnowledgeQueryItself(): void
    {
        self::assertTrue(PlanEligibility::useLegacyRouter(false, Capability::RagQuery, Capability::Chat, true));
        self::assertFalse(PlanEligibility::useLegacyRouter(false, Capability::DocumentGeneration, Capability::Chat, true), 'a file is still made on the graph');
    }
}
