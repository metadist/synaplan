<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Service;

use App\AI\Catalog\ProviderCatalog;
use App\AI\Credential\ProviderKeyCatalog;
use App\AI\Credential\ProviderKeyStore;
use App\AI\Service\HuggingFaceRouterPins;
use App\AI\Service\ModelProbeResult;
use App\AI\Service\OpenRouterServedModels;
use App\AI\Service\ProviderModelInventory;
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

final class ProviderModelInventoryTest extends TestCase
{
    public function testParsesOpenAiCompatibleListing(): void
    {
        $listing = $this->inventory(new MockResponse('{"data":[{"id":"openai/gpt-oss-120b"},{"id":"Whisper-Large-V3"}]}'))
            ->fetch('groq');

        $this->assertTrue($listing->isConclusive());
        $this->assertTrue($listing->serves('openai/gpt-oss-120b'));
        $this->assertTrue($listing->serves('whisper-large-v3'), 'Model ids must match case-insensitively.');
        $this->assertFalse($listing->serves('llama-3.3-70b-versatile'));
    }

    public function testParsesGeminiListingAndStripsTheModelsPrefix(): void
    {
        $listing = $this->inventory(new MockResponse('{"models":[{"name":"models/gemini-2.5-flash"}]}'), 'google')
            ->fetch('google');

        $this->assertTrue($listing->isConclusive());
        $this->assertTrue($listing->serves('gemini-2.5-flash'));
    }

    /**
     * An empty or unrecognised payload must never become a conclusive empty
     * catalog — that would report every model of the provider as discontinued.
     */
    public function testEmptyPayloadIsInconclusiveRatherThanAnEmptyCatalog(): void
    {
        $listing = $this->inventory(new MockResponse('{"data":[]}'))->fetch('groq');

        $this->assertFalse($listing->isConclusive());
        $this->assertSame(ProviderModelListing::STATUS_UNREACHABLE, $listing->status);
    }

    public function testHttpErrorIsInconclusive(): void
    {
        $listing = $this->inventory(new MockResponse('{"error":"nope"}', ['http_code' => 500]))->fetch('groq');

        $this->assertFalse($listing->isConclusive());
        $this->assertSame(ProviderModelListing::STATUS_UNREACHABLE, $listing->status);
    }

    public function testTransportFailureIsInconclusive(): void
    {
        $client = new MockHttpClient(static function (): MockResponse {
            throw new \RuntimeException('DNS failure');
        });

        $listing = $this->inventoryWithClient($client)->fetch('groq');

        $this->assertFalse($listing->isConclusive());
        $this->assertSame(ProviderModelListing::STATUS_UNREACHABLE, $listing->status);
    }

    public function testProviderWithoutKeyIsReportedAsNotConfigured(): void
    {
        $listing = $this->inventory(new MockResponse('{"data":[{"id":"x"}]}'), 'google')->fetch('mistral');

        $this->assertSame(ProviderModelListing::STATUS_NOT_CONFIGURED, $listing->status);
        $this->assertFalse($listing->isConclusive());
    }

    /**
     * HuggingFace validates keys against `whoami-v2`, which lists no models.
     * What it serves is the router's public list: one id per model and live
     * partner. The token goes to the token check, which comes first, and is
     * not sent to the router.
     */
    public function testHuggingFaceListsThePinsOfTheRouter(): void
    {
        $router = new HuggingFaceRouterStub([
            'moonshotai/Kimi-K2.6' => [HuggingFaceRouterStub::partner('deepinfra'), HuggingFaceRouterStub::partner('parasail', priced: false)],
            'moonshotai/Kimi-K2.5' => [HuggingFaceRouterStub::partner('azure'), HuggingFaceRouterStub::partner('deepinfra', status: 'staging')],
        ]);

        $listing = $router->inventory($this->createStub(ConfigRepository::class))->fetch('HuggingFace');

        $this->assertTrue($listing->isConclusive());
        $this->assertTrue($listing->serves('moonshotai/Kimi-K2.6:deepinfra'));
        $this->assertTrue($listing->serves('moonshotai/Kimi-K2.6:parasail'), 'A live partner without a price still serves the pin.');
        $this->assertFalse($listing->serves('moonshotai/Kimi-K2.5:deepinfra'), 'A partner that is not live does not serve the pin.');
        $this->assertSame([HuggingFaceRouterStub::WHOAMI_URL, HuggingFaceRouterPins::MODELS_URL], $router->urls());
        $this->assertSame('Bearer '.HuggingFaceRouterStub::FAKE_TOKEN, $router->requests[0]['authorization']);
        $this->assertNull($router->requests[1]['authorization'], 'The public list is read without the token.');
    }

