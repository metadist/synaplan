<?php

declare(strict_types=1);

namespace App\Tests\AI\Provider;

use App\AI\Exception\ProviderException;
use App\AI\Provider\HuggingFaceProvider;
use App\AI\StructuredOutput\StructuredOutputSchema;
use App\AI\Vision\VisionReply;
use App\Model\ModelCatalog;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Unit tests for HuggingFaceProvider.
 *
 * Most tests use {@see MockHttpClient} so we exercise real request building
 * (URL, headers, JSON body) without hitting the network.
 */
class HuggingFaceProviderTest extends TestCase
{
    private const API_KEY = 'test-key';

    // ==================== METADATA ====================

    public function testCapabilities(): void
    {
        $provider = $this->makeProvider();

        $capabilities = $provider->getCapabilities();

        $this->assertContains('chat', $capabilities);
        $this->assertContains('vision', $capabilities);
        $this->assertContains('embedding', $capabilities);
        $this->assertContains('image_generation', $capabilities);
        $this->assertContains('video_generation', $capabilities);
    }

    public function testMetadata(): void
    {
        $provider = $this->makeProvider();

        $this->assertSame('huggingface', $provider->getName());
        $this->assertSame('HuggingFace', $provider->getDisplayName());
        $this->assertStringContainsString('Unified API', $provider->getDescription());
        $this->assertStringContainsString('vision', $provider->getDescription());
        $this->assertTrue($provider->isAvailable());
    }

    public function testStatusReportsHealthyWhenApiKeyConfigured(): void
    {
        $status = $this->makeProvider()->getStatus();

        $this->assertTrue($status['healthy']);
        $this->assertArrayNotHasKey('latency_ms', $status, 'Status must not advertise fake latency metrics');
        $this->assertArrayNotHasKey('error_rate', $status);
    }

    public function testProviderUnavailableWithoutApiKey(): void
    {
        $provider = $this->makeProvider(apiKey: null);

        $this->assertFalse($provider->isAvailable());
        $status = $provider->getStatus();
        $this->assertFalse($status['healthy']);
        $this->assertStringContainsString('not configured', $status['error']);
    }

    public function testRequiredEnvVarsExposeTokenUrl(): void
    {
        $envVars = $this->makeProvider()->getRequiredEnvVars();

        $this->assertArrayHasKey('HUGGINGFACE_API_KEY', $envVars);
        $this->assertTrue($envVars['HUGGINGFACE_API_KEY']['required']);
        $this->assertStringContainsString('huggingface.co', $envVars['HUGGINGFACE_API_KEY']['hint']);
    }

    public function testGetDimensionsKnownAndUnknown(): void
    {
        $provider = $this->makeProvider();

        $this->assertSame(1024, $provider->getDimensions('BAAI/bge-m3'));
        $this->assertSame(384, $provider->getDimensions('sentence-transformers/all-MiniLM-L6-v2'));
        $this->assertSame(768, $provider->getDimensions('some/unknown-model'));
    }

    // ==================== PRECONDITION TESTS ====================

    public function testChatThrowsExceptionWithoutApiKey(): void
    {
        $this->expectExceptionMessageContains('HUGGINGFACE_API_KEY');
        $this->makeProvider(apiKey: null)->chat([['role' => 'user', 'content' => 'hi']], ['model' => 'm']);
    }

    public function testChatThrowsExceptionWithoutModel(): void
    {
        $this->expectExceptionMessageContains('Model must be specified');
        $this->makeProvider()->chat([['role' => 'user', 'content' => 'hi']]);
    }

    public function testChatThrowsExceptionWithEmptyMessages(): void
    {
        $this->expectExceptionMessageContains('must not be empty');
        $this->makeProvider()->chat([], ['model' => 'm']);
    }

    public function testChatStreamThrowsExceptionWithEmptyMessages(): void
    {
        $this->expectExceptionMessageContains('must not be empty');
        $this->makeProvider()->chatStream([], static fn (): null => null, ['model' => 'm']);
    }

