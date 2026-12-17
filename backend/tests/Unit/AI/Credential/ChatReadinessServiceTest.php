<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Credential;

use App\AI\Catalog\ProviderCatalog;
use App\AI\Credential\ChatReadinessService;
use App\AI\Credential\ProviderDefaultsService;
use App\AI\Credential\ProviderKeyCatalog;
use App\AI\Provider\AnthropicProvider;
use App\AI\Provider\OllamaProvider;
use App\AI\Service\OllamaModelInventory;
use App\AI\Service\ProviderRegistry;
use App\Entity\Config;
use App\Entity\Model;
use App\Repository\ConfigRepository;
use App\Repository\ModelHealthRepository;
use App\Repository\ModelRepository;
use App\Repository\UserRepository;
use App\Service\ModelConfigService;
use App\Tests\Support\CatalogKeyModels;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Unit tests for {@see ChatReadinessService::isChatReady()}.
 *
 * Regression coverage for the live false positive where every authenticated
 * user saw the "no AI provider connected" banner although their chat worked:
 * readiness only checked the GLOBAL default chat model's provider, while the
 * chat pipeline resolves the model per user (per-user override first).
 *
 * ModelConfigService is final (cannot be mocked), so a real instance is built
 * on mocked repositories; ProviderDefaultsService is final too and never
 * reached by these paths, so a real instance on mocks is safe.
 */
class ChatReadinessServiceTest extends TestCase
{
    private const USER_ID = 42;
    private const USER_MODEL_BID = 7;
    private const GLOBAL_MODEL_BID = 9;

    private ProviderRegistry&MockObject $providerRegistry;
    private ConfigRepository&MockObject $configRepository;
    private ModelRepository&MockObject $modelRepository;

    protected function setUp(): void
    {
        $this->providerRegistry = $this->createMock(ProviderRegistry::class);
        $this->configRepository = $this->createMock(ConfigRepository::class);
        $this->modelRepository = CatalogKeyModels::storedReferences($this->createMock(ModelRepository::class));
    }

    private function service(): ChatReadinessService
    {
        $ollamaModelInventory = new OllamaModelInventory($this->providerRegistry, new ArrayAdapter());

        $modelConfigService = new ModelConfigService(
            $this->configRepository,
            $this->modelRepository,
            $this->createMock(UserRepository::class),
            new ArrayAdapter(),
            $this->providerRegistry,
            $ollamaModelInventory,
            $this->createMock(ModelHealthRepository::class),
            new NullLogger(),
        );

        return new ChatReadinessService(
            $this->providerRegistry,
            new ProviderDefaultsService($this->configRepository, new ArrayAdapter(), new NullLogger(), new ProviderKeyCatalog(ProviderCatalog::builtIn()), ProviderCatalog::builtIn(), CatalogKeyModels::seeded($this->createStub(ModelRepository::class))),
            $modelConfigService,
            $this->modelRepository,
            $ollamaModelInventory,
            new ArrayAdapter(),
            new NullLogger(),
        );
    }

    /**
     * @param array<int, string> $bindings    ownerId => provider service of the bound CHAT model
     * @param array<int, string> $providerIds ownerId => provider model id of the bound CHAT model
     */
    private function givenDefaultChatBindings(array $bindings, array $providerIds = []): void
    {
        $bidByOwner = [
            self::USER_ID => self::USER_MODEL_BID,
            0 => self::GLOBAL_MODEL_BID,
        ];

        $this->configRepository->method('findOneBy')->willReturnCallback(
            function (array $criteria) use ($bindings, $bidByOwner): ?Config {
                $ownerId = $criteria['ownerId'] ?? null;
                if ('DEFAULTMODEL' !== ($criteria['group'] ?? null) || 'CHAT' !== ($criteria['setting'] ?? null)) {
                    return null;
                }
                if (!isset($bindings[$ownerId])) {
                    return null;
                }

                $config = new Config();
                $config->setOwnerId((int) $ownerId);
                $config->setGroup('DEFAULTMODEL');
                $config->setSetting('CHAT');
                $config->setValue((string) $bidByOwner[$ownerId]);

                return $config;
            }
        );

        $modelsByBid = [];
        foreach ($bindings as $ownerId => $serviceName) {
            $model = new Model();
            $model->setService($serviceName);
            $model->setProviderId($providerIds[$ownerId] ?? '');
            $modelsByBid[$bidByOwner[$ownerId]] = $model;
        }

        $this->modelRepository->method('find')->willReturnCallback(
            static fn ($bid): ?Model => $modelsByBid[(int) $bid] ?? null
        );
    }

