<?php

namespace App\Tests\Unit;

use App\AI\Interface\ProviderMetadataInterface;
use App\AI\Service\OllamaModelInventory;
use App\AI\Service\ProviderRegistry;
use App\Entity\Config;
use App\Entity\GroupConfig;
use App\Entity\GroupMember;
use App\Entity\Model;
use App\Model\ModelCatalog;
use App\Repository\ConfigRepository;
use App\Repository\GroupConfigRepository;
use App\Repository\GroupMemberRepository;
use App\Repository\ModelHealthRepository;
use App\Repository\ModelRepository;
use App\Repository\UserRepository;
use App\Service\Config\LayeredConfigResolver;
use App\Service\Iam\AuditLogWriter;
use App\Service\Iam\IamConfig;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\ModelConfigService;
use App\Tests\Support\CatalogKeyModels;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;

class ModelConfigServiceTest extends TestCase
{
    // Intersection types so PHPStan understands that the mocks expose
    // PHPUnit's `expects()`/`method()`. The previous concrete-only typing
    // forced phpstan-baseline.neon to swallow ~50 "undefined method"
    // entries for this file (Copilot review on PR #986).
    private ConfigRepository&MockObject $configRepository;
    private ModelRepository&MockObject $modelRepository;
    private UserRepository&MockObject $userRepository;
    private CacheItemPoolInterface&MockObject $cache;
    private ProviderRegistry&MockObject $providerRegistry;
    private OllamaModelInventory&MockObject $ollamaModelInventory;
    private ModelHealthRepository&MockObject $modelHealthRepository;
    private ModelConfigService $service;
    private CacheItemInterface&MockObject $cacheItem;

    protected function setUp(): void
    {
        $this->configRepository = $this->createMock(ConfigRepository::class);
        $this->modelRepository = CatalogKeyModels::seeded($this->createMock(ModelRepository::class));
        $this->userRepository = $this->createMock(UserRepository::class);
        $this->cache = $this->createMock(CacheItemPoolInterface::class);
        $this->providerRegistry = $this->createMock(ProviderRegistry::class);
        $this->cacheItem = $this->createMock(CacheItemInterface::class);

        // Default: return some available providers for fallback tests
        $this->providerRegistry->method('getAvailableProviders')
            ->willReturn(['openai', 'groq']);

        $this->ollamaModelInventory = $this->createMock(OllamaModelInventory::class);

        $this->modelHealthRepository = $this->createMock(ModelHealthRepository::class);
        $this->modelHealthRepository->method('findOfflineModelIds')->willReturn([]);

        $this->service = new ModelConfigService(
            $this->configRepository,
            $this->modelRepository,
            $this->userRepository,
            $this->cache,
            $this->providerRegistry,
            $this->ollamaModelInventory,
            $this->modelHealthRepository,
            new NullLogger(),
        );
    }

    public function testGetDefaultProviderWithUserSpecificConfig(): void
    {
        $userId = 1;
        $capability = 'chat';
        $expectedProvider = 'openai';

        // Mock cache miss
        $this->cacheItem->method('isHit')->willReturn(false);
        $this->cache->method('getItem')->willReturn($this->cacheItem);

        // Mock user-specific config
        $config = $this->createMock(Config::class);
        $config->method('getValue')->willReturn($expectedProvider);

        $this->configRepository
            ->expects($this->once())
            ->method('findByOwnerGroupAndSetting')
            ->with($userId, 'ai', 'default_chat_provider')
            ->willReturn($config);

        $result = $this->service->getDefaultProvider($userId, $capability);

        $this->assertEquals($expectedProvider, $result);
    }

    public function testGetDefaultProviderWithGlobalConfig(): void
    {
        $userId = 1;
        $capability = 'chat';
        $expectedProvider = 'claude';

        // Mock cache miss
        $this->cacheItem->method('isHit')->willReturn(false);
        $this->cache->method('getItem')->willReturn($this->cacheItem);

        // Mock no user-specific config, but global config exists
        $this->configRepository
            ->expects($this->exactly(2))
            ->method('findByOwnerGroupAndSetting')
            ->willReturnCallback(function ($ownerId, $group, $setting) use ($expectedProvider) {
                if (0 === $ownerId) {
                    $config = $this->createMock(Config::class);
                    $config->method('getValue')->willReturn($expectedProvider);

                    return $config;
                }

                return null;
            });

        $result = $this->service->getDefaultProvider($userId, $capability);

        $this->assertEquals($expectedProvider, $result);
    }

    public function testGetDefaultProviderFallback(): void
    {
        $userId = 1;
        $capability = 'chat';

        // Mock cache miss
        $this->cacheItem->method('isHit')->willReturn(false);
        $this->cache->method('getItem')->willReturn($this->cacheItem);

        // Mock no config found
        $this->configRepository
            ->method('findByOwnerGroupAndSetting')
            ->willReturn(null);

        $result = $this->service->getDefaultProvider($userId, $capability);

        $this->assertEquals('test', $result);
    }

    public function testGetDefaultProviderFromCache(): void
    {
        $userId = 1;
        $capability = 'chat';
        $cachedProvider = 'cached_openai';

        // Mock cache hit
        $this->cacheItem->method('isHit')->willReturn(true);
        $this->cacheItem->method('get')->willReturn($cachedProvider);
        $this->cache->method('getItem')->willReturn($this->cacheItem);

        // Should not call repository
        $this->configRepository
            ->expects($this->never())
            ->method('findByOwnerGroupAndSetting');

        $result = $this->service->getDefaultProvider($userId, $capability);

        $this->assertEquals($cachedProvider, $result);
    }

    public function testGetDefaultModelWithUserConfig(): void
    {
        $capability = 'CHAT';
        $userId = 1;
        $expectedModelId = 42;

        $this->givenModels([$expectedModelId => 'Ollama']);

        // Mock user-specific config
        $config = $this->createMock(Config::class);
        $config->method('getValue')->willReturn((string) $expectedModelId);

        $this->configRepository
            ->expects($this->once())
            ->method('findOneBy')
            ->with([
                'ownerId' => $userId,
                'group' => 'DEFAULTMODEL',
                'setting' => 'CHAT',
            ])
            ->willReturn($config);

        $result = $this->service->getDefaultModel($capability, $userId);

        $this->assertEquals($expectedModelId, $result);
    }

    public function testGetDefaultModelWithGlobalConfig(): void
    {
        $capability = 'CHAT';
        $userId = 1;
        $expectedModelId = 99;

        // Mock no user config, but global config exists
        $globalConfig = $this->createMock(Config::class);
        $globalConfig->method('getValue')->willReturn((string) $expectedModelId);

        $this->configRepository
            ->expects($this->exactly(2))
            ->method('findOneBy')
            ->willReturnCallback(function ($criteria) use ($globalConfig) {
                if (0 === $criteria['ownerId']) {
                    return $globalConfig;
                }

                return null;
            });

        $result = $this->service->getDefaultModel($capability, $userId);

        $this->assertEquals($expectedModelId, $result);
    }

    /** The planner, reader and checker are instance settings (§0 #20): a member's row is not read. */
    public function testGetDefaultModelIgnoresAPersonalRowForAnInstanceSlot(): void
    {
        foreach (['PLAN', 'READ', 'VERIFY'] as $slot) {
            $configs = $this->createMock(ConfigRepository::class);
            $configs->method('findOneBy')->willReturnCallback(function (array $criteria): Config {
                self::assertSame(0, $criteria['ownerId'], 'only the instance row is read');
                $row = $this->createMock(Config::class);
                $row->method('getValue')->willReturn('99');

                return $row;
            });
            $service = new ModelConfigService($configs, $this->modelRepository, $this->userRepository, $this->cache, $this->providerRegistry, $this->ollamaModelInventory, $this->modelHealthRepository, new NullLogger());

            $this->assertSame(99, $service->getDefaultModel($slot, 1), $slot);
        }
    }

    /** With the layered config, the chain is asked without the personal row for an instance slot only. */
    public function testTheConfigChainLeavesThePersonalRowOutForAnInstanceSlotOnly(): void
    {
        $asked = [];
        $resolver = $this->createMock(LayeredConfigResolver::class);
        $resolver->method('chain')->willReturnCallback(
            static function (?int $userId, string $group, string $setting, bool $personal = true) use (&$asked): array {
                $asked[$setting] = $personal;

                return ['99'];
            }
        );
        $service = new ModelConfigService($this->configRepository, $this->modelRepository, $this->userRepository, $this->cache, $this->providerRegistry, $this->ollamaModelInventory, $this->modelHealthRepository, new NullLogger(), $resolver);

        foreach (['PLAN', 'READ', 'VERIFY', 'CHAT'] as $slot) {
            $this->assertSame(99, $service->getDefaultModel($slot, 1), $slot);
        }
        $this->assertSame(['PLAN' => false, 'READ' => false, 'VERIFY' => false, 'CHAT' => true], $asked);
    }

