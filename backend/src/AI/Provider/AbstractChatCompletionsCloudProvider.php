<?php

declare(strict_types=1);

namespace App\AI\Provider;

use App\AI\Catalog\DescribesProviderInterface;
use App\AI\Credential\ProviderKeyStore;
use App\AI\Exception\ProviderException;
use App\AI\Exception\ProviderFailureFactory;
use App\AI\Interface\ChatProviderInterface;
use App\AI\Interface\MeteredVisionProviderInterface;
use App\AI\Interface\ToolCallingChatProviderInterface;
use App\AI\Provider\Concerns\ChatCompletionsToolSupport;
use App\AI\Stream\OpenAiChatCompletionsDecoder;
use App\AI\StructuredOutput\StructuredOutputCapability;
use App\AI\StructuredOutput\StructuredOutputSchema;
use App\AI\StructuredOutput\StructuredOutputTranslator;
use App\AI\Vision\ExplainsImageFromMeteredCall;
use App\AI\Vision\VisionReply;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Shared client, chat, stream and vision path for fixed-URL OpenAI-compatible
 * cloud providers (key store + one base URI).
 *
 * TrustedTokens, A2Agent, Meta and Cerebras are the current subclasses. Mistral, Groq and xAI
 * are candidates later — they carry provider-specific extras (audio, media,
 * per-endpoint clients) that this base does not model.
 *
 * Every subclass describes itself ({@see DescribesProviderInterface}) and
 * carries `#[AsAiProvider]`, so the catalog finds it by class alone.
 */
abstract class AbstractChatCompletionsCloudProvider implements ChatProviderInterface, ToolCallingChatProviderInterface, MeteredVisionProviderInterface, DescribesProviderInterface
{
    use ChatCompletionsToolSupport;
    use ExplainsImageFromMeteredCall;

    protected const VISION_MAX_TOKENS = 2048;

    private ?\OpenAI\Client $client = null;

    /** Key the cached client was built with (rebuild on key change). */
    private ?string $clientKey = null;

    /**
     * $apiKey is an explicit override (tests, custom wiring) that wins over
     * the ProviderKeyStore. Production wiring passes only the store, so keys
     * saved in the admin UI (or imported from env) apply without a restart.
     */
    public function __construct(
        protected readonly LoggerInterface $logger,
        private readonly ?string $apiKey = null,
        private readonly string $uploadDir = '/var/www/backend/var/uploads',
        private readonly ?ProviderKeyStore $keyStore = null,
        private readonly StructuredOutputTranslator $structuredOutputTranslator = new StructuredOutputTranslator(new StructuredOutputCapability()),
        private readonly ?HttpClientInterface $httpClient = null,
    ) {
    }

    abstract public function getName(): string;

    abstract public function getDisplayName(): string;

    abstract public function getDescription(): string;

    /**
     * @return list<string>
     */
    abstract public function getCapabilities(): array;

    /**
     * @return array<string, string>
     */
    abstract public function getDefaultModels(): array;

    abstract protected function baseUri(): string;

    abstract protected function envVarName(): string;

    abstract protected function envVarHint(): string;

    protected function resolveApiKey(): ?string
    {
        if (null !== $this->apiKey && '' !== $this->apiKey) {
            return $this->apiKey;
        }

        return $this->keyStore?->getKey($this->getName());
    }

