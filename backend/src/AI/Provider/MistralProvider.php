<?php

namespace App\AI\Provider;

use App\AI\Credential\ProviderKeyStore;
use App\AI\Exception\ProviderException;
use App\AI\Exception\ProviderFailureFactory;
use App\AI\Interface\ChatProviderInterface;
use App\AI\Interface\MeteredVisionProviderInterface;
use App\AI\Interface\SpeechToTextProviderInterface;
use App\AI\Interface\TextToSpeechProviderInterface;
use App\AI\Interface\ToolCallingChatProviderInterface;
use App\AI\Provider\Concerns\ChatCompletionsToolSupport;
use App\AI\Provider\Mistral\MistralReasoning;
use App\AI\Stream\OpenAiChatCompletionsDecoder;
use App\AI\StructuredOutput\StructuredOutputCapability;
use App\AI\StructuredOutput\StructuredOutputSchema;
use App\AI\StructuredOutput\StructuredOutputTranslator;
use App\AI\Vision\ExplainsImageFromMeteredCall;
use App\AI\Vision\VisionReply;
use App\Service\File\FileHelper;
use App\Service\Media\PublicMediaName;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Mistral AI Provider.
 *
 * Chat uses Mistral's OpenAI-compatible endpoint (/v1/chat/completions) over
 * plain HTTP. openai-php cannot be used: Mistral Large 4 returns message
 * content as a list of thinking/text parts, which that client types as
 * `?string`. The Voxtral audio endpoints are not OpenAI-shaped either:
 *  - Speech-to-text  : POST /v1/audio/transcriptions (Voxtral Mini Transcribe)
 *  - Text-to-speech  : POST /v1/audio/speech (Voxtral TTS, returns base64 JSON)
 *
 * @see https://docs.mistral.ai/
 * @see https://docs.mistral.ai/studio-api/audio/overview
 */
class MistralProvider implements ChatProviderInterface, ToolCallingChatProviderInterface, SpeechToTextProviderInterface, TextToSpeechProviderInterface, MeteredVisionProviderInterface
{
    use ChatCompletionsToolSupport;
    use ExplainsImageFromMeteredCall;
    private const PROVIDER_NAME = 'mistral';
    private const TRANSCRIBE_ENDPOINT = 'https://api.mistral.ai/v1/audio/transcriptions';
    private const SPEECH_ENDPOINT = 'https://api.mistral.ai/v1/audio/speech';
    private const VOICES_ENDPOINT = 'https://api.mistral.ai/v1/audio/voices';

    private const DEFAULT_TRANSCRIBE_MODEL = 'voxtral-mini-latest';
    private const DEFAULT_TTS_MODEL = 'voxtral-mini-tts-2603';
    private const DEFAULT_TTS_FORMAT = 'mp3';

    // Hosted Voxtral TTS has NO implicit default voice (unlike the open-weights
    // checkpoint): /v1/audio/speech rejects a request that supplies neither
    // `voice_id` nor `ref_audio`. This documented preset is the last-resort
    // fallback when the live voices catalog can't be reached.
    private const DEFAULT_TTS_VOICE = 'fr_marie_neutral';
    private const DEFAULT_VISION_MODEL = 'mistral-medium-latest';
    private const VISION_MAX_TOKENS = 2048;
    /**
     * A model that always thinks spends part of the budget on its trace, also
     * at its lowest level. Most image callers set no limit, so this default
     * keeps a long page from ending in the middle of the reasoning.
     */
    private const VISION_THINKING_MAX_TOKENS = 8192;
    public const CHAT_ENDPOINT = 'https://api.mistral.ai/v1/chat/completions';
    private const CHAT_TIMEOUT_SECONDS = 180;

    /**
     * Models that accept `reasoning_effort`. Large 3's pinned id
     * (`mistral-large-2512`) rejects the parameter with HTTP 400, so it must
     * not be sent there. `mistral-large-latest` is Large 4 as of 2026-11-19
     * and accepts it, the same as the pinned Large 4 ids.
     *
     * @var list<string>
     */
    private const REASONING_EFFORT_MODELS = [
        'mistral-large-4',
        'mistral-large-4-0',
        'mistral-large-latest',
    ];

