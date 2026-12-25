<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Health\Probe;

use App\AI\Catalog\ProviderCatalog;
use App\AI\Credential\ProviderKeyCatalog;
use App\AI\Credential\ProviderKeyStore;
use App\AI\Health\FailureKind;
use App\AI\Health\Probe\PlatformKeyModelListProbe;
use App\AI\Health\Probe\ProbeResult;
use App\AI\Service\HuggingFaceRouterPins;
use App\AI\Service\ModelProbeResult;
use App\AI\Service\OpenRouterServedModels;
use App\AI\Service\ProviderModelInventory;
use App\AI\Service\ProviderModelInventoryInterface;
use App\AI\Service\ProviderModelListing;
use App\Repository\ConfigRepository;
use App\Service\Security\EncryptionService;
use App\Tests\Support\HuggingFaceRouterStub;
use App\Tests\Support\OpenRouterStub;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * HuggingFace's whoami-v2 is not a model list but still a credential check;
 * the pins it serves come from the router's public list. OpenRouter's `/key`
 * is the same kind of check, and its models come from its public list.
 * Media/speech providers stay out — they have no cheap authenticated probe.
 */
final class PlatformKeyModelListProbeTest extends TestCase
{
    public function testSupportsListingProvidersAndHuggingFaceCredentialCheck(): void
    {
        $probe = new PlatformKeyModelListProbe(
            $this->createStub(HttpClientInterface::class),
            $this->createStub(ProviderKeyStore::class),
            $this->createStub(ProviderModelInventoryInterface::class),
            new NullLogger(),
            new ProviderKeyCatalog(ProviderCatalog::builtIn()),
        );

        self::assertTrue($probe->supports('groq'));
        self::assertTrue($probe->supports('huggingface'), 'whoami-v2 still tells a bad key from an outage');
        self::assertFalse($probe->supports('thehive'));
        self::assertFalse($probe->supports('higgsfield'));
        self::assertFalse($probe->supports('elevenlabs'));
    }

    public function testAnthropicPaginationFollowsHasMoreAndAfterId(): void
    {
        $requested = [];
        $client = new MockHttpClient(function (string $method, string $url) use (&$requested): MockResponse {
            $requested[] = $url;
            if (!str_contains($url, 'after_id=')) {
                return new MockResponse(json_encode([
                    'data' => [['id' => 'claude-a']],
                    'has_more' => true,
                    'last_id' => 'claude-a',
                ], \JSON_THROW_ON_ERROR));
            }

            return new MockResponse(json_encode([
                'data' => [['id' => 'claude-b']],
                'has_more' => false,
                'last_id' => 'claude-b',
            ], \JSON_THROW_ON_ERROR));
        });

        $keyStore = new ProviderKeyStore(
            $this->createStub(ConfigRepository::class),
            new EncryptionService('unit-test-secret', new NullLogger()),
            new NullLogger(),
            new ProviderKeyCatalog(ProviderCatalog::builtIn()),
            ['anthropic' => 'unit-test-provider-key-0123456789'],
        );

        $result = (new PlatformKeyModelListProbe(
            $client,
            $keyStore,
            $this->createStub(ProviderModelInventoryInterface::class),
            new NullLogger(),
            new ProviderKeyCatalog(ProviderCatalog::builtIn()),
        ))->probe('anthropic');

        self::assertTrue($result->isOk());
        self::assertContains('claude-a', $result->modelIds);
        self::assertContains('claude-b', $result->modelIds);
        self::assertCount(2, $requested);
        self::assertStringContainsString('after_id=claude-a', $requested[1]);
    }

    public function testATransientTransportFailureIsRetriedOnceAndThenSucceeds(): void
    {
        $attempts = 0;
        $client = new MockHttpClient(function () use (&$attempts): MockResponse {
            ++$attempts;
            if (1 === $attempts) {
                throw new \RuntimeException('Failed to connect to api.anthropic.com port 443 after 4001 ms');
            }

            return new MockResponse(json_encode([
                'data' => [['id' => 'claude-a']],
                'has_more' => false,
            ], \JSON_THROW_ON_ERROR));
        });

        $result = $this->probe($client);

        self::assertTrue($result->isOk());
        self::assertContains('claude-a', $result->modelIds);
        self::assertSame(2, $attempts);
    }

