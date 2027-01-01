<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\CodingClient;

use App\AI\Credential\ChatReadinessService;
use App\Entity\Model;
use App\Entity\ModelPriceHistory;
use App\Model\ModelCatalog;
use App\Repository\ModelPriceHistoryRepository;
use App\Repository\ModelRepository;
use App\Service\Api\OpenAiGatewayModels;
use App\Service\Api\OpenAiModelList;
use App\Service\Api\OpenAiToolCallingGate;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\ProviderFee;
use App\Service\CodingClient\CodingClientConfig;
use App\Service\CodingClient\CodingClientSetup;
use App\Service\CodingClient\CodingModelPrices;
use App\Service\CodingClient\CodingModels;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\Iam\Policy\ModelAllowListGuard;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use App\Service\ModelConfigService;
use App\Service\RateLimitService;
use App\Service\Usage\CachePriceResolver;
use App\Service\Usage\PriceSnapshots;
use App\Tests\Support\BillingSettingsDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

/** Which models a coding client is offered, and what it is told about them. */
final class CodingClientConfigTest extends TestCase
{
    use BillingSettingsDoubles;

    private const USER = 7;

    /** @var list<Model> */
    private array $catalog = [];
    private string $codingModel = 'z-ai/glm-5.3';
    private ?int $defaultModel = null;
    private bool $claudeAllowed = false;
    private string $now = '2026-12-31 12:00:00';
    /** @var list<string> services without a key on this installation */
    private array $unavailable = [];
    /** @var list<int> models the group of the person may not pick */
    private array $forbidden = [];
    /** @var array<int, ModelPriceHistory> prices entered later, by model */
    private array $history = [];

    public function testTheClientGetsAProviderItCanUseAsItIs(): void
    {
        $this->catalog = [
            $this->model(1, 'TensorX', 'z-ai/glm-5.3', ['tool_use', 'code'], 1_048_576, 64_000, [1.75, 4.5, 0.4375]),
            $this->model(2, 'TensorX', 'z-ai/glm-5.3-flash', ['tool_use', 'vision'], 1_048_576, 64_000, [0.2, 0.5, 0.05]),
        ];

        self::assertSame([
            'model' => 'synaplan/z-ai/glm-5.3',
            'small_model' => 'synaplan/model-of-the-session',
            'provider' => ['synaplan' => [
                'npm' => '@ai-sdk/openai-compatible',
                'name' => 'Synaplan',
                'options' => ['baseURL' => 'https://synaplan.example/v1', 'apiKey' => '{env:SYNAPLAN_API_KEY}'],
                'models' => [
                    'z-ai/glm-5.3' => [
                        'name' => 'glm-5.3 (TensorX)',
                        'tool_call' => true,
                        'attachment' => false,
                        'modalities' => ['input' => ['text'], 'output' => ['text']],
                        'limit' => ['context' => 1_048_576, 'input' => 256_000, 'output' => 64_000],
                        'cost' => ['input' => 1.925, 'output' => 4.95, 'cache_read' => 0.48125],
                    ],
                    'z-ai/glm-5.3-flash' => [
                        'name' => 'glm-5.3-flash (TensorX)',
                        'tool_call' => true,
                        'attachment' => true,
                        'modalities' => ['input' => ['text', 'image'], 'output' => ['text']],
                        'limit' => ['context' => 1_048_576, 'input' => 256_000, 'output' => 64_000],
                        'cost' => ['input' => 0.22, 'output' => 0.55, 'cache_read' => 0.055],
                    ],
                ],
            ]],
        ], $this->config()->forUser(self::USER));
    }

    public function testAModelWithinTheWorkingWindowKeepsItsOwnLimits(): void
    {
        $this->catalog = [$this->model(1, 'Groq', 'small', ['tool_use'], 131_072, 131_072)];

        $limit = $this->config()->forUser(self::USER)['provider']['synaplan']['models']['small']['limit'];

        self::assertSame(['context' => 131_072, 'output' => 65_536], $limit, 'an answer never takes the whole window');
    }