    /**
     * The availability check reads the inventory without the health probe
     * before it. A token HuggingFace rejects must not end as "checked": the
     * public list would answer all the same.
     */
    #[DataProvider('refusedTokens')]
    public function testARejectedHuggingFaceTokenLeavesTheProviderUnchecked(int $status): void
    {
        $router = new HuggingFaceRouterStub(['moonshotai/Kimi-K2.6' => [HuggingFaceRouterStub::partner('deepinfra')]]);
        $router->whoamiStatus = $status;

        $listing = $router->inventory($this->createStub(ConfigRepository::class))->fetch('huggingface');

        $this->assertFalse($listing->isConclusive());
        $this->assertSame(ProviderModelListing::STATUS_UNREACHABLE, $listing->status);
        $this->assertSame(sprintf('The provider API returned HTTP %d.', $status), $listing->detail);
        $this->assertSame([HuggingFaceRouterStub::WHOAMI_URL], $router->urls(), 'The router is not asked.');
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function refusedTokens(): iterable
    {
        yield 'revoked' => [401];
        yield 'not allowed' => [403];
        yield 'the token check is down' => [503];
    }

    /**
     * A list that cannot be read, is empty, or names no live partner must
     * never become a conclusive empty catalog: every pin would look gone.
     */
    #[DataProvider('unreadableRouterLists')]
    public function testAnUnreadableHuggingFaceListIsInconclusive(int $status, ?string $body): void
    {
        $router = new HuggingFaceRouterStub();
        $router->listStatus = $status;
        $router->listBody = $body;

        $listing = $router->inventory($this->createStub(ConfigRepository::class))->fetch('huggingface');

        $this->assertFalse($listing->isConclusive());
        $this->assertSame(ProviderModelListing::STATUS_UNREACHABLE, $listing->status);
        $this->assertSame([], $listing->modelIds);
    }

    /**
     * @return iterable<string, array{int, string|null}>
     */
    public static function unreadableRouterLists(): iterable
    {
        yield 'server error' => [503, '{"error":"unavailable"}'];
        yield 'a redirect' => [302, ''];
        yield 'rate limited' => [429, '{}'];
        yield 'an empty list' => [200, '{"object":"list","data":[]}'];
        yield 'no list at all' => [200, '{"error":"maintenance"}'];
        yield 'not json' => [200, '<html>Bad gateway</html>'];
        yield 'models without a live partner' => [200, '{"data":[{"id":"moonshotai/Kimi-K2.6","providers":[{"provider":"deepinfra","status":"staging"}]}]}'];
    }

    public function testHuggingFaceWithoutATokenIsNotConfiguredAndNotAsked(): void
    {
        $router = new HuggingFaceRouterStub(['moonshotai/Kimi-K2.6' => [HuggingFaceRouterStub::partner('deepinfra')]]);
        $inventory = $router->inventory($this->createStub(ConfigRepository::class), token: null);

        $this->assertSame(ProviderModelListing::STATUS_NOT_CONFIGURED, $inventory->fetch('huggingface')->status);
        $this->assertSame(ModelProbeResult::Inconclusive, $inventory->probe('huggingface', 'moonshotai/Kimi-K2.6:deepinfra'));
        $this->assertSame([], $router->requests);
    }

    /**
     * The verdict about one pin comes from the router's answer about its
     * model. The Kimi K2.5 case of 2026-12-10: the model is still routed,
     * DeepInfra no longer serves it, and every call to the pin answers
     * HTTP 400 `model_not_supported`.
     */
    public function testAHuggingFacePinIsJudgedByThePartnersOfItsModel(): void
    {
        $router = new HuggingFaceRouterStub([
            'moonshotai/Kimi-K2.5' => [HuggingFaceRouterStub::partner('amazon-bedrock'), HuggingFaceRouterStub::partner('azure')],
            'moonshotai/Kimi-K2.6' => [HuggingFaceRouterStub::partner('deepinfra', priced: false)],
        ]);
        $inventory = $router->inventory($this->createStub(ConfigRepository::class));

        $this->assertSame(ModelProbeResult::Gone, $inventory->probe('HuggingFace', 'moonshotai/Kimi-K2.5:deepinfra'));
        $this->assertSame(ModelProbeResult::Alive, $inventory->probe('HuggingFace', 'moonshotai/Kimi-K2.5:azure'));
        $this->assertSame(ModelProbeResult::Alive, $inventory->probe('HuggingFace', 'moonshotai/Kimi-K2.6:deepinfra'), 'A live partner without a price serves the pin.');
        $this->assertSame(ModelProbeResult::Gone, $inventory->probe('HuggingFace', 'moonshotai/Kimi-K2:deepinfra'), 'The router does not know the model of the pin.');
        $this->assertSame(ModelProbeResult::Inconclusive, $inventory->probe('HuggingFace', 'BAAI/bge-m3'), 'An id without a partner may be served by another route.');

        $this->assertSame(HuggingFaceRouterPins::MODELS_URL.'/moonshotai/Kimi-K2.5', $router->urls()[0]);
        foreach ($router->requests as $request) {
            $this->assertSame('GET', $request['method']);
            $this->assertNull($request['authorization'], 'The router answers about a model without the token.');
        }
    }

    #[DataProvider('routerAnswersThatSayNothing')]
    public function testARouterAnswerThatSaysNothingLeavesAHuggingFacePinOpen(int $status): void
    {
        $router = new HuggingFaceRouterStub(['moonshotai/Kimi-K2.5' => [HuggingFaceRouterStub::partner('azure')]]);
        $router->modelStatus = $status;

        $verdict = $router->inventory($this->createStub(ConfigRepository::class))->probe('huggingface', 'moonshotai/Kimi-K2.5:deepinfra');

        $this->assertSame(ModelProbeResult::Inconclusive, $verdict);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function routerAnswersThatSayNothing(): iterable
    {
        yield 'rate limited' => [429];
        yield 'server error' => [500];
        yield 'unavailable' => [503];
        yield 'a redirect' => [302];
        yield 'forbidden' => [403];
    }

    public function testATransportFailureLeavesAHuggingFacePinOpen(): void
    {
        $client = new MockHttpClient(static function (): MockResponse {
            throw new \RuntimeException('DNS failure');
        });

        $inventory = $this->inventoryWithClient($client, 'huggingface');

        $this->assertSame(ModelProbeResult::Inconclusive, $inventory->probe('huggingface', 'moonshotai/Kimi-K2.5:deepinfra'));
        $this->assertSame(ProviderModelListing::STATUS_UNREACHABLE, $inventory->fetch('huggingface')->status);
    }

    public function testAHuggingFaceIdThatIsNoModelIdIsNotAsked(): void
    {
        $router = new HuggingFaceRouterStub();
        $inventory = $router->inventory($this->createStub(ConfigRepository::class));

        $this->assertSame(ModelProbeResult::Inconclusive, $inventory->probe('huggingface', '../api/whoami-v2:deepinfra'));
        $this->assertSame(ModelProbeResult::Inconclusive, $inventory->probe('huggingface', 'moonshotai/Kimi-K2.5:'));
        $this->assertSame([], $router->requests);
    }

    /**
     * OpenRouter's key endpoint (`/key`) names no model either. Its public
     * list does (#4145): the key is proven first, then the list is read
     * without it.
     */
    public function testOpenRouterListsTheModelsOfItsPublicList(): void
    {
        $openRouter = new OpenRouterStub(['z-ai/glm-5.4' => 3, 'deepseek/deepseek-v4.1-flash' => 2, 'deepseek/deepseek-v4.1-flash:free' => 1]);

        $listing = $openRouter->inventory($this->createStub(ConfigRepository::class))->fetch('openrouter');

        $this->assertTrue($listing->isConclusive());
        $this->assertTrue($listing->serves('z-ai/glm-5.4'));
        $this->assertTrue($listing->serves('Z-AI/GLM-5.4'), 'Model ids must match case-insensitively.');
        $this->assertTrue($listing->serves('deepseek/deepseek-v4.1-flash:free'));
        $this->assertFalse($listing->serves('z-ai/glm-5.4:nitro'), 'A routing suffix is not in the list; it is asked about.');
        $this->assertFalse($listing->serves('moonshotai/kimi-k2.6'));
        $this->assertSame([OpenRouterStub::KEY_URL, OpenRouterServedModels::MODELS_URL], $openRouter->urls());
        $this->assertSame('Bearer '.OpenRouterStub::FAKE_KEY, $openRouter->requests[0]['authorization']);
        $this->assertNull($openRouter->requests[1]['authorization'], 'The list is public: the key is not sent to it.');
    }

    /**
     * A caller that has just had the key accepted says so, and the key
     * endpoint is not asked a second time in the same run: a second check
     * that is rate limited would leave the run without a list (#4147).
     */
    public function testACallerThatHasCheckedTheKeyIsNotMadeToCheckItAgain(): void
    {
        $openRouter = new OpenRouterStub(['z-ai/glm-5.4' => 3]);
        $openRouter->keyStatus = 429;
        $router = new HuggingFaceRouterStub(['moonshotai/Kimi-K2.6' => [HuggingFaceRouterStub::partner('deepinfra')]]);
        $router->whoamiStatus = 429;
        $config = $this->createStub(ConfigRepository::class);

        $this->assertTrue($openRouter->inventory($config)->fetch('openrouter', keyAccepted: true)->serves('z-ai/glm-5.4'));
        $this->assertSame([OpenRouterServedModels::MODELS_URL], $openRouter->urls());
        $this->assertTrue($router->inventory($config)->fetch('huggingface', keyAccepted: true)->serves('moonshotai/Kimi-K2.6:deepinfra'));
        $this->assertSame([HuggingFaceRouterPins::MODELS_URL], $router->urls());

        $this->assertFalse($openRouter->inventory($config)->fetch('openrouter')->isConclusive(), 'Without that word the key is asked, and a refusal stands.');
        $this->assertFalse($openRouter->inventory($config, null)->fetch('openrouter', keyAccepted: true)->isConclusive(), 'A provider without a key is not configured, whatever the caller says.');
    }

    /** Where the list itself is behind the key, the word of the caller changes nothing: the list is the check. */
    public function testAListBehindTheKeyIsAskedWithTheKeyWhateverTheCallerSays(): void
    {
        $sent = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent[] = implode(' ', $options['normalized_headers']['authorization'] ?? []);

            return new MockResponse('{"error":"invalid key"}', ['http_code' => 401]);
        });

        $listing = $this->inventoryWithClient($client)->fetch('groq', keyAccepted: true);

        $this->assertFalse($listing->isConclusive());
        $this->assertSame(['Authorization: Bearer unit-test-provider-key-0123456789'], $sent);
    }

