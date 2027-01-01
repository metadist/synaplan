<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\AI\OpenAI\OpenAiGatewayToolLoop;
use App\AI\Service\AiFacade;
use App\Repository\ModelRepository;
use App\Service\Api\IssuedToolCalls;
use App\Service\Api\OpenAiChatRunner;
use App\Service\Api\OpenAiGatewayModels;
use App\Service\Api\OpenAiModelList;
use App\Service\Api\OpenAiToolCallingGate;
use App\Service\Http\ConnectionHeartbeat;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\Iam\Policy\ModelAllowListGuard;
use App\Service\ModelConfigService;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

/**
 * Real gateway model services over the test's own repository and config
 * doubles, with an allow-list that accepts every model.
 */
trait OpenAiGatewayDoubles
{
    use ClockedRedis;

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

    private function chatRunner(AiFacade $facade, OpenAiGatewayToolLoop $toolLoop): OpenAiChatRunner
    {
        return new OpenAiChatRunner($facade, $toolLoop, new ConnectionHeartbeat(new MockClock(), new NullLogger()), $this->issuedToolCalls());
    }

    /** @param list<string> $ids tool calls user 7 was given before */
    private function issuedToolCalls(array $ids = []): IssuedToolCalls
    {
        $issued = new IssuedToolCalls($this->clockedRedis(new MockClock()));
        $issued->issued(7, $ids);

        return $issued;
    }

    private function modelList(ModelRepository $models, OpenAiToolCallingGate $gate): OpenAiModelList
    {
        return new OpenAiModelList($models, $this->openAllowList(), $gate);
    }
}