    /** Kilo Code keeps min(20,000, longest answer) free below `input`, and asks for 32,000 at most. */
    #[DataProvider('windowsAboveTheWorkingWindow')]
    public function testAFullConversationAndItsAnswerFitTheWindow(int $window, int $maxOutput, int $expected): void
    {
        $this->catalog = [$this->model(1, 'Other', 'long', ['tool_use'], $window, $maxOutput)];

        $limit = $this->offered('long')['limit'];

        self::assertSame($expected, $limit['input']);
        $answer = min($limit['output'], 32_000);
        self::assertLessThanOrEqual($window, $limit['input'] - min(20_000, $answer) + $answer);
    }

    /** @return iterable<string, array{int, int, int}> */
    public static function windowsAboveTheWorkingWindow(): iterable
    {
        yield 'a little larger, with long answers' => [262_144, 32_768, 230_144];
        yield 'a little larger, with short answers' => [262_144, 4_096, 256_000];
        yield 'much larger' => [1_048_576, 128_000, 256_000];
    }

    public function testAPriceThatIsNotPerTokenIsLeftOut(): void
    {
        $local = $this->model(1, 'Ollama', 'qwen', ['tool_use'], 128_000, 16_384);
        $local->setInUnit('free');
        $this->catalog = [$local];

        self::assertArrayNotHasKey('cost', $this->config()->forUser(self::USER)['provider']['synaplan']['models']['qwen']);
    }

    public function testAPriceNobodyKnowsIsLeftOut(): void
    {
        $imported = $this->model(1, 'OpenRouter', 'new/model', ['tool_use'], 128_000, 16_384, [0.0, 0.0, 0.0]);
        $imported->setJson([...$imported->getJson(), 'meta' => [...$imported->getJson()['meta'], 'import' => ['priceKnown' => false]]]);
        $this->catalog = [$imported];

        self::assertArrayNotHasKey('cost', $this->offered('new/model'));
    }

    /** A provider announced a price for a date. Billing changes on that day, and the row follows with the next seed. */
    public function testAPriceAnnouncedForADateCountsFromThatDate(): void
    {
        $this->catalog = [$this->model(1, 'Google', 'gemini-3.8-flash', ['tool_use'], 200_000, 64_000, [0.75, 3.75, 0.075])];

        $this->now = '2026-12-31 23:59:59';
        self::assertSame(['input' => 0.825, 'output' => 4.125, 'cache_read' => 0.0825], $this->offered('gemini-3.8-flash')['cost']);
        $this->now = '2027-01-01 00:00:00';
        self::assertSame(['input' => 1.65, 'output' => 8.25, 'cache_read' => 0.165], $this->offered('gemini-3.8-flash')['cost']);
    }

    /** An administrator entered another price. It wins over the row in billing, and it brings no price for cached tokens. */
    public function testThePriceBillingTakesIsTheOneTheClientIsTold(): void
    {
        $this->catalog = [
            $this->model(1, 'TensorX', 'z-ai/glm-5.3', ['tool_use'], 1_048_576, 64_000, [1.75, 4.5, 0.4375]),
            $this->model(2, 'TensorX', 'z-ai/glm-5.3-flash', ['tool_use'], 1_048_576, 64_000, [0.2, 0.5, 0.05]),
        ];
        $this->history[1] = (new ModelPriceHistory())->setPriceIn('2.00000000')->setPriceOut('5.00000000')->setInUnit('per1M')->setOutUnit('per1M');

        self::assertSame(['input' => 2.2, 'output' => 5.5, 'cache_read' => 1.1], $this->offered('z-ai/glm-5.3')['cost']);
        self::assertSame(['input' => 0.22, 'output' => 0.55, 'cache_read' => 0.055], $this->offered('z-ai/glm-5.3-flash')['cost']);
    }

