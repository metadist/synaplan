<?php

declare(strict_types=1);

namespace App\AI\Provider;

use App\AI\Catalog\Attribute\AsAiProvider;
use App\AI\Catalog\InlineImageRule;
use App\AI\Catalog\ModelListing;
use App\AI\Catalog\ProviderBranding;
use App\AI\Catalog\ProviderCapability;
use App\AI\Catalog\ProviderDefaults;
use App\AI\Catalog\ProviderDescriptor;
use App\AI\Catalog\ProviderDialects;
use App\AI\Catalog\ProviderEndpoint;
use App\AI\Catalog\ProviderKeyPresentation;
use App\AI\Catalog\ProviderKeySpec;
use App\AI\Catalog\ProviderKeyValidation;
use App\AI\Catalog\ProviderPricing;
use App\AI\Catalog\ReasoningLadder;
use App\AI\Credential\ProviderKeyStore;
use App\AI\Exception\ProviderException;
use App\AI\Interface\EmbeddingProviderInterface;
use App\AI\Provider\Hetzner\HetznerEmbeddings;
use App\AI\Provider\Hetzner\HetznerFailure;
use App\AI\Provider\Hetzner\HetznerImages;
use App\AI\Provider\Hetzner\HetznerReasoning;
use App\AI\StructuredOutput\StructuredOutputCapability;
use App\AI\StructuredOutput\StructuredOutputDialect;
use App\AI\StructuredOutput\StructuredOutputTranslator;
use App\AI\Vision\VisionReply;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Hetzner Inference API — open-weight models hosted by Hetzner in Germany
 * and Finland, at https://inference.hetzner.com/v1.
 *
 * Hetzner keeps no prompts or answers and trains on none. Only the
 * OpenAI-compatible endpoints are used (chat completions, embeddings); the
 * Anthropic-compatible `/v1/messages` is not.
 *
 * What differs from OpenAI, and where it is handled:
 *   - Reasoning streams as `delta.reasoning` ({@see self::streamedReasoning()}).
 *   - GLM answers an unknown reasoning level with its most expensive one, and
 *     Qwen answers it with HTTP 400, so every request sends a level the model
 *     lists ({@see HetznerReasoning}).
 *   - Images must be inline base64; a link is refused ({@see HetznerImages}).
 *   - 429 means either "rate limit" (retry later) or "the token's monthly
 *     spending cap is reached" (no retry helps), and an unknown or retired
 *     model answers 401 like a bad key ({@see HetznerFailure}).
 *   - 100 requests per minute per model and token, 300 s per request,
 *     65,536 output tokens, 32 MiB per request.
 *
 * @see https://docs.hetzner.com/ai/inference-api/
 */
#[AsAiProvider]
class HetznerProvider extends AbstractChatCompletionsCloudProvider implements EmbeddingProviderInterface
{
    public const PROVIDER_NAME = 'hetzner';
    public const BASE_URI = 'https://inference.hetzner.com/v1';
    private const ENV_VAR = 'HETZNER_API_KEY';
    private const DEFAULT_CHAT_MODEL = 'zai-org/GLM-5.3';
    private const DEFAULT_FAST_MODEL = 'zai-org/GLM-5.3-Flash';
    private const DEFAULT_EMBEDDING_MODEL = 'BAAI/bge-m3';

    private readonly HetznerEmbeddings $embeddings;

    public function __construct(
        LoggerInterface $logger,
        ?string $apiKey = null,
        string $uploadDir = '/var/www/backend/var/uploads',
        ?ProviderKeyStore $keyStore = null,
        StructuredOutputTranslator $structuredOutputTranslator = new StructuredOutputTranslator(new StructuredOutputCapability()),
        private readonly ?HttpClientInterface $http = null,
    ) {
        parent::__construct($logger, $apiKey, $uploadDir, $keyStore, $structuredOutputTranslator, $http);
        $this->embeddings = new HetznerEmbeddings(self::BASE_URI.'/embeddings', $http);
    }