    private const TIMEOUT_AUDIO_SECONDS = 120;

    /**
     * Cached raw preset-voice catalog, used to resolve a default voice when the
     * caller didn't pick one. `null` until first lookup.
     *
     * @var array<int, array<string, mixed>>|null
     */
    private ?array $presetVoiceCache = null;

    /**
     * $apiKey is an explicit override (tests, custom wiring) that wins over
     * the ProviderKeyStore. Production wiring passes only the store, so keys
     * saved in the admin UI (or imported from env) apply without a restart.
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
        private readonly ?string $apiKey = null,
        private readonly string $uploadDir = '/var/www/backend/var/uploads',
        private readonly ?ProviderKeyStore $keyStore = null,
        private readonly StructuredOutputTranslator $structuredOutputTranslator = new StructuredOutputTranslator(new StructuredOutputCapability()),
    ) {
    }

    private function resolveApiKey(): ?string
    {
        if (null !== $this->apiKey && '' !== $this->apiKey) {
            return $this->apiKey;
        }

        return $this->keyStore?->getKey($this->getName());
    }

    // ==================== METADATA ====================

    public function getName(): string
    {
        return self::PROVIDER_NAME;
    }

    public function getDisplayName(): string
    {
        return 'Mistral AI';
    }

    public function getDescription(): string
    {
        return 'Mistral AI — chat (Mistral Medium/Large, Large 4 and Mistral 5 Flash/Nano), transcription (Voxtral Mini Transcribe) and text-to-speech (Voxtral TTS).';
    }

    public function getCapabilities(): array
    {
        return ['chat', 'vision', 'speech_to_text', 'text_to_speech'];
    }

    public function getDefaultModels(): array
    {
        return [
            'chat' => 'mistral-medium-latest',
            'vision' => self::DEFAULT_VISION_MODEL,
            'speech_to_text' => self::DEFAULT_TRANSCRIBE_MODEL,
            'text_to_speech' => self::DEFAULT_TTS_MODEL,
        ];
    }

    public function getStatus(): array
    {
        if (!$this->isAvailable()) {
            return [
                'healthy' => false,
                'error' => 'API key not configured',
            ];
        }

        return [
            'healthy' => true,
            'latency_ms' => 0,
            'error_rate' => 0.0,
            'active_connections' => 0,
        ];
    }

    public function isAvailable(): bool
    {
        $key = $this->resolveApiKey();

        return null !== $key && '' !== $key;
    }

    public function getRequiredEnvVars(): array
    {
        return [
            'MISTRAL_API_KEY' => [
                'required' => true,
                'hint' => 'Get your API key from https://console.mistral.ai/',
            ],
        ];
    }

    // ==================== CHAT ====================

    public function chat(array $messages, array $options = []): array
    {
        $this->assertChat($options);

        try {
            $requestOptions = $this->buildChatOptions($messages, $options, false);
            $responseArray = $this->postChatCompletion($requestOptions);
            $choice = is_array($responseArray['choices'][0] ?? null) ? $responseArray['choices'][0] : [];
            $message = is_array($choice['message'] ?? null) ? $choice['message'] : [];
            $split = $this->splitMessageContent($message['content'] ?? '');

            return $this->mergeChatCompletionsToolResult([
                'content' => $split['text'],
                'usage' => $this->parseUsage(is_array($responseArray['usage'] ?? null) ? $responseArray['usage'] : []),
            ], $choice);
        } catch (ProviderException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logger->error('Mistral chat error', [
                'error' => $e->getMessage(),
                'model' => $options['model'] ?? 'unknown',
            ]);

            throw (new ProviderFailureFactory())->fromThrowable($e, self::PROVIDER_NAME, 'chat');
        }
    }

    public function chatStream(array $messages, callable $callback, array $options = []): array
    {
        $this->assertChat($options);

        try {
            $requestOptions = $this->buildChatOptions($messages, $options, true);
            $response = $this->openChatCompletion($requestOptions, true);
            // Throws an HttpExceptionInterface on 3xx-5xx, which
            // ProviderFailureFactory turns into a classified failure.
            $response->getHeaders();

            $usage = $this->parseUsage([]);
            $decoder = new OpenAiChatCompletionsDecoder(false);

            foreach ($this->httpClient->stream($response) as $chunk) {
                foreach ($decoder->feed($chunk->getContent()) as $piece) {
                    if ('error' === $piece->kind && is_array($piece->data)) {
                        throw $this->streamFailure($piece->data);
                    }
                    if ('reasoning' === $piece->kind && is_string($piece->data)) {
                        $callback(['type' => 'reasoning', 'content' => $piece->data]);
                    }
                    if ('content' === $piece->kind) {
                        $this->emitContentParts($piece->data, $callback);
                    }
                    if ('tool_choice' === $piece->kind) {
                        $this->emitChatCompletionsToolDeltas($piece->data, $callback);
                    }
                }
            }
            if ([] !== $decoder->usage()) {
                $usage = $this->parseUsage($decoder->usage());
            }
            $finishReason = $decoder->finishReason();

            $callback(['type' => 'finish', 'finish_reason' => $finishReason ?? 'stop']);

            return ['usage' => $usage];
        } catch (ProviderException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logger->error('Mistral streaming error', [
                'error' => $e->getMessage(),
                'model' => $options['model'] ?? 'unknown',
            ]);

            throw (new ProviderFailureFactory())->fromThrowable($e, self::PROVIDER_NAME, 'chat_stream', 'Mistral streaming error');
        }
    }

    // ==================== VISION (Pixtral / multimodal chat) ====================

    public function explainImageMetered(string $imageUrl, string $prompt = '', array $options = []): VisionReply
    {
        $this->assertApiKey();

        $model = $options['model'] ?? self::DEFAULT_VISION_MODEL;
        $prompt = '' !== $prompt ? $prompt : 'Please describe this image in detail.';

        try {
            $body = [
                'model' => $model,
                'messages' => [[
                    'role' => 'user',
                    'content' => [
                        ['type' => 'text', 'text' => $prompt],
                        ['type' => 'image_url', 'image_url' => ['url' => $this->imageToDataUrl($imageUrl)]],
                    ],
                ]],
                'max_tokens' => $options['max_tokens'] ?? self::visionMaxTokens($model),
            ];
            $lowest = MistralReasoning::lowest($model);
            if (null !== $lowest) {
                $body['reasoning_effort'] = $lowest;
            } elseif ($this->acceptsReasoningEffort($model)) {
                $body['reasoning_effort'] = 'none';
            }
            $responseArray = $this->postChatCompletion($body);
            $choice = is_array($responseArray['choices'][0] ?? null) ? $responseArray['choices'][0] : [];
            $message = is_array($choice['message'] ?? null) ? $choice['message'] : [];

            return VisionReply::fromChatCompletion($this->splitMessageContent($message['content'] ?? '')['text'], $responseArray['usage'] ?? null);
        } catch (ProviderException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ProviderException('Mistral vision error: '.$e->getMessage(), self::PROVIDER_NAME, null, 0, $e);
        }
    }

    public function extractTextFromImage(string $imageUrl): string
    {
        return $this->explainImage(
            $imageUrl,
            'Extract all text from this image. Provide only the extracted text, preserving line breaks, without any commentary.',
        );
    }

    public function compareImages(string $imageUrl1, string $imageUrl2): array
    {
        $this->assertApiKey();

        try {
            $body = [
                'model' => self::DEFAULT_VISION_MODEL,
                'messages' => [[
                    'role' => 'user',
                    'content' => [
                        ['type' => 'text', 'text' => 'Compare these two images and describe the differences and similarities.'],
                        ['type' => 'image_url', 'image_url' => ['url' => $this->imageToDataUrl($imageUrl1)]],
                        ['type' => 'image_url', 'image_url' => ['url' => $this->imageToDataUrl($imageUrl2)]],
                    ],
                ]],
                'max_tokens' => self::VISION_MAX_TOKENS,
            ];
            $responseArray = $this->postChatCompletion($body);
            $choice = is_array($responseArray['choices'][0] ?? null) ? $responseArray['choices'][0] : [];
            $message = is_array($choice['message'] ?? null) ? $choice['message'] : [];

            return [
                'comparison' => $this->splitMessageContent($message['content'] ?? '')['text'],
                'image1' => basename($imageUrl1),
                'image2' => basename($imageUrl2),
            ];
        } catch (ProviderException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ProviderException('Mistral image comparison error: '.$e->getMessage(), self::PROVIDER_NAME, null, 0, $e);
        }
    }

    // ==================== SPEECH TO TEXT (Voxtral Mini Transcribe) ====================

    public function transcribe(string $audioPath, array $options = []): array
    {
        $this->assertApiKey();

        $model = $options['model'] ?? self::DEFAULT_TRANSCRIBE_MODEL;
        $fullPath = $this->resolveExistingPath($audioPath);

        $fields = [
            'model' => $model,
            'file' => DataPart::fromPath($fullPath),
        ];

        if (!empty($options['language'])) {
            $fields['language'] = $options['language'];
        }

        $this->logger->info('Mistral: Transcribing audio', [
            'model' => $model,
            'file' => basename($audioPath),
        ]);

        try {
            $formData = new FormDataPart($fields);
            $key = $this->resolveApiKey();

            $response = $this->httpClient->request('POST', self::TRANSCRIBE_ENDPOINT, [
                'auth_bearer' => $key,
                'headers' => $formData->getPreparedHeaders()->toArray(),
                'body' => $formData->bodyToIterable(),
                'timeout' => self::TIMEOUT_AUDIO_SECONDS,
            ]);

            $this->assertHttpOk($response, 'transcription');
            $data = $response->toArray();

            return [
                'text' => $data['text'] ?? '',
                'language' => $data['language'] ?? 'unknown',
                'duration' => $data['usage']['audio_duration'] ?? ($data['duration'] ?? 0),
                'segments' => $data['segments'] ?? [],
            ];
        } catch (ProviderException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ProviderException('Mistral transcription error: '.$e->getMessage(), self::PROVIDER_NAME, null, 0, $e);
        }
    }

    /**
     * Mistral's Voxtral transcription endpoint has no dedicated translate mode
     * (unlike Whisper). Translation is therefore not supported.
     */
    public function translateAudio(string $audioPath, string $targetLang): string
    {
        throw new ProviderException('Mistral (Voxtral) does not support audio translation. Use transcribe() instead.', self::PROVIDER_NAME);
    }