    /**
     * A key OpenRouter rejects must not end as "checked" through a list
     * anyone may read.
     */
    #[DataProvider('refusedTokens')]
    public function testARejectedOpenRouterKeyLeavesTheProviderUnchecked(int $status): void
    {
        $openRouter = new OpenRouterStub(['z-ai/glm-5.4' => 3]);
        $openRouter->keyStatus = $status;

        $listing = $openRouter->inventory($this->createStub(ConfigRepository::class))->fetch('openrouter');

        $this->assertFalse($listing->isConclusive());
        $this->assertSame(ProviderModelListing::STATUS_UNREACHABLE, $listing->status);
        $this->assertSame(sprintf('The provider API returned HTTP %d.', $status), $listing->detail);
        $this->assertSame([OpenRouterStub::KEY_URL], $openRouter->urls(), 'The list is not asked.');
    }

    /**
     * A list that cannot be read, or that is no list, is never an empty
     * catalog: that would report every OpenRouter row as discontinued.
     */
    #[DataProvider('unreadableOpenRouterLists')]
    public function testAnUnreadableOpenRouterListIsInconclusive(int $status, ?string $body, string $detail): void
    {
        $openRouter = new OpenRouterStub(['z-ai/glm-5.4' => 3]);
        $openRouter->listStatus = $status;
        $openRouter->listBody = $body;

        $listing = $openRouter->inventory($this->createStub(ConfigRepository::class))->fetch('openrouter');

        $this->assertFalse($listing->isConclusive());
        $this->assertSame(ProviderModelListing::STATUS_UNREACHABLE, $listing->status);
        $this->assertSame([], $listing->modelIds);
        $this->assertStringContainsString($detail, (string) $listing->detail);
    }

