<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Model;

use App\AI\Catalog\ProviderCatalog;
use App\AI\Credential\ChatReadinessService;
use App\AI\Credential\ProviderKeyCatalog;
use App\AI\Service\ProviderRegistry;
use App\Entity\Model;
use App\Entity\User;
use App\Repository\ModelRepository;
use App\Service\Config\LayeredConfigResolver;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\Model\ModelListingService;
use App\Service\ModelConfigService;
use PHPUnit\Framework\TestCase;

final class ModelListingServiceTest extends TestCase
{
    public function testUnavailableModelsAreHiddenUnlessAskedFor(): void
    {
        $service = $this->listing([$this->model(1, 'openai', 'chat'), $this->model(2, 'groq', 'chat')], unavailable: [2]);

        $visible = $service->forUser($this->user(), includeUnavailable: false, applyGroupPolicy: false);
        $all = $service->forUser($this->user(), includeUnavailable: true, applyGroupPolicy: false);

        self::assertSame([1], array_column($visible['models']['CHAT'], 'id'));
        self::assertSame([1, 2], array_column($all['models']['CHAT'], 'id'));
        self::assertFalse($all['models']['CHAT'][1]['available']);
    }

    public function testRerankAndHiddenFreeModelsNeverReachAPicker(): void
    {
        $free = $this->model(3, 'openai', 'chat')->setPriceIn(0.0)->setPriceOut(0.0);
        $service = $this->listing([$this->model(1, 'jina', 'rerank'), $free, $this->model(4, 'openai', 'chat')]);

        $payload = $service->forUser($this->user(), includeUnavailable: true, applyGroupPolicy: false);

        foreach ($payload['models'] as $rows) {
            self::assertNotContains(1, array_column($rows, 'id'));
            self::assertNotContains(3, array_column($rows, 'id'));
        }
        self::assertSame([4], array_column($payload['models']['CHAT'], 'id'));
    }

    public function testAnEndpointModelNamesItsEndpoint(): void
    {
        $demo = $this->model(5, 'OpenAICompatible', 'chat')->setJson(['endpoint' => 'synaplan-demo']);
        $service = $this->listing([$demo, $this->model(6, 'openai', 'chat')]);

        $rows = $service->forUser($this->user(), includeUnavailable: false, applyGroupPolicy: false)['models']['CHAT'];

        self::assertSame('synaplan-demo', $rows[0]['endpoint']);
        self::assertArrayNotHasKey('endpoint', $rows[1]);
    }

    public function testSpeechRecognitionPricesAreListedPerHour(): void
    {
        $perMinute = $this->model(7, 'openai', 'sound2text')->setPriceIn(0.0045)->setInUnit('permin')->setPriceOut(0.0)->setOutUnit('-');
        $perHour = $this->model(8, 'groq', 'sound2text')->setPriceIn(0.111)->setInUnit('perhour')->setPriceOut(0.0)->setOutUnit('-');
        $service = $this->listing([$perMinute, $perHour]);

        $rows = $service->forUser($this->user(), includeUnavailable: false, applyGroupPolicy: false)['models']['SOUND2TEXT'];

        self::assertSame([
            ['amount' => 0.27, 'unit' => 'hour'],
            ['amount' => 0.111, 'unit' => 'hour'],
        ], array_column($rows, 'comparablePrice'));
        self::assertSame(0.0045, $rows[0]['priceIn'], 'the catalog price stays as it is');
    }

    public function testTheDescriptionFallsBackToTheCatalogText(): void
    {
        $seeded = $this->model(8, 'openai', 'chat')->setJson(['description' => 'Seeded by the catalog.']);
        $edited = $this->model(9, 'openai', 'chat')
            ->setJson(['description' => 'Seeded by the catalog.'])
            ->setDescription('Written by an administrator.');
        $blank = $this->model(10, 'openai', 'chat')->setDescription('  ');
        $service = $this->listing([$seeded, $edited, $blank]);

        $rows = $service->forUser($this->user(), includeUnavailable: false, applyGroupPolicy: false)['models']['CHAT'];

        self::assertSame(
            ['Seeded by the catalog.', 'Written by an administrator.', null],
            array_column($rows, 'description'),
        );
    }

    public function testALockedDefaultStaysVisibleBehindTheAllowList(): void
    {
        $policy = $this->createStub(GroupPolicyService::class);
        $policy->method('rowsAreRestricted')->willReturn(true);
        $policy->method('filterModelsByAllowList')->willReturn([]);
        $resolver = $this->createStub(LayeredConfigResolver::class);
        $resolver->method('isLocked')->willReturnCallback(static fn (string $group, string $capability): bool => 'CHAT' === $capability);
        $resolver->method('modelAllowListGroupIds')->willReturn([]);
        $defaults = $this->createStub(ModelConfigService::class);
        $defaults->method('reportedDefault')->willReturn(['id' => 7, 'source' => 'group', 'locked' => true]);

        $service = $this->listing([$this->model(7, 'openai', 'chat')], modelConfig: $defaults, policy: $policy, resolver: $resolver);
        $payload = $service->forUser($this->user(), includeUnavailable: false, applyGroupPolicy: true);

        self::assertSame([7], array_column($payload['models']['CHAT'], 'id'));
        self::assertSame([], $payload['models']['SORT']);
        self::assertContains('CHAT', $payload['restricted']);
        self::assertSame(['names' => [], 'combined' => false], $payload['groupLimits']);
    }

    /**
     * @param list<Model> $models
     * @param list<int>   $unavailable model ids whose provider has no key
     */
    private function listing(
        array $models,
        array $unavailable = [],
        ?ModelConfigService $modelConfig = null,
        ?GroupPolicyService $policy = null,
        ?LayeredConfigResolver $resolver = null,
    ): ModelListingService {
        $repository = $this->createStub(ModelRepository::class);
        $repository->method('findBy')->willReturn($models);

        $byProviderId = [];
        foreach ($models as $model) {
            $byProviderId[$model->getProviderId()] = !in_array($model->getId(), $unavailable, true);
        }
        $readiness = $this->createStub(ChatReadinessService::class);
        $readiness->method('providerAvailability')->willReturn([]);
        $readiness->method('modelAvailability')->willReturnCallback(
            static fn (string $service, string $providerId): array => ($byProviderId[$providerId] ?? true)
                ? ['available' => true, 'reason' => null]
                : ['available' => false, 'reason' => 'no_key'],
        );

        $registry = $this->createStub(ProviderRegistry::class);
        $registry->method('getUniqueProviders')->willReturn([]);

        return new ModelListingService(
            $repository,
            $readiness,
            $registry,
            $modelConfig ?? $this->createStub(ModelConfigService::class),
            new ProviderKeyCatalog(ProviderCatalog::builtIn()),
            null,
            $policy,
            $resolver,
        );
    }

    private function model(int $id, string $service, string $tag): Model
    {
        $model = (new Model())
            ->setService($service)
            ->setProviderId($service.'-'.$id)
            ->setTag($tag)
            ->setName('Model '.$id)
            ->setPriceIn(1.0)
            ->setPriceOut(1.0);
        (new \ReflectionProperty(Model::class, 'id'))->setValue($model, $id);

        return $model;
    }

    private function user(): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 7);

        return $user;
    }
}
