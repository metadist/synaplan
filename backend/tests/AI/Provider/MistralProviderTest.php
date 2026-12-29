<?php

declare(strict_types=1);

namespace App\Tests\AI\Provider;

use App\AI\Exception\ProviderException;
use App\AI\Provider\MistralProvider;
use App\AI\StructuredOutput\StructuredOutputSchema;
use App\Model\ModelCatalog;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Unit tests for MistralProvider.
 *
 * Chat runs through the openai-php client (built internally), so only its
 * preconditions are asserted here. The Voxtral audio endpoints use Symfony's
 * HttpClient and are exercised with {@see MockHttpClient}.
 */
class MistralProviderTest extends TestCase
{
    private const API_KEY = 'test-key';

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir().'/mistral_test_'.uniqid();
        mkdir($this->tempDir, 0o755, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            $files = glob($this->tempDir.'/*') ?: [];
            array_map('unlink', $files);
            rmdir($this->tempDir);
        }
    }

    // ==================== METADATA ====================

    public function testMetadata(): void
    {
        $provider = $this->makeProvider();

        $this->assertSame('mistral', $provider->getName());
        $this->assertSame('Mistral AI', $provider->getDisplayName());
        $this->assertTrue($provider->isAvailable());
    }

    public function testCapabilities(): void
    {
        $capabilities = $this->makeProvider()->getCapabilities();

        $this->assertContains('chat', $capabilities);
        $this->assertContains('vision', $capabilities);
        $this->assertContains('speech_to_text', $capabilities);
        $this->assertContains('text_to_speech', $capabilities);
    }

    public function testStatusHealthyWhenConfigured(): void
    {
        $this->assertTrue($this->makeProvider()->getStatus()['healthy']);
    }

    public function testProviderUnavailableWithoutApiKey(): void
    {
        $provider = $this->makeProvider(apiKey: null);

        $this->assertFalse($provider->isAvailable());
        $status = $provider->getStatus();
        $this->assertFalse($status['healthy']);
        $this->assertStringContainsString('not configured', $status['error']);
    }

    public function testRequiredEnvVars(): void
    {
        $envVars = $this->makeProvider()->getRequiredEnvVars();

        $this->assertArrayHasKey('MISTRAL_API_KEY', $envVars);
        $this->assertTrue($envVars['MISTRAL_API_KEY']['required']);
        $this->assertStringContainsString('console.mistral.ai', $envVars['MISTRAL_API_KEY']['hint']);
    }

    // ==================== PRECONDITIONS ====================

    public function testChatThrowsWithoutModel(): void
    {
        $this->expectExceptionMessageContains('Model must be specified');
        $this->makeProvider()->chat([['role' => 'user', 'content' => 'hi']]);
    }

    public function testChatThrowsWithoutApiKey(): void
    {
        $this->expectExceptionMessageContains('MISTRAL_API_KEY');
        $this->makeProvider(apiKey: null)->chat([['role' => 'user', 'content' => 'hi']], ['model' => 'mistral-large-latest']);
    }

    public function testTranscribeThrowsWithoutApiKey(): void
    {
        $this->expectExceptionMessageContains('MISTRAL_API_KEY');
        $this->makeProvider(apiKey: null)->transcribe('audio.mp3');
    }

    public function testSynthesizeThrowsWithoutApiKey(): void
    {
        $this->expectExceptionMessageContains('MISTRAL_API_KEY');
        $this->makeProvider(apiKey: null)->synthesize('hello');
    }

    public function testExplainImageThrowsWithoutApiKey(): void
    {
        $this->expectExceptionMessageContains('MISTRAL_API_KEY');
        $this->makeProvider(apiKey: null)->explainImage('image.png');
    }

    public function testExtractTextFromImageThrowsWithoutApiKey(): void
    {
        $this->expectExceptionMessageContains('MISTRAL_API_KEY');
        $this->makeProvider(apiKey: null)->extractTextFromImage('image.png');
    }

    public function testExplainImageThrowsWhenFileMissing(): void
    {
        $this->expectExceptionMessageContains('Image file not found');
        $this->makeProvider()->explainImage('does-not-exist.png');
    }

    // ==================== STRUCTURED OUTPUT (Phase 2a) ====================

    public function testChatOptionsMergeStructuredOutputAsJsonSchema(): void
    {
        $request = $this->buildChatOptions([], [
            'model' => 'mistral-large-latest',
            'structured_output' => new StructuredOutputSchema('sort_result', ['type' => 'object']),
        ], false);

        $this->assertSame('json_schema', $request['response_format']['type']);
        $this->assertSame('sort_result', $request['response_format']['json_schema']['name']);
        $this->assertSame(['type' => 'object'], $request['response_format']['json_schema']['schema']);
    }

    public function testChatOptionsWithoutStructuredOutputOmitResponseFormat(): void
    {
        $request = $this->buildChatOptions([], ['model' => 'mistral-large-latest'], false);

        $this->assertArrayNotHasKey('response_format', $request);
    }

    /**
     * Large 4 always thinks and answers `none`, `minimal` and `max` with
     * HTTP 400, so Thinking off sends its cheapest level, `low`. Large 3's
     * pinned id rejects the parameter and never gets it.
     */
    public function testLarge4SendsOnlyALevelItLists(): void
    {
        $off = $this->buildChatOptions([], ['model' => 'mistral-large-4', 'reasoning' => false], false);
        $on = $this->buildChatOptions([], ['model' => 'mistral-large-4', 'reasoning' => true], false);
        $alias = $this->buildChatOptions([], ['model' => 'mistral-large-latest', 'reasoning' => false], false);
        $pinned = $this->buildChatOptions([], ['model' => 'mistral-large-4-0', 'reasoning' => false], false);
        $medium = $this->buildChatOptions([], ['model' => 'mistral-large-4', 'reasoning_effort' => 'medium'], false);
        $max = $this->buildChatOptions([], ['model' => 'mistral-large-4', 'reasoning_effort' => 'max'], false);
        $none = $this->buildChatOptions([], ['model' => 'mistral-large-4', 'reasoning_effort' => 'none'], false);
        $rowDefault = $this->buildChatOptions([], ['model' => 'mistral-large-4', 'reasoning' => true, 'modelConfig' => ModelCatalog::find('mistral:mistral-large-4:chat')[0]['json']], false);
        $large3 = $this->buildChatOptions([], ['model' => 'mistral-large-2512', 'reasoning' => false], false);

        $this->assertSame('low', $off['reasoning_effort']);
        $this->assertArrayNotHasKey('reasoning_effort', $on);
        $this->assertSame('low', $alias['reasoning_effort']);
        $this->assertSame('low', $pinned['reasoning_effort']);
        $this->assertSame('medium', $medium['reasoning_effort']);
        $this->assertSame('high', $max['reasoning_effort']);
        $this->assertSame('low', $none['reasoning_effort']);
        // Thinking on without a level keeps Mistral's own default, `high`.
        $this->assertSame('high', $rowDefault['reasoning_effort']);
        $this->assertArrayNotHasKey('reasoning_effort', $large3);
    }

    /**
     * Mistral 5 always thinks and answers `none` and `medium` with HTTP 400,
     * so it only ever gets low, high or max.
     */
    public function testMistral5SendsOnlyALevelItLists(): void
    {
        $off = $this->buildChatOptions([], ['model' => 'mistral-5-flash', 'reasoning' => false], false);
        $on = $this->buildChatOptions([], ['model' => 'mistral-5-flash', 'reasoning' => true], false);
        $medium = $this->buildChatOptions([], ['model' => 'mistral-5-nano', 'reasoning_effort' => 'medium'], false);
        $none = $this->buildChatOptions([], ['model' => 'mistral-5-nano', 'reasoning_effort' => 'none'], false);
        $max = $this->buildChatOptions([], ['model' => 'mistral-5-0-nano', 'reasoning_effort' => 'max'], false);
        $rowDefault = $this->buildChatOptions([], ['model' => 'mistral-5-flash', 'modelConfig' => ['reasoning_effort_default' => 'high']], false);

        $this->assertSame('low', $off['reasoning_effort']);
        $this->assertArrayNotHasKey('reasoning_effort', $on);
        $this->assertSame('low', $medium['reasoning_effort']);
        $this->assertSame('low', $none['reasoning_effort']);
        $this->assertSame('max', $max['reasoning_effort']);
        $this->assertSame('high', $rowDefault['reasoning_effort']);
    }

    /**
     * Mistral 5 answers HTTP 400 to a temperature other than 1.0 and to any
     * penalty ("controlled by reasoning_effort for this model").
     */
    public function testMistral5LeavesOutTheSamplingItsLevelControls(): void
    {
        $sampling = ['temperature' => 0.3, 'stop' => ['END'], 'seed' => 7, 'presence_penalty' => 0.5, 'frequency_penalty' => 0.5];
        $flash = $this->buildChatOptions([], ['model' => 'mistral-5-flash'] + $sampling, false);
        $large = $this->buildChatOptions([], ['model' => 'mistral-large-4'] + $sampling, false);

        $this->assertArrayNotHasKey('temperature', $flash);
        $this->assertArrayNotHasKey('presence_penalty', $flash);
        $this->assertArrayNotHasKey('frequency_penalty', $flash);
        $this->assertSame(['END'], $flash['stop']);
        $this->assertSame(7, $flash['random_seed']);
        $this->assertSame(0.3, $large['temperature']);
        $this->assertSame(0.5, $large['presence_penalty']);
        $this->assertSame(0.5, $large['frequency_penalty']);
    }

    /**
     * The ladder names Flash and Nano one by one. Another Mistral 5 model
     * keeps the plain request until its own levels are read.
     */
    public function testAnotherMistral5ModelDoesNotInheritTheFlashLadder(): void
    {
        $body = $this->buildChatOptions([], ['model' => 'mistral-5-large', 'temperature' => 0.3, 'reasoning_effort' => 'max'], false);

        $this->assertSame(0.3, $body['temperature']);
        $this->assertArrayNotHasKey('reasoning_effort', $body);
    }

    public function testVisionCallOnAThinkingModelSendsItsLowestLevelInsteadOfNone(): void
    {
        $image = $this->tempDir.'/pixel.png';
        file_put_contents($image, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=', true));
        $bodies = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$bodies): MockResponse {
            $bodies[] = json_decode((string) $options['body'], true, 512, \JSON_THROW_ON_ERROR);

            return new MockResponse(json_encode([
                'choices' => [[
                    'finish_reason' => 'stop',
                    'message' => ['role' => 'assistant', 'content' => [
                        ['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => 'look']]],
                        ['type' => 'text', 'text' => 'a pixel'],
                    ]],
                ]],
                'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 3, 'total_tokens' => 8],
            ], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
        });

        $provider = $this->makeProvider(httpClient: $client);
        $flash = $provider->explainImageMetered('pixel.png', '', ['model' => 'mistral-5-flash']);
        $provider->explainImageMetered('pixel.png', '', ['model' => 'mistral-large-4']);
        $provider->explainImageMetered('pixel.png', '', ['model' => 'mistral-medium-latest']);

        $this->assertSame('a pixel', $flash->content);
        $this->assertSame('low', $bodies[0]['reasoning_effort'] ?? null);
        $this->assertSame('low', $bodies[1]['reasoning_effort'] ?? null);
        $this->assertArrayNotHasKey('reasoning_effort', $bodies[2]);
        // Always thinking: an image call without a limit leaves room for the trace.
        $this->assertSame(8192, $bodies[0]['max_tokens'] ?? null);
        $this->assertSame(8192, $bodies[1]['max_tokens'] ?? null);
        $this->assertSame(2048, $bodies[2]['max_tokens'] ?? null);
    }

    public function testChatPassesStringContentThrough(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode([
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => ['role' => 'assistant', 'content' => 'hello'],
            ]],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
        ], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]));

        $result = $this->makeProvider(httpClient: $client)->chat(
            [['role' => 'user', 'content' => 'hi']],
            ['model' => 'mistral-large-latest'],
        );

        $this->assertSame('hello', $result['content']);
    }

    public function testChatKeepsOnlyTheVisibleTextFromThinkingParts(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode([
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => [
                    'role' => 'assistant',
                    'content' => [
                        ['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => 'draft']]],
                        ['type' => 'text', 'text' => 'ok'],
                    ],
                ],
            ]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 4, 'total_tokens' => 14],
        ], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]));

        $result = $this->makeProvider(httpClient: $client)->chat(
            [['role' => 'user', 'content' => 'hi']],
            ['model' => 'mistral-large-4'],
        );

        $this->assertSame('ok', $result['content']);
        $this->assertSame(10, $result['usage']['prompt_tokens']);
    }

    public function testChatHttpErrorKeepsTheUpstreamStatusForClassification(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode([
            'object' => 'error',
            'message' => 'Rate limit exceeded',
            'type' => 'rate_limited',
            'code' => '1300',
        ], \JSON_THROW_ON_ERROR), [
            'http_code' => 429,
            'response_headers' => ['content-type' => 'application/json'],
        ]));

        try {
            $this->makeProvider(httpClient: $client)->chat(
                [['role' => 'user', 'content' => 'hi']],
                ['model' => 'mistral-large-4'],
            );
            $this->fail('Expected a ProviderException');
        } catch (ProviderException $e) {
            $this->assertSame(429, $e->getContext()['status_code'] ?? null);
            $this->assertSame('rate_limited', $e->getContext()['error_type'] ?? null);
            $this->assertSame('chat', $e->getContext()['stage'] ?? null);
        }
    }

    public function testChatStreamErrorFrameFailsInsteadOfEndingEmpty(): void
    {
        $chunks = [
            'data: {"object":"error","message":"Internal error","type":"internal_error","code":"3000","raw_status_code":500}'."\n",
        ];
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse($chunks, [
            'response_headers' => ['content-type' => 'text/event-stream'],
        ]));

        $events = [];
        try {
            $this->makeProvider(httpClient: $client)->chatStream(
                [['role' => 'user', 'content' => 'hi']],
                static function (string|array $chunk) use (&$events): void {
                    $events[] = $chunk;
                },
                ['model' => 'mistral-large-4'],
            );
            $this->fail('Expected a ProviderException');
        } catch (ProviderException $e) {
            $this->assertSame(500, $e->getContext()['status_code'] ?? null);
            $this->assertSame('chat_stream', $e->getContext()['stage'] ?? null);
            $this->assertSame([], $events);
        }
    }

    public function testChatStreamSplitsThinkingPartsFromTheAnswer(): void
    {
        $chunks = [
            'data: {"choices":[{"delta":{"content":[{"type":"thinking","thinking":[{"type":"text","text":"draft"}]}]},"finish_reason":null}]}'."\n",
            'data: {"choices":[{"delta":{"content":[{"type":"text","text":"ok"}]},"finish_reason":"stop"}],"usage":{"prompt_tokens":3,"completion_tokens":2,"total_tokens":5}}'."\n"
                .'data: [DONE]'."\n",
        ];
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse($chunks, [
            'response_headers' => ['content-type' => 'text/event-stream'],
        ]));

        $events = [];
        $result = $this->makeProvider(httpClient: $client)->chatStream(
            [['role' => 'user', 'content' => 'hi']],
            static function (string|array $chunk) use (&$events): void {
                $events[] = $chunk;
            },
            ['model' => 'mistral-large-4'],
        );

        $this->assertSame([
            ['type' => 'reasoning', 'content' => 'draft'],
            'ok',
            ['type' => 'finish', 'finish_reason' => 'stop'],
        ], $events);
        $this->assertSame(3, $result['usage']['prompt_tokens']);
    }

    public function testTranslateAudioIsNotSupported(): void
    {
        $this->expectExceptionMessageContains('does not support audio translation');
        $this->makeProvider()->translateAudio('audio.mp3', 'en');
    }

    public function testTranscribeThrowsWhenFileMissing(): void
    {
        $this->expectExceptionMessageContains('Audio file not found');
        $this->makeProvider()->transcribe('does-not-exist.mp3');
    }

    // ==================== SPEECH TO TEXT ====================

    public function testTranscribePostsToVoxtralEndpointAndReturnsText(): void
    {
        $audioFile = $this->tempDir.'/sample.mp3';
        file_put_contents($audioFile, 'FAKEAUDIO');

        $captured = [];
        $client = new MockHttpClient(function (string $method, string $url, array $opts) use (&$captured): MockResponse {
            $captured = ['method' => $method, 'url' => $url, 'opts' => $opts];

            return new MockResponse(json_encode([
                'text' => 'Hello world',
                'language' => 'en',
            ]), ['response_headers' => ['content-type' => 'application/json']]);
        });

        $result = $this->makeProvider(httpClient: $client)->transcribe($audioFile, [
            'model' => 'voxtral-mini-latest',
            'language' => 'en',
        ]);

        $this->assertSame('Hello world', $result['text']);
        $this->assertSame('en', $result['language']);

        $this->assertSame('POST', $captured['method']);
        $this->assertSame('https://api.mistral.ai/v1/audio/transcriptions', $captured['url']);
        $this->assertContains('Authorization: Bearer test-key', $captured['opts']['headers']);
    }

    /**
     * A transcription is billed on the audio length alone, so a length that
     * is not read is a call that costs nothing. Mistral reports it as
     * `usage.prompt_audio_seconds`; this is the response of
     * voxtral-mini-transcribe-3-0 as read on 2026-12-24.
     */
    public function testTranscribeReportsTheAudioSecondsMistralBillsOn(): void
    {
        $audioFile = $this->tempDir.'/sample.mp3';
        file_put_contents($audioFile, 'FAKEAUDIO');

        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode([
            'model' => 'voxtral-mini-transcribe-3-0',
            'text' => 'Hello, this is a short test of the speech model.',
            'language' => null,
            'segments' => [],
            'usage' => [
                'prompt_audio_seconds' => 42,
                'prompt_tokens' => 3,
                'total_tokens' => 391,
                'completion_tokens' => 13,
            ],
        ]), ['response_headers' => ['content-type' => 'application/json']]));

        $result = $this->makeProvider(httpClient: $client)->transcribe($audioFile);

        $this->assertSame(42, $result['duration']);
        $this->assertSame('unknown', $result['language']);
    }

    /**
     * Without a model in the options the provider names its own, and the
     * usage row is priced from that id. Each one is a live catalog row of
     * the capability it serves, also after Mistral deprecated Medium 3.5,
     * Voxtral Mini Transcribe 2 and Voxtral TTS.
     */
    public function testEveryDefaultModelIsALiveCatalogRowOfItsCapability(): void
    {
        $tags = ['chat' => 'chat', 'vision' => 'pic2text', 'speech_to_text' => 'sound2text', 'text_to_speech' => 'text2sound'];
        $defaults = $this->makeProvider()->getDefaultModels();

        $this->assertSame(array_keys($tags), array_keys($defaults));
        foreach ($tags as $capability => $tag) {
            $bid = ModelCatalog::findBidByKey('mistral:'.$defaults[$capability].':'.$tag);
            $this->assertNotNull($bid, $capability.' default '.$defaults[$capability].' has no '.$tag.' row');
            $this->assertFalse(ModelCatalog::isRetired($bid), $capability.' default '.$defaults[$capability].' is retired');
            $this->assertSame(1, ModelCatalog::entry($bid)['active'] ?? null, $capability.' default '.$defaults[$capability].' is inactive');
        }
    }

    public function testTranscribeWrapsHttpErrors(): void
    {
        $audioFile = $this->tempDir.'/sample.mp3';
        file_put_contents($audioFile, 'FAKEAUDIO');

        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('nope', ['http_code' => 500]));

        try {
            $this->makeProvider(httpClient: $client)->transcribe($audioFile);
            $this->fail('Expected ProviderException');
        } catch (ProviderException $e) {
            $this->assertStringContainsString('HTTP 500', $e->getMessage());
        }
    }

    // ==================== TEXT TO SPEECH ====================

    public function testSynthesizeWritesDecodedAudioAndForwardsBody(): void
    {
        $captured = [];
        $client = new MockHttpClient(function (string $method, string $url, array $opts) use (&$captured): MockResponse {
            $captured = ['method' => $method, 'url' => $url, 'body' => json_decode($opts['body'], true), 'headers' => $opts['headers']];

            return new MockResponse(json_encode([
                'audio_data' => base64_encode('AUDIO-BYTES'),
            ]), ['response_headers' => ['content-type' => 'application/json']]);
        });

        $filename = $this->makeProvider(httpClient: $client)->synthesize('Hello there', [
            'model' => 'voxtral-mini-tts-2603',
            'voice' => 'my-voice',
        ]);

        $this->assertStringEndsWith('.mp3', $filename);
        $this->assertFileExists($this->tempDir.'/'.$filename);
        $this->assertSame('AUDIO-BYTES', file_get_contents($this->tempDir.'/'.$filename));

        $this->assertSame('https://api.mistral.ai/v1/audio/speech', $captured['url']);
        $this->assertSame('voxtral-mini-tts-2603', $captured['body']['model']);
        $this->assertSame('Hello there', $captured['body']['input']);
        $this->assertSame('mp3', $captured['body']['response_format']);
        $this->assertSame('my-voice', $captured['body']['voice_id']);
        $this->assertContains('Authorization: Bearer test-key', $captured['headers']);
    }

    public function testSynthesizeResolvesDefaultVoiceWhenNoneSupplied(): void
    {
        $speechBody = [];
        $client = new MockHttpClient(function (string $method, string $url, array $opts) use (&$speechBody): MockResponse {
            if (str_contains($url, '/audio/voices')) {
                // The default-voice resolver reads the voice list first, at the largest page the API serves.
                $this->assertStringContainsString('limit=100', $url);

                return new MockResponse(json_encode([
                    'items' => [
                        ['slug' => 'fr_marie_neutral', 'languages' => ['fr_fr'], 'type' => 'preset'],
                        ['slug' => 'en_emma_neutral', 'languages' => ['en_us'], 'type' => 'preset'],
                    ],
                    'total' => 2,
                ]), ['response_headers' => ['content-type' => 'application/json']]);
            }

            $speechBody = json_decode($opts['body'], true);

            return new MockResponse(json_encode([
                'audio_data' => base64_encode('AUDIO-BYTES'),
            ]), ['response_headers' => ['content-type' => 'application/json']]);
        });

        $filename = $this->makeProvider(httpClient: $client)->synthesize('Hello there', [
            'language' => 'en',
        ]);

        $this->assertStringEndsWith('.mp3', $filename);
        // Must send a voice (language-matched preset) — never an empty body that
        // the hosted endpoint rejects with "Either ref_audio or voice must be provided."
        $this->assertSame('en_emma_neutral', $speechBody['voice_id']);
        $this->assertArrayNotHasKey('ref_audio', $speechBody);
    }

    /** A German text was read by the French fallback voice: the list came back empty (#4144). */
    public function testAGermanTextIsReadByAGermanVoiceThatWorksWithTheSpeechModel(): void
    {
        $speechBodies = [];
        $voiceRequests = 0;
        $client = new MockHttpClient(static function (string $method, string $url, array $opts) use (&$speechBodies, &$voiceRequests): MockResponse {
            if (str_contains($url, '/audio/voices')) {
                ++$voiceRequests;

                return new MockResponse(json_encode([
                    'items' => [
                        ['slug' => 'voice_3150', 'languages' => ['en_us'], 'type' => 'preset', 'compatible_tts_models' => ['voxtral-mini-tts-3-0', 'voxtral-mini-tts-3-1']],
                        ['slug' => 'voice_3158', 'languages' => ['de'], 'type' => 'preset', 'compatible_tts_models' => ['voxtral-mini-tts-3-1']],
                        ['slug' => 'voice_481', 'languages' => ['de'], 'type' => 'preset', 'compatible_tts_models' => ['voxtral-mini-tts-3-0', 'voxtral-mini-tts-3-1']],
                    ],
                    'total' => 3,
                    'page' => 1,
                    'page_size' => 100,
                    'total_pages' => 1,
                ]), ['response_headers' => ['content-type' => 'application/json']]);
            }
            $speechBodies[] = json_decode($opts['body'], true);

            return new MockResponse(json_encode(['audio_data' => base64_encode('AUDIO-BYTES')]), ['response_headers' => ['content-type' => 'application/json']]);
        });
        $provider = $this->makeProvider(httpClient: $client);

        $provider->synthesize('Guten Morgen zusammen.', ['language' => 'de']);
        $provider->synthesize('Guten Morgen zusammen.', ['language' => 'de', 'model' => 'voxtral-mini-tts-3-1']);
        $provider->synthesize('Good morning.', ['language' => 'en']);

        $this->assertSame(['voice_481', 'voice_3158', 'voice_3150'], array_column($speechBodies, 'voice_id'));
        $this->assertSame(1, $voiceRequests, 'the list is read once for the instance');
    }

    public function testSynthesizeFallsBackToDefaultVoiceWhenCatalogUnavailable(): void
    {
        $speechBody = [];
        $client = new MockHttpClient(function (string $method, string $url, array $opts) use (&$speechBody): MockResponse {
            if (str_contains($url, '/audio/voices')) {
                return new MockResponse('boom', ['http_code' => 500]);
            }

            $speechBody = json_decode($opts['body'], true);

            return new MockResponse(json_encode([
                'audio_data' => base64_encode('AUDIO-BYTES'),
            ]), ['response_headers' => ['content-type' => 'application/json']]);
        });

        $this->makeProvider(httpClient: $client)->synthesize('Hello there');

        $this->assertSame('fr_marie_neutral', $speechBody['voice_id']);
    }

    public function testSynthesizeThrowsWhenNoAudioReturned(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode(['audio_data' => '']), [
            'response_headers' => ['content-type' => 'application/json'],
        ]));

        $this->expectExceptionMessageContains('no audio data');
        $this->makeProvider(httpClient: $client)->synthesize('hi');
    }

    public function testSynthesizeStreamYieldsDecodedAudioFragments(): void
    {
        $chunks = [
            'data: {"audio_data":"'.base64_encode('AA').'"}'."\n",
            'data: {"audio_data":"'.base64_encode('BB').'"}'."\n"
                .'data: {"type":"speech.audio.done"}'."\n"
                .'data: [DONE]'."\n",
        ];

        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse($chunks, [
            'response_headers' => ['content-type' => 'text/event-stream'],
        ]));

        $out = '';
        foreach ($this->makeProvider(httpClient: $client)->synthesizeStream('hi', ['model' => 'voxtral-mini-tts-2603']) as $fragment) {
            $out .= $fragment;
        }

        $this->assertSame('AABB', $out);
    }

    public function testGetStreamContentTypeMapsFormats(): void
    {
        $provider = $this->makeProvider();

        $this->assertSame('audio/mpeg', $provider->getStreamContentType());
        $this->assertSame('audio/mpeg', $provider->getStreamContentType(['format' => 'mp3']));
        $this->assertSame('audio/ogg', $provider->getStreamContentType(['format' => 'opus']));
        $this->assertSame('audio/wav', $provider->getStreamContentType(['format' => 'pcm']));
        $this->assertSame('audio/flac', $provider->getStreamContentType(['format' => 'flac']));
    }

    public function testSupportsStreaming(): void
    {
        $this->assertTrue($this->makeProvider()->supportsStreaming());
    }

    // ==================== VOICES ====================

    public function testGetVoicesMapsApiResponse(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode([
            'voices' => [
                ['id' => 'aria', 'name' => 'Aria', 'description' => 'Warm'],
                ['voice_id' => 'leo', 'name' => 'Leo'],
            ],
        ]), ['response_headers' => ['content-type' => 'application/json']]));

        $voices = $this->makeProvider(httpClient: $client)->getVoices();

        $this->assertCount(2, $voices);
        $this->assertSame('aria', $voices[0]['id']);
        $this->assertSame('Aria', $voices[0]['name']);
        $this->assertSame('leo', $voices[1]['id']);
    }

    /** The live answer: the voices under `items`, in pages. */
    public function testGetVoicesReadsEveryPageOfTheLiveShape(): void
    {
        $pages = [
            ['items' => array_map(static fn (int $n): array => ['id' => 'id-'.$n, 'name' => 'Voice '.$n, 'slug' => 'voice_'.$n], range(1, 100)), 'total' => 101],
            ['items' => [['id' => 'id-101', 'name' => 'Voice 101', 'slug' => 'voice_101', 'description' => 'Calm']], 'total' => 101],
        ];
        $client = new MockHttpClient(static function () use (&$pages): MockResponse {
            return new MockResponse(json_encode(array_shift($pages)), ['response_headers' => ['content-type' => 'application/json']]);
        });

        $voices = $this->makeProvider(httpClient: $client)->getVoices();

        $this->assertCount(101, $voices);
        $this->assertSame(['id' => 'id-1', 'name' => 'Voice 1', 'description' => ''], $voices[0]);
        $this->assertSame(['id' => 'id-101', 'name' => 'Voice 101', 'description' => 'Calm'], $voices[100]);
    }

    public function testGetVoicesReturnsEmptyWithoutApiKey(): void
    {
        $this->assertSame([], $this->makeProvider(apiKey: null)->getVoices());
    }

    public function testGetVoicesReturnsEmptyOnError(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('boom', ['http_code' => 500]));

        $this->assertSame([], $this->makeProvider(httpClient: $client)->getVoices());
    }

    // ==================== HELPERS ====================

    private function makeProvider(
        ?HttpClientInterface $httpClient = null,
        ?string $apiKey = self::API_KEY,
    ): MistralProvider {
        return new MistralProvider(
            $httpClient ?? new MockHttpClient(),
            new NullLogger(),
            $apiKey,
            $this->tempDir,
        );
    }

    private function expectExceptionMessageContains(string $needle): void
    {
        $this->expectException(ProviderException::class);
        $this->expectExceptionMessageMatches('/'.preg_quote($needle, '/').'/');
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed>       $options
     *
     * @return array<string, mixed>
     */
    private function buildChatOptions(array $messages, array $options, bool $stream): array
    {
        $provider = $this->makeProvider();

        return (new \ReflectionClass($provider))->getMethod('buildChatOptions')->invoke($provider, $messages, $options, $stream);
    }
}