    public function testAPricePerThousandTokensIsConverted(): void
    {
        $dear = $this->model(1, 'Other', 'dear', ['tool_use', 'code'], 200_000, 16_000);
        $dear->setPriceIn(0.002);
        $dear->setInUnit('per1K');
        $dear->setPriceOut(0.008);
        $dear->setOutUnit('per1K');
        $json = $dear->getJson();
        unset($json['cache_read_price_per_1M']);
        $dear->setJson($json);
        $this->catalog = [$dear];

        self::assertSame(['input' => 2.2, 'output' => 8.8, 'cache_read' => 1.1], $this->offered('dear')['cost']);
    }

    public function testTheFeeOfTheProviderIsPartOfThePrice(): void
    {
        $this->catalog = [$this->model(1, 'OpenRouter', 'z-ai/glm-5.3', ['tool_use'], 1_048_576, 64_000, [1.0, 2.0, 0.1])];

        self::assertSame(['input' => 1.155, 'output' => 2.31, 'cache_read' => 0.1155], $this->offered('z-ai/glm-5.3')['cost'], 'the fee of 5 percent, and the markup of 10 on both');
    }

    /**
     * Some providers charge the whole request more from a size on, and the
     * clients drop that price from a configuration. So the work stays below
     * it, with room for the results of one step: the clients condense 20,000
     * tokens before the limit, and only after a step.
     */
    #[DataProvider('dearerAboveASize')]
    public function testTheWorkStaysBelowASizeFromWhichARequestCostsMore(string $service, string $providerId, int $window): void
    {
        $this->claudeAllowed = true;
        $this->catalog = [$this->model(1, $service, $providerId, ['tool_use'], $window, 64_000)];
        $threshold = ModelCatalog::contextPricing($providerId)['threshold_tokens'] ?? null;
        self::assertNotNull($threshold);

        $offered = $this->offered($providerId);

        self::assertLessThanOrEqual($threshold - 40_000, $offered['limit']['input'] - 20_000);
        self::assertSame(['input', 'output', 'cache_read'], array_keys($offered['cost']));
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function dearerAboveASize(): iterable
    {
        yield 'from 100,000 tokens' => ['Anthropic', 'claude-haiku-5-5', 200_000];
        yield 'from 200,000 tokens' => ['xAI', 'grok-4.7', 500_000];
        yield 'from 272,000 tokens' => ['OpenAI', 'gpt-6.1-sol', 1_050_000];
    }

    /**
     * Two services offer one id. The chat completion runs on the person's
     * default, so that is the model whose price and window count.
     */
    public function testTheModelBehindAnIdIsTheOneTheRequestRunsOn(): void
    {
        $this->catalog = [
            $this->model(1, 'TensorX', 'z-ai/glm-5.3', ['tool_use'], 1_048_576, 64_000, [1.0, 2.0, 0.1]),
            $this->model(2, 'Other', 'z-ai/glm-5.3', ['tool_use'], 200_000, 16_000, [3.0, 9.0, 0.3]),
        ];
        self::assertSame('glm-5.3 (TensorX)', $this->offered('z-ai/glm-5.3')['name']);

        $this->defaultModel = 2;

        $offered = $this->offered('z-ai/glm-5.3');
        self::assertSame('glm-5.3 (Other)', $offered['name']);
        self::assertSame(['context' => 200_000, 'output' => 16_000], $offered['limit']);
        self::assertSame(3.3, $offered['cost']['input']);

        $this->catalog[1]->setJson(['features' => [], 'meta' => ['context_window' => 200_000]]);
        self::assertSame([], $this->config()->forUser(self::USER), 'the tool calls would not reach the model that runs');
    }

    /** The id of one model may be the name of a better one. */
    public function testAModelMayAnswerToTheIdOfAnother(): void
    {
        $this->catalog = [
            $this->model(1, 'Groq', 'openai/gpt-oss-120b', ['tool_use'], 131_072, 32_000),
            $this->model(2, 'Cerebras', 'gpt-oss-120b', ['tool_use'], 65_536, 32_000),
        ];

        self::assertSame('gpt-oss-120b (Groq)', $this->offered('gpt-oss-120b')['name']);
        self::assertSame('gpt-oss-120b (Groq)', $this->offered('openai/gpt-oss-120b')['name']);
    }

    /** @param callable(self): void $change */
    #[DataProvider('unfitModels')]
    public function testAModelThatCannotDoTheWorkIsNotOffered(callable $change): void
    {
        $this->catalog = [
            $this->model(1, 'TensorX', 'z-ai/glm-5.3', ['tool_use'], 1_048_576, 64_000),
            $this->model(2, 'Other', 'unfit', ['tool_use'], 200_000, 16_000),
        ];
        self::assertArrayHasKey('unfit', $this->config()->forUser(self::USER)['provider']['synaplan']['models']);

        $change($this);

        self::assertSame(['z-ai/glm-5.3'], array_keys($this->config()->forUser(self::USER)['provider']['synaplan']['models']));
    }

    /** @return iterable<string, array{callable(self): void}> */
    public static function unfitModels(): iterable
    {
        yield 'no tool calls' => [static function (self $test): void { $test->catalog[1]->setJson(['features' => [], 'meta' => ['context_window' => 200_000]]); }];
        yield 'unknown window' => [static function (self $test): void { $test->catalog[1]->setJson(['features' => ['tool_use']]); }];
        yield 'window too small for the instructions' => [static function (self $test): void { $test->catalog[1]->setJson(['features' => ['tool_use'], 'meta' => ['context_window' => 16_000]]); }];
        yield 'provider without a key here' => [static function (self $test): void { $test->unavailable = ['Other']; }];
        yield 'Claude on the key of the installation' => [static function (self $test): void { $test->catalog[1]->setService('Anthropic'); }];
        yield 'Claude through another service' => [static function (self $test): void { $test->catalog[1]->setProviderId('anthropic/claude-opus-5-6'); }];
    }

    public function testClaudeIsOfferedWhereTheAdministratorAllowedIt(): void
    {
        $this->catalog = [$this->model(1, 'Anthropic', 'claude-opus-5-6', ['tool_use'], 1_000_000, 128_000)];
        self::assertSame([], $this->config()->forUser(self::USER));

        $this->claudeAllowed = true;

        self::assertSame('synaplan/claude-opus-5-6', $this->config()->forUser(self::USER)['model']);
    }

    /** An administrator may lock a default the group is not allowed to pick. It runs, so a session can start on it. */
    public function testALockedDefaultOutsideTheAllowListIsOffered(): void
    {
        $this->catalog = [
            $this->model(1, 'A', 'allowed', ['tool_use', 'code'], 200_000, 16_000),
            $this->model(2, 'B', 'locked', ['tool_use'], 200_000, 16_000),
        ];
        $this->forbidden = [2];
        self::assertSame(['allowed'], array_keys($this->config()->forUser(self::USER)['provider']['synaplan']['models']));

        $this->defaultModel = 2;
        $config = $this->config()->forUser(self::USER);

        self::assertSame('synaplan/locked', $config['model']);
        self::assertSame(['locked', 'allowed'], array_keys($config['provider']['synaplan']['models']));
        self::assertSame(1.1, $config['provider']['synaplan']['models']['locked']['cost']['input']);

        $this->catalog[1]->setJson(['features' => [], 'meta' => ['context_window' => 200_000]]);
        self::assertSame('synaplan/allowed', $this->config()->forUser(self::USER)['model'], 'without tool calls it cannot code');
    }

    /** A client asks on every start, and a catalog has more than a hundred models. */
    public function testThePricesOfAllModelsAreAskedForOnce(): void
    {
        $models = array_map(fn (int $id): Model => $this->model($id, 'TensorX', 'model-'.$id, ['tool_use'], 200_000, 16_000), range(1, 50));
        $history = $this->createMock(ModelPriceHistoryRepository::class);
        $history->expects(self::once())->method('findPricesAtTimestamp')->with($models)->willReturn([]);
        $history->expects(self::never())->method('findPriceAtTimestamp');
        $limits = $this->createMock(RateLimitService::class);
        $limits->expects(self::once())->method('getMarkupPercent')->willReturn(10.0);

        self::assertCount(50, (new CodingModelPrices(new PriceSnapshots($history), $limits, new ProviderFee($this->billingSettings(env: []), new NullLogger()), new CachePriceResolver(), new MockClock($this->now)))->ofAll($models));
    }

    public function testTheMainModelFollowsTheSettingThenThePersonThenTheCatalog(): void
    {
        $this->catalog = [
            $this->model(1, 'A', 'general', ['tool_use'], 200_000, 16_000),
            $this->model(2, 'B', 'coder', ['tool_use', 'code'], 200_000, 16_000),
            $this->model(3, 'C', 'mine', ['tool_use'], 200_000, 16_000),
            $this->model(4, 'D', 'z-ai/glm-5.3', ['tool_use'], 200_000, 16_000),
        ];
        $this->defaultModel = 3;

        self::assertSame('synaplan/z-ai/glm-5.3', $this->config()->forUser(self::USER)['model']);
        $this->codingModel = 'retired';
        self::assertSame('synaplan/mine', $this->config()->forUser(self::USER)['model']);
        $this->defaultModel = null;
        self::assertSame('synaplan/coder', $this->config()->forUser(self::USER)['model']);
        array_splice($this->catalog, 1, 1);
        self::assertSame('synaplan/general', $this->config()->forUser(self::USER)['model']);
    }

    /** A name no model has: then both clients name a session with the model it runs on. */
    public function testSideJobsGoToTheModelOfTheSession(): void
    {
        $this->catalog = [$this->model(1, 'TensorX', 'z-ai/glm-5.3', ['tool_use'], 200_000, 16_000)];

        $config = $this->config()->forUser(self::USER);

        self::assertStringStartsWith('synaplan/', $config['small_model']);
        self::assertArrayNotHasKey(substr($config['small_model'], \strlen('synaplan/')), $config['provider']['synaplan']['models']);
    }

    public function testWithoutAFitModelThereIsNothingToConfigure(): void
    {
        self::assertSame([], $this->config()->forUser(self::USER));
        self::assertSame([
            'command' => 'kilo auth login https://synaplan.example',
            'apiBaseUrl' => 'https://synaplan.example/v1',
            'model' => null,
            'models' => [],
        ], (new CodingClientSetup($this->config(), $this->models()))->forUser(self::USER));
    }

    public function testTheAppShowsTheSameModels(): void
    {
        $this->catalog = [
            $this->model(1, 'TensorX', 'z-ai/glm-5.3', ['tool_use'], 1_048_576, 64_000),
            $this->model(2, 'TensorX', 'z-ai/glm-5.3-flash', ['tool_use'], 1_048_576, 64_000, [0.2, 0.5, 0.05]),
        ];

        $setup = (new CodingClientSetup($this->config(), $this->models()))->forUser(self::USER);

        self::assertSame('z-ai/glm-5.3', $setup['model']);
        self::assertCount(2, $setup['models']);
        self::assertSame([
            'id' => 'z-ai/glm-5.3',
            'name' => 'glm-5.3',
            'provider' => 'TensorX',
            'contextWindow' => 1_048_576,
            'workingWindow' => 256_000,
            'maxOutput' => 64_000,
            'vision' => false,
        ], $setup['models'][0]);
    }

    /** @return array<string, mixed> what the client is told about a model */
    private function offered(string $id): array
    {
        return $this->config()->forUser(self::USER)['provider']['synaplan']['models'][$id];
    }

    private function config(): CodingClientConfig
    {
        return new CodingClientConfig($this->models(), $this->prices(), 'https://synaplan.example/');
    }

    private function prices(): CodingModelPrices
    {
        $limits = $this->createStub(RateLimitService::class);
        $limits->method('getMarkupPercent')->willReturn(10.0);
        $fees = new ProviderFee($this->billingSettings(env: [BillingSetting::PROVIDER_FEE_PERCENT->envVar() => '{"openrouter":5}']), new NullLogger());

        $history = $this->createStub(ModelPriceHistoryRepository::class);
        $history->method('findPricesAtTimestamp')->willReturnCallback(fn (): array => $this->history);

        return new CodingModelPrices(new PriceSnapshots($history), $limits, $fees, new CachePriceResolver(), new MockClock($this->now));
    }

    private function models(): CodingModels
    {
        $repository = $this->createStub(ModelRepository::class);
        $repository->method('findActiveByTag')->willReturnCallback(fn (string $tag): array => 'chat' === $tag ? $this->catalog : []);
        $repository->method('findActiveByTagAndIdentity')->willReturnCallback(fn (string $tag, string $id): ?Model => array_find($this->catalog, static fn (Model $model): bool => \in_array($id, [$model->getProviderId(), $model->getName()], true)));
        $repository->method('find')->willReturnCallback(fn (mixed $id): ?Model => array_find($this->catalog, static fn (Model $model): bool => $model->getId() === $id));
        $gate = $this->createStub(OpenAiToolCallingGate::class);
        $gate->method('allows')->willReturnCallback(static fn (Model $model): bool => $model->hasFeature('tool_use'));
        $readiness = $this->createStub(ChatReadinessService::class);
        $readiness->method('modelAvailability')->willReturnCallback(fn (string $service): array => ['available' => !\in_array($service, $this->unavailable, true), 'reason' => null]);
        $gateway = $this->createStub(MessagesGatewayConfig::class);
        $gateway->method('allowOperatorKey')->willReturn($this->claudeAllowed);
        $gateway->method('codingModel')->willReturn($this->codingModel);
        $config = $this->createStub(ModelConfigService::class);
        $config->method('getDefaultModel')->willReturn($this->defaultModel);
        $config->method('getConfiguredDefaultModel')->willReturn($this->defaultModel);

        $policy = $this->createStub(GroupPolicyService::class);
        $policy->method('isModelAllowed')->willReturnCallback(fn (?int $userId, int $modelId): bool => !\in_array($modelId, $this->forbidden, true));
        $policy->method('filterModelsByAllowList')->willReturnCallback(fn (?int $userId, array $rows): array => array_values(array_filter($rows, fn (array $row): bool => !\in_array($row['id'], $this->forbidden, true))));
        $allowList = new ModelAllowListGuard($policy, $config);

        return new CodingModels(new OpenAiModelList($repository, $allowList, $gate), new OpenAiGatewayModels($repository, $config, $allowList), $readiness, $gateway, $config);
    }

    /**
     * @param list<string>               $features
     * @param array{float, float, float} $prices   input, output and cached input, per million tokens
     */
    private function model(int $id, string $service, string $providerId, array $features, int $window, int $maxOutput, array $prices = [1.0, 2.0, 0.1]): Model
    {
        $model = new Model();
        (new \ReflectionProperty(Model::class, 'id'))->setValue($model, $id);
        $model->setService($service);
        $model->setName(basename($providerId));
        $model->setTag('chat');
        $model->setProviderId($providerId);
        $model->setPriceIn($prices[0]);
        $model->setInUnit('per1M');
        $model->setPriceOut($prices[1]);
        $model->setOutUnit('per1M');
        $model->setJson(['features' => $features, 'cache_read_price_per_1M' => $prices[2], 'meta' => ['context_window' => $window, 'max_output' => $maxOutput]]);

        return $model;
    }
}