    public function testAPersistentTransportFailureStaysTransientAfterOneRetry(): void
    {
        $attempts = 0;
        $client = new MockHttpClient(function () use (&$attempts): MockResponse {
            ++$attempts;

            throw new \RuntimeException('Failed to connect to api.anthropic.com port 443 after 4001 ms');
        });

        $result = $this->probe($client);

        self::assertTrue($result->isFailed());
        self::assertSame(FailureKind::Transient, $result->kind);
        self::assertStringContainsString('Could not reach the provider API', $result->message);
        self::assertSame(2, $attempts);
    }

    public function testAnUpstreamServerErrorIsRetriedOnce(): void
    {
        $attempts = 0;
        $client = new MockHttpClient(function () use (&$attempts): MockResponse {
            ++$attempts;
            if (1 === $attempts) {
                return new MockResponse('{}', ['http_code' => 503]);
            }

            return new MockResponse(json_encode([
                'data' => [['id' => 'claude-a']],
                'has_more' => false,
            ], \JSON_THROW_ON_ERROR));
        });

        $result = $this->probe($client);

        self::assertTrue($result->isOk());
        self::assertContains('claude-a', $result->modelIds);
        self::assertSame(2, $attempts);
    }

    public function testAPersistentUpstreamServerErrorReturnsHttpStatusAfterOneRetry(): void
    {
        $attempts = 0;
        $client = new MockHttpClient(function () use (&$attempts): MockResponse {
            ++$attempts;

            return new MockResponse('{}', ['http_code' => 503]);
        });

        $result = $this->probe($client);

        self::assertTrue($result->isFailed());
        self::assertSame(FailureKind::Transient, $result->kind);
        self::assertSame('Provider catalog returned HTTP 503.', $result->message);
        self::assertSame(2, $attempts);
    }

    public function testATransientAuthOrWafRejectionIsRetriedOnceAndSucceeds(): void
    {
        $attempts = 0;
        $client = new MockHttpClient(function () use (&$attempts): MockResponse {
            ++$attempts;
            if (1 === $attempts) {
                return new MockResponse('{}', ['http_code' => 403]);
            }

            return new MockResponse(json_encode([
                'data' => [['id' => 'claude-a']],
                'has_more' => false,
            ], \JSON_THROW_ON_ERROR));
        });

        $result = $this->probe($client);

        self::assertTrue($result->isOk());
        self::assertContains('claude-a', $result->modelIds);
        self::assertSame(2, $attempts);
    }

    public function testAPersistentRejectedKeyFailsAfterOneRetry(): void
    {
        $attempts = 0;
        $client = new MockHttpClient(function () use (&$attempts): MockResponse {
            ++$attempts;

            return new MockResponse('{}', ['http_code' => 401]);
        });

        $result = $this->probe($client);

        self::assertTrue($result->isFailed());
        self::assertSame(FailureKind::Credential, $result->kind);
        self::assertSame(2, $attempts);
    }

    public function testARateLimitedCatalogCheckReturnsReachableInsteadOfFailing(): void
    {
        $attempts = 0;
        $client = new MockHttpClient(function () use (&$attempts): MockResponse {
            ++$attempts;

            return new MockResponse('{}', ['http_code' => 429]);
        });

        $result = $this->probe($client);

        self::assertTrue($result->isOk(), 'A 429 on /models proves the provider is up and accepted the key');
        self::assertFalse($result->isFailed());
        self::assertFalse($result->listingComplete);
        self::assertSame(2, $attempts);
    }