    public function testEmbedThrowsExceptionWithoutApiKey(): void
    {
        $this->expectExceptionMessageContains('HUGGINGFACE_API_KEY');
        $this->makeProvider(apiKey: null)->embed('hi', ['model' => 'm']);
    }

    public function testEmbedBatchThrowsExceptionWithoutModel(): void
    {
        $this->expectExceptionMessageContains('Model must be specified');
        $this->makeProvider()->embedBatch(['hi']);
    }

    public function testGenerateImageThrowsExceptionWithoutApiKey(): void
    {
        $this->expectExceptionMessageContains('HUGGINGFACE_API_KEY');
        $this->makeProvider(apiKey: null)->generateImage('cat', ['model' => 'm']);
    }

    public function testGenerateVideoThrowsExceptionWithoutApiKey(): void
    {
        $this->expectExceptionMessageContains('HUGGINGFACE_API_KEY');
        $this->makeProvider(apiKey: null)->generateVideo('cat', ['model' => 'm']);
    }

    public function testExplainImageThrowsExceptionWithoutApiKey(): void
    {
        $this->expectExceptionMessageContains('HUGGINGFACE_API_KEY');
        $this->makeProvider(apiKey: null)->explainImage('img.png', 'desc', ['model' => 'm']);
    }

    public function testCompareImagesThrowsExceptionWithoutApiKey(): void
    {
        $this->expectExceptionMessageContains('HUGGINGFACE_API_KEY');
        $this->makeProvider(apiKey: null)->compareImages('a.png', 'b.png');
    }

    /**
     * The fallback is spelled out in the provider, so the retirement registry
     * cannot see it. It has to be a model the catalog still offers for image
     * analysis, or the request goes to a retired one.
     */
    public function testExplainImageWithoutAModelUsesALiveCatalogVisionRow(): void
    {
        $captured = [];
        $client = new MockHttpClient(function (string $method, string $url, array $opts) use (&$captured): MockResponse {
            $captured = json_decode($opts['body'], true);

            return new MockResponse(
                json_encode(['choices' => [['message' => ['content' => 'a pixel']]]]),
                ['response_headers' => ['content-type' => 'application/json']],
            );
        });

        $this->withPixel($client, static fn (HuggingFaceProvider $provider): string => $provider->explainImage('pixel.png'));

        $liveVisionIds = [];
        foreach (ModelCatalog::all() as $row) {
            if ('HuggingFace' === $row['service'] && 'pic2text' === $row['tag'] && 1 === $row['active']) {
                $liveVisionIds[] = $row['providerId'];
            }
        }

        $this->assertContains($captured['model'] ?? null, $liveVisionIds);
        $this->assertSame('default', $captured['service_tier'] ?? null, 'Vision calls bill the standard tier like chat');
    }