    /**
     * @return iterable<string, array{int, string|null, string}>
     */
    public static function unreadableOpenRouterLists(): iterable
    {
        yield 'server error' => [503, null, 'OpenRouter returned HTTP 503.'];
        yield 'rate limited' => [429, null, 'OpenRouter returned HTTP 429.'];
        yield 'a redirect is not followed' => [302, '{"data":[{"id":"z-ai/glm-5.4"}]}', 'OpenRouter returned HTTP 302.'];
        yield 'an empty list' => [200, '{"data":[]}', 'OpenRouter returned no recognisable model list.'];
        yield 'a body without data' => [200, '{"error":{"message":"busy"}}', 'OpenRouter returned no recognisable model list.'];
        yield 'a body that is no JSON' => [200, '<html>busy</html>', 'Could not read the OpenRouter model list'];
    }

    public function testOpenRouterWithoutAKeyIsNotConfiguredAndNotAsked(): void
    {
        $openRouter = new OpenRouterStub(['z-ai/glm-5.4' => 3]);
        $inventory = $openRouter->inventory($this->createStub(ConfigRepository::class), null);

        $this->assertSame(ProviderModelListing::STATUS_NOT_CONFIGURED, $inventory->fetch('openrouter')->status);
        $this->assertSame(ModelProbeResult::Inconclusive, $inventory->probe('openrouter', 'z-ai/glm-5.4'));
        $this->assertSame([], $openRouter->urls());
    }