    /**
     * The token check passes and the router's list names the live pins: the
     * listing is complete, so a pin it does not name is asked about, and it
     * is not authoritative, so the list alone retires nothing.
     */
    public function testHuggingFaceListsThePinsTheRouterServes(): void
    {
        $router = new HuggingFaceRouterStub([
            'moonshotai/Kimi-K2.6' => [HuggingFaceRouterStub::partner('deepinfra')],
            'moonshotai/Kimi-K2.5' => [HuggingFaceRouterStub::partner('azure')],
        ]);

        $result = $this->huggingFaceProbe($router)->probe('HuggingFace');

        self::assertTrue($result->isOk());
        self::assertTrue($result->listingComplete);
        self::assertFalse($result->listingAuthoritative);
        self::assertTrue($result->offers('moonshotai/Kimi-K2.6:deepinfra'));
        self::assertFalse($result->offers('moonshotai/Kimi-K2.5:deepinfra'));
        // The probe checks the token, and the inventory checks it before it reads the public list.
        self::assertSame([HuggingFaceRouterStub::WHOAMI_URL, HuggingFaceRouterStub::WHOAMI_URL, HuggingFaceRouterPins::MODELS_URL], $router->urls());
        self::assertSame('Bearer '.HuggingFaceRouterStub::FAKE_TOKEN, $router->requests[0]['authorization']);
        self::assertNull($router->requests[2]['authorization'], 'the token goes to the token check only');
    }

    /**
     * A pin is matched as the availability check matches it: exactly. The
     * generic listing match also accepts a listed id that ends on `/` and the
     * wanted one (Google's `models/…` prefix), which would make a listed
     * `org/model:partner` speak for a row `model:partner`, and the router
     * would never be asked about that row.
     */
    public function testAHuggingFacePinIsMatchedExactlyNotByItsEnding(): void
    {
        $router = new HuggingFaceRouterStub([
            'moonshotai/Kimi-K2.6' => [HuggingFaceRouterStub::partner('deepinfra')],
        ]);

        $result = $this->huggingFaceProbe($router)->probe('HuggingFace');

        self::assertTrue($result->offers('moonshotai/Kimi-K2.6:deepinfra'));
        self::assertTrue($result->offers('MoonshotAI/kimi-k2.6:DeepInfra'), 'the list is matched whatever the case');
        self::assertFalse($result->offers('Kimi-K2.6:deepinfra'), 'another model than the listed one');
        self::assertFalse($result->offers('Kimi-K2.6'), 'and so is the model without its namespace');
    }

    public function testAHuggingFacePinTheListDoesNotNameIsConfirmedAtTheRouter(): void
    {
        $router = new HuggingFaceRouterStub([
            'moonshotai/Kimi-K2.5' => [HuggingFaceRouterStub::partner('azure')],
            'moonshotai/Kimi-K2.6' => [HuggingFaceRouterStub::partner('deepinfra', priced: false)],
        ]);
        $probe = $this->huggingFaceProbe($router);

        self::assertSame(ModelProbeResult::Gone, $probe->confirm('HuggingFace', 'moonshotai/Kimi-K2.5:deepinfra'));
        self::assertSame(ModelProbeResult::Alive, $probe->confirm('HuggingFace', 'moonshotai/Kimi-K2.6:deepinfra'));
        self::assertSame(ModelProbeResult::Inconclusive, $probe->confirm('HuggingFace', ' '));
    }

    /**
     * A rejected token is a credential problem of the whole provider. The
     * router is not asked: its list is public and would look healthy.
     */
    public function testARejectedHuggingFaceTokenIsACredentialFailure(): void
    {
        $router = new HuggingFaceRouterStub(['moonshotai/Kimi-K2.6' => [HuggingFaceRouterStub::partner('deepinfra')]]);
        $router->whoamiStatus = 401;

        $result = $this->huggingFaceProbe($router)->probe('HuggingFace');

        self::assertTrue($result->isFailed());
        self::assertSame(FailureKind::Credential, $result->kind);
        self::assertSame([HuggingFaceRouterStub::WHOAMI_URL, HuggingFaceRouterStub::WHOAMI_URL], $router->urls(), 'one retry, and no request to the router');
    }

    /**
     * The token works and the list cannot be read or is empty: that says
     * nothing about any pin. The result is the bare reachability check, and
     * the evaluator asks about no model.
     */
    #[DataProvider('unreadableRouterLists')]
    public function testAnUnreadableHuggingFaceListSaysNothingAboutAnyPin(int $status, ?string $body): void
    {
        $router = new HuggingFaceRouterStub(['moonshotai/Kimi-K2.6' => [HuggingFaceRouterStub::partner('deepinfra')]]);
        $router->listStatus = $status;
        $router->listBody = $body;

        $result = $this->huggingFaceProbe($router)->probe('HuggingFace');

        self::assertTrue($result->isOk(), 'the provider is up and the token works');
        self::assertFalse($result->listingComplete);
        self::assertSame([], $result->modelIds);
        self::assertStringContainsString('could not be read', $result->message);
    }

