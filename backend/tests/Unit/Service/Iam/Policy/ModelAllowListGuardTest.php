<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Iam\Policy;

use App\Entity\Model;
use App\Repository\ModelRepository;
use App\Service\Billing\BillingSetting;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\Iam\Policy\ModelAllowListGuard;
use App\Service\Iam\Policy\ModelNotAllowedException;
use App\Service\Iam\Policy\ModelNotInPlanException;
use App\Service\ModelConfigService;
use App\Tests\Support\SeatModelDoubles;
use PHPUnit\Framework\TestCase;

/**
 * A model an API request names: the seat of the account is asked first,
 * then the group allow-list. The locked default of a capability passes the
 * allow-list, never the seat.
 *
 * `assertInPlan()` and `assertIdInPlan()` ask the seat and nothing else,
 * for a place that stores or uses a model somebody named.
 */
final class ModelAllowListGuardTest extends TestCase
{
    use SeatModelDoubles;

    /** The account the seat cases ask for. */
    private const EDU_ACCOUNT = 7;

    public function testAnAllowedModelPasses(): void
    {
        $this->guard(true)->assertAllowed(7, $this->model(5), 'gpt-test');

        $this->addToAssertionCount(1);
    }

    public function testAModelOutsideTheListIsRefusedByTheNameTheCallerUsed(): void
    {
        try {
            $this->guard(false)->assertAllowed(7, $this->model(5), 'openai:gpt-test:chat');
            self::fail('Expected ModelNotAllowedException.');
        } catch (ModelNotAllowedException $e) {
            self::assertSame('openai:gpt-test:chat', $e->model);
            self::assertStringContainsString('openai:gpt-test:chat', $e->getMessage());
        }
    }

    public function testTheGuardAsksThePolicyForTheModelId(): void
    {
        $policy = $this->createMock(GroupPolicyService::class);
        $policy->expects(self::once())->method('isModelAllowed')->with(7, 5)->willReturn(true);

        self::assertTrue((new ModelAllowListGuard($policy, $this->createStub(ModelConfigService::class)))->isAllowed(7, 5));
    }

    public function testTheLockedDefaultOfTheCapabilityPassesOutsideTheList(): void
    {
        $config = $this->createMock(ModelConfigService::class);
        $config->expects(self::once())->method('getConfiguredDefaultModel')->with('CHAT', 7)->willReturn(5);

        $this->guard(false, $config)->assertAllowed(7, $this->model(5), 'gpt-test', 'CHAT');

        $this->addToAssertionCount(1);
    }

    public function testAnotherModelThanTheDefaultIsStillRefused(): void
    {
        $config = $this->createStub(ModelConfigService::class);
        $config->method('getConfiguredDefaultModel')->willReturn(9);

        $this->expectException(ModelNotAllowedException::class);

        $this->guard(false, $config)->assertAllowed(7, $this->model(5), 'gpt-test', 'CHAT');
    }

    public function testWithoutACapabilityTheDefaultIsNotConsulted(): void
    {
        $config = $this->createMock(ModelConfigService::class);
        $config->expects(self::never())->method('getConfiguredDefaultModel');

        self::assertFalse($this->guard(false, $config)->isAllowed(7, 5));
    }

    public function testFilterKeepsTheAllowedModelsInOrderWithOnePolicyCall(): void
    {
        $policy = $this->createMock(GroupPolicyService::class);
        $policy->expects(self::once())->method('filterModelsByAllowList')->willReturnCallback(
            static fn (?int $userId, array $rows): array => array_values(array_filter($rows, static fn (array $row): bool => 6 !== $row['id'])),
        );
        $policy->expects(self::never())->method('isModelAllowed');
        $models = [$this->model(5), $this->model(6), $this->model(7)];

        $kept = (new ModelAllowListGuard($policy, $this->createStub(ModelConfigService::class)))->filterAllowed(7, $models);

        self::assertSame([$models[0], $models[2]], $kept);
    }

