<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\CodingClient;

use App\AI\Credential\ChatReadinessService;
use App\Entity\Model;
use App\Repository\ModelRepository;
use App\Service\Api\OpenAiToolCallingGate;
use App\Service\CodingClient\CodingClientConfig;
use App\Service\CodingClient\CodingClientSetup;
use App\Service\CodingClient\CodingModels;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use App\Service\ModelConfigService;
use App\Service\RateLimitService;
use App\Service\Usage\CachePriceResolver;
use App\Tests\Support\OpenAiGatewayDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which models a coding client is offered, and what it is told about them. */
final class CodingClientConfigTest extends TestCase
{
    use OpenAiGatewayDoubles;

    private const USER = 7;

    /** @var list<Model> */
    private array $catalog = [];
    private string $codingModel = 'z-ai/glm-5.3';
    private ?int $defaultModel = null;
    private bool $claudeAllowed = false;
    /** @var list<string> services without a key on this installation */
    private array $unavailable = [];

    public function testTheClientGetsAProviderItCanUseAsItIs(): void
    {
        $this->catalog = [
            $this->model(1, 'TensorX', 'z-ai/glm-5.3', ['tool_use', 'code'], 1_048_576, 64_000, [1.75, 4.5, 0.4375]),
            $this->model(2, 'TensorX', 'z-ai/glm-5.3-flash', ['tool_use', 'vision'], 1_048_576, 64_000, [0.2, 0.5, 0.05]),
        ];

        self::assertSame([
            'model' => 'synaplan/z-ai/glm-5.3',
            'small_model' => 'synaplan/z-ai/glm-5.3-flash',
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

    public function testAPriceThatIsNotPerTokenIsLeftOut(): void
    {
        $local = $this->model(1, 'Ollama', 'qwen', ['tool_use'], 128_000, 16_384);
        $local->setInUnit('free');
        $this->catalog = [$local];

        self::assertArrayNotHasKey('cost', $this->config()->forUser(self::USER)['provider']['synaplan']['models']['qwen']);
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

    public function testSideJobsStayWithTheServiceOfTheMainModel(): void
    {
        $this->catalog = [
            $this->model(1, 'TensorX', 'z-ai/glm-5.3', ['tool_use'], 200_000, 16_000, [1.75, 4.5, 0.4]),
            $this->model(2, 'Other', 'cheaper elsewhere', ['tool_use'], 200_000, 16_000, [0.01, 0.01, 0.01]),
            $this->model(3, 'TensorX', 'no price', ['tool_use'], 200_000, 16_000, [0.0, 0.0, 0.0]),
        ];

        self::assertSame('synaplan/z-ai/glm-5.3', $this->config()->forUser(self::USER)['small_model']);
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
        $this->catalog = [$this->model(1, 'TensorX', 'z-ai/glm-5.3', ['tool_use'], 1_048_576, 64_000)];

        $setup = (new CodingClientSetup($this->config(), $this->models()))->forUser(self::USER);

        self::assertSame('z-ai/glm-5.3', $setup['model']);
        self::assertSame([[
            'id' => 'z-ai/glm-5.3',
            'name' => 'glm-5.3',
            'provider' => 'TensorX',
            'contextWindow' => 1_048_576,
            'workingWindow' => 256_000,
            'maxOutput' => 64_000,
            'vision' => false,
        ]], $setup['models']);
    }

    private function config(): CodingClientConfig
    {
        $limits = $this->createStub(RateLimitService::class);
        $limits->method('getMarkupPercent')->willReturn(10.0);

        return new CodingClientConfig($this->models(), $limits, new CachePriceResolver(), 'https://synaplan.example/');
    }

    private function models(): CodingModels
    {
        $repository = $this->createStub(ModelRepository::class);
        $repository->method('findActiveByTag')->willReturnCallback(fn (string $tag): array => 'chat' === $tag ? $this->catalog : []);
        $gate = $this->createStub(OpenAiToolCallingGate::class);
        $gate->method('allows')->willReturnCallback(static fn (Model $model): bool => $model->hasFeature('tool_use'));
        $readiness = $this->createStub(ChatReadinessService::class);
        $readiness->method('modelAvailability')->willReturnCallback(fn (string $service): array => ['available' => !\in_array($service, $this->unavailable, true), 'reason' => null]);
        $gateway = $this->createStub(MessagesGatewayConfig::class);
        $gateway->method('allowOperatorKey')->willReturn($this->claudeAllowed);
        $gateway->method('codingModel')->willReturn($this->codingModel);
        $config = $this->createStub(ModelConfigService::class);
        $config->method('getDefaultModel')->willReturn($this->defaultModel);

        return new CodingModels($this->modelList($repository, $gate), $readiness, $gateway, $config);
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