    /**
     * @return iterable<string, array{int, string|null}>
     */
    public static function unreadableRouterLists(): iterable
    {
        yield 'the router is down' => [503, '{"error":"unavailable"}'];
        yield 'an empty list' => [200, '{"object":"list","data":[]}'];
        yield 'not json' => [200, '<html>Bad gateway</html>'];
    }

    public function testHuggingFaceWithoutATokenIsSkipped(): void
    {
        $router = new HuggingFaceRouterStub(['moonshotai/Kimi-K2.6' => [HuggingFaceRouterStub::partner('deepinfra')]]);

        $result = $this->huggingFaceProbe($router, token: null)->probe('HuggingFace');

        self::assertTrue($result->isSkipped());
        self::assertSame([], $router->requests);
    }

    /**
     * OpenRouter's key endpoint proves the key and names no model. Its public
     * list is the hint (#4145), matched exactly: a listed model does not
     * speak for the same model with a routing suffix, which is asked about.
     */
    public function testOpenRouterOffersTheModelsOfItsPublicList(): void
    {
        $openRouter = new OpenRouterStub(['z-ai/glm-5.4' => 3, 'deepseek/deepseek-v4.1-flash' => 2]);

        $result = $this->openRouterProbe($openRouter)->probe('OpenRouter');

        self::assertTrue($result->isOk());
        self::assertTrue($result->listingComplete);
        self::assertFalse($result->listingAuthoritative, 'the list is a hint; the address of a model decides');
        self::assertTrue($result->offers('z-ai/glm-5.4'));
        self::assertTrue($result->offers('Z-AI/GLM-5.4'), 'the list is matched whatever the case');
        self::assertFalse($result->offers('glm-5.4'), 'the model without its lab is another id');
        self::assertFalse($result->offers('z-ai/glm-5.4:nitro'));
        self::assertFalse($result->offers('moonshotai/kimi-k2.6'));
        self::assertSame(
            [OpenRouterStub::KEY_URL, OpenRouterStub::KEY_URL, OpenRouterServedModels::MODELS_URL],
            $openRouter->urls(),
            'the probe proves the key, then the inventory proves it for itself and reads the list',
        );
    }

    public function testAnOpenRouterModelTheListDoesNotNameIsConfirmedAtItsOwnAddress(): void
    {
        $openRouter = new OpenRouterStub(['z-ai/glm-5.4' => 3]);
        $openRouter->unlisted = ['z-ai/glm-5.4:nitro' => 3];
        $probe = $this->openRouterProbe($openRouter);

        self::assertSame(ModelProbeResult::Gone, $probe->confirm('OpenRouter', 'moonshotai/kimi-k2.6'));
        self::assertSame(ModelProbeResult::Alive, $probe->confirm('OpenRouter', 'z-ai/glm-5.4:nitro'));
        self::assertSame(ModelProbeResult::Inconclusive, $probe->confirm('OpenRouter', ' '));
    }

    /**
     * A rejected key is a credential problem of the whole provider. The list
     * is not asked: it is public and would look healthy.
     */
    public function testARejectedOpenRouterKeyIsACredentialFailure(): void
    {
        $openRouter = new OpenRouterStub(['z-ai/glm-5.4' => 3]);
        $openRouter->keyStatus = 401;

        $result = $this->openRouterProbe($openRouter)->probe('OpenRouter');

        self::assertTrue($result->isFailed());
        self::assertSame(FailureKind::Credential, $result->kind);
        self::assertSame([OpenRouterStub::KEY_URL, OpenRouterStub::KEY_URL], $openRouter->urls(), 'one retry, and no request to the list');
    }

