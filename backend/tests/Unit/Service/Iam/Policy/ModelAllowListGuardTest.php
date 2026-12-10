<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Iam\Policy;

use App\Entity\Model;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\Iam\Policy\ModelAllowListGuard;
use App\Service\Iam\Policy\ModelNotAllowedException;
use App\Service\ModelConfigService;
use PHPUnit\Framework\TestCase;

final class ModelAllowListGuardTest extends TestCase
{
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
