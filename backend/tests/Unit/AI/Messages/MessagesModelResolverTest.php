<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Messages;

use App\AI\Messages\MessagesModelResolver;
use App\Entity\Model;
use App\Repository\ModelRepository;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\Iam\Policy\ModelAllowListGuard;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use App\Service\ModelConfigService;
use App\Tests\Support\CatalogKeyModels;
use App\Tests\Support\OpenAiGatewayDoubles;
use App\Tests\Support\SeatModelDoubles;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class MessagesModelResolverTest extends TestCase
{
    use OpenAiGatewayDoubles;
    use SeatModelDoubles;

    private ModelRepository&MockObject $modelRepository;
    private MessagesGatewayConfig&MockObject $config;
    private MessagesModelResolver $resolver;

    protected function setUp(): void
    {
        $this->modelRepository = CatalogKeyModels::seeded($this->createMock(ModelRepository::class));
        $this->config = $this->createMock(MessagesGatewayConfig::class);
        $this->config->method('modelAliases')->willReturn([]);
        $this->resolver = new MessagesModelResolver(
            $this->modelRepository,
            $this->config,
            $this->createMock(LoggerInterface::class),
            $this->openAllowList(),
        );
    }

    public function testResolveReturnsNullForEmpty(): void
    {
        $this->assertNull($this->resolver->resolve(null));
        $this->assertNull($this->resolver->resolve(''));
        $this->assertNull($this->resolver->resolve('   '));
    }

    public function testResolveByProviderId(): void
    {
        $model = $this->makeModel(42, 'Anthropic', 'claude-sonnet-4-6', 'Claude Sonnet 4.6');
        $this->expectLookupSequence([$model, null]);

        $resolved = $this->resolver->resolve('claude-sonnet-4-6');

        $this->assertNotNull($resolved);
        $this->assertSame('anthropic', $resolved['provider']);
        $this->assertSame('claude-sonnet-4-6', $resolved['providerModelId']);
        $this->assertSame(42, $resolved['model_id']);
        $this->assertNull($resolved['aliased_from']);
    }

    public function testResolveAppliesAliasMap(): void
    {
        $this->config = $this->createMock(MessagesGatewayConfig::class);
        $this->config->method('modelAliases')->willReturn([
            'claude-sonnet-4-6' => 'claude-sonnet-4-5-20250929',
        ]);
        $this->resolver = new MessagesModelResolver(
            $this->modelRepository,
            $this->config,
            $this->createMock(LoggerInterface::class),
            $this->openAllowList(),
        );

        $model = $this->makeModel(7, 'Anthropic', 'claude-sonnet-4-5-20250929', 'Sonnet');
        $this->expectLookupSequence([$model, null]);

        $resolved = $this->resolver->resolve('claude-sonnet-4-6');

        $this->assertNotNull($resolved);
        $this->assertSame('claude-sonnet-4-5-20250929', $resolved['providerModelId']);
        $this->assertSame('claude-sonnet-4-6', $resolved['aliased_from']);
    }

    public function testResolveAppliesAliasToOpenAiCatalogModel(): void
    {
        $this->config = $this->createMock(MessagesGatewayConfig::class);
        $this->config->method('modelAliases')->willReturn([
            'claude-sonnet-4-6' => 'gpt-4o',
        ]);
        $this->resolver = new MessagesModelResolver(
            $this->modelRepository,
            $this->config,
            $this->createMock(LoggerInterface::class),
            $this->openAllowList(),
        );

        $model = $this->makeModel(11, 'OpenAI', 'gpt-4o', 'GPT-4o');
        $this->expectLookupSequence([$model, null]);

        $resolved = $this->resolver->resolve('claude-sonnet-4-6');

        $this->assertNotNull($resolved);
        $this->assertSame('openai', $resolved['provider']);
        $this->assertSame('gpt-4o', $resolved['providerModelId']);
        $this->assertSame('claude-sonnet-4-6', $resolved['aliased_from']);
    }

    public function testResolveStripsDatedSuffix(): void
    {
        // First lookup (dated id) misses both providerId and name;
        // second lookup (stripped) hits providerId.
        $model = $this->makeModel(9, 'Anthropic', 'claude-haiku-4-5', 'Haiku');
        $this->expectLookupSequence([null, null, $model, null]);

        $resolved = $this->resolver->resolve('claude-haiku-4-5-20251001');

        $this->assertNotNull($resolved);
        $this->assertSame('claude-haiku-4-5', $resolved['providerModelId']);
    }

    public function testResolveByCatalogKey(): void
    {
        $key = 'anthropic:claude-haiku-5-5:chat';
        $bid = \App\Model\ModelCatalog::findBidByKey($key);
        if (null === $bid) {
            $this->markTestSkipped('Catalog key '.$key.' is not in ModelCatalog on this install.');
        }

        $model = $this->makeModel($bid, 'Anthropic', 'claude-haiku-5-5', 'Claude Haiku 5.5');
        $model->method('getActive')->willReturn(1);
        $model->method('getTag')->willReturn('chat');
        $this->modelRepository->expects($this->once())->method('find')->with($bid)->willReturn($model);

        $resolved = $this->resolver->resolve($key);

        $this->assertNotNull($resolved);
        $this->assertSame($bid, $resolved['model_id']);
        $this->assertSame('claude-haiku-5-5', $resolved['providerModelId']);
        $this->assertSame($key, $resolved['requested']);
    }

    public function testCatalogKeyOfAnEmbeddingModelIsNotAChatModel(): void
    {
        $key = 'ollama:bge-m3:vectorize';
        $bid = \App\Model\ModelCatalog::findBidByKey($key);
        if (null === $bid) {
            $this->markTestSkipped('Catalog key '.$key.' is not in ModelCatalog on this install.');
        }

        $model = $this->makeModel($bid, 'Ollama', 'bge-m3', 'bge-m3');
        $model->method('getActive')->willReturn(1);
        $model->method('getTag')->willReturn('vectorize');
        $this->modelRepository->method('find')->willReturn($model);
        $this->expectLookupSequence([null, null, null, null]);

        $this->assertNull($this->resolver->resolve($key));
    }

    public function testResolveSelectedKeepsTheChosenRow(): void
    {
        $model = $this->makeModel(42, 'OpenAI', 'gpt-5.4', 'GPT-5.4 chat');
        $this->modelRepository->expects($this->never())->method('createQueryBuilder');

        $resolved = $this->resolver->resolveSelected($model);

        $this->assertSame(42, $resolved['model_id']);
        $this->assertSame('openai', $resolved['provider']);
        $this->assertSame('gpt-5.4', $resolved['providerModelId']);
    }

    public function testResolveFailsClosedWhenUnknown(): void
    {
        $this->expectLookupSequence([null, null, null, null]);

        $this->assertNull($this->resolver->resolve('totally-unknown-model-xyz'));
    }

    public function testSuggestionsAreTheAnthropicChatModelsTheAllowListAccepts(): void
    {
        $sonnet = $this->makeModel(1, 'Anthropic', 'claude-sonnet-4-6', 'Claude Sonnet 4.6');
        $opus = $this->makeModel(2, 'Anthropic', 'claude-opus-4-1', 'Claude Opus 4.1');
        $gpt = $this->makeModel(3, 'OpenAI', 'gpt-test', 'GPT Test');
        $models = $this->createStub(ModelRepository::class);
        $models->method('findActiveByTag')->willReturnMap([['chat', [$sonnet, $opus, $gpt]]]);
        $policy = $this->createStub(GroupPolicyService::class);
        $policy->method('filterModelsByAllowList')->willReturnCallback(
            static fn (?int $userId, array $rows): array => array_values(array_filter($rows, static fn (array $row): bool => 2 !== $row['id'])),
        );
        $resolver = new MessagesModelResolver(
            $models,
            $this->config,
            $this->createStub(LoggerInterface::class),
            new ModelAllowListGuard($policy, $this->createStub(ModelConfigService::class)),
        );

        self::assertSame(['claude-sonnet-4-6'], $resolver->listResolvableAnthropicModelIds(7));
        self::assertStringNotContainsString('claude-opus-4-1', $resolver->notFoundMessage('claude-x', 7));
        self::assertStringContainsString('`claude-x`', $resolver->notFoundMessage('claude-x', 7));
    }

    public function testTheLockedChatDefaultIsNotOutsideTheAllowList(): void
    {
        $policy = $this->createStub(GroupPolicyService::class);
        $policy->method('isModelAllowed')->willReturn(false);
        $config = $this->createStub(ModelConfigService::class);
        $config->method('getConfiguredDefaultModel')->willReturnMap([['CHAT', 7, 42]]);
        $resolver = new MessagesModelResolver(
            $this->modelRepository,
            $this->config,
            $this->createStub(LoggerInterface::class),
            new ModelAllowListGuard($policy, $config),
        );
        $resolved = $resolver->resolveSelected($this->makeModel(42, 'Anthropic', 'claude-sonnet-4-6', 'Claude Sonnet 4.6'));

        self::assertFalse($resolver->isOutsideAllowList(7, $resolved));
        self::assertTrue($resolver->isOutsideAllowList(8, $resolved));
    }

    public function testTheRefusalSaysWhichRuleLeftTheModelOut(): void
    {
        $policy = $this->createStub(GroupPolicyService::class);
        $policy->method('isModelAllowed')->willReturn(false);
        $eduRow = self::modelRow(self::EDU_MODEL);
        $proRow = self::modelRow(self::PRO_MODEL);
        $openRow = self::modelRow('open-chat', 'chat', self::OPEN_SERVICE);
        $this->modelRepository->method('find')->willReturnMap([[41, null, null, $eduRow], [42, null, null, $proRow], [44, null, null, $openRow]]);
        $resolver = new MessagesModelResolver(
            $this->modelRepository,
            $this->config,
            $this->createStub(LoggerInterface::class),
            new ModelAllowListGuard($policy, $this->createStub(ModelConfigService::class), $this->seatModelPolicy(levels: [7 => 'EDU'])),
        );
        $named = static fn (int $id, string $requested): array => [
            'provider' => 'anthropic', 'providerModelId' => $requested, 'displayModel' => $requested, 'model_id' => $id, 'requested' => $requested, 'aliased_from' => null,
        ];

        self::assertSame(
            'The model `pro-model` is not included in your plan. It is available on PRO.',
            $resolver->refusalMessage(7, $named(42, self::PRO_MODEL)),
            'the seat does not reach it',
        );
        self::assertStringContainsString('`edu-model` is not allowed for this account', $resolver->refusalMessage(7, $named(41, self::EDU_MODEL)), 'the seat reaches it, the allow-list does not hold it');
        self::assertStringContainsString('`open-chat` is not allowed for this account', $resolver->refusalMessage(7, $named(44, 'open-chat')), 'the seat reaches a model of a service that is not a frontier service, the allow-list does not hold it');
        self::assertStringContainsString('`claude-gone` is not allowed for this account', $resolver->refusalMessage(7, $named(43, 'claude-gone')), 'a row that is gone');
    }

    private function makeModel(int $id, string $service, string $providerId, string $name): Model&MockObject
    {
        $model = $this->createMock(Model::class);
        $model->method('getId')->willReturn($id);
        $model->method('getService')->willReturn($service);
        $model->method('getProviderId')->willReturn($providerId);
        $model->method('getName')->willReturn($name);

        return $model;
    }

    /**
     * Each findActiveModel issues two QueryBuilder chains (providerId, then name).
     * Provide results in that order for every findActiveModel call.
     *
     * @param list<Model|null> $results
     */
    private function expectLookupSequence(array $results): void
    {
        $qbQueue = [];
        foreach ($results as $result) {
            $qbQueue[] = $this->makeQueryBuilderReturning($result);
        }

        $this->modelRepository->method('createQueryBuilder')
            ->willReturnCallback(function () use (&$qbQueue) {
                if ([] === $qbQueue) {
                    return $this->makeQueryBuilderReturning(null);
                }

                return array_shift($qbQueue);
            });
    }

    private function makeQueryBuilderReturning(?Model $result): QueryBuilder&MockObject
    {
        $query = $this->createMock(Query::class);
        $query->method('getOneOrNullResult')->willReturn($result);

        $qb = $this->createMock(QueryBuilder::class);
        $qb->method('where')->willReturnSelf();
        $qb->method('andWhere')->willReturnSelf();
        $qb->method('setParameter')->willReturnSelf();
        $qb->method('setMaxResults')->willReturnSelf();
        $qb->method('orderBy')->willReturnSelf();
        $qb->method('getQuery')->willReturn($query);

        return $qb;
    }
}