    public function testGetDefaultModelReturnsNullWhenNotFound(): void
    {
        $capability = 'CHAT';
        $userId = 1;

        $this->configRepository
            ->method('findOneBy')
            ->willReturn(null);

        $result = $this->service->getDefaultModel($capability, $userId);

        $this->assertNull($result);
    }

    /**
     * The failure this guards against: an install whose first API key arrives
     * AFTER the first account was created. resetUserDefaults() has already
     * written the code-recommended per-user bindings, the key-save path repairs
     * only the global row, and the user is left pointed at a provider they
     * never configured — chat fails and the setup banner keeps asking for a
     * provider that is plainly connected.
     */
    public function testGetDefaultModelSkipsAUserOverrideWhoseProviderHasNoKey(): void
    {
        $this->givenModels([249 => 'Anthropic', 9 => 'Groq']);
        $this->givenUsableProviders(['groq']);
        $this->givenDefaultModelRows([1 => 249, 0 => 9]);

        self::assertSame(9, $this->service->getDefaultModel('CHAT', 1));
    }

    public function testGetDefaultModelKeepsAUserOverrideWhoseProviderHasAKey(): void
    {
        $this->givenModels([249 => 'Anthropic', 9 => 'Groq']);
        $this->givenUsableProviders(['anthropic', 'groq']);
        $this->givenDefaultModelRows([1 => 249, 0 => 9]);

        self::assertSame(249, $this->service->getDefaultModel('CHAT', 1));
    }

    /**
     * Nothing is usable, so the global default is no better than the user's own
     * binding. Keep the configured one rather than shuffling to an equally
     * dead alternative.
     */
    public function testGetDefaultModelKeepsTheUserOverrideWhenTheGlobalDefaultIsAlsoUnusable(): void
    {
        $this->givenModels([249 => 'Anthropic', 255 => 'OpenAI']);
        $this->givenUsableProviders(['groq']);
        $this->givenDefaultModelRows([1 => 249, 0 => 255]);

        self::assertSame(249, $this->service->getDefaultModel('CHAT', 1));
    }

    /**
     * An empty registry means "cannot tell", not "nothing works" — a bare
     * ProviderRegistry must never be the reason a configured default is
     * replaced.
     */
    public function testGetDefaultModelKeepsTheUserOverrideWhenNoProviderIsRegistered(): void
    {
        $this->givenModels([249 => 'Anthropic', 9 => 'Groq']);
        $this->givenUsableProviders([]);
        $this->givenDefaultModelRows([1 => 249, 0 => 9]);

        self::assertSame(249, $this->service->getDefaultModel('CHAT', 1));
    }

    /**
     * The test catalog binds capabilities to negative placeholder BIDs that
     * have no BMODELS row. Those mean "let the provider registry decide" and
     * must resolve unchanged.
     */
    public function testGetDefaultModelKeepsAnOverridePointingAtAPlaceholderId(): void
    {
        $this->givenModels([]);
        $this->givenDefaultModelRows([1 => -1, 0 => 9]);

        self::assertSame(-1, $this->service->getDefaultModel('CHAT', 1));
    }

    /**
     * S5 wires LayeredConfigResolver + GroupPolicyService into getDefaultModel.
     * The policy parser must still accept TestProvider placeholder BIDs (-1…-7)
     * or CI/E2E silently route at a cloud model (HuggingFace 401 on #1719).
     */
    public function testGetDefaultModelKeepsPlaceholderIdThroughGroupPolicyParser(): void
    {
        $resolver = $this->createMock(LayeredConfigResolver::class);
        $resolver->method('chain')->with(1, 'DEFAULTMODEL', 'CHAT')->willReturn(['-1']);
        $resolver->method('allowedCatalogKeys')->willReturn([]);

        $policy = new GroupPolicyService(
            $resolver,
            $this->createMock(GroupConfigRepository::class),
            $this->configRepository,
            $this->modelRepository,
            $this->createMock(AuditLogWriter::class),
        );

        $this->service = new ModelConfigService(
            $this->configRepository,
            $this->modelRepository,
            $this->userRepository,
            $this->cache,
            $this->providerRegistry,
            $this->ollamaModelInventory,
            $this->modelHealthRepository,
            new NullLogger(),
            $resolver,
            $policy,
        );
        $this->givenModels([]);

        self::assertSame(-1, $this->service->getDefaultModel('CHAT', 1));
    }

    /**
     * #2103: a locked instance chat default answers even when the member's
     * allow-list does not contain it. The settings payload names that same id.
     */
    public function testLockedDefaultWinsOverTheAllowList(): void
    {
        $this->wireAllowList(locked: true, allowedIds: [76, 257], chain: ['249'], source: 'admin');
        $this->givenModels([249 => 'Anthropic', 76 => 'Groq']);
        $this->givenUsableProviders(['anthropic', 'groq']);

        self::assertSame(249, $this->service->getDefaultModel('CHAT', 1));
        self::assertSame(
            ['id' => 249, 'source' => 'admin', 'locked' => true],
            $this->service->reportedDefault('CHAT', 1),
        );
    }

    /**
     * #2104: a personal default outside the allow-list is not the effective
     * default. Generation and the settings payload both name the next allowed id.
     */
    public function testPersonalDefaultOutsideTheAllowListIsSkipped(): void
    {
        $this->wireAllowList(locked: false, allowedIds: [76, 257], chain: ['324', '76'], source: 'group');
        $this->givenModels([324 => 'Groq', 76 => 'Groq']);
        $this->givenUsableProviders(['groq']);

        self::assertSame(76, $this->service->getDefaultModel('CHAT', 1));
        self::assertSame(
            ['id' => 76, 'source' => 'group', 'locked' => false],
            $this->service->reportedDefault('CHAT', 1),
        );
    }

    /**
     * An allowed personal default whose provider has no key is not the model
     * that answers. The settings payload names the fallback, not the stored id.
     */
    public function testReportedDefaultFollowsAnUnusableProvider(): void
    {
        $resolver = $this->createMock(LayeredConfigResolver::class);
        $resolver->method('isLocked')->willReturn(false);
        $resolver->method('chain')->willReturn(['249', '9']);
        $resolver->method('sourceForValue')->willReturnCallback(
            static fn (?int $userId, string $group, string $setting, string $value): string => '9' === $value ? 'admin' : 'user',
        );
        $policy = $this->createMock(GroupPolicyService::class);
        $policy->method('isModelAllowed')->willReturn(true);
        $policy->method('modelIdFromStored')->willReturnCallback(
            static fn (string $raw): ?int => is_numeric($raw) ? (int) $raw : null,
        );
        $this->service = new ModelConfigService(
            $this->configRepository,
            $this->modelRepository,
            $this->userRepository,
            $this->cache,
            $this->providerRegistry,
            $this->ollamaModelInventory,
            $this->modelHealthRepository,
            new NullLogger(),
            $resolver,
            $policy,
        );
        $this->givenModels([249 => 'Anthropic', 9 => 'Groq']);
        $this->givenUsableProviders(['groq']);

        self::assertSame(
            ['id' => 9, 'source' => 'admin', 'locked' => false],
            $this->service->reportedDefault('CHAT', 1),
        );
    }

    /**
     * @param list<int>    $allowedIds
     * @param list<string> $chain
     */
    private function wireAllowList(bool $locked, array $allowedIds, array $chain, string $source): void
    {
        $resolver = $this->createMock(LayeredConfigResolver::class);
        $resolver->method('isLocked')->willReturn($locked);
        $resolver->method('chain')->willReturn($chain);
        $resolver->method('sourceForValue')->willReturn($source);

        $policy = $this->createMock(GroupPolicyService::class);
        // As the real method: the allow-list does not apply to a default an admin locked.
        $policy->method('isModelAllowed')->willReturnCallback(
            static fn (?int $userId, int $modelId, ?string $capability = null, bool $lockedDefault = false): bool => $lockedDefault || in_array($modelId, $allowedIds, true),
        );
        $policy->method('modelIdFromStored')->willReturnCallback(
            static fn (string $raw): ?int => is_numeric($raw) ? (int) $raw : null,
        );

        $this->service = new ModelConfigService(
            $this->configRepository,
            $this->modelRepository,
            $this->userRepository,
            $this->cache,
            $this->providerRegistry,
            $this->ollamaModelInventory,
            $this->modelHealthRepository,
            new NullLogger(),
            $resolver,
            $policy,
        );
    }