    // ==================== TEXT TO SPEECH (Voxtral TTS) ====================

    public function synthesize(string $text, array $options = []): string
    {
        $this->assertApiKey();

        $format = $options['format'] ?? self::DEFAULT_TTS_FORMAT;

        $this->logger->info('Mistral: Synthesizing speech', [
            'model' => $options['model'] ?? self::DEFAULT_TTS_MODEL,
            'format' => $format,
            'text_length' => strlen($text),
        ]);

        try {
            $key = $this->resolveApiKey();

            $response = $this->httpClient->request('POST', self::SPEECH_ENDPOINT, [
                'auth_bearer' => $key,
                'json' => $this->buildSpeechBody($text, $options, false),
                'timeout' => self::TIMEOUT_AUDIO_SECONDS,
            ]);

            $this->assertHttpOk($response, 'TTS');
            $data = $response->toArray();

            $base64 = $data['audio_data'] ?? '';
            if ('' === $base64) {
                throw new ProviderException('Mistral TTS returned no audio data', self::PROVIDER_NAME);
            }

            $audio = base64_decode($base64, true);
            if (false === $audio) {
                throw new ProviderException('Mistral TTS returned invalid base64 audio', self::PROVIDER_NAME);
            }

            $extension = 'pcm' === $format ? 'wav' : $format;
            $filename = PublicMediaName::speech($extension);
            $outputPath = $this->uploadDir.'/'.$filename;

            if (!FileHelper::createDirectory($this->uploadDir)) {
                throw new \RuntimeException('Unable to create upload directory: '.$this->uploadDir);
            }

            FileHelper::writeFile($outputPath, $audio);

            return $filename;
        } catch (ProviderException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ProviderException('Mistral TTS error: '.$e->getMessage(), self::PROVIDER_NAME, null, 0, $e);
        }
    }