    /**
     * The key works and the list cannot be read or is empty: that says
     * nothing about any model. The result is the bare reachability check.
     */
    #[DataProvider('unreadableOpenRouterLists')]
    public function testAnUnreadableOpenRouterListSaysNothingAboutAnyModel(int $status, ?string $body): void
    {
        $openRouter = new OpenRouterStub(['z-ai/glm-5.4' => 3]);
        $openRouter->listStatus = $status;
        $openRouter->listBody = $body;

        $result = $this->openRouterProbe($openRouter)->probe('OpenRouter');

        self::assertTrue($result->isOk(), 'the provider is up and the key works');
        self::assertFalse($result->listingComplete);
        self::assertSame([], $result->modelIds);
        self::assertStringContainsString('could not be read', $result->message);
    }

    /**
     * @return iterable<string, array{int, string|null}>
     */
    public static function unreadableOpenRouterLists(): iterable
    {
        yield 'the list is down' => [503, null];
        yield 'an empty list' => [200, '{"data":[]}'];
        yield 'not json' => [200, '<html>Bad gateway</html>'];
    }

    public function testOpenRouterWithoutAKeyIsSkipped(): void
    {
        $openRouter = new OpenRouterStub(['z-ai/glm-5.4' => 3]);

        $result = $this->openRouterProbe($openRouter, key: null)->probe('OpenRouter');

        self::assertTrue($result->isSkipped());
        self::assertSame([], $openRouter->requests);
    }

    /**
     * A provider whose key endpoint proves the key and for which nothing
     * reads what it serves keeps the bare reachability check.
     */
    public function testACredentialsOnlyProviderWithoutAPublicListKeepsTheBareReachabilityCheck(): void
    {
        $openRouter = new OpenRouterStub(['z-ai/glm-5.4' => 3]);
        $config = $this->createStub(ConfigRepository::class);
        $inventory = $this->createStub(ProviderModelInventoryInterface::class);
        $inventory->method('fetch')->willReturn(ProviderModelListing::noListingEndpoint('Provider exposes no model-listing endpoint.'));
        $inventory->method('probe')->willReturn(ModelProbeResult::Inconclusive);

        $probe = new PlatformKeyModelListProbe(
            $openRouter->client(),
            $openRouter->keyStore($config),
            $inventory,
            new NullLogger(),
            new ProviderKeyCatalog(ProviderCatalog::builtIn()),
        );
        $result = $probe->probe('OpenRouter');

        self::assertTrue($result->isOk());
        self::assertFalse($result->listingComplete);
        self::assertSame('Credentials accepted; this provider does not publish a model list.', $result->message);
        self::assertSame(ModelProbeResult::Inconclusive, $probe->confirm('OpenRouter', 'moonshotai/kimi-k2.6'));
    }

    private function openRouterProbe(OpenRouterStub $openRouter, ?string $key = OpenRouterStub::FAKE_KEY): PlatformKeyModelListProbe
    {
        $config = $this->createStub(ConfigRepository::class);

        return new PlatformKeyModelListProbe(
            $openRouter->client(),
            $openRouter->keyStore($config, $key),
            $openRouter->inventory($config, $key),
            new NullLogger(),
            new ProviderKeyCatalog(ProviderCatalog::builtIn()),
        );
    }

    private function huggingFaceProbe(HuggingFaceRouterStub $router, ?string $token = HuggingFaceRouterStub::FAKE_TOKEN): PlatformKeyModelListProbe
    {
        $config = $this->createStub(ConfigRepository::class);

        return new PlatformKeyModelListProbe(
            $router->client(),
            $router->keyStore($config, $token),
            $router->inventory($config, $token),
            new NullLogger(),
            new ProviderKeyCatalog(ProviderCatalog::builtIn()),
        );
    }

    private function probe(HttpClientInterface $client): ProbeResult
    {
        $keyStore = new ProviderKeyStore(
            $this->createStub(ConfigRepository::class),
            new EncryptionService('unit-test-secret', new NullLogger()),
            new NullLogger(),
            new ProviderKeyCatalog(ProviderCatalog::builtIn()),
            ['anthropic' => 'unit-test-provider-key-0123456789'],
        );

        return (new PlatformKeyModelListProbe(
            $client,
            $keyStore,
            $this->createStub(ProviderModelInventoryInterface::class),
            new NullLogger(),
            new ProviderKeyCatalog(ProviderCatalog::builtIn()),
        ))->probe('anthropic');
    }
}