    /**
     * Lazily build the API client with the CURRENT key; rebuilt when the key
     * changes at runtime (admin UI save / env import).
     */
    private function client(): ?\OpenAI\Client
    {
        $key = $this->resolveApiKey();
        if (null === $key || '' === $key) {
            $this->client = null;
            $this->clientKey = null;

            return null;
        }

        if (null === $this->client || $this->clientKey !== $key) {
            if (null === $this->httpClient) {
                throw new \LogicException($this->getName().' requires the shared HTTP client.');
            }
            $this->client = \OpenAI::factory()
                ->withApiKey($key)
                ->withBaseUri($this->baseUri())
                ->withHttpClient(new \Symfony\Component\HttpClient\Psr18Client($this->httpClient))
                ->make();
            $this->clientKey = $key;
        }

        return $this->client;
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
            $this->envVarName() => [
                'required' => true,
                'hint' => $this->envVarHint(),
            ],
        ];
    }

    public function chat(array $messages, array $options = []): array
    {
        $this->assertChat($options);

        try {
            $requestOptions = $this->buildChatOptions($messages, $options, false);
            $response = $this->client()->chat()->create($requestOptions);
            $responseArray = $response->toArray();

            return $this->mergeChatCompletionsToolResult([
                'content' => $response->choices[0]->message->content ?? '',
                'usage' => $this->parseUsage($responseArray['usage'] ?? []),
            ], $responseArray['choices'][0] ?? []);
        } catch (ProviderException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logger->error(sprintf('%s chat error', $this->getDisplayName()), [
                'error' => $e->getMessage(),
                'model' => $options['model'] ?? 'unknown',
            ]);

            throw $this->upstreamFailure($e, 'chat', 'chat error');
        }
    }

    public function chatStream(array $messages, callable $callback, array $options = []): array
    {
        $this->assertChat($options);

        try {
            $requestOptions = $this->buildChatOptions($messages, $options, true);
            $stream = $this->client()->chat()->createStreamed($requestOptions);

            $usage = $this->parseUsage([]);
            $finishReason = null;
            $decoder = new OpenAiChatCompletionsDecoder(false);

            foreach ($stream as $response) {
                $responseArray = $response->toArray();
                $decoder->accept($responseArray);
                if ([] !== $decoder->usage()) {
                    $usage = $this->parseUsage($decoder->usage());
                }
                if (null !== $decoder->finishReason()) {
                    $finishReason = $decoder->finishReason();
                }

                $reasoning = $this->streamedReasoning($responseArray);
                if (null !== $reasoning) {
                    $callback([
                        'type' => 'reasoning',
                        'content' => $reasoning,
                    ]);
                }

                // OpenRouter sends `content: ""` beside every reasoning delta.
                // Passed on, each one would end the reasoning block, and the
                // answer would carry one block per reasoning token.
                $content = $response->choices[0]->delta->content ?? null;
                if (null !== $content && '' !== $content) {
                    $callback($content);
                }

                $this->emitChatCompletionsToolDeltas($responseArray['choices'][0] ?? [], $callback);
            }

            $callback(['type' => 'finish', 'finish_reason' => $finishReason ?? 'stop']);

            return ['usage' => $usage];
        } catch (ProviderException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logger->error(sprintf('%s streaming error', $this->getDisplayName()), [
                'error' => $e->getMessage(),
                'model' => $options['model'] ?? 'unknown',
            ]);

            throw $this->upstreamFailure($e, 'chat_stream', 'streaming error');
        }
    }

    public function explainImageMetered(string $imageUrl, string $prompt = '', array $options = []): VisionReply
    {
        $this->assertApiKey();

        $model = $options['model'] ?? $this->defaultVisionModel();
        $prompt = '' !== $prompt ? $prompt : 'Please describe this image in detail.';

        try {
            $response = $this->client()->chat()->create(array_merge([
                'model' => $model,
                'messages' => [[
                    'role' => 'user',
                    'content' => [
                        ['type' => 'text', 'text' => $prompt],
                        ['type' => 'image_url', 'image_url' => ['url' => $this->imageToDataUrl($imageUrl)]],
                    ],
                ]],
                'max_tokens' => $options['max_tokens'] ?? self::VISION_MAX_TOKENS,
            ], $this->visionRequestOptions((string) $model)));

            return VisionReply::fromChatCompletion($response->choices[0]->message->content ?? '', $response->usage?->toArray());
        } catch (ProviderException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw $this->upstreamFailure($e, 'vision', 'vision error');
        }
    }

    public function extractTextFromImage(string $imageUrl): string
    {
        return $this->explainImage(
            $imageUrl,
            'Extract all text from this image. Provide only the extracted text without any commentary.',
        );
    }

    public function compareImages(string $imageUrl1, string $imageUrl2): array
    {
        $this->assertApiKey();

        try {
            $response = $this->client()->chat()->create(array_merge([
                'model' => $this->defaultVisionModel(),
                'messages' => [[
                    'role' => 'user',
                    'content' => [
                        ['type' => 'text', 'text' => 'Compare these two images and describe the differences and similarities.'],
                        ['type' => 'image_url', 'image_url' => ['url' => $this->imageToDataUrl($imageUrl1)]],
                        ['type' => 'image_url', 'image_url' => ['url' => $this->imageToDataUrl($imageUrl2)]],
                    ],
                ]],
                'max_tokens' => self::VISION_MAX_TOKENS,
            ], $this->visionRequestOptions($this->defaultVisionModel())));

            return [
                'comparison' => $response->choices[0]->message->content ?? '',
                'image1' => basename($imageUrl1),
                'image2' => basename($imageUrl2),
            ];
        } catch (ProviderException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw $this->upstreamFailure($e, 'image_comparison', 'image comparison error');
        }
    }

    /**
     * Wraps an SDK failure with the upstream HTTP status, so a rejected key
     * counts as a credential failure and not against the model.
     */
    private function upstreamFailure(\Throwable $e, string $stage, string $label): ProviderException
    {
        return (new ProviderFailureFactory())->fromThrowable($e, $this->getName(), $stage, sprintf('%s %s', $this->getDisplayName(), $label));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function assertChat(array $options): void
    {
        if (!isset($options['model'])) {
            throw new ProviderException('Model must be specified in options', $this->getName());
        }

        $this->assertApiKey();
    }

    protected function assertApiKey(): void
    {
        if (null === $this->client()) {
            throw ProviderException::missingApiKey($this->getName(), $this->envVarName());
        }
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed>       $options
     *
     * @return array<string, mixed>
     */
    protected function buildChatOptions(array $messages, array $options, bool $stream): array
    {
        $request = [
            'model' => $options['model'],
            'messages' => $messages,
            'max_tokens' => $options['max_tokens'] ?? ChatProviderInterface::DEFAULT_MAX_COMPLETION_TOKENS,
        ];

        if (isset($options['temperature'])) {
            $request['temperature'] = $options['temperature'];
        }
        $request += ChatSamplingFields::chatCompletions($options, $this->chatSamplingFields());

        if ($stream) {
            $request['stream'] = true;
            $request['stream_options'] = ['include_usage' => true];
        }

        $schema = $options['structured_output'] ?? null;
        if ($schema instanceof StructuredOutputSchema) {
            $request = array_merge($request, $this->structuredOutputTranslator->translate($this->getName(), is_string($options['model'] ?? null) ? $options['model'] : null, $stream, $schema));
        }

        return $this->applyChatCompletionsToolOptions($request, $options);
    }

    /**
     * The optional sampling fields this upstream documents
     * ({@see ChatSamplingFields}). Narrow it where an upstream rejects one.
     *
     * @return list<string>
     */
    protected function chatSamplingFields(): array
    {
        return ChatSamplingFields::CHAT_COMPLETIONS;
    }

    /**
     * Extra top-level fields for vision requests. Reasoning tokens count
     * against the vision output cap, so a model that thinks by default can
     * truncate its own description unless the subclass turns thinking down.
     *
     * @return array<string, mixed>
     */
    protected function visionRequestOptions(string $model): array
    {
        return [];
    }

    /**
     * Reasoning text carried by one streamed chunk, or null when it has none.
     *
     * Providers disagree on the field name (`reasoning` vs `reasoning_content`)
     * and the SDK delta object drops unknown fields, so the raw chunk is read.
     * The base streams no reasoning; a subclass whose upstream does overrides this.
     *
     * @param array<string, mixed> $responseArray
     */
    protected function streamedReasoning(array $responseArray): ?string
    {
        return null;
    }

    /**
     * @param array<string, mixed> $usage
     *
     * @return array{prompt_tokens: int, completion_tokens: int, total_tokens: int, cached_tokens: int, cache_creation_tokens: int}
     */
    private function parseUsage(array $usage): array
    {
        $details = is_array($usage['prompt_tokens_details'] ?? null) ? $usage['prompt_tokens_details'] : [];

        return [
            'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
            'total_tokens' => (int) ($usage['total_tokens'] ?? 0),
            'cached_tokens' => (int) ($details['cached_tokens'] ?? 0),
            'cache_creation_tokens' => 0,
        ];
    }

    /**
     * Last chance to adapt an image URL (data URL or public link) to what the
     * upstream accepts. Throw a ProviderException for input it cannot take.
     */
    protected function prepareImageUrl(string $imageUrl): string
    {
        return $imageUrl;
    }

    protected function imageToDataUrl(string $imageUrl): string
    {
        return $this->prepareImageUrl($this->resolveImageUrl($imageUrl));
    }

    private function resolveImageUrl(string $imageUrl): string
    {
        if (str_starts_with($imageUrl, 'data:')) {
            return $imageUrl;
        }

        if (str_starts_with($imageUrl, 'http://') || str_starts_with($imageUrl, 'https://')) {
            return $imageUrl;
        }

        $fullPath = str_starts_with($imageUrl, '/')
            ? $imageUrl
            : $this->uploadDir.'/'.ltrim($imageUrl, '/');

        if (!is_file($fullPath)) {
            throw new ProviderException("Image file not found: {$fullPath}", $this->getName());
        }

        $imageData = file_get_contents($fullPath);
        if (false === $imageData) {
            throw new ProviderException("Failed to read image file: {$fullPath}", $this->getName());
        }

        $mimeType = mime_content_type($fullPath) ?: 'application/octet-stream';

        return 'data:'.$mimeType.';base64,'.base64_encode($imageData);
    }

    private function defaultVisionModel(): string
    {
        return $this->getDefaultModels()['vision'] ?? '';
    }
}