    public function synthesizeStream(string $text, array $options = []): \Generator
    {
        $this->assertApiKey();

        $key = $this->resolveApiKey();

        $response = $this->httpClient->request('POST', self::SPEECH_ENDPOINT, [
            'auth_bearer' => $key,
            'headers' => ['Accept' => 'text/event-stream'],
            'json' => $this->buildSpeechBody($text, $options, true),
            'buffer' => false,
            'timeout' => self::TIMEOUT_AUDIO_SECONDS,
        ]);

        $this->assertHttpOk($response, 'TTS stream');

        // Mistral streams SSE: each `speech.audio.delta` event carries a
        // base64-encoded audio fragment; `speech.audio.done` ends the stream.
        $buffer = '';
        foreach ($this->httpClient->stream($response) as $chunk) {
            $buffer .= $chunk->getContent();

            while (false !== ($pos = strpos($buffer, "\n"))) {
                $line = trim(substr($buffer, 0, $pos));
                $buffer = substr($buffer, $pos + 1);

                if ('' === $line || !str_starts_with($line, 'data:')) {
                    continue;
                }

                $payload = trim(substr($line, 5));
                if ('' === $payload || '[DONE]' === $payload) {
                    continue;
                }

                $event = json_decode($payload, true);
                if (!is_array($event)) {
                    continue;
                }

                $audioB64 = $event['audio_data']
                    ?? ($event['audio'] ?? ($event['delta'] ?? ($event['data']['audio'] ?? null)));
                if (is_string($audioB64) && '' !== $audioB64) {
                    $decoded = base64_decode($audioB64, true);
                    if (false !== $decoded && '' !== $decoded) {
                        yield $decoded;
                    }
                }
            }
        }
    }

