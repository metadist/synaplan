<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Repository\ModelRepository;
use App\Service\Api\OpenAiGatewayModels;
use App\Service\Api\OpenAiModelList;
use App\Service\Api\OpenAiToolCallingGate;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\Iam\Policy\ModelAllowListGuard;
use App\Service\ModelConfigService;

/**
 * Real gateway model services over the test's own repository and config
 * doubles, with an allow-list that accepts every model.
 */
trait OpenAiGatewayDoubles
{
    private function openAllowList(): ModelAllowListGuard
    {
        return new ModelAllowListGuard($this->openPolicy(), $this->createStub(ModelConfigService::class));
    }

    private function openPolicy(): GroupPolicyService
    {
        $policy = $this->createStub(GroupPolicyService::class);
        $policy->method('isModelAllowed')->willReturn(true);
        $policy->method('filterModelsByAllowList')->willReturnArgument(1);

        return $policy;
    }

    private function gatewayModels(ModelRepository $models, ModelConfigService $config): OpenAiGatewayModels
    {
        return new OpenAiGatewayModels($models, $config, $this->openAllowList());
    }

    private function modelList(ModelRepository $models, OpenAiToolCallingGate $gate): OpenAiModelList
    {
        return new OpenAiModelList($models, $this->openAllowList(), $gate);
    }
}