    public function testTheSeatIsAskedFirstAndItsRefusalNamesThePlanThatHasTheModel(): void
    {
        $policy = $this->createMock(GroupPolicyService::class);
        $policy->expects(self::never())->method('isModelAllowed');
        $guard = new ModelAllowListGuard($policy, $this->createStub(ModelConfigService::class), $this->seatModelPolicy(levels: [self::EDU_ACCOUNT => 'EDU']));

        try {
            $guard->assertAllowed(self::EDU_ACCOUNT, self::modelRow(self::PRO_MODEL), self::PRO_MODEL);
            self::fail('Expected ModelNotInPlanException.');
        } catch (ModelNotInPlanException $e) {
            self::assertSame('The model `pro-model` is not included in your plan. It is available on PRO.', $e->getMessage());
            self::assertSame(self::PRO_MODEL, $e->model);
            self::assertSame('PRO', $e->availableOn);
            self::assertSame('model_not_in_plan', $e->errorCode());
        }
    }

    public function testTheRefusalOfTheSeatIsStillTheRefusalEveryRouteCatches(): void
    {
        $guard = new ModelAllowListGuard($this->createStub(GroupPolicyService::class), $this->createStub(ModelConfigService::class), $this->seatModelPolicy(levels: [self::EDU_ACCOUNT => 'EDU']));

        $this->expectException(ModelNotAllowedException::class);
        $this->expectExceptionMessage('not included in your plan');

        $guard->assertAllowed(self::EDU_ACCOUNT, self::modelRow(self::CORE_MODEL), self::CORE_MODEL);
    }

    public function testWhenNoPlanOnSaleHasTheModelTheRefusalNamesNone(): void
    {
        $seat = $this->seatModelPolicy(levels: [self::EDU_ACCOUNT => 'EDU'], forSale: ['EDU']);
        $guard = new ModelAllowListGuard($this->createStub(GroupPolicyService::class), $this->createStub(ModelConfigService::class), $seat);

        try {
            $guard->assertAllowed(self::EDU_ACCOUNT, self::modelRow(self::PRO_MODEL), self::PRO_MODEL);
            self::fail('Expected ModelNotInPlanException.');
        } catch (ModelNotInPlanException $e) {
            self::assertSame('The model `pro-model` is not included in your plan.', $e->getMessage());
            self::assertNull($e->availableOn);
        }
    }

    public function testAModelNoSeatIsOfferedIsRefusedToProAndNamesTheTeamPlan(): void
    {
        $guard = new ModelAllowListGuard($this->policyAnswering(true), $this->createStub(ModelConfigService::class), $this->seatModelPolicy(levels: [self::EDU_ACCOUNT => 'PRO']));

        try {
            $guard->assertAllowed(self::EDU_ACCOUNT, self::modelRow(self::NO_PLAN_MODEL), self::NO_PLAN_MODEL, 'CHAT');
            self::fail('Expected ModelNotInPlanException.');
        } catch (ModelNotInPlanException $e) {
            self::assertSame('The model `offered-to-none` is not included in your plan. It is available on Team.', $e->getMessage());
        }
    }

    public function testAModelTheSeatReachesIsRefusedByTheAllowListInItsOwnWords(): void
    {
        $guard = new ModelAllowListGuard($this->policyAnswering(false), $this->createStub(ModelConfigService::class), $this->seatModelPolicy(levels: [self::EDU_ACCOUNT => 'EDU']));

        try {
            $guard->assertAllowed(self::EDU_ACCOUNT, self::modelRow(self::EDU_MODEL), self::EDU_MODEL);
            self::fail('Expected ModelNotAllowedException.');
        } catch (ModelNotAllowedException $e) {
            self::assertNotInstanceOf(ModelNotInPlanException::class, $e);
            self::assertSame('model_not_allowed', $e->errorCode());
            self::assertStringContainsString('is not allowed for this account', $e->getMessage());
        }
    }