    public function getStreamContentType(array $options = []): string
    {
        $format = $options['format'] ?? self::DEFAULT_TTS_FORMAT;

        return match ($format) {
            'opus' => 'audio/ogg',
            'flac' => 'audio/flac',
            'wav', 'pcm' => 'audio/wav',
            default => 'audio/mpeg',
        };
    }

    public function supportsStreaming(): bool
    {
        return true;
    }

    public function getVoices(): array
    {
        if (!$this->isAvailable()) {
            return [];
        }

        try {
            $key = $this->resolveApiKey();

            $response = $this->httpClient->request('GET', self::VOICES_ENDPOINT, [
                'auth_bearer' => $key,
                'timeout' => 30,
            ]);

            if (200 !== $response->getStatusCode()) {
                return [];
            }

            $data = $response->toArray(false);
            $voices = $data['voices'] ?? (array_is_list($data) ? $data : []);

            $result = [];
            foreach ($voices as $voice) {
                if (!is_array($voice)) {
                    continue;
                }
                $id = $voice['id'] ?? ($voice['voice_id'] ?? ($voice['name'] ?? null));
                if (null === $id) {
                    continue;
                }
                $result[] = [
                    'id' => (string) $id,
                    'name' => (string) ($voice['name'] ?? $id),
                    'description' => (string) ($voice['description'] ?? ''),
                ];
            }

            return $result;
        } catch (\Throwable $e) {
            $this->logger->error('Failed to fetch Mistral voices: '.$e->getMessage());

            return [];
        }
    }