    public static function descriptor(): ProviderDescriptor
    {
        return new ProviderDescriptor(
            name: self::PROVIDER_NAME,
            displayName: 'Hetzner',
            // Vision is GLM 5.3 Flash and Qwen4 35B; GLM 5.3 and Bienenelfe read no images.
            capabilities: [ProviderCapability::Chat, ProviderCapability::Vision, ProviderCapability::Embedding],
            endpoints: [
                ProviderEndpoint::chatCompletions(self::BASE_URI.'/chat/completions'),
                ProviderEndpoint::api(self::BASE_URI.'/embeddings'),
            ],
            key: ProviderKeySpec::platform(
                envVar: self::ENV_VAR,
                consoleUrl: 'https://console.hetzner.com',
                validation: ProviderKeyValidation::bearer(self::BASE_URI.'/models'),
                listOrder: 20,
                modelListing: ModelListing::Lists,
                fieldDescription: 'Hetzner Inference token (starts with hit_) — open models hosted by Hetzner in Germany and Finland; Hetzner keeps no prompts. Create it in the Hetzner Console under your project → Inference. 100 requests per minute per model; each token has a monthly spending cap (default €10).',
                configSection: ProviderKeyPresentation::SECTION_CLOUD,
                configOrder: 16,
            ),
            dialects: new ProviderDialects(
                structuredOutput: StructuredOutputDialect::OPENAI_JSON_SCHEMA,
                // Hetzner decodes against the schema with or without `strict`
                // (read live on 2026-12-16). GLM 5.3 once filled its whole
                // output with whitespace inside the object, so it is not listed.
                strictSchemaModels: ['zai-org/glm-5.3-flash', 'aleph-alpha/bienenelfe-1', 'qwen/qwen4-35b-a3b'],
                // Tool use is the row's `tool_use` feature.
                catalogToolUse: false,
                reasoning: ReasoningLadder::prefixes(HetznerReasoning::LEVELS),
                // The public API refuses an image link before the call.
                inlineImages: InlineImageRule::DataUrlsOnly,
            ),
            // The strong model answers; the fast one reads images and writes
            // the routing summaries. Sort, plan, tools and analyze need a
            // schema the model keeps: they stay with the provider that has
            // one until a recorded run says otherwise. Ranked last, so the
            // first-run pick of every existing install stays as it is.
            defaults: new ProviderDefaults(bindings: [
                'CHAT' => self::PROVIDER_NAME.':'.self::DEFAULT_CHAT_MODEL.':chat',
                'SUMMARIZE' => self::PROVIDER_NAME.':'.self::DEFAULT_FAST_MODEL.':chat',
                'PIC2TEXT' => self::PROVIDER_NAME.':'.self::DEFAULT_FAST_MODEL.':pic2text',
            ], preferenceRank: 17),
            pricing: ProviderPricing::none(),
            liveVoiceSessions: null,
            branding: new ProviderBranding(icon: 'simple-icons:hetzner', flag: 'circle-flags:eu', helpKey: self::PROVIDER_NAME),
        );
    }

    public function getName(): string
    {
        return self::PROVIDER_NAME;
    }

    public function getDisplayName(): string
    {
        return 'Hetzner';
    }

    public function getDescription(): string
    {
        return 'Hetzner Inference API — open models hosted in Germany and Finland, no prompts kept.';
    }

    public function getCapabilities(): array
    {
        return ['chat', 'vision', 'embedding'];
    }

    public function getDefaultModels(): array
    {
        return [
            'chat' => self::DEFAULT_CHAT_MODEL,
            'vision' => self::DEFAULT_FAST_MODEL,
            'embedding' => self::DEFAULT_EMBEDDING_MODEL,
        ];
    }

    public function chat(array $messages, array $options = []): array
    {
        try {
            return parent::chat($messages, $options);
        } catch (ProviderException $e) {
            throw HetznerFailure::translate($e, $this->modelOf($options));
        }
    }