    public function testALockedDefaultDoesNotReachPastTheSeat(): void
    {
        // The configured default is the PRO row itself, as after an admin locked it.
        $config = $this->createStub(ModelConfigService::class);
        $config->method('getConfiguredDefaultModel')->willReturn(5);
        $proRow = self::modelRow(self::PRO_MODEL);
        (new \ReflectionProperty(Model::class, 'id'))->setValue($proRow, 5);
        $guard = new ModelAllowListGuard($this->policyAnswering(true), $config, $this->seatModelPolicy(levels: [self::EDU_ACCOUNT => 'EDU']));

        $this->expectException(ModelNotInPlanException::class);

        $guard->assertAllowed(self::EDU_ACCOUNT, $proRow, self::PRO_MODEL, 'CHAT');
    }

    public function testWhileTheRuleDoesNotActTheSeatSaysNothing(): void
    {
        $proRow = self::modelRow(self::PRO_MODEL);
        $off = $this->seatModelPolicy(stored: [BillingSetting::SEAT_MODEL_RULES->value => 'false'], levels: [self::EDU_ACCOUNT => 'EDU']);
        $noBilling = $this->seatModelPolicy(billing: false, levels: [self::EDU_ACCOUNT => 'EDU']);

        (new ModelAllowListGuard($this->policyAnswering(true), $this->createStub(ModelConfigService::class), $off))->assertAllowed(self::EDU_ACCOUNT, $proRow, self::PRO_MODEL);
        (new ModelAllowListGuard($this->policyAnswering(true), $this->createStub(ModelConfigService::class), $noBilling))->assertAllowed(self::EDU_ACCOUNT, $proRow, self::PRO_MODEL);

        $this->addToAssertionCount(2);
    }

    public function testTheSeatRuleAloneRefusesWhatTheSeatDoesNotReachAndAsksNothingElse(): void
    {
        $policy = $this->createMock(GroupPolicyService::class);
        $policy->expects(self::never())->method('isModelAllowed');
        $config = $this->createMock(ModelConfigService::class);
        $config->expects(self::never())->method('getConfiguredDefaultModel');
        $guard = new ModelAllowListGuard($policy, $config, $this->seatModelPolicy(levels: [self::EDU_ACCOUNT => 'EDU', 9 => 'PRO']));

        $guard->assertInPlan(self::EDU_ACCOUNT, self::modelRow(self::EDU_MODEL), self::EDU_MODEL, 'CHAT');
        $guard->assertInPlan(9, self::modelRow(self::PRO_MODEL), self::PRO_MODEL, 'CHAT');

        try {
            $guard->assertInPlan(self::EDU_ACCOUNT, self::modelRow(self::PRO_MODEL), 'assistant:helper', 'CHAT');
            self::fail('Expected ModelNotInPlanException.');
        } catch (ModelNotInPlanException $e) {
            self::assertSame('The model `assistant:helper` is not included in your plan. It is available on PRO.', $e->getMessage());
            self::assertSame('model_not_in_plan', $e->errorCode());
        }
    }

    public function testAnEduSeatReachesAChatModelOfAServiceThatIsNotAFrontierService(): void
    {
        $guard = new ModelAllowListGuard($this->policyAnswering(true), $this->createStub(ModelConfigService::class), $this->seatModelPolicy(levels: [self::EDU_ACCOUNT => 'EDU']));
        $open = self::modelRow('open-chat', 'chat', self::OPEN_SERVICE);

        $guard->assertInPlan(self::EDU_ACCOUNT, $open, 'open-chat', 'CHAT');
        $guard->assertAllowed(self::EDU_ACCOUNT, $open, 'open-chat', 'CHAT');

        $this->addToAssertionCount(2);
    }

