<?php

declare(strict_types=1);

namespace App\Tests\AI\Credential;

use App\AI\Catalog\DescribesProviderInterface;
use App\AI\Catalog\ProviderBranding;
use App\AI\Catalog\ProviderCapability;
use App\AI\Catalog\ProviderCatalog;
use App\AI\Catalog\ProviderDefaults;
use App\AI\Catalog\ProviderDescriptor;
use App\AI\Catalog\ProviderDialects;
use App\AI\Catalog\ProviderEndpoint;
use App\AI\Catalog\ProviderPricing;
use App\AI\Credential\ProviderDefaultsService;
use App\AI\Credential\ProviderKeyCatalog;
use App\Entity\Config;
use App\Model\ModelCatalog;
use App\Repository\ConfigRepository;
use App\Repository\ModelRepository;
use App\Tests\Support\CatalogKeyModels;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class ProviderDefaultsServiceTest extends TestCase
{
    /** @var array<string, string> keyed by "owner|group|setting" */
    private array $written = [];

    private ConfigRepository&Stub $configRepository;
    private ArrayAdapter $cache;
    private ProviderDefaultsService $service;

    protected function setUp(): void
    {
        $this->written = [];

        $this->configRepository = $this->createStub(ConfigRepository::class);
        $this->configRepository->method('setValue')->willReturnCallback(
            function (int $ownerId, string $group, string $setting, string $value): Config {
                $this->written[$ownerId.'|'.$group.'|'.$setting] = $value;

                return (new Config())->setOwnerId($ownerId)->setGroup($group)->setSetting($setting)->setValue($value);
            }
        );

        $this->cache = new ArrayAdapter();
        $this->service = new ProviderDefaultsService($this->configRepository, $this->cache, new NullLogger(), new ProviderKeyCatalog(ProviderCatalog::builtIn()), ProviderCatalog::builtIn(), CatalogKeyModels::seeded($this->createStub(ModelRepository::class)));
    }

    /**
     * Locks the mapping promised in the class docblock: every catalog key in
     * each provider's descriptor defaults must resolve to exactly one ModelCatalog entry. Fails
     * on catalog drift (renamed/removed models) at test time instead of at
     * apply time in an operator's install.
     */
    /**
     * Media and speech providers share the key store (Providers & keys is the one
     * editor) but serve no chat model, so they have no recommended defaults.
     * Perplexity is here since its Sonar rows are retired: the key still serves
     * the web search, and the catalog has no chat row for it. Anything else in
     * the store must have some.
     */
    private const NO_CHAT_PROVIDERS = ['thehive', 'higgsfield', 'elevenlabs', 'perplexity'];

    /**
     * @return list<string>
     */
    private static function chatProviders(): array
    {
        $catalog = new ProviderKeyCatalog(ProviderCatalog::builtIn());
        $chat = array_values(array_filter($catalog->providerNames(), $catalog->servesChat(...)));
        $chat[] = 'ollama';

        return $chat;
    }

    /**
     * The catalog flag is what the API and the first-run wizard read; the
     * defaults service must agree with it in both directions.
     */
    public function testMediaAndSpeechProvidersHaveNoDefaultsAndSayWhy(): void
    {
        $catalog = new ProviderKeyCatalog(ProviderCatalog::builtIn());
        foreach (self::NO_CHAT_PROVIDERS as $provider) {
            self::assertFalse($catalog->servesChat($provider), $provider.' is a media/speech provider');
            self::assertFalse($this->service->supports($provider), $provider.' serves no chat model and must not offer "apply defaults"');
        }
        foreach ($catalog->providerNames() as $provider) {
            self::assertSame(
                $catalog->servesChat($provider),
                $this->service->supports($provider),
                $provider.': catalog chat flag and recommended defaults disagree'
            );
        }
    }

    public function testEveryRecommendedDefaultResolvesInTheModelCatalog(): void
    {
        foreach (self::chatProviders() as $provider) {
            self::assertTrue($this->service->supports($provider), sprintf('No recommended defaults defined for supported provider "%s"', $provider));

            $defaults = $this->service->getRecommendedDefaults($provider);

            self::assertNotEmpty($defaults);
            self::assertArrayHasKey('CHAT', $defaults, sprintf('Provider "%s" must at least bind a CHAT default', $provider));
            foreach ($defaults as $capability => $bid) {
                self::assertGreaterThan(0, $bid, sprintf('%s/%s resolved to an invalid BID', $provider, $capability));
            }
        }
    }

    /**
     * Resolving is not enough. "Use this provider" writes these bindings
     * unattended — the first-run wizard, the admin button and
     * `app:provider:apply-defaults --auto` on container start all go through
     * here — so a recommendation pointing at a model that has since been
     * retired or deactivated would silently bind the install to something that
     * cannot serve a request. That is not hypothetical: the xAI SOUND2TEXT
     * recommendation outlived the retirement of `grok-stt` and had to be
     * removed by hand in #1514, and nothing would have caught it. That
     * retirement was taken back in #4078; the rule stands.
     */
    public function testNoRecommendedDefaultPointsAtARetiredOrInactiveModel(): void
    {
        $byBid = [];
        foreach (ModelCatalog::all() as $model) {
            $byBid[(int) $model['id']] = $model;
        }

        $problems = [];
        foreach (self::chatProviders() as $provider) {
            foreach ($this->service->getRecommendedDefaults($provider) as $capability => $bid) {
                $reasons = [];
                if (ModelCatalog::isRetired($bid)) {
                    $reasons[] = 'retired';
                }
                if (0 === (int) ($byBid[$bid]['active'] ?? 0)) {
                    $reasons[] = 'inactive';
                }
                if ([] !== $reasons) {
                    $problems[] = sprintf('%s/%s → BID %d (%s)', $provider, $capability, $bid, implode(' + ', $reasons));
                }
            }
        }

        self::assertSame([], $problems, sprintf(
            "Recommended default(s) point at a model that can no longer serve a request:\n  %s\n"
            ."Repoint them at a live model, or drop the capability from the provider's descriptor defaults so it keeps\n"
            .'whatever the install had instead of being rebound to a dead model.',
            implode("\n  ", $problems),
        ));
    }

    public function testAutoApplyNoopsWhenCurrentDefaultIsAvailable(): void
    {
        $this->configRepository->method('getValue')->willReturn('anthropic');

        $applied = $this->service->autoApplyBestAvailable([
            'anthropic' => true,
            'groq' => true,
        ]);

        self::assertNull($applied);
        self::assertSame([], $this->written);
    }

    public function testAutoApplyPicksFirstAvailableInPreferenceOrder(): void
    {
        $this->configRepository->method('getValue')->willReturn('anthropic');

        $applied = $this->service->autoApplyBestAvailable([
            'anthropic' => false,
            'openai' => false,
            'groq' => true,
            'google' => true,
        ]);

        self::assertSame('groq', $applied);
        self::assertSame('groq', $this->written['0|ai|default_chat_provider'] ?? null);
    }

    public function testAutoApplyDoesNothingWhenNoProviderIsAvailable(): void
    {
        $this->configRepository->method('getValue')->willReturn('anthropic');

        // A reachable-but-empty Ollama must arrive here as false — otherwise the
        // install would silently bind CHAT to a model that was never pulled.
        $applied = $this->service->autoApplyBestAvailable([
            'anthropic' => false,
            'groq' => false,
            'ollama' => false,
        ]);

        self::assertNull($applied);
        self::assertSame([], $this->written, 'nothing may be written when no provider can serve chat');
    }

    public function testAutoApplyFallsThroughToOllama(): void
    {
        $this->configRepository->method('getValue')->willReturn('anthropic');

        $applied = $this->service->autoApplyBestAvailable([
            'anthropic' => false,
            'ollama' => true,
        ]);

        self::assertSame('ollama', $applied);
        self::assertSame('ollama', $this->written['0|ai|default_chat_provider'] ?? null);
    }

    /**
     * The test/E2E environment routes chat at the TestProvider on purpose, and a
     * dummy GROQ_API_KEY makes Groq look "available" (isAvailable() only checks
     * that a key string exists). Auto-apply must not hijack that: it broke the
     * Ollama and WhatsApp E2E suites by silently repointing chat at Groq, which
     * then answered "invalid api key".
     */
    public function testAutoApplyNeverOverridesTheTestProviderDefault(): void
    {
        $this->configRepository->method('getValue')->willReturn('test');

        $applied = $this->service->autoApplyBestAvailable(['test' => false, 'groq' => true], 'test');

        self::assertNull($applied);
        self::assertSame([], $this->written);
    }

    /**
     * A deliberately chosen local default must survive a transient outage — one
     * request while Ollama restarts may not permanently repoint the install at a
     * cloud provider.
     */
    public function testAutoApplyNeverOverridesAKeylessDefaultThatIsMomentarilyUnavailable(): void
    {
        $this->configRepository->method('getValue')->willReturn('ollama');

        $applied = $this->service->autoApplyBestAvailable(['ollama' => false, 'groq' => true], 'ollama');

        self::assertNull($applied);
        self::assertSame([], $this->written);
    }

    /**
     * Guards the case where the provider flag and the CHAT binding disagree: an
     * admin picked an Ollama chat model while the flag still says anthropic.
     * The explicit binding wins — nothing is rewritten.
     */
    public function testAutoApplyRespectsAnExplicitKeylessChatBindingOverTheProviderFlag(): void
    {
        $this->configRepository->method('getValue')->willReturn('anthropic');

        $applied = $this->service->autoApplyBestAvailable(['anthropic' => false, 'groq' => true], 'ollama');

        self::assertNull($applied);
        self::assertSame([], $this->written);
    }

    /**
     * The Tier 3 target case: the seeded Anthropic default with no Anthropic key.
     */
    public function testAutoApplyRepairsAKeyedCloudDefaultWithoutAKey(): void
    {
        $this->configRepository->method('getValue')->willReturn('anthropic');

        $applied = $this->service->autoApplyBestAvailable(['anthropic' => false, 'groq' => true], 'anthropic');

        self::assertSame('groq', $applied);
        self::assertSame('groq', $this->written['0|ai|default_chat_provider'] ?? null);
    }

    public function testUnknownProviderIsRejected(): void
    {
        self::assertFalse($this->service->supports('not-a-provider'));

        $this->expectException(\InvalidArgumentException::class);
        $this->service->getRecommendedDefaults('not-a-provider');
    }

    public function testApplyGlobalDefaultsWritesBindingsProviderFlagAndClearsCache(): void
    {
        $item = $this->cache->getItem('model_config_probe');
        $item->set('cached');
        $this->cache->save($item);

        $applied = $this->service->applyGlobalDefaults('groq');

        foreach ($applied as $capability => $bid) {
            self::assertSame((string) $bid, $this->written['0|DEFAULTMODEL|'.$capability] ?? null, sprintf('capability %s must be written as a global default', $capability));
        }
        self::assertSame('groq', $this->written['0|ai|default_chat_provider'] ?? null);
        self::assertFalse($this->cache->getItem('model_config_probe')->isHit(), 'model_config cache must be invalidated');
    }

    public function testApplyDoesNotTouchUnrelatedCapabilities(): void
    {
        $this->service->applyGlobalDefaults('groq');

        self::assertArrayNotHasKey('0|DEFAULTMODEL|VECTORIZE', $this->written, 'VECTORIZE (local embeddings) must keep its current value');
    }

    public function testTwoProvidersWithTheSameRankBothStayInThePreferenceOrder(): void
    {
        $catalog = new ProviderCatalog([TiedBravoProvider::class, TiedAlphaProvider::class, RankedFirstProvider::class]);
        $service = new ProviderDefaultsService($this->configRepository, $this->cache, new NullLogger(), new ProviderKeyCatalog($catalog), $catalog, CatalogKeyModels::seeded($this->createStub(ModelRepository::class)));

        self::assertSame(['first', 'alpha', 'bravo'], $service->preferenceOrder(), 'rank first, then the name breaks the tie; nobody is dropped');
    }
}

/** @internal */
abstract class RankedFixtureProvider implements DescribesProviderInterface
{
    protected static function ranked(string $name, int $rank): ProviderDescriptor
    {
        return new ProviderDescriptor(
            name: $name,
            displayName: ucfirst($name),
            capabilities: [ProviderCapability::Chat],
            endpoints: [ProviderEndpoint::localChatCompletions()],
            key: null,
            dialects: new ProviderDialects(),
            defaults: new ProviderDefaults(bindings: ['CHAT' => $name.':model:chat'], preferenceRank: $rank),
            pricing: ProviderPricing::none(),
            liveVoiceSessions: null,
            branding: new ProviderBranding('mdi:robot'),
        );
    }
}

/** @internal */
final class RankedFirstProvider extends RankedFixtureProvider
{
    public static function descriptor(): ProviderDescriptor
    {
        return self::ranked('first', 1);
    }
}

/** @internal */
final class TiedAlphaProvider extends RankedFixtureProvider
{
    public static function descriptor(): ProviderDescriptor
    {
        return self::ranked('alpha', 7);
    }
}

/** @internal */
final class TiedBravoProvider extends RankedFixtureProvider
{
    public static function descriptor(): ProviderDescriptor
    {
        return self::ranked('bravo', 7);
    }
}