    /**
     * A positive BID with no row is a deleted model, not a placeholder. Passing
     * it on leaves the caller with a model id but no provider and no model
     * name, so the registry quietly answers from its own default — the user
     * gets a different model than the one configured and nothing says so.
     */
    public function testGetDefaultModelSkipsABindingWhoseModelRowIsGone(): void
    {
        $this->givenModels([255 => 'OpenAI']);
        $this->givenUsableProviders(['openai']);
        $this->givenDefaultModelRows([1 => 9, 0 => 255]);

        self::assertSame(255, $this->service->getDefaultModel('CHAT', 1));
    }

    public function testResolveUsableModelIdSwapsAnOverrideWhoseModelRowIsGone(): void
    {
        $this->givenModels([255 => 'OpenAI']);
        $this->givenUsableProviders(['openai']);
        $this->givenDefaultModelRows([0 => 255]);

        self::assertSame(255, $this->service->resolveUsableModelId(9, 'CHAT', 1));
    }

    /**
     * Ollama reports itself available as soon as the server answers, which a
     * stock install does while holding nothing but the embedding model. Falling
     * back to a local model nobody downloaded would trade one dead binding for
     * another — and discard the user's choice on the way.
     */
    public function testGetDefaultModelKeepsTheUserOverrideWhenTheGlobalOllamaModelIsNotPulled(): void
    {
        $this->givenModels([249 => 'Anthropic', 77 => 'Ollama'], [77 => 'llama3']);
        $this->givenUsableProviders(['ollama']);
        $this->givenDefaultModelRows([1 => 249, 0 => 77]);

        $this->ollamaModelInventory->method('isPulled')->with('llama3')->willReturn(false);

        self::assertSame(249, $this->service->getDefaultModel('CHAT', 1));
    }

    public function testGetDefaultModelFallsBackToAnOllamaModelThatIsPulled(): void
    {
        $this->givenModels([249 => 'Anthropic', 77 => 'Ollama'], [77 => 'llama3']);
        $this->givenUsableProviders(['ollama']);
        $this->givenDefaultModelRows([1 => 249, 0 => 77]);

        $this->ollamaModelInventory->method('isPulled')->with('llama3')->willReturn(true);

        self::assertSame(77, $this->service->getDefaultModel('CHAT', 1));
    }

    /**
     * The mirror image: a user who deliberately bound chat to a local model
     * keeps it, and only loses it while that model is absent.
     */
    public function testGetDefaultModelSkipsAUserOverrideWhoseOllamaModelIsNotPulled(): void
    {
        $this->givenModels([77 => 'Ollama', 9 => 'Groq'], [77 => 'llama3']);
        $this->givenUsableProviders(['ollama', 'groq']);
        $this->givenDefaultModelRows([1 => 77, 0 => 9]);

        $this->ollamaModelInventory->method('isPulled')->with('llama3')->willReturn(false);

        self::assertSame(9, $this->service->getDefaultModel('CHAT', 1));
    }

    /**
     * The production failure this guards against: Groq shut down
     * llama-3.3-70b-versatile (BID 9), Version20260819080000 deactivated the
     * row, and every account still bound to it kept sending the dead upstream
     * id — one hard "model_not_found" per message, including for anonymous
     * visitors on the guest path.
     */
    public function testGetDefaultModelSkipsADeactivatedUserOverride(): void
    {
        $this->givenModels([9 => 'Groq', 255 => 'OpenAI'], [], inactiveModelIds: [9]);
        $this->givenUsableProviders(['groq', 'openai']);
        $this->givenDefaultModelRows([1 => 9, 0 => 255]);

        self::assertSame(255, $this->service->getDefaultModel('CHAT', 1));
    }

    /**
     * The global row used to be returned unchecked, so a whole install could
     * sit on a retired model with no per-user binding to save it.
     */
    public function testGetDefaultModelSkipsADeactivatedGlobalBinding(): void
    {
        $this->givenModels([9 => 'Groq', 324 => 'Groq'], [], inactiveModelIds: [9]);
        $this->givenUsableProviders(['groq']);
        $this->givenDefaultModelRows([0 => 9]);
        $this->givenCapabilityCatalog('chat', [324 => 'Groq']);

        self::assertSame(324, $this->service->getDefaultModel('CHAT', 1));
    }

    /**
     * Both bindings dead: rather than fail the request, pick a live model of
     * the same capability.
     */
    public function testGetDefaultModelFallsBackToALiveModelWhenEveryBindingIsDeactivated(): void
    {
        $this->givenModels([9 => 'Groq', 17 => 'Groq', 324 => 'Groq'], [], inactiveModelIds: [9, 17]);
        $this->givenUsableProviders(['groq']);
        $this->givenDefaultModelRows([1 => 9, 0 => 17]);
        $this->givenCapabilityCatalog('chat', [324 => 'Groq']);

        self::assertSame(324, $this->service->getDefaultModel('CHAT', 1));
    }

    /**
     * No live candidate either — keep reporting the configured binding instead
     * of returning null, so callers can still name the model they meant to use.
     */
    public function testGetDefaultModelKeepsTheDeadBindingWhenNoLiveModelExists(): void
    {
        $this->givenModels([9 => 'Groq'], [], inactiveModelIds: [9]);
        $this->givenUsableProviders(['groq']);
        $this->givenDefaultModelRows([1 => 9]);

        self::assertSame(9, $this->service->getDefaultModel('CHAT', 1));
    }

    /**
     * A widget's aiModelId or a prompt's aiModel override is read AHEAD of the
     * default, so it has to be revalidated on its own.
     */
    public function testResolveUsableModelIdSwapsADeactivatedOverrideForTheDefault(): void
    {
        $this->givenModels([9 => 'Groq', 255 => 'OpenAI'], [], inactiveModelIds: [9]);
        $this->givenUsableProviders(['groq', 'openai']);
        $this->givenDefaultModelRows([0 => 255]);

        self::assertSame(255, $this->service->resolveUsableModelId(9, 'CHAT', 1));
    }

    /**
     * A widget still bound to a retired BID must land on the successor the
     * registry recorded, not on whichever DEFAULTMODEL happens to be live —
     * those are often a different provider and a different price.
     */
    public function testResolveUsableModelIdFollowsTheRecordedSuccessor(): void
    {
        $this->givenModels(
            [335 => 'TrustedTokens', 332 => 'TrustedTokens', 255 => 'OpenAI'],
            inactiveModelIds: [335],
            successorByModelId: [335 => 332],
        );
        $this->givenUsableProviders(['trustedtokens', 'openai']);
        $this->givenDefaultModelRows([0 => 255]);

        self::assertSame(332, $this->service->resolveUsableModelId(335, 'CHAT', 1));
    }

    /**
     * `successor: null` is a statement: do not invent a replacement. The
     * capability default is then the correct fall-through (xAI grok-stt).
     */
    public function testResolveUsableModelIdFallsToTheDefaultWhenRetirementRecordedNoSuccessor(): void
    {
        $this->givenModels(
            [321 => 'xAI', 255 => 'OpenAI'],
            inactiveModelIds: [321],
        );
        $this->givenUsableProviders(['xai', 'openai']);
        $this->givenDefaultModelRows([0 => 255]);

        self::assertSame(255, $this->service->resolveUsableModelId(321, 'CHAT', 1));
    }

    /**
     * The dated Flash-0731 successor was itself retired; the walk has to land
     * on the live row, not stop on the next dead one.
     */
    public function testResolveUsableModelIdWalksAChainOfRetiredSuccessors(): void
    {
        $this->givenModels(
            [335 => 'TrustedTokens', 336 => 'TrustedTokens', 332 => 'TrustedTokens', 255 => 'OpenAI'],
            inactiveModelIds: [335, 336],
            successorByModelId: [335 => 336, 336 => 332],
        );
        $this->givenUsableProviders(['trustedtokens', 'openai']);
        $this->givenDefaultModelRows([0 => 255]);

        self::assertSame(332, $this->service->resolveUsableModelId(335, 'CHAT', 1));
    }

    /**
     * DEFAULTMODEL itself may still hold the retired BID. Following the
     * successor there is what saves an install that never had a widget override.
     */
    public function testGetDefaultModelFollowsTheSuccessorOfARetiredBinding(): void
    {
        $this->givenModels(
            [335 => 'TrustedTokens', 332 => 'TrustedTokens', 255 => 'OpenAI'],
            inactiveModelIds: [335],
            successorByModelId: [335 => 332],
        );
        $this->givenUsableProviders(['trustedtokens', 'openai']);
        $this->givenDefaultModelRows([1 => 335, 0 => 255]);

        self::assertSame(332, $this->service->getDefaultModel('CHAT', 1));
    }