    /**
     * A refused stream (bad token, unknown model) is a plain-text 401 that the
     * SDK reads as a stream without events, which would end as an empty
     * answer. The finish event is held until something arrived; a stream
     * that carried nothing at all, not even prompt tokens, is a refusal and
     * is named ({@see HetznerFailure::silentStream()}).
     */
    public function chatStream(array $messages, callable $callback, array $options = []): array
    {
        $heard = false;
        $heldFinish = null;
        $relay = static function (mixed $event) use ($callback, &$heard, &$heldFinish): void {
            if (!$heard && is_array($event) && 'finish' === ($event['type'] ?? null)) {
                $heldFinish = $event;

                return;
            }
            $heard = true;
            $callback($event);
        };

        try {
            $result = parent::chatStream($messages, $relay, $options);
        } catch (ProviderException $e) {
            throw HetznerFailure::translate($e, $this->modelOf($options));
        }

        if (!$heard && 0 === $result['usage']['prompt_tokens']) {
            throw HetznerFailure::silentStream($this->http, self::BASE_URI.'/models', (string) $this->resolveApiKey(), $this->modelOf($options));
        }
        if (null !== $heldFinish) {
            $callback($heldFinish);
        }

        return $result;
    }

    /**
     * Image reading is a default binding (PIC2TEXT), so its failures get the
     * same Hetzner reading as chat: a spending cap is not a rate limit.
     */
    public function explainImageMetered(string $imageUrl, string $prompt = '', array $options = []): VisionReply
    {
        try {
            return parent::explainImageMetered($imageUrl, $prompt, $options);
        } catch (ProviderException $e) {
            $model = $this->modelOf($options);

            throw HetznerFailure::translate($e, '' !== $model ? $model : self::DEFAULT_FAST_MODEL);
        }
    }

    public function compareImages(string $imageUrl1, string $imageUrl2): array
    {
        try {
            return parent::compareImages($imageUrl1, $imageUrl2);
        } catch (ProviderException $e) {
            throw HetznerFailure::translate($e, self::DEFAULT_FAST_MODEL);
        }
    }

    public function embed(string $text, array $options = []): array
    {
        $batch = $this->embedBatch([$text], $options);

        return [
            'embedding' => $batch['embeddings'][0] ?? [],
            'usage' => $batch['usage'],
        ];
    }

    public function embedBatch(array $texts, array $options = []): array
    {
        $key = $this->resolveApiKey();
        if (null === $key || '' === $key) {
            throw ProviderException::missingApiKey(self::PROVIDER_NAME, self::ENV_VAR);
        }
        $model = $options['model'] ?? null;

        return $this->embeddings->embed(
            $key,
            is_string($model) && '' !== $model ? $model : self::DEFAULT_EMBEDDING_MODEL,
            $texts,
        );
    }

    public function getDimensions(string $model): int
    {
        return HetznerEmbeddings::DIMENSIONS;
    }

    protected function baseUri(): string
    {
        return self::BASE_URI;
    }

    protected function envVarName(): string
    {
        return self::ENV_VAR;
    }

    protected function envVarHint(): string
    {
        return 'Create an Inference token in the Hetzner Console (your project → Inference), then paste it under Admin → AI infrastructure → Providers & keys.';
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed>       $options
     *
     * @return array<string, mixed>
     */
    protected function buildChatOptions(array $messages, array $options, bool $stream): array
    {
        $request = parent::buildChatOptions($messages, $options, $stream);
        $request['messages'] = HetznerImages::inlineOnly($request['messages']);

        $effort = HetznerReasoning::effortFor($this->modelOf($options), $options);
        if (null !== $effort) {
            $request['reasoning_effort'] = $effort;
        }

        return $request;
    }

    /**
     * Describing an image needs no thinking; the lowest level keeps the
     * vision output cap for the description.
     */
    protected function visionRequestOptions(string $model): array
    {
        $lowest = HetznerReasoning::lowest($model);

        return null !== $lowest ? ['reasoning_effort' => $lowest] : [];
    }

    protected function prepareImageUrl(string $imageUrl): string
    {
        return HetznerImages::inlineUrl($imageUrl);
    }

    protected function streamedReasoning(array $responseArray): ?string
    {
        $reasoning = $responseArray['choices'][0]['delta']['reasoning'] ?? null;

        return is_string($reasoning) && '' !== $reasoning ? $reasoning : null;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function modelOf(array $options): string
    {
        $model = $options['model'] ?? '';

        return is_string($model) ? $model : '';
    }
}
