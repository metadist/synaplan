<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Media;

use App\Entity\Model;
use App\Service\Exception\NoModelAvailableException;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\Iam\Policy\ModelAllowListGuard;
use App\Service\Iam\Policy\ModelNotAllowedException;
use App\Service\Media\MediaModelGate;
use App\Service\ModelConfigService;
use PHPUnit\Framework\TestCase;

final class MediaModelGateTest extends TestCase
{
    public function testAnActiveImageModelNamedByAnAllowedUserPasses(): void
    {
        $this->gate(true)->assertUsable($this->model('text2pic'), 'image', 7);

        $this->addToAssertionCount(1);
    }

    public function testAChatModelCannotDrawAnImage(): void
    {
        $this->expectException(NoModelAvailableException::class);

        $this->gate(true)->assertUsable($this->model('chat'), 'image', 7);
    }

    public function testAnImageModelCannotMakeAVideo(): void
    {
        $this->expectException(NoModelAvailableException::class);

        $this->gate(true)->assertUsable($this->model('text2pic'), 'video', 7);
    }

    public function testAnInactiveModelIsRefused(): void
    {
        $this->expectException(NoModelAvailableException::class);

        $this->gate(true)->assertUsable($this->model('text2pic', 0), 'image', 7);
    }

    public function testANamedModelOutsideTheAllowListIsRefused(): void
    {
        $this->expectException(ModelNotAllowedException::class);

        $this->gate(false)->assertUsable($this->model('text2vid'), 'video', 7);
    }

    public function testTheDefaultModelSkipsTheAllowList(): void
    {
        $this->gate(false)->assertUsable($this->model('text2pic'), 'pic2pic', null);

        $this->addToAssertionCount(1);
    }

    private function gate(bool $allowed): MediaModelGate
    {
        $policy = $this->createStub(GroupPolicyService::class);
        $policy->method('isModelAllowed')->willReturn($allowed);

        return new MediaModelGate(new ModelAllowListGuard($policy, $this->createStub(ModelConfigService::class)));
    }

    private function model(string $tag, int $active = 1): Model
    {
        $model = $this->createStub(Model::class);
        $model->method('getId')->willReturn(5);
        $model->method('getActive')->willReturn($active);
        $model->method('getTag')->willReturn($tag);
        $model->method('getName')->willReturn('Test model');
        $model->method('getProviderId')->willReturn('test-model');

        return $model;
    }
}