    /**
     * Speech, research and the gateway read the stored binding without the
     * quality fallback. A retired binding there still means its successor:
     * whisper-1 moved to GPT Transcribe, not to the next layer's model.
     */
    public function testGetConfiguredDefaultModelFollowsTheSuccessorOfARetiredBinding(): void
    {
        $this->givenModels(
            [82 => 'OpenAI', 454 => 'OpenAI', 255 => 'OpenAI'],
            inactiveModelIds: [82],
            successorByModelId: [82 => 454],
        );
        $this->givenUsableProviders(['openai']);
        $this->givenDefaultModelRows([1 => 82, 0 => 255]);

        self::assertSame(454, $this->service->getConfiguredDefaultModel('SOUND2TEXT', 1));
    }

    /**
     * A successor whose provider has no key cannot answer, so the next stored
     * binding does, exactly as for a retirement without a successor.
     */
    public function testGetConfiguredDefaultModelSkipsASuccessorWithoutAKey(): void
    {
        $this->givenModels(
            [41 => 'OpenAI', 451 => 'Google', 255 => 'OpenAI'],
            inactiveModelIds: [41],
            successorByModelId: [41 => 451],
        );
        $this->givenUsableProviders(['openai']);
        $this->givenDefaultModelRows([1 => 41, 0 => 255]);

        self::assertSame(255, $this->service->getConfiguredDefaultModel('TEXT2SOUND', 1));
    }

    /**
     * #2413: a user who picked gpt-image-1.5 for image edits lands on the
     * successor the retirement records, GPT Image 2.5 Flare.
     */
    public function testAUserLevelPic2PicBindingToGptImage15ResolvesToFlare(): void
    {
        $flare = ModelCatalog::successorBid(151);
        self::assertSame(348, $flare);
        $this->givenModels(
            [151 => 'OpenAI', 348 => 'OpenAI', 371 => 'Google'],
            inactiveModelIds: [151],
            successorByModelId: [151 => $flare],
        );
        $this->givenUsableProviders(['openai', 'google']);
        $this->givenDefaultModelRows([1 => 151, 0 => 371]);

        self::assertSame(348, $this->service->getDefaultModel('PIC2PIC', 1));
    }

    /**
     * #2407: no OpenAI key falls through Flare and Sunburst to Nano Banana 2.
     * A row without the pic2pic feature is never that fallback.
     */
    public function testPic2PicWithoutOpenAiUsesNanoBanana2(): void
    {
        $this->givenModels(
            [348 => 'OpenAI', 349 => 'OpenAI', 371 => 'Google', 100 => 'Google'],
            featuresByModelId: [
                348 => ['pic2pic'],
                349 => ['pic2pic'],
                371 => ['pic2pic'],
                100 => ['image'],
            ],
        );
        $this->givenCapabilityCatalog('text2pic', [100 => 'Google', 371 => 'Google']);
        $this->givenUsableProviders(['google']);
        $this->givenDefaultModelRows([0 => 348]);

        self::assertSame(371, $this->service->getDefaultModel('PIC2PIC', null));
    }

    public function testPic2PicSkipsAGenericRowThatCannotEdit(): void
    {
        $this->givenModels([]);
        $this->givenCapabilityCatalog('text2pic', [100 => 'Google', 200 => 'Google'], [
            100 => ['image'],
            200 => ['pic2pic', 'image'],
        ]);
        $this->givenUsableProviders(['google']);
        $this->givenDefaultModelRows([0 => 1]);

        self::assertSame(200, $this->service->getDefaultModel('PIC2PIC', null));
    }

    public function testARepurposedFlareRowIsNotTheImageFallback(): void
    {
        $this->givenModels(
            [348 => 'OpenAI', 500 => 'Google'],
            tagsByModelId: [348 => 'chat', 500 => 'text2pic'],
        );
        $this->givenCapabilityCatalog('text2pic', [500 => 'Google']);
        $this->givenUsableProviders(['openai', 'google']);
        $this->givenDefaultModelRows([0 => 1]);

        self::assertSame(500, $this->service->getDefaultModel('TEXT2PIC', null));
    }

    public function testPic2PicWithoutGoogleUsesFlare(): void
    {
        $this->givenModels([348 => 'OpenAI', 371 => 'Google']);
        $this->givenUsableProviders(['openai']);
        $this->givenDefaultModelRows([0 => 371]);

        self::assertSame(348, $this->service->getDefaultModel('PIC2PIC', null));
    }

    public function testAUserImageBindingWinsOverTheGlobalFlareDefault(): void
    {
        $this->givenModels([348 => 'OpenAI', 371 => 'Google']);
        $this->givenUsableProviders(['openai', 'google']);
        $this->givenDefaultModelRows([1 => 371, 0 => 348]);

        self::assertSame(371, $this->service->getDefaultModel('PIC2PIC', 1));
    }

    public function testShippedImageDefaultsAreFlare(): void
    {
        $defaults = (new \ReflectionClass(\App\Seed\DefaultModelConfigSeeder::class))->getConstant('PROD_MODEL_DEFAULTS');
        self::assertIsArray($defaults);
        $bySetting = [];
        foreach ($defaults as $row) {
            $bySetting[$row['setting']] = $row['modelKey'];
        }

        self::assertSame('openai:gpt-image-2.5-flare:text2pic', $bySetting['PIC2PIC']);
        self::assertSame('openai:gpt-image-2.5-flare:text2pic', $bySetting['TEXT2PIC']);
        self::assertSame(348, ModelCatalog::findBidByKey($bySetting['PIC2PIC']));
    }

    public function testReplacementForRetiredModelFollowsTheSuccessor(): void
    {
        $this->givenModels(
            [151 => 'OpenAI', 348 => 'OpenAI'],
            inactiveModelIds: [151],
            successorByModelId: [151 => 348],
            retiredModelIds: [151],
        );
        $this->givenUsableProviders(['openai']);

        self::assertSame(348, $this->service->replacementForRetiredModel(151, 'TEXT2PIC', 1));
    }

    /**
     * An operator who switched a retired row back on makes it look usable;
     * the provider has still shut it down, so it must never be handed back.
     */
    public function testReplacementForRetiredModelNeverReturnsTheRetiredIdItself(): void
    {
        $this->givenModels([29 => 'OpenAI'], retiredModelIds: [29]);
        $this->givenUsableProviders(['openai']);

        self::assertNull($this->service->replacementForRetiredModel(29, 'TEXT2PIC', 1));
    }

    /**
     * With no usable successor and no usable default, getDefaultModel() hands
     * back the configured binding — here another retired row.
     */
    public function testReplacementForRetiredModelRejectsARetiredFallback(): void
    {
        $this->givenModels(
            [29 => 'OpenAI', 151 => 'OpenAI'],
            inactiveModelIds: [29, 151],
            retiredModelIds: [29, 151],
        );
        $this->givenUsableProviders(['openai']);
        $this->givenDefaultModelRows([1 => 151]);

        self::assertNull($this->service->replacementForRetiredModel(29, 'TEXT2PIC', 1));
    }

    public function testResolveUsableModelIdKeepsAnOverrideThatStillWorks(): void
    {
        $this->givenModels([255 => 'OpenAI']);
        $this->givenUsableProviders(['openai']);

        self::assertSame(255, $this->service->resolveUsableModelId(255, 'CHAT', 1));
    }

    /**
     * Nothing to validate — a caller that never picked a model must not be
     * handed one behind its back.
     */
    public function testResolveUsableModelIdPassesNullThrough(): void
    {
        $this->givenModels([]);

        self::assertNull($this->service->resolveUsableModelId(null, 'CHAT', 1));
    }

    /**
     * @param array<int, string> $servicesByModelId
     * @param array<int, string> $providerIdsByModelId
     * @param list<int>          $inactiveModelIds     BIDs to hand back with BACTIVE = 0
     * @param array<int, int>    $successorByModelId
     * @param list<int>          $retiredModelIds      BIDs whose row carries BRETIREDON
     */
    private function givenModels(
        array $servicesByModelId,
        array $providerIdsByModelId = [],
        array $inactiveModelIds = [],
        array $successorByModelId = [],
        array $retiredModelIds = [],
        array $featuresByModelId = [],
        array $tagsByModelId = [],
    ): void {
        $this->modelRepository
            ->method('find')
            ->willReturnCallback(function (int $modelId) use ($servicesByModelId, $providerIdsByModelId, $inactiveModelIds, $successorByModelId, $retiredModelIds, $featuresByModelId, $tagsByModelId): ?Model {
                if (!isset($servicesByModelId[$modelId])) {
                    return null;
                }

                $model = $this->createMock(Model::class);
                $model->method('getId')->willReturn($modelId);
                $model->method('getTag')->willReturn($tagsByModelId[$modelId] ?? 'text2pic');
                $model->method('getService')->willReturn($servicesByModelId[$modelId]);
                $model->method('getProviderId')->willReturn($providerIdsByModelId[$modelId] ?? '');
                $model->method('getActive')->willReturn(in_array($modelId, $inactiveModelIds, true) ? 0 : 1);
                $model->method('getSelectable')->willReturn(1);
                $model->method('getFeatures')->willReturn($featuresByModelId[$modelId] ?? ['pic2pic', 'image']);
                $model->method('getSuccessorId')->willReturn($successorByModelId[$modelId] ?? null);
                $model->method('isRetired')->willReturn(in_array($modelId, $retiredModelIds, true));

                return $model;
            });
    }