    public function testTheSeatRuleAloneRefusesARowOfAnotherTagNamedForAChatStep(): void
    {
        $guard = new ModelAllowListGuard($this->createStub(GroupPolicyService::class), $this->createStub(ModelConfigService::class), $this->seatModelPolicy(levels: [self::EDU_ACCOUNT => 'EDU']));
        $memory = self::modelRow(self::PRO_MODEL, 'mem');

        $guard->assertInPlan(self::EDU_ACCOUNT, $memory, self::PRO_MODEL, 'MEM');
        $guard->assertInPlan(self::EDU_ACCOUNT, $memory, self::PRO_MODEL);

        $this->expectException(ModelNotInPlanException::class);
        $guard->assertInPlan(self::EDU_ACCOUNT, $memory, self::PRO_MODEL, 'CHAT');
    }

    public function testTheSeatRuleAloneSaysNothingWhileTheRuleDoesNotAct(): void
    {
        $proRow = self::modelRow(self::PRO_MODEL);
        $rows = $this->createMock(ModelRepository::class);
        // No row is looked up for an account the rule does not limit.
        $rows->expects(self::never())->method('find');
        $off = $this->seatModelPolicy(stored: [BillingSetting::SEAT_MODEL_RULES->value => 'false'], levels: [self::EDU_ACCOUNT => 'EDU']);
        $noBilling = $this->seatModelPolicy(billing: false, levels: [self::EDU_ACCOUNT => 'EDU']);
        $team = $this->seatModelPolicy(levels: [self::EDU_ACCOUNT => 'TEAM']);

        foreach ([$off, $noBilling, $team, null] as $seat) {
            $guard = new ModelAllowListGuard($this->createStub(GroupPolicyService::class), $this->createStub(ModelConfigService::class), $seat, $rows);

            $guard->assertInPlan(self::EDU_ACCOUNT, $proRow, self::PRO_MODEL, 'CHAT');
            $guard->assertIdInPlan(self::EDU_ACCOUNT, 5, 'CHAT');
        }

        $this->addToAssertionCount(8);
    }

    public function testAnIdASaveNamesIsRefusedByTheNameOfItsRow(): void
    {
        $proRow = self::modelRow(self::PRO_MODEL);
        $eduRow = self::modelRow(self::EDU_MODEL);
        $rows = $this->createStub(ModelRepository::class);
        $rows->method('find')->willReturnCallback(static fn (mixed $id): ?Model => match ($id) {
            5 => $proRow,
            6 => $eduRow,
            default => null,
        });
        $guard = new ModelAllowListGuard($this->createStub(GroupPolicyService::class), $this->createStub(ModelConfigService::class), $this->seatModelPolicy(levels: [self::EDU_ACCOUNT => 'EDU']), $rows);

        $guard->assertIdInPlan(self::EDU_ACCOUNT, 6, 'CHAT');
        // Nothing to say about an id that names no row, or about "no model".
        $guard->assertIdInPlan(self::EDU_ACCOUNT, 404, 'CHAT');
        $guard->assertIdInPlan(self::EDU_ACCOUNT, 0, 'CHAT');
        $guard->assertIdInPlan(self::EDU_ACCOUNT, -1, 'CHAT');

        try {
            $guard->assertIdInPlan(self::EDU_ACCOUNT, 5, 'CHAT');
            self::fail('Expected ModelNotInPlanException.');
        } catch (ModelNotInPlanException $e) {
            self::assertSame(self::PRO_MODEL, $e->model);
            self::assertSame('PRO', $e->availableOn);
        }
    }

    private function policyAnswering(bool $allowed): GroupPolicyService
    {
        $policy = $this->createStub(GroupPolicyService::class);
        $policy->method('isModelAllowed')->willReturn($allowed);

        return $policy;
    }

    private function guard(bool $allowed, ?ModelConfigService $config = null): ModelAllowListGuard
    {
        $policy = $this->createStub(GroupPolicyService::class);
        $policy->method('isModelAllowed')->willReturn($allowed);

        return new ModelAllowListGuard($policy, $config ?? $this->createStub(ModelConfigService::class));
    }

    private function model(int $id): Model
    {
        $model = $this->createStub(Model::class);
        $model->method('getId')->willReturn($id);

        return $model;
    }
}
