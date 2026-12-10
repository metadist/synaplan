<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Api;

use App\Entity\Model;
use App\Repository\ModelRepository;
use App\Service\Api\OpenAiModelList;
use App\Service\Api\OpenAiToolCallingGate;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\Iam\Policy\ModelAllowListGuard;
use App\Service\ModelConfigService;
use PHPUnit\Framework\TestCase;

final class OpenAiModelListTest extends TestCase
{
    public function testEveryKindIsListedOnceWithItsKind(): void
    {
        $list = $this->list([
            'chat' => [$this->model(1, 'gpt-test', 'chat'), $this->model(2, 'shared-id', 'chat')],
            'vectorize' => [$this->model(3, 'bge-m3', 'vectorize'), $this->model(4, 'shared-id', 'vectorize')],
            'text2pic' => [$this->model(5, 'image-test', 'text2pic')],
            'sound2text' => [$this->model(6, 'whisper', 'sound2text')],
        ]);

        $rows = $list->forUser(7);

        self::assertSame(
            ['gpt-test' => 'chat', 'shared-id' => 'chat', 'bge-m3' => 'embedding', 'image-test' => 'image', 'whisper' => 'transcription'],
            array_column($rows, 'synaplan:kind', 'id'),
        );
        self::assertSame('model', $rows[0]['object']);
    }

    public function testTheAllowListRunsBeforeTheDuplicateCheck(): void
    {
        $list = $this->list([
            'chat' => [$this->model(2, 'shared-id', 'chat')],
            'vectorize' => [$this->model(4, 'shared-id', 'vectorize')],
        ], allowedIds: [4]);

        $rows = $list->forUser(7);

        self::assertCount(1, $rows);
        self::assertSame('embedding', $rows[0]['synaplan:kind']);
    }

    public function testAModelOutsideTheAllowListIsNotListed(): void
    {
        $list = $this->list([
            'chat' => [$this->model(1, 'gpt-test', 'chat'), $this->model(2, 'blocked', 'chat')],
        ], allowedIds: [1]);

        self::assertSame(['gpt-test'], array_column($list->forUser(7), 'id'));
    }

    /**
     * @param array<string, list<Model>> $byTag
     * @param list<int>|null             $allowedIds
     */
    private function list(array $byTag, ?array $allowedIds = null): OpenAiModelList
    {
        $models = $this->createStub(ModelRepository::class);
        $models->method('findActiveByTag')->willReturnCallback(static fn (string $tag): array => $byTag[$tag] ?? []);

        $policy = $this->createStub(GroupPolicyService::class);
        $policy->method('filterModelsByAllowList')->willReturnCallback(
            static fn (?int $userId, array $rows): array => null === $allowedIds
                ? $rows
                : array_values(array_filter($rows, static fn (array $row): bool => in_array($row['id'], $allowedIds, true))),
        );

        $allowList = new ModelAllowListGuard($policy, $this->createStub(ModelConfigService::class));

        return new OpenAiModelList($models, $allowList, $this->createStub(OpenAiToolCallingGate::class));
    }

    private function model(int $id, string $providerId, string $tag): Model
    {
        $model = $this->createStub(Model::class);
        $model->method('getId')->willReturn($id);
        $model->method('getProviderId')->willReturn($providerId);
        $model->method('getName')->willReturn($providerId);
        $model->method('getService')->willReturn('Test');
        $model->method('getTag')->willReturn($tag);

        return $model;
    }
}
