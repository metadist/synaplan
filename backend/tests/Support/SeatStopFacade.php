<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\AI\Credential\HiggsfieldCredentialResolver;
use App\AI\Health\ModelHealthRecorder;
use App\AI\Interface\ChatProviderInterface;
use App\AI\Pipeline\AiCall;
use App\AI\Pipeline\AiCallHookInterface;
use App\AI\Pipeline\AiCallPipeline;
use App\AI\Pipeline\AiCallResult;
use App\AI\Pipeline\AsAiCallHook;
use App\AI\Pipeline\Hook\SeatModelHook;
use App\AI\Service\AiFacade;
use App\AI\Service\ProviderRegistry;
use App\Entity\Model;
use App\Repository\ModelRepository;
use App\Service\Billing\SeatChatCall;
use App\Service\Billing\SeatModelPolicy;
use App\Service\Email\InternalEmailService;
use App\Service\File\UserUploadPathBuilder;
use App\Service\Infrastructure\CircuitBreaker;
use App\Service\ModelConfigService;
use App\Service\Notification\DiscordNotificationService;
use App\Service\Usage\AiChatUsageMeter;
use App\Service\Usage\TranscriptionUsageRecorder;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * The real facade over the real pipeline with the seat stop in it, and a
 * chat provider of the test that counts its calls.
 *
 * The provider is called `house` and answers with `house-model` when a call
 * names none. `house` is a frontier service in the settings of
 * {@see SeatModelDoubles}, so `house-model` is for PRO only unless the
 * test stores a plan for it. Nothing leaves the process. A test reads how often the
 * provider was called from {@see $providerCalls}, how each call ended from
 * {@see $outcomes}, and how often a usage row was asked for from
 * {@see $usageRecords}.
 */
trait SeatStopFacade
{
    use SeatModelDoubles;

    private const HOUSE = 'house';
    private const HOUSE_MODEL = 'house-model';

    /** How often the provider was called, by the buffered and the streamed path together. */
    private int $providerCalls = 0;

    /** @var list<string> the model each provider call was sent with, `(none)` when the call named none */
    private array $sentModels = [];

    /** @var list<string> how each call of the pipeline ended */
    private array $outcomes = [];

    /** How often the facade asked for a usage row. */
    private int $usageRecords = 0;

    /**
     * @param list<string> $chatRows `provider:model` of each model the catalog has a chat row for
     */
    private function facadeWithTheSeatStop(SeatModelPolicy $policy, array $chatRows = [], ?LoggerInterface $logger = null, ?ModelRepository $catalog = null): AiFacade
    {
        $provider = $this->houseProvider();
        $registry = $this->createStub(ProviderRegistry::class);
        $registry->method('getChatProvider')->willReturn($provider);
        $config = $this->createStub(ModelConfigService::class);
        $config->method('getDefaultProvider')->willReturn(self::HOUSE);

        $facade = new AiFacade(
            $registry,
            $config,
            $this->createStub(CircuitBreaker::class),
            new NullLogger(),
            $this->createStub(UserUploadPathBuilder::class),
            $this->createStub(DiscordNotificationService::class),
            $this->createStub(InternalEmailService::class),
            $this->createStub(CacheInterface::class),
            $this->createStub(CacheItemPoolInterface::class),
            $this->createStub(HiggsfieldCredentialResolver::class),
            $this->createStub(TranscriptionUsageRecorder::class),
            $this->createStub(ModelHealthRecorder::class),
            '/tmp',
        );
        $meter = $this->createStub(AiChatUsageMeter::class);
        $meter->method('record')->willReturnCallback(function (): null {
            ++$this->usageRecords;

            return null;
        });
        $facade->setUsageMeter($meter);
        $facade->setPipeline(new AiCallPipeline([
            new SeatModelHook(new SeatChatCall($policy, $catalog ?? $this->chatCatalog($chatRows), $logger ?? new NullLogger())),
            $this->outcomeRecorder(),
        ]));

        return $facade;
    }

    /**
     * @param list<string> $chatRows
     */
    private function chatCatalog(array $chatRows): ModelRepository
    {
        $byId = [];
        $ids = [];
        foreach ($chatRows as $key) {
            [$service, $providerId] = explode(':', $key, 2);
            $id = count($byId) + 1;
            $byId[$id] = self::modelRow($providerId, 'chat', $service);
            $ids[$key] = $id;
        }
        $catalog = $this->createStub(ModelRepository::class);
        $catalog->method('findIdByServiceProviderIdAndTag')->willReturnCallback(
            static fn (string $service, string $providerId, string $tag): ?int => 'chat' === $tag ? $ids[strtolower($service).':'.strtolower($providerId)] ?? null : null
        );
        $catalog->method('find')->willReturnCallback(static fn (mixed $id): ?Model => $byId[$id] ?? null);

        return $catalog;
    }

    /** A hook at the end of the pipeline that notes how each call ended. */
    private function outcomeRecorder(): AiCallHookInterface
    {
        $note = function (string $outcome): void {
            $this->outcomes[] = $outcome;
        };

        return new #[AsAiCallHook(priority: 100)] class($note) implements AiCallHookInterface {
            /** @param \Closure(string): void $note */
            public function __construct(private readonly \Closure $note)
            {
            }

            public function before(AiCall $call): AiCall
            {
                return $call;
            }

            public function after(AiCall $call, AiCallResult $result): void
            {
                ($this->note)($result->outcome->value);
            }
        };
    }

    private function houseProvider(): ChatProviderInterface
    {
        $count = function (array $options): void {
            ++$this->providerCalls;
            $this->sentModels[] = is_string($options['model'] ?? null) ? $options['model'] : '(none)';
        };

        return new class(self::HOUSE, self::HOUSE_MODEL, $count) implements ChatProviderInterface {
            /** @param \Closure(array<string, mixed>): void $count */
            public function __construct(
                private readonly string $name,
                private readonly string $model,
                private readonly \Closure $count,
            ) {
            }

            public function chat(array $messages, array $options = []): array
            {
                ($this->count)($options);

                return ['content' => 'an answer of the house', 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2, 'cached_tokens' => 0, 'cache_creation_tokens' => 0]];
            }

            public function chatStream(array $messages, callable $callback, array $options = []): array
            {
                ($this->count)($options);
                $callback('an answer of the house');

                return ['usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2, 'cached_tokens' => 0, 'cache_creation_tokens' => 0]];
            }

            public function getName(): string
            {
                return $this->name;
            }

            public function getDisplayName(): string
            {
                return $this->name;
            }

            public function getDescription(): string
            {
                return '';
            }

            public function getCapabilities(): array
            {
                return ['chat'];
            }

            public function getDefaultModels(): array
            {
                return ['chat' => $this->model];
            }

            public function getStatus(): array
            {
                return [];
            }

            public function isAvailable(): bool
            {
                return true;
            }

            public function getRequiredEnvVars(): array
            {
                return [];
            }
        };
    }
}
