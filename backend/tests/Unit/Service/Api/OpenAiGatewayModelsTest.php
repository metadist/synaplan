<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Api;

use App\Entity\Model;
use App\Repository\ModelRepository;
use App\Service\Api\OpenAiGatewayException;
use App\Service\Api\OpenAiGatewayModels;
use App\Service\Billing\BillingSetting;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\Iam\Policy\ModelAllowListGuard;
use App\Service\ModelConfigService;
use App\Tests\Support\SeatModelDoubles;
use PHPUnit\Framework\TestCase;

final class OpenAiGatewayModelsTest extends TestCase
{
    use SeatModelDoubles;

    public function testANamedModelResolvesByIdentity(): void
    {
        $model = $this->model(5, 'chat');
        $models = $this->createStub(ModelRepository::class);
        $models->method('findActiveByTagAndIdentity')->willReturn($model);

        self::assertSame($model, $this->service($models)->resolve('chat', 'CHAT', 'gpt-test', 7));
    }

    public function testAnUnknownNamedModelIs404AndNeverTheDefault(): void
    {
        $models = $this->createStub(ModelRepository::class);
        $models->method('findActiveByTagAndIdentity')->willReturn(null);
        $models->method('find')->willReturn($this->model(5, 'chat'));
        $config = $this->createStub(ModelConfigService::class);
        $config->method('getDefaultModel')->willReturn(5);

        $error = $this->failure(fn (): Model => $this->service($models, $config)->resolve('chat', 'CHAT', 'no-such-model', 7));

        self::assertSame(404, $error->httpStatus);
        self::assertSame('model_not_found', $error->errorCode);
        self::assertSame('model', $error->param);
    }

    public function testAModelOfAnotherKindIs404(): void
    {
        $models = $this->createStub(ModelRepository::class);
        $models->method('findActiveByTagAndIdentity')->willReturn($this->model(9, 'vectorize'));

        $error = $this->failure(fn (): Model => $this->service($models)->resolve('chat', 'CHAT', 'bge-m3', 7));

        self::assertSame(404, $error->httpStatus);
    }

    public function testAModelOutsideTheAllowListIs403(): void
    {
        $models = $this->createStub(ModelRepository::class);
        $models->method('findActiveByTagAndIdentity')->willReturn($this->model(5, 'chat'));

        $error = $this->failure(fn (): Model => $this->service($models, null, false)->resolve('chat', 'CHAT', 'gpt-test', 7));

        self::assertSame(403, $error->httpStatus);
        self::assertSame('model_not_allowed', $error->errorCode);
        self::assertSame('model', $error->param);
        self::assertStringContainsString('gpt-test', $error->getMessage());
    }

    public function testTheDefaultModelIsNotCheckedAgainstTheAllowList(): void
    {
        $model = $this->model(5, 'chat');
        $models = $this->createStub(ModelRepository::class);
        $models->method('find')->willReturn($model);
        $config = $this->createStub(ModelConfigService::class);
        $config->method('getDefaultModel')->willReturn(5);

        self::assertSame($model, $this->service($models, $config, false)->resolve('chat', 'CHAT', null, 7));
    }

    public function testNamingTheLockedDefaultOutsideTheAllowListRunsIt(): void
    {
        $model = $this->createStub(Model::class);
        $model->method('getId')->willReturn(5);
        $model->method('getActive')->willReturn(1);
        $model->method('getTag')->willReturn('chat');
        $model->method('getProviderId')->willReturn('gpt-locked');
        $models = $this->createStub(ModelRepository::class);
        $models->method('find')->willReturn($model);
        $config = $this->createStub(ModelConfigService::class);
        $config->method('getConfiguredDefaultModel')->willReturn(5);

        self::assertSame($model, $this->service($models, $config, false)->resolve('chat', 'CHAT', 'gpt-locked', 7));
    }

    public function testTheChatModelOfAnAssistantIsAskedOfTheSeatOfTheCallerAndOfNothingElse(): void
    {
        $policy = $this->createMock(GroupPolicyService::class);
        $policy->expects(self::never())->method('isModelAllowed');
        $guard = new ModelAllowListGuard($policy, $this->createStub(ModelConfigService::class), $this->seatModelPolicy(levels: [7 => 'EDU', 9 => 'PRO']));
        $service = new OpenAiGatewayModels($this->createStub(ModelRepository::class), $this->createStub(ModelConfigService::class), $guard);
        $proRow = self::modelRow(self::PRO_MODEL);
        $eduRow = self::modelRow(self::EDU_MODEL);
        $openRow = self::modelRow('open-chat', 'chat', self::OPEN_SERVICE);

        self::assertSame($eduRow, $service->ofAssistant($eduRow, 'assistant:helper', 7));
        self::assertSame($openRow, $service->ofAssistant($openRow, 'assistant:helper', 7), 'an EDU caller runs an assistant on a model of a service that is not a frontier service');
        self::assertSame($proRow, $service->ofAssistant($proRow, 'assistant:helper', 9), 'a PRO caller runs the assistant');

        $failure = $this->failure(static fn (): Model => $service->ofAssistant($proRow, 'assistant:helper', 7));
        self::assertSame(403, $failure->httpStatus);
        self::assertSame('model_not_in_plan', $failure->errorCode);
        self::assertSame('The model `assistant:helper` is not included in your plan. It is available on PRO.', $failure->getMessage());
    }

    public function testWhileTheRuleDoesNotActTheAssistantRunsOnItsModel(): void
    {
        $proRow = self::modelRow(self::PRO_MODEL);
        foreach ([
            $this->seatModelPolicy(stored: [BillingSetting::SEAT_MODEL_RULES->value => 'false'], levels: [7 => 'EDU']),
            $this->seatModelPolicy(billing: false, levels: [7 => 'EDU']),
            null,
        ] as $seat) {
            $guard = new ModelAllowListGuard($this->createStub(GroupPolicyService::class), $this->createStub(ModelConfigService::class), $seat);
            $service = new OpenAiGatewayModels($this->createStub(ModelRepository::class), $this->createStub(ModelConfigService::class), $guard);

            self::assertSame($proRow, $service->ofAssistant($proRow, 'assistant:helper', 7));
        }
    }

    private function service(ModelRepository $models, ?ModelConfigService $config = null, bool $allowed = true): OpenAiGatewayModels
    {
        $policy = $this->createStub(GroupPolicyService::class);
        $policy->method('isModelAllowed')->willReturn($allowed);

        return new OpenAiGatewayModels($models, $config ?? $this->createStub(ModelConfigService::class), new ModelAllowListGuard($policy, $this->createStub(ModelConfigService::class)));
    }

    private function model(int $id, string $tag): Model
    {
        $model = $this->createStub(Model::class);
        $model->method('getId')->willReturn($id);
        $model->method('getActive')->willReturn(1);
        $model->method('getTag')->willReturn($tag);

        return $model;
    }

    private function failure(callable $call): OpenAiGatewayException
    {
        try {
            $call();
        } catch (OpenAiGatewayException $e) {
            return $e;
        }
        self::fail('Expected an OpenAiGatewayException.');
    }
}