    /**
     * Catalog rows the last-resort capability pick can choose from. Without
     * this, findByTag() returns an empty list and getDefaultModel() falls
     * through to the configured binding.
     *
     * @param array<int, string>       $servicesByModelId
     * @param array<int, list<string>> $featuresByModelId
     */
    private function givenCapabilityCatalog(string $tag, array $servicesByModelId, array $featuresByModelId = []): void
    {
        $models = [];
        foreach ($servicesByModelId as $modelId => $service) {
            $model = $this->createMock(Model::class);
            $model->method('getId')->willReturn($modelId);
            $model->method('getTag')->willReturn($tag);
            $model->method('getService')->willReturn($service);
            $model->method('getProviderId')->willReturn('');
            $model->method('getActive')->willReturn(1);
            $model->method('getSelectable')->willReturn(1);
            $model->method('getFeatures')->willReturn($featuresByModelId[$modelId] ?? ['pic2pic', 'image']);
            $models[] = $model;
        }

        $this->modelRepository
            ->method('findByTag')
            ->willReturnCallback(static fn (string $requested): array => $requested === $tag ? $models : []);
    }

    /**
     * @param list<string> $names
     * @param list<string> $unavailable registered providers that currently have no credentials
     */
    private function givenUsableProviders(array $names, array $unavailable = []): void
    {
        $providers = [];
        foreach ($names as $name) {
            $provider = $this->createMock(ProviderMetadataInterface::class);
            $provider->method('getName')->willReturn($name);
            $provider->method('isAvailable')->willReturn(true);
            $providers[$name] = $provider;
        }
        foreach ($unavailable as $name) {
            $provider = $this->createMock(ProviderMetadataInterface::class);
            $provider->method('getName')->willReturn($name);
            $provider->method('isAvailable')->willReturn(false);
            $providers[$name] = $provider;
        }

        $this->providerRegistry->method('getUniqueProviders')->willReturn($providers);

        // The snapshot is cached; these tests want it computed every time.
        $this->cacheItem->method('isHit')->willReturn(false);
        $this->cache->method('getItem')->willReturn($this->cacheItem);
    }

    /**
     * @param array<int, int> $modelIdByOwnerId
     */
    private function givenDefaultModelRows(array $modelIdByOwnerId): void
    {
        $this->configRepository
            ->method('findOneBy')
            ->willReturnCallback(function (array $criteria) use ($modelIdByOwnerId): ?Config {
                $modelId = $modelIdByOwnerId[$criteria['ownerId']] ?? null;
                if (null === $modelId) {
                    return null;
                }

                $config = $this->createMock(Config::class);
                $config->method('getValue')->willReturn((string) $modelId);

                return $config;
            });
    }

    public function testGetProviderForModel(): void
    {
        $modelId = 5;
        $expectedProvider = 'OpenAI';

        $model = $this->createMock(Model::class);
        $model->method('getService')->willReturn($expectedProvider);

        $this->modelRepository
            ->expects($this->once())
            ->method('find')
            ->with($modelId)
            ->willReturn($model);

        $result = $this->service->getProviderForModel($modelId);

        $this->assertEquals('openai', $result); // lowercased
    }

    public function testGetProviderForModelReturnsNullWhenNotFound(): void
    {
        $modelId = 999;

        $this->modelRepository
            ->expects(self::any())
            ->method('find')
            ->with($modelId)
            ->willReturn(null);

        $result = $this->service->getProviderForModel($modelId);

        $this->assertNull($result);
    }

    public function testGetModelName(): void
    {
        $modelId = 10;
        $expectedProviderId = 'gpt-4';

        $model = $this->createMock(Model::class);
        $model->method('getProviderId')->willReturn($expectedProviderId);

        $this->modelRepository
            ->expects($this->once())
            ->method('find')
            ->with($modelId)
            ->willReturn($model);

        $result = $this->service->getModelName($modelId);

        $this->assertEquals($expectedProviderId, $result);
    }

    public function testGetModelNameFallsBackToName(): void
    {
        $modelId = 10;
        $expectedName = 'GPT-4 Model';

        $model = $this->createMock(Model::class);
        $model->method('getProviderId')->willReturn(''); // empty provider ID
        $model->method('getName')->willReturn($expectedName);

        $this->modelRepository
            ->expects(self::any())
            ->method('find')
            ->with($modelId)
            ->willReturn($model);

        $result = $this->service->getModelName($modelId);

        $this->assertEquals($expectedName, $result);
    }

    public function testGetModelNameReturnsNullWhenNotFound(): void
    {
        $modelId = 999;

        $this->modelRepository
            ->expects(self::any())
            ->method('find')
            ->with($modelId)
            ->willReturn(null);

        $result = $this->service->getModelName($modelId);

        $this->assertNull($result);
    }

    public function testSetDefaultProviderCreatesNewConfig(): void
    {
        $userId = 5;
        $capability = 'chat';
        $provider = 'claude';

        $this->configRepository
            ->expects($this->once())
            ->method('findByOwnerGroupAndSetting')
            ->with($userId, 'ai', 'default_chat_provider')
            ->willReturn(null);

        $this->configRepository
            ->expects($this->once())
            ->method('save')
            ->with($this->callback(function ($config) use ($provider) {
                return $config instanceof Config
                       && $config->getValue() === $provider;
            }));

        $this->cache
            ->expects($this->once())
            ->method('deleteItem')
            ->with("model_config.provider.{$userId}.{$capability}");

        $this->service->setDefaultProvider($userId, $capability, $provider);
    }

    public function testSetDefaultProviderUpdatesExistingConfig(): void
    {
        $userId = 5;
        $capability = 'chat';
        $provider = 'openai';

        $existingConfig = $this->createMock(Config::class);
        $existingConfig
            ->expects($this->once())
            ->method('setValue')
            ->with($provider);

        $this->configRepository
            ->method('findByOwnerGroupAndSetting')
            ->willReturn($existingConfig);

        $this->configRepository
            ->expects($this->once())
            ->method('save');

        $this->service->setDefaultProvider($userId, $capability, $provider);
    }

    public function testGetUserAiConfig(): void
    {
        // Mock cache miss
        $this->cacheItem->method('isHit')->willReturn(false);
        $this->cache->method('getItem')->willReturn($this->cacheItem);

        // Mock provider config
        $chatConfig = $this->createMock(Config::class);
        $chatConfig->method('getValue')->willReturn('openai');

        $visionConfig = $this->createMock(Config::class);
        $visionConfig->method('getValue')->willReturn('anthropic');

        $this->configRepository
            ->method('findByOwnerGroupAndSetting')
            ->willReturnCallback(function ($ownerId, $group, $setting) use ($chatConfig, $visionConfig) {
                if (str_contains($setting, 'chat')) {
                    return $chatConfig;
                }
                if (str_contains($setting, 'vision')) {
                    return $visionConfig;
                }

                return null;
            });

        $result = $this->service->getUserAiConfig(1);

        $this->assertArrayHasKey('chat', $result);
        $this->assertArrayHasKey('vision', $result);
        $this->assertArrayHasKey('embedding', $result);
        $this->assertEquals('openai', $result['chat']['provider']);
    }

    public function testGetUserAiConfigFallsBackWhenPic2TextModelRowIsMissing(): void
    {
        // Cache miss for the chat/embedding getDefaultProvider lookups.
        $this->cacheItem->method('isHit')->willReturn(false);
        $this->cache->method('getItem')->willReturn($this->cacheItem);

        // DEFAULTMODEL.PIC2TEXT points at id 999 — but that row was deleted.
        $picTextConfig = $this->createMock(Config::class);
        $picTextConfig->method('getValue')->willReturn('999');

        $this->configRepository
            ->method('findOneBy')
            ->willReturnCallback(function (array $criteria) use ($picTextConfig) {
                if (($criteria['group'] ?? null) === 'DEFAULTMODEL'
                    && ($criteria['setting'] ?? null) === 'PIC2TEXT') {
                    return $picTextConfig;
                }

                return null;
            });

        // Stale: model row no longer exists → provider lookup returns null.
        $this->modelRepository->expects(self::any())->method('find')->with(999)->willReturn(null);

        // Vision falls through to the capability default chain. There's no
        // BCONFIG row, so it walks through findFallbackProvider() and lands
        // on the first available provider from the registry mock.
        $this->configRepository
            ->method('findByOwnerGroupAndSetting')
            ->willReturn(null);

        // First available provider from setUp() is 'openai'; ensure modelRepository->findByTag
        // returns a model owned by openai so findFallbackProvider returns it.
        $openAiModel = $this->createMock(Model::class);
        $openAiModel->method('getService')->willReturn('openai');
        $this->modelRepository->method('findByTag')->willReturn([$openAiModel]);

        $result = $this->service->getUserAiConfig(1);

        $this->assertSame('openai', $result['vision']['provider']);
        $this->assertNull(
            $result['vision']['model'],
            'Stale PIC2TEXT model id must be nulled out when the referenced row is gone'
        );
    }