    /**
     * The second stage: an id the list does not name is asked about at the
     * address of its hosts. Only OpenRouter's own 404 says it is gone.
     */
    public function testAnOpenRouterModelIsJudgedByTheAnswerForItsHosts(): void
    {
        $openRouter = new OpenRouterStub(['z-ai/glm-5.4' => 3, 'openrouter/auto' => 0]);
        $openRouter->unlisted = ['z-ai/glm-5.4:nitro' => 3];
        $inventory = $openRouter->inventory($this->createStub(ConfigRepository::class));

        $this->assertSame(ModelProbeResult::Gone, $inventory->probe('openrouter', 'moonshotai/kimi-k2.6'));
        $this->assertSame(ModelProbeResult::Alive, $inventory->probe('openrouter', 'z-ai/glm-5.4'));
        $this->assertSame(ModelProbeResult::Alive, $inventory->probe('openrouter', 'z-ai/glm-5.4:nitro'), 'A routing suffix is answered with the hosts of its model.');
        $this->assertSame(ModelProbeResult::Inconclusive, $inventory->probe('openrouter', 'openrouter/auto'), 'A model without a host at this moment is not gone.');

        $this->assertSame(OpenRouterStub::endpointsUrl('moonshotai/kimi-k2.6'), $openRouter->urls()[0]);
        foreach ($openRouter->requests as $request) {
            $this->assertNull($request['authorization'], 'The address is public: the key is not sent to it.');
        }
    }

    #[DataProvider('routerAnswersThatSayNothing')]
    public function testAnOpenRouterAnswerThatSaysNothingLeavesAModelOpen(int $status): void
    {
        $openRouter = new OpenRouterStub(['z-ai/glm-5.4' => 3]);
        $openRouter->modelStatus = $status;

        $verdict = $openRouter->inventory($this->createStub(ConfigRepository::class))->probe('openrouter', 'moonshotai/kimi-k2.6');

        $this->assertSame(ModelProbeResult::Inconclusive, $verdict);
    }

    public function testATransportFailureLeavesAnOpenRouterModelOpen(): void
    {
        $client = new MockHttpClient(static function (): MockResponse {
            throw new \RuntimeException('DNS failure');
        });

        $this->assertSame(ModelProbeResult::Inconclusive, $this->inventoryWithClient($client, 'openrouter')->probe('openrouter', 'moonshotai/kimi-k2.6'));
    }

    public function testAnOpenRouterIdThatIsNoModelIdIsNotAsked(): void
    {
        $openRouter = new OpenRouterStub();
        $inventory = $openRouter->inventory($this->createStub(ConfigRepository::class));

        foreach (['glm-5.4', '~z-ai/glm-latest', '../key', 'z-ai/glm-5.4?x=1'] as $id) {
            $this->assertSame(ModelProbeResult::Inconclusive, $inventory->probe('openrouter', $id));
        }
        $this->assertSame([], $openRouter->urls());
    }

    public function testSelfHostedProviderHasNoListingEndpoint(): void
    {
        $listing = $this->inventory(new MockResponse('{}'))->fetch('ollama');

        $this->assertSame(ProviderModelListing::STATUS_NO_LISTING_ENDPOINT, $listing->status);
    }

    public function testProbeVerdicts(): void
    {
        $expected = [
            200 => ModelProbeResult::Alive,
            404 => ModelProbeResult::Gone,
            400 => ModelProbeResult::Gone,
            401 => ModelProbeResult::Inconclusive,
            429 => ModelProbeResult::Inconclusive,
            500 => ModelProbeResult::Inconclusive,
        ];

        foreach ($expected as $status => $verdict) {
            $actual = $this->inventory(new MockResponse('{}', ['http_code' => $status]))
                ->probe('groq', 'some-model');

            $this->assertSame($verdict, $actual, sprintf('HTTP %d must map to %s.', $status, $verdict->name));
        }
    }

