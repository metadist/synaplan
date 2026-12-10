<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Iam\Policy;

use App\Entity\Model;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\Iam\Policy\ModelAllowListGuard;
use App\Service\Iam\Policy\ModelNotAllowedException;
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

        self::assertTrue((new ModelAllowListGuard($policy))->isAllowed(7, 5));
    }

    private function guard(bool $allowed): ModelAllowListGuard
    {
        $policy = $this->createStub(GroupPolicyService::class);
        $policy->method('isModelAllowed')->willReturn($allowed);

        return new ModelAllowListGuard($policy);
    }

    private function model(int $id): Model
    {
        $model = $this->createStub(Model::class);
        $model->method('getId')->willReturn($id);

        return $model;
    }
}