    /**
     * The picture is most of the prompt of a vision call and only the router
     * counts it, so its token counts have to come back with the answer.
     */
    public function testAVisionCallHandsBackTheTokensTheRouterReported(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode([
            'choices' => [['message' => ['content' => 'a pixel']]],
            'usage' => [
                'prompt_tokens' => 2711,
                'completion_tokens' => 1000,
                'total_tokens' => 3711,
                'prompt_tokens_details' => ['cached_tokens' => 512],
            ],
        ])));
        $reported = ['prompt_tokens' => 2711, 'completion_tokens' => 1000, 'total_tokens' => 3711, 'cached_tokens' => 512];

        $reply = $this->withPixel($client, static fn (HuggingFaceProvider $provider): VisionReply => $provider->explainImageMetered('pixel.png', 'What is this?'));
        $this->assertSame('a pixel', $reply->content);
        $this->assertSame($reported, $reply->usage);

        $comparison = $this->withPixel($client, static fn (HuggingFaceProvider $provider): array => $provider->compareImages('pixel.png', 'pixel.png'));
        $this->assertSame('a pixel', $comparison['comparison']);
        $this->assertSame($reported, $comparison['usage']);

        $this->assertSame('a pixel', $this->withPixel($client, static fn (HuggingFaceProvider $provider): string => $provider->extractTextFromImage('pixel.png')));
    }

    /**
     * No counts means "not reported": the usage row then falls back to its
     * estimate instead of billing zero tokens.
     */
    public function testAVisionCallWithoutReportedTokensHandsBackNone(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode([
            'choices' => [['message' => ['content' => 'a pixel']]],
        ])));

        $reply = $this->withPixel($client, static fn (HuggingFaceProvider $provider): VisionReply => $provider->explainImageMetered('pixel.png'));

        $this->assertSame('a pixel', $reply->content);
        $this->assertSame([], $reply->usage);
    }

    public function testCreateVariationsAlwaysThrows(): void
    {
        $this->expectExceptionMessageContains('not supported');
        $this->makeProvider()->createVariations('img.png');
    }

    // ==================== CHAT REQUEST BUILDING ====================

    public function testChatPostsToOpenAiCompatibleEndpointAndForwardsAllOptions(): void
    {
        $captured = [];
        $client = new MockHttpClient(function (string $method, string $url, array $opts) use (&$captured): MockResponse {
            $captured = ['method' => $method, 'url' => $url, 'opts' => $opts];

            return new MockResponse(json_encode([
                'choices' => [['message' => ['content' => 'pong']]],
                'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 3, 'total_tokens' => 8],
            ]), ['response_headers' => ['content-type' => 'application/json']]);
        });

        $result = $this->makeProvider(httpClient: $client)->chat(
            [['role' => 'user', 'content' => 'ping']],
            [
                'model' => 'moonshotai/Kimi-K2.6',
                'temperature' => 0.5,
                'top_p' => 0.9,
                'max_tokens' => 256,
                'stop' => ['END'],
                'seed' => 42,
                'presence_penalty' => 0.1,
                'frequency_penalty' => 0.2,
            ],
        );

        $this->assertSame('pong', $result['content']);
        $this->assertSame(5, $result['usage']['prompt_tokens']);
        $this->assertSame(8, $result['usage']['total_tokens']);
        $this->assertSame(0, $result['usage']['cached_tokens']);

        $this->assertSame('POST', $captured['method']);
        $this->assertSame('https://router.huggingface.co/v1/chat/completions', $captured['url']);

        $body = json_decode($captured['opts']['body'], true);
        $this->assertSame('moonshotai/Kimi-K2.6', $body['model']);
        $this->assertFalse($body['stream']);
        $this->assertSame(0.5, $body['temperature']);
        $this->assertSame(0.9, $body['top_p']);
        $this->assertSame(256, $body['max_tokens']);
        $this->assertSame(['END'], $body['stop']);
        $this->assertSame(42, $body['seed']);
        $this->assertSame(0.1, $body['presence_penalty']);
        $this->assertSame(0.2, $body['frequency_penalty']);
        $this->assertContains('Authorization: Bearer test-key', $captured['opts']['headers']);
    }

    public function testChatReadsCachedTokensFromPromptDetails(): void
    {
        $client = new MockHttpClient(function (string $method, string $url, array $opts): MockResponse {
            return new MockResponse(json_encode([
                'choices' => [['message' => ['content' => 'pong']]],
                'usage' => [
                    'prompt_tokens' => 20,
                    'completion_tokens' => 4,
                    'total_tokens' => 24,
                    'prompt_tokens_details' => ['cached_tokens' => 12],
                ],
            ]), ['response_headers' => ['content-type' => 'application/json']]);
        });

        $result = $this->makeProvider(httpClient: $client)->chat(
            [['role' => 'user', 'content' => 'ping']],
            ['model' => 'moonshotai/Kimi-K2.6'],
        );

        $this->assertSame(12, $result['usage']['cached_tokens']);
        $this->assertSame(0, $result['usage']['cache_creation_tokens']);
    }

    /**
     * Without an explicit tier the router may answer from DeepInfra's priority
     * endpoint, billed at 1.5x the catalog price. Both chat paths must ask for
     * the standard tier, and a caller option must not switch it.
     */
    public function testChatAndStreamRequestTheStandardServiceTier(): void
    {
        $bodies = [];
        $client = new MockHttpClient(function (string $method, string $url, array $opts) use (&$bodies): MockResponse {
            $body = json_decode($opts['body'], true);
            $bodies[] = $body;

            if (true === $body['stream']) {
                return new MockResponse(["data: {\"choices\":[{\"delta\":{\"content\":\"ok\"},\"finish_reason\":\"stop\"}]}\ndata: [DONE]\n"], [
                    'response_headers' => ['content-type' => 'text/event-stream'],
                ]);
            }

            return new MockResponse(json_encode(['choices' => [['message' => ['content' => 'ok']]]]));
        });
        $provider = $this->makeProvider(httpClient: $client);
        $options = ['model' => 'moonshotai/Kimi-K2.6:deepinfra', 'service_tier' => 'priority'];

        $provider->chat([['role' => 'user', 'content' => 'hi']], $options);
        $provider->chatStream([['role' => 'user', 'content' => 'hi']], static function (): void {}, $options);

        $this->assertCount(2, $bodies);
        $this->assertFalse($bodies[0]['stream']);
        $this->assertTrue($bodies[1]['stream']);
        foreach ($bodies as $body) {
            $this->assertSame('default', $body['service_tier']);
        }
    }

    public function testChatAppliesProviderStrategySuffix(): void
    {
        $captured = [];
        $client = new MockHttpClient(function (string $method, string $url, array $opts) use (&$captured): MockResponse {
            $captured = json_decode($opts['body'], true);

            return new MockResponse(json_encode(['choices' => [['message' => ['content' => '']]]]));
        });

        $this->makeProvider(httpClient: $client)->chat(
            [['role' => 'user', 'content' => 'hi']],
            ['model' => 'moonshotai/Kimi-K2.6', 'provider_strategy' => 'fastest'],
        );

        $this->assertSame('moonshotai/Kimi-K2.6:fastest', $captured['model']);
    }

    public function testKimiK27ForcedSamplingParamsOverrideCallerValues(): void
    {
        $captured = [];
        $client = new MockHttpClient(function (string $method, string $url, array $opts) use (&$captured): MockResponse {
            $captured = json_decode($opts['body'], true);

            return new MockResponse(json_encode([
                'choices' => [['message' => ['content' => 'ok']]],
                'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
            ]), ['response_headers' => ['content-type' => 'application/json']]);
        });

        $this->makeProvider(httpClient: $client)->chat(
            [['role' => 'user', 'content' => 'hi']],
            [
                'model' => 'moonshotai/Kimi-K2.7-Code',
                'temperature' => 0.0,
                'top_p' => 0.1,
            ],
        );

        $this->assertSame(1.0, $captured['temperature'], 'K2.7 must enforce temperature=1.0 regardless of caller input');
        $this->assertSame(0.95, $captured['top_p'], 'K2.7 must enforce top_p=0.95 regardless of caller input');
        $this->assertSame('moonshotai/Kimi-K2.7-Code', $captured['model']);
    }

    public function testKimiK3ForcedSamplingParamsOverrideCallerValuesAndReasoningEffortIsForwarded(): void
    {
        $captured = [];
        $client = new MockHttpClient(function (string $method, string $url, array $opts) use (&$captured): MockResponse {
            $captured = json_decode($opts['body'], true);

            return new MockResponse(json_encode([
                'choices' => [['message' => ['content' => 'ok']]],
                'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
            ]), ['response_headers' => ['content-type' => 'application/json']]);
        });

        $this->makeProvider(httpClient: $client)->chat(
            [['role' => 'user', 'content' => 'hi']],
            [
                'model' => 'moonshotai/Kimi-K3:deepinfra',
                'temperature' => 0.0,
                'top_p' => 0.1,
                'reasoning_effort' => 'low',
            ],
        );

        $this->assertSame(1.0, $captured['temperature'], 'K3 must enforce temperature=1.0 regardless of caller input');
        $this->assertSame(0.95, $captured['top_p'], 'K3 must enforce top_p=0.95 regardless of caller input');
        $this->assertSame('low', $captured['reasoning_effort'], 'reasoning_effort must be forwarded to the router');
        $this->assertSame('moonshotai/Kimi-K3:deepinfra', $captured['model']);
    }

    public function testKimiK31ProUsesTheSameForcedSamplingAsK3(): void
    {
        $captured = [];
        $client = new MockHttpClient(function (string $method, string $url, array $opts) use (&$captured): MockResponse {
            $captured = json_decode($opts['body'], true);

            return new MockResponse(json_encode([
                'choices' => [['message' => ['content' => 'ok']]],
                'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
            ]), ['response_headers' => ['content-type' => 'application/json']]);
        });

        $this->makeProvider(httpClient: $client)->chat(
            [['role' => 'user', 'content' => 'hi']],
            [
                'model' => 'moonshotai/Kimi-K3.1-Pro:together',
                'temperature' => 0.0,
                'top_p' => 0.1,
                'reasoning_effort' => 'max',
            ],
        );

        $this->assertSame(1.0, $captured['temperature']);
        $this->assertSame(0.95, $captured['top_p']);
        $this->assertSame('max', $captured['reasoning_effort']);
        $this->assertSame('moonshotai/Kimi-K3.1-Pro:together', $captured['model']);
    }

    // ==================== STRUCTURED OUTPUT (Phase 2a) ====================

    public function testChatForwardsStructuredOutputAsOpenAiJsonSchema(): void
    {
        $captured = [];
        $client = new MockHttpClient(function (string $method, string $url, array $opts) use (&$captured): MockResponse {
            $captured = json_decode($opts['body'], true);

            return new MockResponse(json_encode([
                'choices' => [['message' => ['content' => '{}']]],
            ]), ['response_headers' => ['content-type' => 'application/json']]);
        });

        $this->makeProvider(httpClient: $client)->chat(
            [['role' => 'user', 'content' => 'ping']],
            [
                'model' => 'moonshotai/Kimi-K2.6',
                'structured_output' => new StructuredOutputSchema('sort_result', ['type' => 'object']),
            ],
        );

        $this->assertSame('json_schema', $captured['response_format']['type']);
        $this->assertSame('sort_result', $captured['response_format']['json_schema']['name']);
        $this->assertSame(['type' => 'object'], $captured['response_format']['json_schema']['schema']);
    }

    public function testChatWithoutStructuredOutputOmitsResponseFormat(): void
    {
        $captured = [];
        $client = new MockHttpClient(function (string $method, string $url, array $opts) use (&$captured): MockResponse {
            $captured = json_decode($opts['body'], true);

            return new MockResponse(json_encode(['choices' => [['message' => ['content' => 'pong']]]]));
        });

        $this->makeProvider(httpClient: $client)->chat(
            [['role' => 'user', 'content' => 'ping']],
            ['model' => 'moonshotai/Kimi-K2.6'],
        );

        $this->assertArrayNotHasKey('response_format', $captured);
    }

    public function testChatWrapsHttpErrorsAsProviderException(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('err', ['http_code' => 500]));

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessageContains('HuggingFace chat error');

        $this->makeProvider(httpClient: $client)->chat(
            [['role' => 'user', 'content' => 'hi']],
            ['model' => 'moonshotai/Kimi-K2.6'],
        );
    }

    public function testChatPropagates402AsBillingProviderException(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('payment required', ['http_code' => 402]));

        try {
            $this->makeProvider(httpClient: $client)->chat(
                [['role' => 'user', 'content' => 'hi']],
                ['model' => 'moonshotai/Kimi-K2.6'],
            );
            $this->fail('Expected ProviderException');
        } catch (ProviderException $e) {
            $this->assertStringContainsString('prepaid credits', $e->getMessage());
            $this->assertStringContainsString('huggingface.co/settings/billing', $e->getMessage());
        }
    }

    // ==================== STREAM PARSING ====================

    public function testChatStreamReassemblesPartialSseLinesAndEmitsFinishSignal(): void
    {
        // Two HTTP chunks; the first ends mid-line on purpose to validate the line buffer.
        $chunks = [
            "data: {\"choices\":[{\"delta\":{\"content\":\"Hel\"}}]}\ndata: {\"choi",
            "ces\":[{\"delta\":{\"content\":\"lo\"},\"finish_reason\":null}]}\n"
                ."data: {\"choices\":[{\"delta\":{},\"finish_reason\":\"stop\"}],\"usage\":{\"prompt_tokens\":2,\"completion_tokens\":1,\"total_tokens\":3}}\n"
                .'data: [DONE]'."\n",
        ];

        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse($chunks, [
            'response_headers' => ['content-type' => 'text/event-stream'],
        ]));

        $received = [];
        $finish = null;
        $callback = static function (mixed $chunk) use (&$received, &$finish): void {
            if (is_array($chunk) && 'finish' === ($chunk['type'] ?? null)) {
                $finish = $chunk;

                return;
            }
            $received[] = $chunk;
        };

        $result = $this->makeProvider(httpClient: $client)->chatStream(
            [['role' => 'user', 'content' => 'hi']],
            $callback,
            ['model' => 'moonshotai/Kimi-K2.6'],
        );

        $this->assertSame(['Hel', 'lo'], $received, 'Both fragments must arrive intact across chunk boundaries');
        $this->assertNotNull($finish, 'A finish signal must be emitted at the end of the stream');
        $this->assertSame('stop', $finish['finish_reason']);
        $this->assertSame(3, $result['usage']['total_tokens']);
    }

    /**
     * Always-thinking models (Kimi K3) stream `reasoning_content` deltas before
     * the answer. They must surface as typed reasoning chunks per the
     * ChatProviderInterface contract — dropping them leaves the caller staring
     * at a silent stream for the whole thinking phase.
     */
    public function testChatStreamEmitsReasoningChunksBeforeContent(): void
    {
        $chunks = [
            "data: {\"choices\":[{\"delta\":{\"reasoning_content\":\"thinking...\"}}]}\n"
                ."data: {\"choices\":[{\"delta\":{\"content\":\"42\"},\"finish_reason\":null}]}\n"
                ."data: {\"choices\":[{\"delta\":{},\"finish_reason\":\"stop\"}],\"usage\":{\"prompt_tokens\":2,\"completion_tokens\":1,\"total_tokens\":3}}\n"
                .'data: [DONE]'."\n",
        ];

        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse($chunks, [
            'response_headers' => ['content-type' => 'text/event-stream'],
        ]));

        $received = [];
        $callback = static function (mixed $chunk) use (&$received): void {
            if (is_array($chunk) && 'finish' === ($chunk['type'] ?? null)) {
                return;
            }
            $received[] = $chunk;
        };

        $this->makeProvider(httpClient: $client)->chatStream(
            [['role' => 'user', 'content' => 'hi']],
            $callback,
            ['model' => 'moonshotai/Kimi-K3:deepinfra'],
        );

        $this->assertSame(
            [['type' => 'reasoning', 'content' => 'thinking...'], '42'],
            $received,
            'Reasoning deltas must arrive as typed chunks, content deltas as plain strings',
        );
    }

    /**
     * Regression: a 402 during streaming must surface as a billing
     * ProviderException BEFORE we touch the SSE body. Otherwise the empty
     * body would yield a phantom successful "finish" callback and silently
     * mask the real billing error from the caller.
     */
    public function testChatStream402PreservesBillingMessageAndDoesNotEmitFinish(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('payment required', ['http_code' => 402]));

        $invocations = [];
        $callback = static function (mixed $chunk) use (&$invocations): void {
            $invocations[] = $chunk;
        };

        try {
            $this->makeProvider(httpClient: $client)->chatStream(
                [['role' => 'user', 'content' => 'hi']],
                $callback,
                ['model' => 'moonshotai/Kimi-K2.6'],
            );
            $this->fail('Expected ProviderException');
        } catch (ProviderException $e) {
            $this->assertStringContainsString('prepaid credits', $e->getMessage());
            $this->assertStringContainsString('huggingface.co/settings/billing', $e->getMessage());
        }

        $this->assertSame([], $invocations, 'Callback must NOT receive any chunks or a phantom finish on 402');
    }

    /**
     * Regression: any non-2xx (5xx, 401, etc.) during streaming must surface
     * as a ProviderException with the HTTP status, not be swallowed as an
     * empty stream that emits a phantom finish event.
     */
    public function testChatStream500PreservesHttpStatusAndDoesNotEmitFinish(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('upstream exploded', ['http_code' => 500]));

        $invocations = [];
        $callback = static function (mixed $chunk) use (&$invocations): void {
            $invocations[] = $chunk;
        };

        try {
            $this->makeProvider(httpClient: $client)->chatStream(
                [['role' => 'user', 'content' => 'hi']],
                $callback,
                ['model' => 'moonshotai/Kimi-K2.6'],
            );
            $this->fail('Expected ProviderException');
        } catch (ProviderException $e) {
            $this->assertStringContainsString('HTTP 500', $e->getMessage());
            $this->assertStringContainsString('upstream exploded', $e->getMessage());
        }

        $this->assertSame([], $invocations, 'Callback must NOT receive any chunks or a phantom finish on 5xx');
    }

    // ==================== EMBEDDING URL ROUTING ====================

    public function testEmbedRoutesThroughDefaultSubProviderAndIncludesNormalize(): void
    {
        $captured = [];
        $client = new MockHttpClient(function (string $method, string $url, array $opts) use (&$captured): MockResponse {
            $captured = ['url' => $url, 'body' => json_decode($opts['body'], true)];

            return new MockResponse(json_encode([[0.1, 0.2, 0.3]]));
        });

        $this->makeProvider(httpClient: $client)->embed('hello world', ['model' => 'BAAI/bge-m3']);

        $this->assertSame('https://router.huggingface.co/hf-inference/models/BAAI/bge-m3', $captured['url']);
        $this->assertSame('hello world', $captured['body']['inputs']);
        $this->assertTrue($captured['body']['normalize']);
    }

    public function testEmbedTreatsExplicitHuggingFaceProviderAsDefault(): void
    {
        $captured = '';
        $client = new MockHttpClient(function (string $method, string $url) use (&$captured): MockResponse {
            $captured = $url;

            return new MockResponse(json_encode([[0.1]]));
        });

        $this->makeProvider(httpClient: $client)
            ->embed('hi', ['model' => 'BAAI/bge-m3', 'provider' => 'HuggingFace']);

        $this->assertSame('https://router.huggingface.co/hf-inference/models/BAAI/bge-m3', $captured);
    }

    public function testEmbedHonoursCustomSubProvider(): void
    {
        $captured = '';
        $client = new MockHttpClient(function (string $method, string $url) use (&$captured): MockResponse {
            $captured = $url;

            return new MockResponse(json_encode([[0.1]]));
        });

        $this->makeProvider(httpClient: $client)
            ->embed('hi', ['model' => 'BAAI/bge-m3', 'provider' => 'sambanova']);

        $this->assertSame('https://router.huggingface.co/sambanova/models/BAAI/bge-m3', $captured);
    }

    // ==================== IMAGE GENERATION ====================

    public function testGenerateImageReturnsDataUrlAndForwardsParameters(): void
    {
        $capturedBody = [];
        $client = new MockHttpClient(function (string $method, string $url, array $opts) use (&$capturedBody): MockResponse {
            $capturedBody = json_decode($opts['body'], true);

            return new MockResponse('PNGDATA', [
                'response_headers' => ['content-type' => 'image/png'],
            ]);
        });

        $result = $this->makeProvider(httpClient: $client)->generateImage('a cat', [
            'model' => 'black-forest-labs/FLUX.1-schnell',
            'width' => 512,
            'height' => 256,
            'guidance_scale' => 4.5,
            'seed' => 7,
            'negative_prompt' => 'blurry',
        ]);

        $this->assertSame('a cat', $capturedBody['inputs']);
        $this->assertSame(512, $capturedBody['parameters']['width']);
        $this->assertSame(256, $capturedBody['parameters']['height']);
        $this->assertSame(4.5, $capturedBody['parameters']['guidance_scale']);
        $this->assertSame(7, $capturedBody['parameters']['seed']);
        $this->assertSame('blurry', $capturedBody['parameters']['negative_prompt']);

        $this->assertCount(1, $result);
        $this->assertStringStartsWith('data:image/png;base64,', $result[0]['url']);
        $this->assertSame('a cat', $result[0]['revised_prompt']);
    }

    public function testGenerateImage402PreservesBillingMessage(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('payment required', ['http_code' => 402]));

        try {
            $this->makeProvider(httpClient: $client)->generateImage('cat', ['model' => 'm']);
            $this->fail('Expected ProviderException');
        } catch (ProviderException $e) {
            $this->assertStringContainsString('prepaid credits', $e->getMessage());
            $this->assertStringContainsString('huggingface.co/settings/billing', $e->getMessage());
        }
    }

    public function testChatReturnsToolCallsFromRecordedFixture(): void
    {
        $json = (string) file_get_contents(
            dirname(__DIR__, 2).'/Fixtures/ai/tools/huggingface/chat_tool_calls.json'
        );
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse($json, [
            'response_headers' => ['content-type' => 'application/json'],
        ]));

        $result = $this->makeProvider(httpClient: $client)->chat(
            [['role' => 'user', 'content' => 'lookup 12']],
            [
                'model' => 'moonshotai/Kimi-K2.5',
                'tools' => [[
                    'type' => 'function',
                    'function' => ['name' => 'lookup', 'parameters' => ['type' => 'object']],
                ]],
            ],
        );

        $this->assertSame('', $result['content']);
        $this->assertSame('tool_calls', $result['finish_reason']);
        $this->assertSame('lookup', $result['tool_calls'][0]['function']['name']);
        $this->assertSame('{"id":12}', $result['tool_calls'][0]['function']['arguments']);
    }

    public function testChatStreamEmitsToolCallDeltasFromRecordedSse(): void
    {
        $sse = (string) file_get_contents(
            dirname(__DIR__, 2).'/Fixtures/ai/tools/huggingface/stream_tool_calls.sse'
        );
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse($sse, [
            'response_headers' => ['content-type' => 'text/event-stream'],
        ]));

        $chunks = [];
        $this->makeProvider(httpClient: $client)->chatStream(
            [['role' => 'user', 'content' => 'lookup 12']],
            static function (mixed $chunk) use (&$chunks): void {
                $chunks[] = $chunk;
            },
            [
                'model' => 'moonshotai/Kimi-K2.5',
                'tools' => [[
                    'type' => 'function',
                    'function' => ['name' => 'lookup', 'parameters' => ['type' => 'object']],
                ]],
            ],
        );

        $deltas = array_values(array_filter(
            $chunks,
            static fn (mixed $c): bool => is_array($c) && 'tool_call_delta' === ($c['type'] ?? null)
        ));
        $this->assertNotEmpty($deltas);
        $finish = $chunks[array_key_last($chunks)];
        $this->assertSame('finish', $finish['type']);
        $this->assertSame('tool_calls', $finish['finish_reason']);
    }

    // ==================== HELPERS ====================

    /**
     * Runs $call on a provider whose upload folder holds `pixel.png`.
     *
     * @template T
     *
     * @param \Closure(HuggingFaceProvider): T $call
     *
     * @return T
     */
    private function withPixel(HttpClientInterface $httpClient, \Closure $call): mixed
    {
        $uploadDir = sys_get_temp_dir().'/hf-vision-'.bin2hex(random_bytes(4));
        mkdir($uploadDir);
        file_put_contents($uploadDir.'/pixel.png', "\x89PNG\r\n\x1a\n");

        try {
            return $call(new HuggingFaceProvider($httpClient, new NullLogger(), self::API_KEY, $uploadDir));
        } finally {
            unlink($uploadDir.'/pixel.png');
            rmdir($uploadDir);
        }
    }

    private function makeProvider(
        ?HttpClientInterface $httpClient = null,
        ?string $apiKey = self::API_KEY,
    ): HuggingFaceProvider {
        return new HuggingFaceProvider(
            $httpClient ?? $this->createMock(HttpClientInterface::class),
            new NullLogger(),
            $apiKey,
        );
    }

    private function expectExceptionMessageContains(string $needle): void
    {
        $this->expectException(ProviderException::class);
        $this->expectExceptionMessageMatches('/'.preg_quote($needle, '/').'/');
    }
}