    /**
     * Resolve a preset voice id for synthesis when the caller didn't pick one.
     *
     * Prefers a preset whose language matches the synthesis language, then the
     * first usable preset, then the documented fallback if the live catalog is
     * unreachable. Guarantees a non-empty voice so the request never 400s.
     */
    private function resolveDefaultVoiceId(?string $language): string
    {
        $voices = $this->fetchPresetVoices();

        if (null !== $language) {
            foreach ($voices as $voice) {
                $slug = $this->voiceSlug($voice);
                if (null !== $slug && $this->voiceMatchesLanguage($voice, $language)) {
                    return $slug;
                }
            }
        }

        foreach ($voices as $voice) {
            $slug = $this->voiceSlug($voice);
            if (null !== $slug) {
                return $slug;
            }
        }

        return self::DEFAULT_TTS_VOICE;
    }

    /**
     * Fetch (and cache for the instance lifetime) the preset voice catalog. The
     * hosted API accepts both the human-readable `slug` and the `id` UUID as a
     * voice identifier; we keep the raw entries so language metadata survives.
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchPresetVoices(): array
    {
        if (null !== $this->presetVoiceCache) {
            return $this->presetVoiceCache;
        }

        $this->presetVoiceCache = [];

        if (!$this->isAvailable()) {
            return $this->presetVoiceCache;
        }

        try {
            $key = $this->resolveApiKey();

            $response = $this->httpClient->request('GET', self::VOICES_ENDPOINT, [
                'auth_bearer' => $key,
                'query' => ['type' => 'preset', 'limit' => 200],
                'timeout' => 30,
            ]);

            if (200 !== $response->getStatusCode()) {
                return $this->presetVoiceCache;
            }

            $data = $response->toArray(false);
            $voices = $data['voices'] ?? (array_is_list($data) ? $data : []);
            $this->presetVoiceCache = array_values(array_filter($voices, 'is_array'));
        } catch (\Throwable $e) {
            $this->logger->warning('Mistral: failed to fetch preset voices for default selection: '.$e->getMessage());
        }

        return $this->presetVoiceCache;
    }

    /**
     * @param array<string, mixed> $voice
     */
    private function voiceSlug(array $voice): ?string
    {
        $slug = $voice['slug'] ?? ($voice['id'] ?? ($voice['voice_id'] ?? null));

        return is_string($slug) && '' !== $slug ? $slug : null;
    }

    /**
     * @param array<string, mixed> $voice
     */
    private function voiceMatchesLanguage(array $voice, string $language): bool
    {
        $target = strtolower(substr($language, 0, 2));
        if ('' === $target) {
            return false;
        }

        $languages = $voice['languages'] ?? [];
        if (!is_array($languages)) {
            return false;
        }

        foreach ($languages as $lang) {
            if (is_string($lang) && str_starts_with(strtolower($lang), $target)) {
                return true;
            }
        }

        return false;
    }

    // ==================== HELPERS ====================

    private function assertChat(array $options): void
    {
        if (!isset($options['model'])) {
            throw new ProviderException('Model must be specified in options', self::PROVIDER_NAME);
        }
        $this->assertApiKey();
    }

    private function assertApiKey(): void
    {
        if (!$this->isAvailable()) {
            throw ProviderException::missingApiKey(self::PROVIDER_NAME, 'MISTRAL_API_KEY');
        }
    }