    public function testUserWithWorkingOverrideIsReadyEvenThoughGlobalDefaultIsBroken(): void
    {
        $this->givenDefaultChatBindings([
            self::USER_ID => 'Anthropic',
            0 => 'Ollama',
        ]);

        $availability = ['anthropic' => true, 'ollama' => false];

        $this->assertTrue(
            $this->service()->isChatReady($availability, null, self::USER_ID),
            'A user whose own default chat model has a usable provider must be ready, regardless of the global default.'
        );
    }

    public function testGlobalDefaultOnBrokenProviderIsNotReadyWithoutUserOverride(): void
    {
        $this->givenDefaultChatBindings([
            0 => 'Ollama',
        ]);

        $availability = ['anthropic' => true, 'ollama' => false];

        $this->assertFalse(
            $this->service()->isChatReady($availability, null, self::USER_ID),
            'Without a per-user override the global default applies — its provider is down, so chat is not ready.'
        );
        $this->assertFalse(
            $this->service()->isChatReady($availability),
            'The install-level (global) readiness must also report not ready.'
        );
    }

    public function testGlobalDefaultWithUsableProviderIsReady(): void
    {
        $this->givenDefaultChatBindings([
            0 => 'Groq',
        ]);

        $this->assertTrue($this->service()->isChatReady(['groq' => true], null, self::USER_ID));
    }

    public function testFallsBackToAnyChatProviderWhenBindingDoesNotResolve(): void
    {
        $this->givenDefaultChatBindings([]);
        $this->providerRegistry->expects($this->once())
            ->method('getAvailableProviders')
            ->with('chat', false)
            ->willReturn(['Groq']);

        $this->assertTrue($this->service()->isChatReady(['groq' => true]));
    }

    public function testNotReadyWhenNothingIsSetAndNoProviderIsUsable(): void
    {
        $this->givenDefaultChatBindings([]);
        $this->providerRegistry->expects($this->once())
            ->method('getAvailableProviders')
            ->with('chat', false)
            ->willReturn([]);

        $this->assertFalse($this->service()->isChatReady([]));
    }

    public function testBuiltInTestProviderDoesNotCountAsReady(): void
    {
        $this->givenDefaultChatBindings([
            0 => 'test',
        ]);
        $this->providerRegistry->expects($this->once())
            ->method('getAvailableProviders')
            ->with('chat', false)
            ->willReturn([]);

        $this->assertFalse(
            $this->service()->isChatReady(['test' => true, 'anthropic' => false]),
            'The demo TestProvider must not make the setup page claim AI is ready.'
        );
    }

    public function testModelAvailabilitySkipsOllamaInventoryWhenOllamaServerIsDown(): void
    {
        $ollama = $this->createMock(OllamaProvider::class);
        $ollama->expects($this->once())->method('isAvailable')->willReturn(false);
        $ollama->method('getDisplayName')->willReturn('Ollama');
        $ollama->expects($this->never())->method('hasModel');

        $this->providerRegistry->method('getUniqueProviders')->willReturn(['ollama' => $ollama]);

        $service = $this->service();

        $this->assertSame(
            ['available' => false, 'reason' => 'provider_unavailable'],
            $service->modelAvailability('Ollama', 'bge-m3'),
        );
        $this->assertSame(
            ['available' => false, 'reason' => 'provider_unavailable'],
            $service->modelAvailability('Ollama', 'gpt-oss:20b'),
        );
    }

    public function testModelAvailabilityStillChecksPulledOllamaModelWhenServerIsUpWithoutChatModel(): void
    {
        $this->givenDefaultChatBindings([]);

        $ollama = $this->createMock(OllamaProvider::class);
        $ollama->expects($this->once())->method('isAvailable')->willReturn(true);
        $ollama->method('getDisplayName')->willReturn('Ollama');
        $ollama->method('hasModel')->willReturnCallback(
            static fn (string $model): bool => 'bge-m3' === $model
        );

        $this->providerRegistry->method('getUniqueProviders')->willReturn(['ollama' => $ollama]);

        $service = $this->service();
        $availability = $service->providerAvailability();

        $this->assertFalse($availability['ollama'], 'Chat availability is false while no Ollama chat model is pulled.');
        $this->assertSame(
            ['available' => true, 'reason' => null],
            $service->modelAvailability('Ollama', 'bge-m3', $availability),
        );
        $this->assertSame(
            ['available' => false, 'reason' => 'not_pulled'],
            $service->modelAvailability('Ollama', 'gpt-oss:20b', $availability),
        );
    }

