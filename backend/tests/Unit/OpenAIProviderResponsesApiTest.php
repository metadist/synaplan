<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\AI\Provider\OpenAI\OpenAIApiClient;
use App\AI\Provider\OpenAI\OpenAIChat;
use App\AI\Provider\OpenAI\OpenAICurlTransport;
use App\AI\Provider\OpenAI\OpenAIImageGeneration;
use App\AI\Provider\OpenAI\OpenAIResponses;
use App\AI\Provider\OpenAI\OpenAIResponsesFormat;
use App\AI\Provider\OpenAIProvider;
use App\AI\StructuredOutput\StructuredOutputCapability;
use App\AI\StructuredOutput\StructuredOutputSchema;
use App\AI\StructuredOutput\StructuredOutputTranslator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class OpenAIProviderResponsesApiTest extends TestCase
{
    private LoggerInterface $logger;
    private HttpClientInterface $httpClient;

    protected function setUp(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->httpClient = $this->createMock(HttpClientInterface::class);
    }

    public function testChatRequiresModel(): void
    {
        $provider = $this->createProvider();

        $this->expectException(\App\AI\Exception\ProviderException::class);
        $this->expectExceptionMessage('Model must be specified in options');

        $provider->chat([['role' => 'user', 'content' => 'Hello']], []);
    }

    public function testChatRequiresApiKey(): void
    {
        $provider = $this->createProvider(apiKey: null);

        $this->expectException(\App\AI\Exception\ProviderException::class);

        $provider->chat([['role' => 'user', 'content' => 'Hello']], ['model' => 'gpt-4o']);
    }

    public function testChatStreamRequiresModel(): void
    {
        $provider = $this->createProvider();

        $this->expectException(\App\AI\Exception\ProviderException::class);
        $this->expectExceptionMessage('Model must be specified in options');

        $provider->chatStream(
            [['role' => 'user', 'content' => 'Hello']],
            static fn (): null => null,
            []
        );
    }

    public function testChatStreamRequiresApiKey(): void
    {
        $provider = $this->createProvider(apiKey: null);

        $this->expectException(\App\AI\Exception\ProviderException::class);

        $provider->chatStream(
            [['role' => 'user', 'content' => 'Hello']],
            static fn (): null => null,
            ['model' => 'gpt-4o']
        );
    }

    public function testExtractSystemMessageViaReflection(): void
    {
        $method = new \ReflectionMethod(OpenAIResponsesFormat::class, 'extractSystemMessage');

        $messages = [
            ['role' => 'system', 'content' => 'You are helpful.'],
            ['role' => 'user', 'content' => 'Hello'],
        ];

        $result = $method->invoke(null, $messages);
        $this->assertSame('You are helpful.', $result);
    }

    public function testExtractSystemMessageReturnsNullWhenMissing(): void
    {
        $method = new \ReflectionMethod(OpenAIResponsesFormat::class, 'extractSystemMessage');

        $messages = [
            ['role' => 'user', 'content' => 'Hello'],
            ['role' => 'assistant', 'content' => 'Hi!'],
        ];

        $result = $method->invoke(null, $messages);
        $this->assertNull($result);
    }

    public function testRemoveSystemMessagesViaReflection(): void
    {
        $method = new \ReflectionMethod(OpenAIResponsesFormat::class, 'removeSystemMessages');

        $messages = [
            ['role' => 'system', 'content' => 'You are helpful.'],
            ['role' => 'user', 'content' => 'Hello'],
            ['role' => 'assistant', 'content' => 'Hi!'],
        ];

        $result = $method->invoke(null, $messages);

        $this->assertCount(2, $result);
        $this->assertSame('user', $result[0]['role']);
        $this->assertSame('assistant', $result[1]['role']);
    }

    public function testRemoveSystemMessagesReindexesArray(): void
    {
        $method = new \ReflectionMethod(OpenAIResponsesFormat::class, 'removeSystemMessages');

        $messages = [
            ['role' => 'system', 'content' => 'System prompt'],
            ['role' => 'user', 'content' => 'Q1'],
        ];

        $result = $method->invoke(null, $messages);

        $this->assertSame([0], array_keys($result));
        $this->assertSame('user', $result[0]['role']);
    }

    public function testNormalizeResponsesUsageViaReflection(): void
    {
        $method = new \ReflectionMethod(OpenAIResponsesFormat::class, 'normalizeResponsesUsage');

        $responseData = [
            'usage' => [
                'input_tokens' => 150,
                'output_tokens' => 80,
                'total_tokens' => 230,
                'input_tokens_details' => [
                    'cached_tokens' => 50,
                ],
            ],
        ];

        $result = $method->invoke(null, $responseData);

        $this->assertSame(150, $result['prompt_tokens']);
        $this->assertSame(80, $result['completion_tokens']);
        $this->assertSame(230, $result['total_tokens']);
        $this->assertSame(50, $result['cached_tokens']);
        $this->assertSame(0, $result['cache_creation_tokens']);
    }

    public function testNormalizeResponsesUsageHandlesMissingData(): void
    {
        $method = new \ReflectionMethod(OpenAIResponsesFormat::class, 'normalizeResponsesUsage');

        $result = $method->invoke(null, []);

        $this->assertSame(0, $result['prompt_tokens']);
        $this->assertSame(0, $result['completion_tokens']);
        $this->assertSame(0, $result['total_tokens']);
        $this->assertSame(0, $result['cached_tokens']);
        $this->assertSame(0, $result['cache_creation_tokens']);
    }

    public function testBuildResponsesRequestViaReflection(): void
    {
        $chat = $this->createChat();
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        $messages = [
            ['role' => 'system', 'content' => 'Be helpful'],
            ['role' => 'user', 'content' => 'Hello'],
        ];

        $result = $method->invoke($chat, $messages, 'gpt-4o', false, []);

        $this->assertSame('gpt-4o', $result['model']);
        $this->assertSame('Be helpful', $result['instructions']);
        $this->assertTrue($result['store']);
        $this->assertSame(4096, $result['max_output_tokens']);
        $this->assertSame(0.7, $result['temperature']);
        $this->assertCount(1, $result['input']);
        $this->assertSame('user', $result['input'][0]['role']);
        $this->assertArrayNotHasKey('previous_response_id', $result);
    }

    public function testBuildResponsesRequestSystemOnlyMessagesFallback(): void
    {
        $chat = $this->createChat();
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        $messages = [
            ['role' => 'system', 'content' => 'You are a helpful assistant.'],
        ];

        $result = $method->invoke($chat, $messages, 'gpt-4o', false, []);

        $this->assertSame('You are a helpful assistant.', $result['instructions']);
        $this->assertNotEmpty($result['input']);
        $this->assertCount(1, $result['input']);
        $this->assertSame('user', $result['input'][0]['role']);
    }

    public function testBuildResponsesRequestWithPreviousResponseId(): void
    {
        $chat = $this->createChat();
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        $messages = [
            ['role' => 'user', 'content' => 'Follow up question'],
        ];

        $options = ['previous_response_id' => 'resp_abc123'];
        $result = $method->invoke($chat, $messages, 'gpt-4o', false, $options);

        $this->assertSame('resp_abc123', $result['previous_response_id']);
    }

    public function testBuildResponsesRequestReasoningModelSkipsTemperature(): void
    {
        $chat = $this->createChat();
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        $messages = [['role' => 'user', 'content' => 'Hello']];

        $result = $method->invoke($chat, $messages, 'o3-mini', true, []);

        $this->assertArrayNotHasKey('temperature', $result);
    }

    public function testBuildResponsesRequestStoreDisabled(): void
    {
        $chat = $this->createChat(storeResponses: false);
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        $messages = [['role' => 'user', 'content' => 'Hello']];

        $result = $method->invoke($chat, $messages, 'gpt-4o', false, []);

        $this->assertFalse($result['store']);
    }

    public function testBuildResponsesRequestPreviousResponseIdWithStoreDisabled(): void
    {
        $chat = $this->createChat(storeResponses: false);
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        $messages = [['role' => 'user', 'content' => 'Follow up']];
        $options = ['previous_response_id' => 'resp_abc123'];

        $result = $method->invoke($chat, $messages, 'gpt-4o', false, $options);

        $this->assertSame('resp_abc123', $result['previous_response_id']);
    }

    public function testBuildResponsesRequestReasoningWithSummary(): void
    {
        $chat = $this->createChat();
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        $messages = [['role' => 'user', 'content' => 'Explain this']];
        $options = ['reasoning' => true];

        $result = $method->invoke($chat, $messages, 'o3-mini', true, $options);

        $this->assertArrayHasKey('reasoning', $result);
        $this->assertSame('auto', $result['reasoning']['summary']);
        $this->assertSame('medium', $result['reasoning']['effort']);
    }

    public function testBuildResponsesRequestNoReasoningForNonReasoningModel(): void
    {
        $chat = $this->createChat();
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        $messages = [['role' => 'user', 'content' => 'Hello']];
        $options = ['reasoning' => true];

        $result = $method->invoke($chat, $messages, 'gpt-4o', false, $options);

        $this->assertArrayNotHasKey('reasoning', $result);
    }

    /**
     * Phase 1e parallel for OpenAI on gpt-5.5+: when the chat pipeline calls
     * with `reasoning => false` (Thinking toggle off) the request must skip
     * chain-of-thought entirely. gpt-5.5 renamed the original `'minimal'`
     * tier to `'none'` and rejects `'minimal'` with HTTP 400, so the lowest
     * tier on this family is `'none'`.
     */
    public function testBuildResponsesRequestDefaultChatUsesNoneEffortOnGpt55(): void
    {
        $chat = $this->createChat();
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        $messages = [['role' => 'user', 'content' => 'Hi']];
        $options = ['reasoning' => false];

        $result = $method->invoke($chat, $messages, 'gpt-5.5', true, $options);

        $this->assertArrayHasKey('reasoning', $result);
        $this->assertSame('none', $result['reasoning']['effort']);
        // No chain-of-thought = nothing to summarise.
        $this->assertArrayNotHasKey('summary', $result['reasoning']);
    }

    /**
     * The original gpt-5 family still uses the legacy `'minimal'` tier name
     * (gpt-5.5 renamed it to `'none'`). Verify we pick the right one per
     * model family.
     */
    public function testBuildResponsesRequestDefaultChatUsesMinimalEffortOnOriginalGpt5(): void
    {
        $chat = $this->createChat();
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        $messages = [['role' => 'user', 'content' => 'Hi']];
        $options = ['reasoning' => false];

        $result = $method->invoke($chat, $messages, 'gpt-5', true, $options);

        $this->assertArrayHasKey('reasoning', $result);
        $this->assertSame('minimal', $result['reasoning']['effort']);
        $this->assertArrayNotHasKey('summary', $result['reasoning']);
    }

    /**
     * o-series models reject both `'minimal'` and `'none'`, so the auto-disable
     * path has to fall back to `'low'` (their lowest available tier). Still
     * faster than the server-side default of `medium`.
     */
    public function testBuildResponsesRequestDefaultChatFallsBackToLowOnOSeries(): void
    {
        $chat = $this->createChat();
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        $messages = [['role' => 'user', 'content' => 'Hi']];
        $options = ['reasoning' => false];

        $result = $method->invoke($chat, $messages, 'o3-mini', true, $options);

        $this->assertArrayHasKey('reasoning', $result);
        $this->assertSame('low', $result['reasoning']['effort']);
        $this->assertArrayNotHasKey('summary', $result['reasoning']);
    }

    /**
     * Everything from gpt-5.4 up exposes an `'xhigh'` tier above `'high'`. The
     * original gpt-5 line and the o-series don't accept it — make sure we pass
     * it through on gpt-5.5 and clamp to `'high'` on gpt-5.
     */
    public function testBuildResponsesRequestXHighEffortPassesThroughOnGpt55(): void
    {
        $chat = $this->createChat();
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        $messages = [['role' => 'user', 'content' => 'Solve this carefully']];
        $options = ['reasoning_effort' => 'xhigh'];

        $result = $method->invoke($chat, $messages, 'gpt-5.5', true, $options);

        $this->assertSame('xhigh', $result['reasoning']['effort']);
        $this->assertSame('auto', $result['reasoning']['summary']);
    }

    public function testBuildResponsesRequestXHighEffortClampsToHighOnGpt5(): void
    {
        $chat = $this->createChat();
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        $messages = [['role' => 'user', 'content' => 'Solve this carefully']];
        $options = ['reasoning_effort' => 'xhigh'];

        $result = $method->invoke($chat, $messages, 'gpt-5', true, $options);

        $this->assertSame('high', $result['reasoning']['effort']);
        $this->assertSame('auto', $result['reasoning']['summary']);
    }

    /**
     * gpt-6-astra publishes `xhigh` and `max`. Pass both through, and clamp
     * `max` down to `xhigh` on gpt-5.5 (highest that family accepts) and to
     * `high` on original gpt-5.
     */
    public function testBuildResponsesRequestMaxEffortPassesThroughOnGpt6Astra(): void
    {
        $chat = $this->createChat();
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        $messages = [['role' => 'user', 'content' => 'Solve this carefully']];
        $options = ['reasoning_effort' => 'max'];

        $result = $method->invoke($chat, $messages, 'gpt-6-astra', true, $options);

        $this->assertSame('max', $result['reasoning']['effort']);
        $this->assertSame('auto', $result['reasoning']['summary']);
    }

    public function testBuildResponsesRequestXHighEffortPassesThroughOnGpt6Astra(): void
    {
        $chat = $this->createChat();
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        $messages = [['role' => 'user', 'content' => 'Solve this carefully']];
        $options = ['reasoning_effort' => 'xhigh'];

        $result = $method->invoke($chat, $messages, 'gpt-6-astra', true, $options);

        $this->assertSame('xhigh', $result['reasoning']['effort']);
        $this->assertSame('auto', $result['reasoning']['summary']);
    }

    public function testBuildResponsesRequestMaxEffortClampsToXHighOnGpt55(): void
    {
        $chat = $this->createChat();
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        $messages = [['role' => 'user', 'content' => 'Solve this carefully']];
        $options = ['reasoning_effort' => 'max'];

        $result = $method->invoke($chat, $messages, 'gpt-5.5', true, $options);

        $this->assertSame('xhigh', $result['reasoning']['effort']);
    }

    public function testBuildResponsesRequestMaxEffortClampsToHighOnGpt5(): void
    {
        $chat = $this->createChat();
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        $messages = [['role' => 'user', 'content' => 'Solve this carefully']];
        $options = ['reasoning_effort' => 'max'];

        $result = $method->invoke($chat, $messages, 'gpt-5', true, $options);

        $this->assertSame('high', $result['reasoning']['effort']);
    }

    public function testBuildResponsesRequestDefaultChatUsesLowEffortOnGpt6Astra(): void
    {
        $chat = $this->createChat();
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        $messages = [['role' => 'user', 'content' => 'Hi']];
        $options = ['reasoning' => false];

        $result = $method->invoke($chat, $messages, 'gpt-6-astra', true, $options);

        $this->assertSame('low', $result['reasoning']['effort']);
        $this->assertArrayNotHasKey('summary', $result['reasoning']);
    }

    /**
     * Per-family lowest-tier mapping, verified against the OpenAI model
     * reference on 2026-09-04. Every family the catalog ships must work with
     * default chat (Thinking toggle off), and the tier names differ per family:
     * sending one the model rejects costs an HTTP 400 round trip and then drops
     * reasoning entirely. Lock the mapping down so a future refactor of
     * `lowestEffortTier()` can't silently regress existing users.
     *
     * @param string $model expected lowest-tier output for this model
     */
    #[DataProvider('lowestEffortTierProvider')]
    public function testLowestEffortTierPerModelFamily(string $model, string $expected): void
    {
        $responses = $this->createResponses();
        $method = new \ReflectionMethod($responses, 'lowestEffortTier');

        $this->assertSame($expected, $method->invoke($responses, $model));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function lowestEffortTierProvider(): array
    {
        return [
            // gpt-5.4 / 5.5 / 5.6 — accept 'none', reject 'minimal'
            'gpt-5.4 (in catalog)' => ['gpt-5.4',                  'none'],
            'gpt-5.4 with date' => ['gpt-5.4-2025-12-01',       'none'],
            'gpt-5.4-mini' => ['gpt-5.4-mini',             'none'],
            'gpt-5.4-nano' => ['gpt-5.4-nano',             'none'],
            'gpt-5.5' => ['gpt-5.5',                  'none'],
            'gpt-5.5 with date suffix' => ['gpt-5.5-2026-01-15',       'none'],
            'gpt-5.6-sol' => ['gpt-5.6-sol',              'none'],
            'gpt-5.6-terra' => ['gpt-5.6-terra',            'none'],
            'gpt-5.6-luna' => ['gpt-5.6-luna',             'none'],
            // gpt-5.5-pro reasons hard by design: no 'none', no 'low'
            'gpt-5.5-pro' => ['gpt-5.5-pro',              'medium'],
            'gpt-5.5-pro with date' => ['gpt-5.5-pro-2026-01-15',   'medium'],
            // gpt-5.x where x < 4 — original 'minimal' tier
            'gpt-5' => ['gpt-5',                    'minimal'],
            'gpt-5.0' => ['gpt-5.0',                  'minimal'],
            'gpt-5.1' => ['gpt-5.1',                  'minimal'],
            'gpt-5.2' => ['gpt-5.2',                  'minimal'],
            'gpt-5.3' => ['gpt-5.3',                  'minimal'],
            'gpt-5 with date suffix' => ['gpt-5-2025-08-06',         'minimal'],
            // o-series — rejects both 'minimal' and 'none'
            'o1' => ['o1',                       'low'],
            'o1-mini' => ['o1-mini',                  'low'],
            'o3' => ['o3',                       'low'],
            'o3-mini' => ['o3-mini',                  'low'],
            'o4-mini' => ['o4-mini',                  'low'],
            // gpt-6-astra — no none/minimal skip tier; lowest published is 'low'
            'gpt-6-astra' => ['gpt-6-astra',              'low'],
            'gpt-6 with date suffix' => ['gpt-6-astra-2026-09-04',   'low'],
            // gpt-6-sol / gpt-6-luna — publish `none` as the skip tier
            'gpt-6-sol' => ['gpt-6-sol',                'none'],
            'gpt-6-luna' => ['gpt-6-luna',               'none'],
            // gpt-6.2-astra / gpt-6.2-sol — the API rejects `none`; lowest is 'low'
            'gpt-6.2-astra' => ['gpt-6.2-astra',            'low'],
            'gpt-6.2-sol' => ['gpt-6.2-sol',              'low'],
            'gpt-6.3-astra' => ['gpt-6.3-astra',          'low'],
        ];
    }

    /**
     * A user whose default chat model is gpt-5.4 must get a request the model
     * accepts. Its published vocabulary is `none (default), low, medium, high,
     * xhigh` — so the skip tier is `'none'`, and the `'minimal'` we used to send
     * came back as HTTP 400, costing a round trip before the rejection cache
     * dropped reasoning altogether.
     */
    public function testGpt54DefaultChatSendsNoneNotMinimal(): void
    {
        $chat = $this->createChat();
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        $messages = [['role' => 'user', 'content' => 'Hi']];
        $options = ['reasoning' => false];

        $result = $method->invoke($chat, $messages, 'gpt-5.4', true, $options);

        $this->assertSame('none', $result['reasoning']['effort']);
        $this->assertNotSame('minimal', $result['reasoning']['effort']);
    }

    /**
     * The GPT-5.6 family matched the bare `gpt-5` prefix before the per-family
     * table existed, so default chat sent `'minimal'` — a tier Sol, Terra and
     * Luna all reject. Their published skip tier is `'none'`.
     */
    #[DataProvider('gpt56ModelProvider')]
    public function testGpt56DefaultChatSendsNone(string $model): void
    {
        $chat = $this->createChat();
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        $result = $method->invoke(
            $chat,
            [['role' => 'user', 'content' => 'Hi']],
            $model,
            true,
            ['reasoning' => false],
        );

        $this->assertSame('none', $result['reasoning']['effort']);
    }

    /**
     * Sol, Terra and Luna publish `max` as their top tier, so a request for it
     * must pass through rather than clamp down to `xhigh`/`high`.
     */
    #[DataProvider('gpt56ModelProvider')]
    public function testGpt56MaxEffortPassesThrough(string $model): void
    {
        $chat = $this->createChat();
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        $result = $method->invoke(
            $chat,
            [['role' => 'user', 'content' => 'Solve this']],
            $model,
            true,
            ['reasoning_effort' => 'max'],
        );

        $this->assertSame('max', $result['reasoning']['effort']);
        $this->assertSame('auto', $result['reasoning']['summary']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function gpt56ModelProvider(): array
    {
        return [
            'sol' => ['gpt-5.6-sol'],
            'terra' => ['gpt-5.6-terra'],
            'luna' => ['gpt-5.6-luna'],
        ];
    }

    /**
     * gpt-5.5-pro accepts only `medium`, `high` and `xhigh`. A request for a
     * cheaper tier — including the default-chat skip path — must clamp UP to
     * `medium` instead of sending a `none`/`low` the model rejects.
     */
    public function testGpt55ProClampsCheapTiersUpToMedium(): void
    {
        $chat = $this->createChat();
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        foreach ([['reasoning' => false], ['reasoning_effort' => 'low']] as $options) {
            $result = $method->invoke(
                $chat,
                [['role' => 'user', 'content' => 'Hi']],
                'gpt-5.5-pro',
                true,
                $options,
            );

            $this->assertSame('medium', $result['reasoning']['effort']);
        }
    }

    /**
     * @param string $errorMessage exception message to test against the matcher
     */
    #[DataProvider('reasoningRejectionErrorProvider')]
    public function testReasoningEffortRejectedErrorDetector(string $errorMessage, bool $expected): void
    {
        $responses = $this->createResponses();
        $method = new \ReflectionMethod($responses, 'isReasoningEffortRejectedError');

        $this->assertSame($expected, $method->invoke($responses, new \Exception($errorMessage)));
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function reasoningRejectionErrorProvider(): array
    {
        return [
            // Real OpenAI 400 messages we want to recover from
            'gpt-5.5 rejecting minimal' => [
                "Unsupported value: 'minimal' is not supported with the 'gpt-5.5' model. Supported values are: 'none', 'low', 'medium', 'high', and 'xhigh'.",
                true,
            ],
            'hypothetical future model rejecting none' => [
                "Unsupported value: 'none' is not supported with the 'gpt-5.6' model. Supported values are: 'minimal', 'low', 'medium', 'high'.",
                true,
            ],
            'o-series rejecting minimal' => [
                "Unsupported value: 'minimal' is not supported with the 'o1' model. Supported values are: 'low', 'medium', 'high'.",
                true,
            ],
            // Unrelated errors must NOT trigger the retry (otherwise we'd
            // strip reasoning on every error, masking real bugs)
            'rate limit' => [
                'Rate limit reached for gpt-5.5 in organization org-abc on tokens per min',
                false,
            ],
            'invalid api key' => [
                'Incorrect API key provided',
                false,
            ],
            'previous_response_id error' => [
                "previous_response_id 'resp_abc' is invalid",
                false,
            ],
        ];
    }

    /**
     * Pre-flight cache: once a model has rejected our reasoning tier, the
     * NEXT request for that model must skip the reasoning block before it
     * even hits the wire. Otherwise we'd pay a 400 + retry round-trip on
     * every subsequent message.
     */
    public function testApplyReasoningRejectionCacheStripsReasoningWhenModelKnownToReject(): void
    {
        $responses = $this->createResponses();

        $cacheProperty = new \ReflectionProperty($responses, 'reasoningRejectionCache');
        $cacheProperty->setValue($responses, ['gpt-future' => true]);

        $method = new \ReflectionMethod($responses, 'applyReasoningRejectionCache');

        $result = $method->invoke($responses, [
            'model' => 'gpt-future',
            'reasoning' => ['effort' => 'minimal'],
            'input' => [],
        ]);

        $this->assertArrayNotHasKey('reasoning', $result);
    }

    public function testApplyReasoningRejectionCachePassesThroughForKnownGoodModel(): void
    {
        $responses = $this->createResponses();
        $method = new \ReflectionMethod($responses, 'applyReasoningRejectionCache');

        $result = $method->invoke($responses, [
            'model' => 'gpt-5.5',
            'reasoning' => ['effort' => 'none'],
            'input' => [],
        ]);

        $this->assertSame(['effort' => 'none'], $result['reasoning']);
    }

    /**
     * When the caller passes neither `reasoning` nor `reasoning_effort`, we
     * must NOT inject a reasoning block — preserve the prior behaviour so
     * tests / advanced callers that opt out of the cross-provider semantics
     * keep getting OpenAI's server-side default.
     */
    public function testBuildResponsesRequestNoReasoningSignalSendsNoBlock(): void
    {
        $chat = $this->createChat();
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        $messages = [['role' => 'user', 'content' => 'Hi']];

        $result = $method->invoke($chat, $messages, 'gpt-5.5', true, []);

        $this->assertArrayNotHasKey('reasoning', $result);
    }

    /**
     * Cross-provider `reasoning_effort` knob takes precedence over the
     * legacy boolean flag. Verifies the explicit-tier path lines up with
     * what GoogleProvider does for the same input.
     */
    public function testBuildResponsesRequestExplicitEffortHigh(): void
    {
        $chat = $this->createChat();
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        $messages = [['role' => 'user', 'content' => 'Solve this carefully']];
        $options = ['reasoning' => true, 'reasoning_effort' => 'high'];

        $result = $method->invoke($chat, $messages, 'gpt-5.5', true, $options);

        $this->assertSame('high', $result['reasoning']['effort']);
        $this->assertSame('auto', $result['reasoning']['summary']);
    }

    /**
     * Native passthrough path: when the caller already supplies a fully
     * formed `reasoning` array, send it verbatim (advanced override).
     */
    public function testBuildResponsesRequestArrayReasoningIsPassedThroughVerbatim(): void
    {
        $chat = $this->createChat();
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        $messages = [['role' => 'user', 'content' => 'Hi']];
        $options = ['reasoning' => ['effort' => 'high', 'summary' => 'concise']];

        $result = $method->invoke($chat, $messages, 'gpt-5.5', true, $options);

        $this->assertSame('high', $result['reasoning']['effort']);
        $this->assertSame('concise', $result['reasoning']['summary']);
    }

    /**
     * The Responses API nests structured output under `text.format`, NOT
     * Chat Completions' top-level `response_format` — verify the schema
     * lands where the API actually expects it.
     */
    public function testBuildResponsesRequestMergesStructuredOutputAsTextFormat(): void
    {
        $chat = $this->createChat();
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        $messages = [['role' => 'user', 'content' => 'Classify this']];
        $schema = new StructuredOutputSchema('sort_classification', ['type' => 'object']);
        $options = ['structured_output' => $schema];

        $result = $method->invoke($chat, $messages, 'gpt-4o', false, $options);

        $this->assertSame('json_schema', $result['text']['format']['type']);
        $this->assertSame('sort_classification', $result['text']['format']['name']);
        $this->assertSame(['type' => 'object'], $result['text']['format']['schema']);
        $this->assertArrayNotHasKey('response_format', $result);
    }

    public function testBuildResponsesRequestWithoutStructuredOutputOmitsTextFormat(): void
    {
        $chat = $this->createChat();
        $method = new \ReflectionMethod($chat, 'buildResponsesRequest');

        $messages = [['role' => 'user', 'content' => 'Hello']];

        $result = $method->invoke($chat, $messages, 'gpt-4o', false, []);

        $this->assertArrayNotHasKey('text', $result);
    }

    public function testReduceToLastUserMessageViaReflection(): void
    {
        $method = new \ReflectionMethod(OpenAIResponsesFormat::class, 'reduceToLastUserMessage');

        $input = [
            ['role' => 'user', 'content' => 'First question'],
            ['role' => 'assistant', 'content' => 'First answer'],
            ['role' => 'user', 'content' => 'Follow up'],
        ];

        $result = $method->invoke(null, $input);

        $this->assertCount(1, $result);
        $this->assertSame('Follow up', $result[0]['content']);
    }

    public function testReduceToLastUserMessageFallsBackToFullInput(): void
    {
        $method = new \ReflectionMethod(OpenAIResponsesFormat::class, 'reduceToLastUserMessage');

        $input = [
            ['role' => 'assistant', 'content' => 'Only assistant messages'],
        ];

        $result = $method->invoke(null, $input);

        $this->assertCount(1, $result);
        $this->assertSame('Only assistant messages', $result[0]['content']);
    }

    public function testIsPreviousResponseErrorViaReflection(): void
    {
        $responses = $this->createResponses();
        $method = new \ReflectionMethod($responses, 'isPreviousResponseError');

        $this->assertTrue($method->invoke($responses, new \Exception('previous_response_id is invalid')));
        $this->assertTrue($method->invoke($responses, new \Exception('invalid_response_id')));
        $this->assertTrue($method->invoke($responses, new \Exception("Previous response with id 'resp_abc123' not found.")));
        $this->assertTrue($method->invoke($responses, new \Exception('previous response expired')));
        $this->assertFalse($method->invoke($responses, new \Exception('rate limit exceeded')));
        $this->assertFalse($method->invoke($responses, new \Exception('model not found')));
    }

    public function testProviderName(): void
    {
        $provider = $this->createProvider();
        $this->assertSame('openai', $provider->getName());
    }

    public function testIsAvailableWithKey(): void
    {
        $provider = $this->createProvider();
        $this->assertTrue($provider->isAvailable());
    }

    public function testIsNotAvailableWithoutKey(): void
    {
        $provider = $this->createProvider(apiKey: null);
        $this->assertFalse($provider->isAvailable());
    }

    public function testSupportsResponsesApiIncludesAllGptImageFamily(): void
    {
        $images = $this->createImages();
        $method = new \ReflectionMethod($images, 'supportsResponsesApi');

        $this->assertTrue($method->invoke($images, 'gpt-image-1'));
        $this->assertTrue($method->invoke($images, 'gpt-image-1.5'));
        $this->assertTrue($method->invoke($images, 'gpt-image-2'));
        $this->assertTrue($method->invoke($images, 'gpt-image-2.5-flare'));
        $this->assertTrue($method->invoke($images, 'gpt-image-2.5-sunburst'));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('gptImageQualityAllowListProvider')]
    public function testGptImageQualityAllowListIsGatedByFamily(string $model, array $expected): void
    {
        $images = $this->createImages();
        $method = new \ReflectionMethod($images, 'allowedGptImageQualities');

        $this->assertSame($expected, $method->invoke($images, $model));
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function gptImageQualityAllowListProvider(): array
    {
        $legacy = ['low', 'medium', 'high', 'auto'];
        $image25 = ['low', 'medium', 'high', 'xhigh', 'max', 'auto'];

        return [
            'gpt-image-1' => ['gpt-image-1', $legacy],
            'gpt-image-1.5' => ['gpt-image-1.5', $legacy],
            'gpt-image-2' => ['gpt-image-2', $legacy],
            'gpt-image-2.5-flare' => ['gpt-image-2.5-flare', $image25],
            'gpt-image-2.5-sunburst' => ['gpt-image-2.5-sunburst', $image25],
        ];
    }

    /**
     * Integration-level regression test for the `/pic` bug:
     * any `gpt-image-*` model (including the new `gpt-image-2`) must dispatch
     * to the Image Generations endpoint, NOT the legacy DALL-E client path.
     * Pic2pic with reference images must go through the Responses API.
     *
     * @param string[] $inputImages
     */
    #[DataProvider('imageApiRoutingProvider')]
    public function testImageApiRoutingForAllSupportedModels(string $model, array $inputImages, string $expectedApi): void
    {
        $images = $this->createImages();
        $method = new \ReflectionMethod($images, 'selectImageApi');

        $this->assertSame(
            $expectedApi,
            $method->invoke($images, $model, $inputImages),
            sprintf('Model "%s" with %d input image(s) must route to "%s" API', $model, \count($inputImages), $expectedApi)
        );
    }

    /**
     * @return array<string, array{0: string, 1: string[], 2: string}>
     */
    public static function imageApiRoutingProvider(): array
    {
        return [
            // Text-to-image: gpt-image-* must use the Image Generations endpoint
            'gpt-image-1 text2pic' => ['gpt-image-1',   [],                  'gpt_image'],
            'gpt-image-1.5 text2pic' => ['gpt-image-1.5', [],                  'gpt_image'],
            'gpt-image-2 text2pic' => ['gpt-image-2',   [],                  'gpt_image'],
            'gpt-image-2.5-flare text2pic' => ['gpt-image-2.5-flare', [],           'gpt_image'],
            'gpt-image-2.5-sunburst text2pic' => ['gpt-image-2.5-sunburst', [],     'gpt_image'],
            // Pic2pic: gpt-image-* with reference images must use the Responses API
            'gpt-image-1 pic2pic' => ['gpt-image-1',   ['/tmp/ref1.png'],   'responses'],
            'gpt-image-1.5 pic2pic' => ['gpt-image-1.5', ['/tmp/ref1.png'],   'responses'],
            'gpt-image-2 pic2pic' => ['gpt-image-2',   ['/tmp/ref1.png'],   'responses'],
            'gpt-image-2.5-flare pic2pic' => ['gpt-image-2.5-flare', ['/tmp/ref1.png'], 'responses'],
            'gpt-image-2.5-sunburst pic2pic' => ['gpt-image-2.5-sunburst', ['/tmp/ref1.png'], 'responses'],
            // DALL-E stays on the legacy Images API client path
            'dall-e-3 text2pic' => ['dall-e-3',      [],                  'dalle'],
            'dall-e-2 text2pic' => ['dall-e-2',      [],                  'dalle'],
            // DALL-E does NOT support the Responses API, so reference images still fall back to DALL-E
            'dall-e-3 with images' => ['dall-e-3',      ['/tmp/ref1.png'],   'dalle'],
        ];
    }

    private function api(): OpenAIApiClient
    {
        return new OpenAIApiClient($this->httpClient, new OpenAICurlTransport(new \Symfony\Component\HttpClient\MockHttpClient()), 'test-key');
    }

    private function createChat(bool $storeResponses = true): OpenAIChat
    {
        $api = $this->api();

        return new OpenAIChat($api, new OpenAIResponses($api, $this->logger), $this->logger, new StructuredOutputTranslator(new StructuredOutputCapability()), $storeResponses);
    }

    private function createResponses(): OpenAIResponses
    {
        return new OpenAIResponses($this->api(), $this->logger);
    }

    private function createImages(): OpenAIImageGeneration
    {
        return new OpenAIImageGeneration($this->api(), $this->logger);
    }

    private function createProvider(?string $apiKey = 'test-key', bool $storeResponses = true): OpenAIProvider
    {
        return new OpenAIProvider(
            $this->logger,
            $this->httpClient,
            $apiKey,
            '/tmp/uploads',
            $storeResponses,
        );
    }
}