    /**
     * @param array<int, mixed>    $messages
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function buildChatOptions(array $messages, array $options, bool $stream): array
    {
        $requestOptions = [
            'model' => $options['model'],
            'messages' => $messages,
            'max_tokens' => $options['max_tokens'] ?? ChatProviderInterface::DEFAULT_MAX_COMPLETION_TOKENS,
        ];

        $model = is_string($options['model'] ?? null) ? $options['model'] : '';
        $sampling = ChatSamplingFields::mistral($options);
        if (isset($options['temperature'])) {
            $sampling = ['temperature' => $options['temperature']] + $sampling;
        }
        $requestOptions += MistralReasoning::sampling($model, $sampling);

        // Mistral 5 takes a level from its own list (MistralReasoning). Large 4
        // only gets thinking off; mistral-large-2512 returns 400
        // "reasoning_effort is not enabled", so it never gets the parameter.
        $effort = MistralReasoning::effortFor($model, $options);
        if (null !== $effort) {
            $requestOptions['reasoning_effort'] = $effort;
        } elseif ($this->acceptsReasoningEffort($model) && array_key_exists('reasoning', $options) && !$options['reasoning']) {
            $requestOptions['reasoning_effort'] = 'none';
        }

        if ($stream) {
            $requestOptions['stream'] = true;
            $requestOptions['stream_options'] = ['include_usage' => true];
        }

        $schema = $options['structured_output'] ?? null;
        if ($schema instanceof StructuredOutputSchema) {
            $requestOptions = array_merge($requestOptions, $this->structuredOutputTranslator->translate($this->getName(), $options['model'] ?? null, $stream, $schema));
        }

        return $this->applyChatCompletionsToolOptions($requestOptions, $options);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function buildSpeechBody(string $text, array $options, bool $stream): array
    {
        $body = [
            'model' => $options['model'] ?? self::DEFAULT_TTS_MODEL,
            'input' => $text,
            'response_format' => $options['format'] ?? self::DEFAULT_TTS_FORMAT,
        ];

        // voice_id (preset or saved voice) and ref_audio (zero-shot cloning) are
        // mutually exclusive; pass whichever the caller supplied. When neither is
        // given we MUST still send a voice — the hosted endpoint 400s otherwise
        // ("Either ref_audio or voice must be provided.") — so resolve a sensible
        // preset default instead of letting the request fail.
        if (!empty($options['voice'])) {
            $body['voice_id'] = $options['voice'];
        } elseif (!empty($options['ref_audio'])) {
            $body['ref_audio'] = $options['ref_audio'];
        } else {
            $language = is_string($options['language'] ?? null) ? $options['language'] : null;
            $body['voice_id'] = $this->resolveDefaultVoiceId($language);
        }

        if ($stream) {
            $body['stream'] = true;
        }

        return $body;
    }

    /**
     * @param array<string, mixed> $usage
     *
     * @return array<string, int>
     */
    private function parseUsage(array $usage): array
    {
        return [
            'prompt_tokens' => $usage['prompt_tokens'] ?? 0,
            'completion_tokens' => $usage['completion_tokens'] ?? 0,
            'total_tokens' => $usage['total_tokens'] ?? 0,
            'cached_tokens' => $usage['prompt_tokens_details']['cached_tokens'] ?? 0,
            'cache_creation_tokens' => 0,
        ];
    }

    private function resolveExistingPath(string $audioPath): string
    {
        $fullPath = str_starts_with($audioPath, '/')
            ? $audioPath
            : $this->uploadDir.'/'.ltrim($audioPath, '/');

        if (!file_exists($fullPath)) {
            throw new ProviderException("Audio file not found: {$fullPath}", self::PROVIDER_NAME);
        }

        return $fullPath;
    }

    /**
     * Build a base64 `data:` URL for the Mistral chat vision API. Remote
     * http(s) URLs are passed through unchanged (Mistral fetches them).
     */
    private function imageToDataUrl(string $imageUrl): string
    {
        if (str_starts_with($imageUrl, 'http://') || str_starts_with($imageUrl, 'https://') || str_starts_with($imageUrl, 'data:')) {
            return $imageUrl;
        }

        $fullPath = str_starts_with($imageUrl, '/')
            ? $imageUrl
            : $this->uploadDir.'/'.ltrim($imageUrl, '/');

        if (!file_exists($fullPath)) {
            throw new ProviderException("Image file not found: {$fullPath}", self::PROVIDER_NAME);
        }

        $mimeType = mime_content_type($fullPath) ?: 'image/jpeg';
        $base64 = base64_encode((string) file_get_contents($fullPath));

        return "data:{$mimeType};base64,{$base64}";
    }