    /**
     * xAI omits grok-voice-3.0 from GET /v1/models and answers 404 for that
     * exact id, while the realtime socket still serves it. The voice roster
     * is the free read that must not retire a working voice model.
     */
    public function testXaiVoiceModelsAreConfirmedThroughTheVoiceRoster(): void
    {
        $requested = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requested): MockResponse {
            $requested[] = $url;

            return new MockResponse(json_encode([
                'voices' => [['voice_id' => 'ara', 'name' => 'Ara']],
            ], \JSON_THROW_ON_ERROR));
        });

        $result = $this->inventoryWithClient($client, 'xai')->probe('xai', 'grok-voice-3.0');

        $this->assertSame(ModelProbeResult::Alive, $result);
        $this->assertSame(['https://api.x.ai/v1/tts/voices'], $requested);
    }

    public function testXaiVoiceProbeWithAnEmptyRosterStaysInconclusive(): void
    {
        $result = $this->inventory(new MockResponse('{"voices":[]}'), 'xai')->probe('xai', 'grok-voice-3.0');

        $this->assertSame(ModelProbeResult::Inconclusive, $result);
    }

    public function testXaiVoiceProbeTreatsAMissingRosterAsGone(): void
    {
        $result = $this->inventory(new MockResponse('{"code":"not-found"}', ['http_code' => 404]), 'xai')
            ->probe('xai', 'grok-voice-latest');

        $this->assertSame(ModelProbeResult::Gone, $result);
    }

    /**
     * Text to speech is called at `POST /v1/tts`, and the roster is only its
     * neighbour. A roster that is gone does not say the endpoint is: the row
     * must not be retired on it a second time. Failing requests decide.
     */
    public function testXaiTextToSpeechIsNeverRetiredOnAMissingRoster(): void
    {
        $inventory = $this->inventory(new MockResponse('{"code":"not-found"}', ['http_code' => 404]), 'xai');

        $this->assertSame(ModelProbeResult::Inconclusive, $inventory->probe('xai', 'grok-tts'));
        $this->assertSame(ModelProbeResult::Inconclusive, $this->inventory(new MockResponse('{"code":"not-found"}', ['http_code' => 404]), 'xai')->probe('xai', 'Grok-TTS'));
    }

    /**
     * `grok-tts` is xAI's documentation name of `POST /v1/tts` and no id the
     * API knows. `GET /v1/models/grok-tts` answers 404 while the endpoint
     * serves, and that 404 retired the row from 2026-08-20 until #4078.
     */
    public function testXaiTextToSpeechIsConfirmedThroughTheVoiceRosterAlthoughTheModelEndpointAnswers404(): void
    {
        $requested = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requested): MockResponse {
            $requested[] = $method.' '.$url;

            return str_ends_with($url, '/tts/voices')
                ? new MockResponse(json_encode(['voices' => [['voice_id' => 'eve', 'name' => 'Eve']]], \JSON_THROW_ON_ERROR))
                : new MockResponse('{"code":"not-found"}', ['http_code' => 404]);
        });

        $result = $this->inventoryWithClient($client, 'xai')->probe('xai', 'grok-tts');

        $this->assertSame(ModelProbeResult::Alive, $result);
        $this->assertSame(['GET https://api.x.ai/v1/tts/voices'], $requested);
    }

    /**
     * What `GET /v1/stt` can answer. Only the refusal for the missing
     * WebSocket upgrade shows that the path is served; a refused key answers
     * 400 as well.
     *
     * @return iterable<string, array{0: int, 1: string, 2: ModelProbeResult}>
     */
    public static function answersOfTheSpeechToTextPath(): iterable
    {
        yield 'refused for the missing upgrade, as xAI answers' => [400, "Connection header did not include 'upgrade'", ModelProbeResult::Alive];
        yield 'refused for the missing upgrade, standard status' => [426, '', ModelProbeResult::Alive];
        yield 'refused for the missing upgrade, in other words' => [400, 'This endpoint expects a WebSocket upgrade.', ModelProbeResult::Alive];
        yield 'a refused key' => [400, '{"code":"Client specified an invalid argument","error":"Incorrect API key provided."}', ModelProbeResult::Inconclusive];
        yield 'a refusal that asks for another plan' => [400, '{"error":"Upgrade your plan to use speech to text."}', ModelProbeResult::Inconclusive];
        yield 'no key' => [401, '', ModelProbeResult::Inconclusive];
        yield 'the handshake is not routed' => [404, 'The requested resource was not found.', ModelProbeResult::Inconclusive];
        yield 'rate limited' => [429, '', ModelProbeResult::Inconclusive];
        yield 'provider error' => [503, '', ModelProbeResult::Inconclusive];
        yield 'an answer nobody documented' => [200, '{}', ModelProbeResult::Inconclusive];
    }

    /**
     * `grok-stt` names `POST /v1/stt` the same way, and no roster lists
     * transcription. Its own path is asked, and the row is never called gone:
     * not for the 404 of the model endpoint, which is not asked at all, and
     * not for a 404 of the handshake.
     */
    #[DataProvider('answersOfTheSpeechToTextPath')]
    public function testXaiSpeechToTextIsNeverGoneAndAliveOnlyWhenItsPathAnswers(int $status, string $body, ModelProbeResult $expected): void
    {
        $requested = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requested, $status, $body): MockResponse {
            $requested[] = $method.' '.$url;

            return str_ends_with($url, '/stt')
                ? new MockResponse($body, ['http_code' => $status])
                : new MockResponse('{"code":"not-found"}', ['http_code' => 404]);
        });

        $result = $this->inventoryWithClient($client, 'xai')->probe('xai', 'grok-stt');

        $this->assertSame($expected, $result);
        $this->assertSame(['GET https://api.x.ai/v1/stt'], $requested, 'GET /v1/models/grok-stt answers 404 for a served endpoint and must not be asked.');
    }

    public function testXaiSpeechToTextStaysInconclusiveWhenItsPathCannotBeReached(): void
    {
        $client = new MockHttpClient(static function (): MockResponse {
            throw new \RuntimeException('DNS failure');
        });

        $this->assertSame(ModelProbeResult::Inconclusive, $this->inventoryWithClient($client, 'xai')->probe('xai', 'grok-stt'));
    }

    /**
     * A roster that answers 200 with something that is no JSON object says
     * nothing about the voice product.
     */
    public function testXaiVoiceProbeWithAnUnreadableRosterStaysInconclusive(): void
    {
        $result = $this->inventory(new MockResponse('<html>maintenance</html>'), 'xai')->probe('xai', 'grok-tts');

        $this->assertSame(ModelProbeResult::Inconclusive, $result);
    }

    public function testXaiChatModelsAreStillAddressedUnderTheListingUrl(): void
    {
        $requested = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requested): MockResponse {
            $requested[] = $url;

            return new MockResponse('{}', ['http_code' => 200]);
        });

        $result = $this->inventoryWithClient($client, 'xai')->probe('xai', 'grok-4.5');

        $this->assertSame(ModelProbeResult::Alive, $result);
        $this->assertSame(['https://api.x.ai/v1/models/grok-4.5'], $requested);
    }

    /**
     * xAI accepts grok-imagine-image-quality on image generation but omits
     * that alias from GET /v1/models and answers 404 for the id. The image
     * roster listing the base model is what keeps the alias alive.
     */
    public function testXaiImageQualityAliasIsConfirmedThroughTheImageRoster(): void
    {
        $requested = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requested): MockResponse {
            $requested[] = $url;

            return new MockResponse(json_encode([
                'models' => [
                    ['id' => 'grok-imagine-image'],
                    ['id' => 'grok-imagine-image-2.0'],
                ],
            ], \JSON_THROW_ON_ERROR));
        });

        $result = $this->inventoryWithClient($client, 'xai')->probe('xai', 'grok-imagine-image-quality');

        $this->assertSame(ModelProbeResult::Alive, $result);
        $this->assertSame(['https://api.x.ai/v1/image-generation-models'], $requested);
    }

    public function testXaiImageQualityAliasIsAliveWhenTheRosterListsTheAliasItself(): void
    {
        $result = $this->inventory(new MockResponse(json_encode([
            'models' => [['id' => 'grok-imagine-image-quality']],
        ], \JSON_THROW_ON_ERROR)), 'xai')->probe('xai', 'grok-imagine-image-quality');

        $this->assertSame(ModelProbeResult::Alive, $result);
    }

    public function testXaiImageProbeWithAnUnrelatedRosterStaysInconclusive(): void
    {
        $result = $this->inventory(new MockResponse('{"models":[{"id":"something-else"}]}'), 'xai')
            ->probe('xai', 'grok-imagine-image-quality');

        $this->assertSame(ModelProbeResult::Inconclusive, $result);
    }

    public function testXaiImageProbeTreatsAMissingRosterAsGone(): void
    {
        $result = $this->inventory(new MockResponse('{"code":"not-found"}', ['http_code' => 404]), 'xai')
            ->probe('xai', 'grok-imagine-image-quality');

        $this->assertSame(ModelProbeResult::Gone, $result);
    }

    public function testProbeAddressesTheModelUnderTheListingUrl(): void
    {
        $requested = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requested): MockResponse {
            $requested[] = $url;

            return new MockResponse('{}', ['http_code' => 404]);
        });

        $this->inventoryWithClient($client)->probe('groq', 'meta-llama/llama-4-scout-17b-16e-instruct');

        $this->assertSame(
            ['https://api.groq.com/openai/v1/models/meta-llama/llama-4-scout-17b-16e-instruct'],
            $requested,
            'A slash inside a model id is part of the path and must survive unescaped.',
        );
    }

    public function testGooglePaginationMergesPages(): void
    {
        $requested = [];
        $client = new MockHttpClient(function (string $method, string $url) use (&$requested): MockResponse {
            $requested[] = $url;
            if (!str_contains($url, 'pageToken=')) {
                return new MockResponse(json_encode([
                    'models' => [['name' => 'models/gemini-a']],
                    'nextPageToken' => 'page2',
                ], \JSON_THROW_ON_ERROR));
            }

            return new MockResponse(json_encode([
                'models' => [['name' => 'models/gemini-b']],
            ], \JSON_THROW_ON_ERROR));
        });

        $listing = $this->inventoryWithClient($client, 'google')->fetch('google');

        $this->assertTrue($listing->isConclusive());
        $this->assertTrue($listing->serves('gemini-a'));
        $this->assertTrue($listing->serves('gemini-b'));
        $this->assertCount(2, $requested);
        $this->assertStringContainsString('pageToken=page2', $requested[1]);
    }

    public function testAnthropicPaginationMergesPagesAndUsesAfterId(): void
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

        $listing = $this->inventoryWithClient($client, 'anthropic')->fetch('anthropic');

        $this->assertTrue($listing->isConclusive());
        $this->assertTrue($listing->serves('claude-a'));
        $this->assertTrue($listing->serves('claude-b'));
        $this->assertCount(2, $requested);
        $this->assertStringContainsString('after_id=claude-a', $requested[1]);
    }

    public function testReadsUnixCreatedAsReleaseDate(): void
    {
        $listing = $this->inventory(new MockResponse(json_encode([
            'data' => [
                ['id' => 'gpt-4o', 'created' => 1715558400],
                ['id' => 'GPT-6.1-Sol', 'created' => 1790186400],
                ['id' => 'undated'],
            ],
        ], \JSON_THROW_ON_ERROR)), 'openai')->fetch('openai');

        $this->assertSame(['gpt-4o' => 1715558400, 'gpt-6.1-sol' => 1790186400], $listing->releasedAt);
        $this->assertSame(['gpt-6.1-sol'], $listing->releasedSince(new \DateTimeImmutable('2026-09-10 00:00:00 UTC')));
    }

    public function testReadsRfc3339CreatedAtAcrossPages(): void
    {
        $client = new MockHttpClient([
            new MockResponse(json_encode([
                'data' => [['id' => 'claude-a', 'created_at' => '2025-02-24T00:00:00Z']],
                'has_more' => true,
                'last_id' => 'claude-a',
            ], \JSON_THROW_ON_ERROR)),
            new MockResponse(json_encode([
                'data' => [['id' => 'claude-b', 'created_at' => '2026-09-22T00:00:00Z']],
                'has_more' => false,
                'last_id' => 'claude-b',
            ], \JSON_THROW_ON_ERROR)),
        ]);

        $listing = $this->inventoryWithClient($client, 'anthropic')->fetch('anthropic');

        $this->assertSame(['claude-b'], $listing->releasedSince(new \DateTimeImmutable('2026-09-10 00:00:00 UTC')));
    }

    /**
     * Mistral stamps every row with the request time and Meta with 0; neither
     * is a release date, so no id may look freshly released.
     */
    public function testPlaceholderStampsAreNotReleaseDates(): void
    {
        $now = time();
        $mistral = $this->inventory(new MockResponse(json_encode([
            'data' => [['id' => 'mistral-large', 'created' => $now], ['id' => 'mistral-small', 'created' => $now]],
        ], \JSON_THROW_ON_ERROR)), 'mistral')->fetch('mistral');
        $meta = $this->inventory(new MockResponse(json_encode([
            'data' => [['id' => 'llama-a', 'created' => 0], ['id' => 'llama-b', 'created' => 0]],
        ], \JSON_THROW_ON_ERROR)))->fetch('groq');

        $since = new \DateTimeImmutable('-14 days');
        $this->assertSame([], $mistral->releasedSince($since));
        $this->assertSame([], $meta->releasedAt);
        $this->assertSame([], $meta->releasedSince($since));
    }

    public function testSecondPageHttpErrorIsUnreachableWithoutPartialList(): void
    {
        $client = new MockHttpClient([
            new MockResponse(json_encode([
                'models' => [['name' => 'models/gemini-a']],
                'nextPageToken' => 'page2',
            ], \JSON_THROW_ON_ERROR)),
            new MockResponse('{"error":"nope"}', ['http_code' => 500]),
        ]);

        $listing = $this->inventoryWithClient($client, 'google')->fetch('google');

        $this->assertFalse($listing->isConclusive());
        $this->assertSame(ProviderModelListing::STATUS_UNREACHABLE, $listing->status);
        $this->assertSame([], $listing->modelIds);
    }

    public function testPaginationSafetyStopIsUnreachable(): void
    {
        $client = new MockHttpClient(static function (): MockResponse {
            return new MockResponse(json_encode([
                'models' => [['name' => 'models/gemini-a']],
                'nextPageToken' => 'forever',
            ], \JSON_THROW_ON_ERROR));
        });

        $listing = $this->inventoryWithClient($client, 'google')->fetch('google');

        $this->assertFalse($listing->isConclusive());
        $this->assertSame(ProviderModelListing::STATUS_UNREACHABLE, $listing->status);
        $this->assertStringContainsString('more pages', (string) $listing->detail);
        $this->assertSame([], $listing->modelIds);
    }

    private function inventory(MockResponse $response, string $provider = 'groq'): ProviderModelInventory
    {
        return $this->inventoryWithClient(new MockHttpClient($response), $provider);
    }

    private function inventoryWithClient(MockHttpClient $client, string $provider = 'groq'): ProviderModelInventory
    {
        $keyStore = new ProviderKeyStore(
            $this->createStub(ConfigRepository::class),
            new EncryptionService('unit-test-secret', new NullLogger()),
            new NullLogger(),
            new ProviderKeyCatalog(ProviderCatalog::builtIn()),
            [$provider => 'unit-test-provider-key-0123456789'],
        );

        return new ProviderModelInventory($client, $keyStore, new NullLogger(), new ProviderKeyCatalog(ProviderCatalog::builtIn()));
    }
}