    public function testGetEffectiveUserIdForMessageWithWhatsAppUnverifiedUser(): void
    {
        $userId = 1;

        // Mock message with WhatsApp channel
        $message = $this->createMock(\App\Entity\Message::class);
        $message->method('getUserId')->willReturn($userId);
        $message->expects(self::any())->method('getMeta')->with('channel')->willReturn('whatsapp');

        // Mock user without verified phone
        $user = $this->createMock(\App\Entity\User::class);
        $user->method('hasVerifiedPhone')->willReturn(false);

        $this->userRepository
            ->expects($this->once())
            ->method('find')
            ->with($userId)
            ->willReturn($user);

        $result = $this->service->getEffectiveUserIdForMessage($message);

        $this->assertNull($result, 'Unverified WhatsApp users should return null');
    }

    public function testGetEffectiveUserIdForMessageWithWhatsAppVerifiedUser(): void
    {
        $userId = 5;

        // Mock message with WhatsApp channel
        $message = $this->createMock(\App\Entity\Message::class);
        $message->method('getUserId')->willReturn($userId);
        $message->expects(self::any())->method('getMeta')->with('channel')->willReturn('whatsapp');

        // Mock user with verified phone
        $user = $this->createMock(\App\Entity\User::class);
        $user->method('hasVerifiedPhone')->willReturn(true);

        $this->userRepository
            ->expects($this->once())
            ->method('find')
            ->with($userId)
            ->willReturn($user);

        $result = $this->service->getEffectiveUserIdForMessage($message);

        $this->assertEquals($userId, $result, 'Verified WhatsApp users should return their userId');
    }

    public function testGetEffectiveUserIdForMessageWithWebChannel(): void
    {
        $userId = 10;

        // Mock message with web channel (not WhatsApp)
        $message = $this->createMock(\App\Entity\Message::class);
        $message->method('getUserId')->willReturn($userId);
        $message->expects(self::any())->method('getMeta')->with('channel')->willReturn('web');

        // Should not check user repository for non-WhatsApp channels
        $this->userRepository
            ->expects($this->never())
            ->method('find');

        $result = $this->service->getEffectiveUserIdForMessage($message);

        $this->assertEquals($userId, $result, 'Web channel should always return userId');
    }

    public function testGetEffectiveUserIdForMessageWithEmailChannel(): void
    {
        $userId = 15;

        // Mock message with email channel and keyword (smart+keyword@synaplan.net)
        $message = $this->createMock(\App\Entity\Message::class);
        $message->method('getUserId')->willReturn($userId);
        $message->method('getMeta')
            ->willReturnCallback(function ($key) {
                if ('channel' === $key) {
                    return 'email';
                }
                if ('email_keyword' === $key) {
                    return 'keyword'; // Has keyword, so should use sender's userId
                }

                return null;
            });

        // Should not check user repository for email channels
        $this->userRepository
            ->expects($this->never())
            ->method('find');

        $result = $this->service->getEffectiveUserIdForMessage($message);

        $this->assertEquals($userId, $result, 'Email channel with keyword should return sender userId');
    }

    public function testGetEffectiveUserIdForMessageWithEmailChannelNoKeyword(): void
    {
        // Regression test for issue #1176: a keyword-less email from an
        // identified sender (smart@synaplan.net) must use the SENDER'S own
        // user id for model selection — same as web chat — not the legacy
        // hardcoded user ID 2.
        $message = $this->createMock(\App\Entity\Message::class);
        $message->method('getUserId')->willReturn(20);
        $message->method('getMeta')
            ->willReturnCallback(function ($key) {
                if ('channel' === $key) {
                    return 'email';
                }
                if ('email_keyword' === $key) {
                    return null; // No keyword (smart@synaplan.net)
                }

                return null;
            });

        // Should not check user repository for email channels
        $this->userRepository
            ->expects($this->never())
            ->method('find');

        $result = $this->service->getEffectiveUserIdForMessage($message);

        $this->assertEquals(
            20,
            $result,
            'Email channel without keyword must return the sender\'s own userId (issue #1176)'
        );
    }

    public function testGetEffectiveUserIdForMessageWithNullChannel(): void
    {
        $userId = 20;

        // Mock message with null channel (default to non-WhatsApp behavior)
        $message = $this->createMock(\App\Entity\Message::class);
        $message->method('getUserId')->willReturn($userId);
        $message->expects(self::any())->method('getMeta')->with('channel')->willReturn(null);

        // Should not check user repository for null channel
        $this->userRepository
            ->expects($this->never())
            ->method('find');

        $result = $this->service->getEffectiveUserIdForMessage($message);

        $this->assertEquals($userId, $result, 'Null channel should always return userId');
    }

    public function testGetEffectiveUserIdForMessageWithUserIdZero(): void
    {
        // Mock message with userId = 0 (anonymous/system user)
        $message = $this->createMock(\App\Entity\Message::class);
        $message->method('getUserId')->willReturn(0);

        // Should not call getMeta or find when userId is 0
        $message->expects($this->never())->method('getMeta');
        $this->userRepository->expects($this->never())->method('find');

        $result = $this->service->getEffectiveUserIdForMessage($message);

        $this->assertNull($result, 'userId = 0 should return null (anonymous/system user)');
    }

    public function testGetEffectiveUserIdForMessageWithUserNotFound(): void
    {
        $userId = 999;

        // Mock message with WhatsApp channel
        $message = $this->createMock(\App\Entity\Message::class);
        $message->method('getUserId')->willReturn($userId);
        $message->expects(self::any())->method('getMeta')->with('channel')->willReturn('whatsapp');

        // Mock user not found in repository
        $this->userRepository
            ->expects($this->once())
            ->method('find')
            ->with($userId)
            ->willReturn(null);

        $result = $this->service->getEffectiveUserIdForMessage($message);

        $this->assertNull($result, 'User not found in database should return null');
    }

    /**
     * Regression test for issue #973.
     *
     * The "New Memory" UI parse endpoint (UserMemoryController::parseMemory)
     * and the async MemoryExtractionService MUST share the same MEM → CHAT
     * fallback chain. Otherwise admins who configure a cheap MEM model see
     * the UI silently fall back to the (expensive) CHAT default.
     */
    public function testGetMemoryModelConfigPrefersUserMemOverGlobalMemAndChat(): void
    {
        $userId = 42;
        $userMemModelId = 220;

        $userMemConfig = $this->createMock(Config::class);
        $userMemConfig->method('getValue')->willReturn((string) $userMemModelId);

        // findOneBy should be hit exactly once — the very first MEM lookup wins.
        $this->configRepository
            ->expects($this->once())
            ->method('findOneBy')
            ->with([
                'ownerId' => $userId,
                'group' => 'DEFAULTMODEL',
                'setting' => 'MEM',
            ])
            ->willReturn($userMemConfig);

        $model = $this->createMock(Model::class);
        $model->method('getService')->willReturn('Groq');
        $model->method('getProviderId')->willReturn('gpt-oss-120b');
        $model->method('getActive')->willReturn(1);

        $this->modelRepository
            ->expects(self::any())
            ->method('find')
            ->with($userMemModelId)
            ->willReturn($model);

        $result = $this->service->getMemoryModelConfig($userId);

        $this->assertSame([
            'model' => 'gpt-oss-120b',
            'provider' => 'groq',
            'model_id' => $userMemModelId,
        ], $result);
    }

