<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Iam\Policy;

use App\Entity\Model;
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
            $guard->assertAllowed(self::EDU_ACCOUNT, self::modelRow('frontier-one', 25.0), 'frontier-one');
            self::fail('Expected ModelNotInPlanException.');
        } catch (ModelNotInPlanException $e) {
            self::assertSame('The model `frontier-one` is not included in your plan. It is available on PRO.', $e->getMessage());
            self::assertSame('frontier-one', $e->model);
            self::assertSame('PRO', $e->availableOn);
            self::assertSame('model_not_in_plan', $e->errorCode());
        }
    }

    public function testTheRefusalOfTheSeatIsStillTheRefusalEveryRouteCatches(): void
    {
        $guard = new ModelAllowListGuard($this->createStub(GroupPolicyService::class), $this->createStub(ModelConfigService::class), $this->seatModelPolicy(levels: [self::EDU_ACCOUNT => 'EDU']));

        $this->expectException(ModelNotAllowedException::class);
        $this->expectExceptionMessage('not included in your plan');

        $guard->assertAllowed(self::EDU_ACCOUNT, self::modelRow('regular-one', 5.0), 'regular-one');
    }

    public function testWhenNoPlanOnSaleHasTheModelTheRefusalNamesNone(): void
    {
        $seat = $this->seatModelPolicy(levels: [self::EDU_ACCOUNT => 'EDU'], forSale: ['EDU']);
        $guard = new ModelAllowListGuard($this->createStub(GroupPolicyService::class), $this->createStub(ModelConfigService::class), $seat);

        try {
            $guard->assertAllowed(self::EDU_ACCOUNT, self::modelRow('frontier-one', 25.0), 'frontier-one');
            self::fail('Expected ModelNotInPlanException.');
        } catch (ModelNotInPlanException $e) {
            self::assertSame('The model `frontier-one` is not included in your plan.', $e->getMessage());
            self::assertNull($e->availableOn);
        }
    }

    public function testAModelTheSeatReachesIsRefusedByTheAllowListInItsOwnWords(): void
    {
        $guard = new ModelAllowListGuard($this->policyAnswering(false), $this->createStub(ModelConfigService::class), $this->seatModelPolicy(levels: [self::EDU_ACCOUNT => 'EDU']));

        try {
            $guard->assertAllowed(self::EDU_ACCOUNT, self::modelRow('basic-one', 0.5), 'basic-one');
            self::fail('Expected ModelNotAllowedException.');
        } catch (ModelNotAllowedException $e) {
            self::assertNotInstanceOf(ModelNotInPlanException::class, $e);
            self::assertSame('model_not_allowed', $e->errorCode());
            self::assertStringContainsString('is not allowed for this account', $e->getMessage());
        }
    }

    public function testALockedDefaultDoesNotReachPastTheSeat(): void
    {
        // The configured default is the frontier row itself, as after an admin locked it.
        $config = $this->createStub(ModelConfigService::class);
        $config->method('getConfiguredDefaultModel')->willReturn(5);
        $frontier = self::modelRow('frontier-one', 25.0);
        (new \ReflectionProperty(Model::class, 'id'))->setValue($frontier, 5);
        $guard = new ModelAllowListGuard($this->policyAnswering(true), $config, $this->seatModelPolicy(levels: [self::EDU_ACCOUNT => 'EDU']));

        $this->expectException(ModelNotInPlanException::class);

        $guard->assertAllowed(self::EDU_ACCOUNT, $frontier, 'frontier-one', 'CHAT');
    }

    public function testWhileTheRuleDoesNotActTheSeatSaysNothing(): void
    {
        $frontier = self::modelRow('frontier-one', 25.0);
        $off = $this->seatModelPolicy(stored: [BillingSetting::SEAT_MODEL_RULES->value => 'false'], levels: [self::EDU_ACCOUNT => 'EDU']);
        $noBilling = $this->seatModelPolicy(billing: false, levels: [self::EDU_ACCOUNT => 'EDU']);

        (new ModelAllowListGuard($this->policyAnswering(true), $this->createStub(ModelConfigService::class), $off))->assertAllowed(self::EDU_ACCOUNT, $frontier, 'frontier-one');
        (new ModelAllowListGuard($this->policyAnswering(true), $this->createStub(ModelConfigService::class), $noBilling))->assertAllowed(self::EDU_ACCOUNT, $frontier, 'frontier-one');

        $this->addToAssertionCount(2);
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