    /**
     * The live lockout: the global default chat model is on a cloud provider,
     * the recommended Ollama chat model is not pulled, and a member bound chat
     * to an Ollama model that is pulled. The snapshot marks Ollama unusable for
     * the whole install, yet that member's chat works and must not be blocked.
     */
    public function testUserWithPulledOwnOllamaModelIsReadyWhileInstallSnapshotMarksOllamaUnusable(): void
    {
        $this->givenDefaultChatBindings(
            [self::USER_ID => 'Ollama', 0 => 'Anthropic'],
            [self::USER_ID => 'gpt-oss:120b', 0 => 'claude-sonnet'],
        );
        $this->givenOllamaServer(reachable: true, pulled: ['gpt-oss:120b']);

        $service = $this->service();

        $this->assertFalse(
            $service->providerAvailability()['ollama'],
            'Precondition: the install-wide Ollama chat model is not pulled.',
        );
        $this->assertTrue(
            $service->isChatReady(userId: self::USER_ID),
            'A member whose own Ollama chat model is pulled can chat.',
        );
    }

    /**
     * Model resolution skips an unpulled Ollama model and falls back to the
     * next usable binding, so readiness follows the model the member actually
     * gets: the global default on a provider that answers.
     */
    public function testUserWithUnpulledOwnOllamaModelFallsBackToAUsableGlobalDefault(): void
    {
        $this->givenDefaultChatBindings(
            [self::USER_ID => 'Ollama', 0 => 'Anthropic'],
            [self::USER_ID => 'gpt-oss:120b', 0 => 'claude-sonnet'],
        );
        $this->givenOllamaServer(reachable: true, pulled: [], cloudProviders: ['anthropic' => true]);

        $service = $this->service();

        $this->assertSame('anthropic', $service->defaultChatService(self::USER_ID));
        $this->assertTrue(
            $service->isChatReady(userId: self::USER_ID),
            'Chat answers through the global default, so it is ready.',
        );
    }

    /**
     * Nothing else answers, so resolution hands back the member's own binding
     * and readiness must judge that model: not pulled means not ready.
     */
    public function testUserWithUnpulledOwnOllamaModelIsNotReady(): void
    {
        $this->givenDefaultChatBindings(
            [self::USER_ID => 'Ollama', 0 => 'Anthropic'],
            [self::USER_ID => 'gpt-oss:120b', 0 => 'claude-sonnet'],
        );
        $this->givenOllamaServer(reachable: true, pulled: []);

        $this->assertFalse(
            $this->service()->isChatReady(userId: self::USER_ID),
            'An Ollama model that is not pulled cannot answer, so chat is not ready.',
        );
    }

    public function testUserWithOwnOllamaModelIsNotReadyWhileOllamaServerIsDown(): void
    {
        $this->givenDefaultChatBindings(
            [self::USER_ID => 'Ollama', 0 => 'Anthropic'],
            [self::USER_ID => 'gpt-oss:120b', 0 => 'claude-sonnet'],
        );
        $this->givenOllamaServer(reachable: false, pulled: ['gpt-oss:120b']);

        $this->assertFalse(
            $this->service()->isChatReady(userId: self::USER_ID),
            'A pulled model on a server that does not answer cannot serve chat.',
        );
    }

    public function testExplicitServiceKeepsTheProviderLevelAnswer(): void
    {
        $this->givenDefaultChatBindings(
            [self::USER_ID => 'Ollama'],
            [self::USER_ID => 'gpt-oss:120b'],
        );
        $this->givenOllamaServer(reachable: true, pulled: ['gpt-oss:120b']);

        $this->assertFalse(
            $this->service()->isChatReady(['ollama' => false], 'ollama', self::USER_ID),
            'A caller that names the service judges by the availability it passed, as the repair path does.',
        );
    }

    /**
     * @param list<string>        $pulled         Ollama model names the server reports as pulled
     * @param array<string, bool> $cloudProviders lowercase provider name => has working credentials
     */
    private function givenOllamaServer(bool $reachable, array $pulled, array $cloudProviders = []): void
    {
        $ollama = $this->createStub(OllamaProvider::class);
        $ollama->method('isAvailable')->willReturn($reachable);
        $ollama->method('getName')->willReturn('ollama');
        $ollama->method('getDisplayName')->willReturn('Ollama');
        $ollama->method('hasModel')->willReturnCallback(
            static fn (string $model): bool => in_array($model, $pulled, true)
        );

        $providers = ['ollama' => $ollama];
        foreach ($cloudProviders as $name => $available) {
            $provider = $this->createStub(AnthropicProvider::class);
            $provider->method('isAvailable')->willReturn($available);
            $provider->method('getName')->willReturn($name);
            $provider->method('getDisplayName')->willReturn(ucfirst($name));
            $providers[$name] = $provider;
        }

        $this->providerRegistry->method('getUniqueProviders')->willReturn($providers);
    }
}