    public function testGetToolsModelConfigPrefersUserToolsOverGlobal(): void
    {
        $userId = 42;
        $userToolsModelId = 221;

        $userToolsConfig = $this->createMock(Config::class);
        $userToolsConfig->method('getValue')->willReturn((string) $userToolsModelId);

        $this->configRepository
            ->expects($this->once())
            ->method('findOneBy')
            ->with([
                'ownerId' => $userId,
                'group' => 'DEFAULTMODEL',
                'setting' => 'TOOLS',
            ])
            ->willReturn($userToolsConfig);

        $model = $this->createMock(Model::class);
        $model->method('getService')->willReturn('Groq');
        $model->method('getProviderId')->willReturn('llama-3.3-70b-versatile');
        $model->method('getActive')->willReturn(1);

        $this->modelRepository
            ->expects(self::any())
            ->method('find')
            ->with($userToolsModelId)
            ->willReturn($model);

        $result = $this->service->getToolsModelConfig($userId);

        $this->assertSame([
            'provider' => 'groq',
            'model' => 'llama-3.3-70b-versatile',
            'model_id' => $userToolsModelId,
        ], $result);
    }

    public function testGetToolsModelConfigWithoutAUserLooksUpGlobalOnly(): void
    {
        $globalToolsModelId = 99;

        $globalToolsConfig = $this->createMock(Config::class);
        $globalToolsConfig->method('getValue')->willReturn((string) $globalToolsModelId);

        $this->configRepository
            ->expects($this->once())
            ->method('findOneBy')
            ->with([
                'ownerId' => 0,
                'group' => 'DEFAULTMODEL',
                'setting' => 'TOOLS',
            ])
            ->willReturn($globalToolsConfig);

        $model = $this->createMock(Model::class);
        $model->method('getService')->willReturn('Groq');
        $model->method('getProviderId')->willReturn('llama-3.3-70b-versatile');
        $model->method('getActive')->willReturn(1);
        $this->modelRepository
            ->expects(self::any())
            ->method('find')
            ->with($globalToolsModelId)
            ->willReturn($model);

        $result = $this->service->getToolsModelConfig();

        $this->assertSame($globalToolsModelId, $result['model_id']);
    }

    public function testGetToolsModelConfigForwardsUserIdToLayeredResolver(): void
    {
        $userId = 9;
        $groupToolsModelId = 331;

        $resolver = $this->createMock(LayeredConfigResolver::class);
        $resolver->expects(self::once())
            ->method('chain')
            ->with($userId, 'DEFAULTMODEL', 'TOOLS')
            ->willReturn([(string) $groupToolsModelId]);

        $this->service = new ModelConfigService(
            $this->configRepository,
            $this->modelRepository,
            $this->userRepository,
            $this->cache,
            $this->providerRegistry,
            $this->ollamaModelInventory,
            $this->modelHealthRepository,
            new NullLogger(),
            $resolver,
        );

        $model = $this->createMock(Model::class);
        $model->method('getService')->willReturn('Groq');
        $model->method('getProviderId')->willReturn('llama-3.3-70b-versatile');
        $model->method('getActive')->willReturn(1);
        $this->modelRepository
            ->expects(self::any())
            ->method('find')
            ->with($groupToolsModelId)
            ->willReturn($model);

        $result = $this->service->getToolsModelConfig($userId);

        $this->assertSame($groupToolsModelId, $result['model_id']);
    }

    public function testGetToolsModelConfigWithoutAUserAsksTheResolverWithNull(): void
    {
        $globalToolsModelId = 99;

        $resolver = $this->createMock(LayeredConfigResolver::class);
        $resolver->expects(self::once())
            ->method('chain')
            ->with(null, 'DEFAULTMODEL', 'TOOLS')
            ->willReturn([(string) $globalToolsModelId]);

        $this->service = new ModelConfigService(
            $this->configRepository,
            $this->modelRepository,
            $this->userRepository,
            $this->cache,
            $this->providerRegistry,
            $this->ollamaModelInventory,
            $this->modelHealthRepository,
            new NullLogger(),
            $resolver,
        );

        $model = $this->createMock(Model::class);
        $model->method('getService')->willReturn('Groq');
        $model->method('getProviderId')->willReturn('llama-3.3-70b-versatile');
        $model->method('getActive')->willReturn(1);
        $this->modelRepository
            ->expects(self::any())
            ->method('find')
            ->with($globalToolsModelId)
            ->willReturn($model);

        $result = $this->service->getToolsModelConfig();

        $this->assertSame($globalToolsModelId, $result['model_id']);
    }

    /**
     * Issue #1874: DEFAULTMODEL.TOOLS is on the group-policy allow-list.
     * Mocking LayeredConfigResolver::chain() would still pass if the group
     * layer never read BGROUPCONFIG. Wire a real resolver so a member's group
     * TOOLS id wins over the global row, and a null user stays global-only.
     */
    public function testGetToolsModelConfigHonoursGroupPolicyOverGlobal(): void
    {
        $userId = 9;
        $groupToolsModelId = 331;
        $globalToolsModelId = 99;

        $groupConfig = $this->createMock(GroupConfigRepository::class);
        $members = $this->createMock(GroupMemberRepository::class);
        $iam = $this->createMock(IamConfig::class);
        $iam->method('isGroupPoliciesEnabled')->willReturn(true);

        $this->configRepository->method('getValue')->willReturn(null);
        $global = new Config();
        $global->setOwnerId(0);
        $global->setGroup('DEFAULTMODEL');
        $global->setSetting('TOOLS');
        $global->setValue((string) $globalToolsModelId);
        $this->configRepository->expects(self::atLeastOnce())
            ->method('findByOwnerGroupAndSetting')
            ->with(0, 'DEFAULTMODEL', 'TOOLS')
            ->willReturn($global);

        $members->expects(self::once())
            ->method('findByUserId')
            ->with($userId)
            ->willReturn([new GroupMember(4, $userId)]);
        $groupRow = new GroupConfig();
        $groupRow->setGroupId(4);
        $groupRow->setGroup('DEFAULTMODEL');
        $groupRow->setSetting('TOOLS');
        $groupRow->setValue((string) $groupToolsModelId);
        $groupConfig->expects(self::once())
            ->method('getForGroups')
            ->with([4], 'DEFAULTMODEL', 'TOOLS')
            ->willReturn([$groupRow]);

        $this->service = new ModelConfigService(
            $this->configRepository,
            $this->modelRepository,
            $this->userRepository,
            $this->cache,
            $this->providerRegistry,
            $this->ollamaModelInventory,
            $this->modelHealthRepository,
            new NullLogger(),
            new LayeredConfigResolver($this->configRepository, $groupConfig, $members, $iam),
        );

        $this->givenModels([
            $groupToolsModelId => 'Groq',
            $globalToolsModelId => 'Groq',
        ], [
            $groupToolsModelId => 'llama-3.3-70b-versatile',
            $globalToolsModelId => 'llama-3.3-70b-versatile',
        ]);

        $forMember = $this->service->getToolsModelConfig($userId);
        $withoutUser = $this->service->getToolsModelConfig();

        $this->assertSame($groupToolsModelId, $forMember['model_id']);
        $this->assertSame($globalToolsModelId, $withoutUser['model_id']);
    }

    public function testGetMemoryModelConfigFallsThroughGlobalMemUserChatToGlobalChat(): void
    {
        $userId = 7;
        $globalChatModelId = 160;

        $globalChatConfig = $this->createMock(Config::class);
        $globalChatConfig->method('getValue')->willReturn((string) $globalChatModelId);

        // Walk the full chain: user MEM → global MEM → user CHAT → global CHAT.
        // Only the very last lookup returns a config.
        $this->configRepository
            ->expects($this->exactly(4))
            ->method('findOneBy')
            ->willReturnCallback(
                function (array $criteria) use ($userId, $globalChatConfig) {
                    static $calls = 0;
                    ++$calls;

                    $expectedSequence = [
                        ['ownerId' => $userId, 'group' => 'DEFAULTMODEL', 'setting' => 'MEM'],
                        ['ownerId' => 0, 'group' => 'DEFAULTMODEL', 'setting' => 'MEM'],
                        ['ownerId' => $userId, 'group' => 'DEFAULTMODEL', 'setting' => 'CHAT'],
                        ['ownerId' => 0, 'group' => 'DEFAULTMODEL', 'setting' => 'CHAT'],
                    ];

                    self::assertSame(
                        $expectedSequence[$calls - 1],
                        $criteria,
                        "Fallback chain step {$calls} called with unexpected criteria"
                    );

                    return 4 === $calls ? $globalChatConfig : null;
                }
            );

        $model = $this->createMock(Model::class);
        $model->method('getService')->willReturn('Anthropic');
        $model->method('getProviderId')->willReturn('claude-opus-4-6');

        $this->modelRepository
            ->expects(self::any())
            ->method('find')
            ->with($globalChatModelId)
            ->willReturn($model);

        $result = $this->service->getMemoryModelConfig($userId);

        $this->assertSame([
            'model' => 'claude-opus-4-6',
            'provider' => 'anthropic',
            'model_id' => $globalChatModelId,
        ], $result);
    }