    /**
     * Large 4 returns message content as a list of parts (thinking + text).
     * Older models return a string. Both shapes become visible text plus the
     * thinking trace.
     *
     * @return array{text: string, reasoning: string}
     */
    private function splitMessageContent(mixed $content): array
    {
        if (is_string($content) || null === $content) {
            return ['text' => (string) $content, 'reasoning' => ''];
        }

        if (!is_array($content)) {
            return ['text' => '', 'reasoning' => ''];
        }

        if (isset($content['type']) || isset($content['text'])) {
            $content = [$content];
        }

        $text = '';
        $reasoning = '';
        foreach ($content as $part) {
            if (is_string($part)) {
                $text .= $part;
                continue;
            }
            if (!is_array($part)) {
                continue;
            }

            $type = is_string($part['type'] ?? null) ? $part['type'] : 'text';
            $piece = $this->partText($part['thinking'] ?? $part['text'] ?? $part['reasoning'] ?? '');
            if ('thinking' === $type || 'reasoning' === $type) {
                $reasoning .= $piece;
                continue;
            }

            $text .= $piece;
        }

        return ['text' => $text, 'reasoning' => $reasoning];
    }

    private function partText(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (!is_array($value)) {
            return '';
        }

        $out = '';
        foreach ($value as $piece) {
            if (is_string($piece)) {
                $out .= $piece;
                continue;
            }
            if (is_array($piece)) {
                $out .= $this->partText($piece['text'] ?? '');
            }
        }

        return $out;
    }

    private function emitContentParts(mixed $content, callable $callback): void
    {
        $split = $this->splitMessageContent($content);
        if ('' !== $split['reasoning']) {
            $callback([
                'type' => 'reasoning',
                'content' => $split['reasoning'],
            ]);
        }
        if ('' !== $split['text']) {
            $callback($split['text']);
        }
    }

    private static function visionMaxTokens(string $model): int
    {
        return null === MistralReasoning::levels($model) ? self::VISION_MAX_TOKENS : self::VISION_THINKING_MAX_TOKENS;
    }

    private function acceptsReasoningEffort(string $model): bool
    {
        return in_array(strtolower($model), self::REASONING_EFFORT_MODELS, true);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function postChatCompletion(array $body): array
    {
        /** @var array<string, mixed> $data */
        $data = $this->openChatCompletion($body, false)->toArray();

        return $data;
    }

    /**
     * @param array<string, mixed> $frame
     */
    private function streamFailure(array $frame): ProviderException
    {
        $error = is_array($frame['error'] ?? null) ? $frame['error'] : $frame;
        $message = is_string($error['message'] ?? null) ? $error['message'] : 'unknown error';
        $code = $error['code'] ?? null;
        $status = $frame['raw_status_code'] ?? $error['raw_status_code'] ?? 0;

        return (new ProviderFailureFactory())->fromParsed(
            'Mistral streaming error: '.$message,
            self::PROVIDER_NAME,
            'chat_stream',
            is_int($status) ? $status : 0,
            is_string($error['type'] ?? null) ? $error['type'] : null,
            is_string($code) || is_int($code) ? $code : null,
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private function openChatCompletion(array $body, bool $stream): ResponseInterface
    {
        $options = [
            'auth_bearer' => $this->resolveApiKey(),
            'json' => $body,
            'timeout' => self::CHAT_TIMEOUT_SECONDS,
        ];
        if ($stream) {
            $options['buffer'] = false;
            $options['headers'] = ['Accept' => 'text/event-stream'];
        }

        return $this->httpClient->request('POST', self::CHAT_ENDPOINT, $options);
    }

    private function assertHttpOk(ResponseInterface $response, string $context): void
    {
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            $detail = '';
            try {
                $detail = substr($response->getContent(false), 0, 500);
            } catch (\Throwable) {
            }

            throw new ProviderException(sprintf('Mistral %s HTTP %d: %s', $context, $status, $detail), self::PROVIDER_NAME);
        }
    }
}