    public function testGetMemoryModelConfigReturnsNullsWhenNothingConfigured(): void
    {
        $this->configRepository
            ->method('findOneBy')
            ->willReturn(null);

        $this->modelRepository
            ->expects($this->never())
            ->method('find');

        $this->assertSame(
            ['model' => null, 'provider' => null, 'model_id' => null],
            $this->service->getMemoryModelConfig(99)
        );
    }

    /**
     * Document summaries and rolling condensation use Text Analytics
     * (DEFAULTMODEL.ANALYZE). The leftover SUMMARIZE slot is never read —
     * even when a Groq row is still stored there.
     */
    public function testGetSummaryModelConfigPrefersTextAnalyticsModel(): void
    {
        $userId = 5;
        $analyzeModelId = 300;

        $analyzeConfig = $this->createMock(Config::class);
        $analyzeConfig->method('getValue')->willReturn((string) $analyzeModelId);

        // First lookup (user ANALYZE) wins — SUMMARIZE is never consulted.
        $this->configRepository
            ->expects($this->once())
            ->method('findOneBy')
            ->with([
                'ownerId' => $userId,
                'group' => 'DEFAULTMODEL',
                'setting' => 'ANALYZE',
            ])
            ->willReturn($analyzeConfig);

        $model = $this->createMock(Model::class);
        $model->method('getService')->willReturn('Anthropic');
        $model->method('getProviderId')->willReturn('claude-sonnet-5');
        $model->method('getActive')->willReturn(1);

        $this->modelRepository
            ->expects(self::any())
            ->method('find')
            ->with($analyzeModelId)
            ->willReturn($model);

        $this->assertSame([
            'model' => 'claude-sonnet-5',
            'provider' => 'anthropic',
            'model_id' => $analyzeModelId,
        ], $this->service->getSummaryModelConfig($userId));
    }

    /**
     * With no ANALYZE binding the summarizer falls back to CHAT — never the
     * leftover SUMMARIZE slot or the Sorting model.
     */
    public function testGetSummaryModelConfigFallsBackToChatModel(): void
    {
        $userId = 9;
        $chatModelId = 73;

        $chatConfig = $this->createMock(Config::class);
        $chatConfig->method('getValue')->willReturn((string) $chatModelId);

        // Chain: user ANALYZE → global ANALYZE → user CHAT (returns here).
        $this->configRepository
            ->expects($this->exactly(3))
            ->method('findOneBy')
            ->willReturnCallback(function (array $criteria) use ($userId, $chatConfig) {
                static $calls = 0;
                ++$calls;

                $expected = [
                    ['ownerId' => $userId, 'group' => 'DEFAULTMODEL', 'setting' => 'ANALYZE'],
                    ['ownerId' => 0, 'group' => 'DEFAULTMODEL', 'setting' => 'ANALYZE'],
                    ['ownerId' => $userId, 'group' => 'DEFAULTMODEL', 'setting' => 'CHAT'],
                ];

                self::assertSame($expected[$calls - 1], $criteria, "Summary fallback step {$calls}");

                return 3 === $calls ? $chatConfig : null;
            });

        $model = $this->createMock(Model::class);
        $model->method('getService')->willReturn('Anthropic');
        $model->method('getProviderId')->willReturn('claude-sonnet-5');
        $model->method('getActive')->willReturn(1);

        $this->modelRepository
            ->expects(self::any())
            ->method('find')
            ->with($chatModelId)
            ->willReturn($model);

        $this->assertSame([
            'model' => 'claude-sonnet-5',
            'provider' => 'anthropic',
            'model_id' => $chatModelId,
        ], $this->service->getSummaryModelConfig($userId));
    }

    public function testGetSummaryModelConfigReturnsNullsWhenNothingConfigured(): void
    {
        $this->configRepository
            ->method('findOneBy')
            ->willReturn(null);

        $this->modelRepository
            ->expects($this->never())
            ->method('find');

        $this->assertSame(
            ['model' => null, 'provider' => null, 'model_id' => null],
            $this->service->getSummaryModelConfig(3)
        );
    }

    public function testGetEffectiveUserIdForMessageWithWebChannelUnverifiedUser(): void
    {
        $userId = 25;

        // Mock message with web channel
        $message = $this->createMock(\App\Entity\Message::class);
        $message->method('getUserId')->willReturn($userId);
        $message->expects(self::any())->method('getMeta')->with('channel')->willReturn('web');

        // User verification should not be checked for web channel
        $this->userRepository
            ->expects($this->never())
            ->method('find');

        $result = $this->service->getEffectiveUserIdForMessage($message);

        $this->assertEquals(
            $userId,
            $result,
            'Web channel should return userId regardless of phone verification status'
        );
    }

    public function testInitializeNewUserDefaultsDoesNotWritePerUserRows(): void
    {
        $this->configRepository->expects($this->never())->method('findBy');
        $this->configRepository->expects($this->never())->method('setValue');
        $this->configRepository->expects($this->never())->method('removeAll');

        $this->service->initializeNewUserDefaults(42);
    }

    public function testResetUserDefaultsWritesOnlyUsableRecommendedModels(): void
    {
        $recommended = array_map(
            static fn (string $key): int => (int) ModelCatalog::findBidByKey($key),
            \App\Seed\DefaultModelConfigSeeder::recommendedDefaultKeys(),
        );
        $servicesById = [];
        $keyToService = [
            'anthropic:claude-sonnet-5:chat' => 'Anthropic',
            'groq:openai/gpt-oss-120b:chat' => 'Groq',
            'groq:openai/gpt-oss-120b:mem' => 'Groq',
            'google:gemini-3.1-flash-image:text2pic' => 'Google',
            'google:gemini-omni-1.2-flash:text2vid' => 'Google',
            'higgsfield:higgsfield-ai/dop/standard:text2vid' => 'Higgsfield',
            'google:gemini-2.5-flash-preview-tts:text2sound' => 'Google',
            'groq:qwen/qwen3.6-27b:pic2text' => 'Groq',
            'groq:whisper-large-v3:sound2text' => 'Groq',
            'ollama:bge-m3:vectorize' => 'Ollama',
        ];
        foreach ($keyToService as $key => $service) {
            $bid = ModelCatalog::findBidByKey($key);
            $this->assertNotNull($bid, "catalog key $key must resolve");
            $servicesById[$bid] = $service;
        }

        $this->givenModels($servicesById);
        $this->givenUsableProviders(['groq']);
        $this->modelRepository->method('findByTag')->willReturn([]);

        $this->configRepository->method('findBy')->willReturn([]);
        $this->configRepository->expects($this->once())->method('removeAll')->with([]);

        $written = [];
        $this->configRepository
            ->expects($this->atLeastOnce())
            ->method('setValue')
            ->willReturnCallback(function (int $ownerId, string $group, string $setting, string $value) use (&$written): Config {
                $this->assertSame(7, $ownerId);
                $this->assertSame('DEFAULTMODEL', $group);
                $written[$setting] = (int) $value;

                return $this->createMock(Config::class);
            });

        $result = $this->service->resetUserDefaults(7);

        $this->assertSame($written, $result['defaults']);
        $this->assertArrayNotHasKey('VECTORIZE', $written);
        $this->assertArrayNotHasKey('CHAT', $written, 'Anthropic CHAT must not be frozen when the provider has no key');
        $this->assertArrayNotHasKey('TEXT2PIC', $written, 'Google image models must not be written without a key');
        $this->assertArrayHasKey('SORT', $written);
        $this->assertSame($recommended['SORT'], $written['SORT']);
        $this->assertArrayHasKey('SOUND2TEXT', $written);
        $this->assertSame($recommended['SOUND2TEXT'], $written['SOUND2TEXT']);
        foreach ($written as $capability => $modelId) {
            $this->assertSame('Groq', $servicesById[$modelId], "$capability must resolve to a Groq model");
        }
    }

    /**
     * isModelUsable() treats an empty usable list as "cannot tell". On a
     * real install the registry is populated and [] means every provider
     * lacks credentials — writing the seed catalog would re-freeze dead
     * Claude/Gemini rows. Clear overrides and write nothing instead.
     */
    public function testResetUserDefaultsWritesNothingWhenRegisteredProvidersAreAllUnavailable(): void
    {
        $existing = [$this->createMock(Config::class)];
        $this->configRepository->method('findBy')->willReturn($existing);
        $this->configRepository->expects($this->once())->method('removeAll')->with($existing);
        $this->configRepository->expects($this->never())->method('setValue');

        $this->givenUsableProviders([], ['anthropic', 'groq', 'google', 'openai']);

        $result = $this->service->resetUserDefaults(7);

        $this->assertSame(1, $result['removed']);
        $this->assertSame(0, $result['written']);
        $this->assertSame([], $result['defaults']);
    }
}
