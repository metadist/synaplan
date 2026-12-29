<?php

declare(strict_types=1);

namespace App\AI\Provider;

use App\AI\Catalog\Attribute\AsAiProvider;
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
use App\AI\Credential\ProviderKeyStore;
use App\AI\Provider\OpenRouter\ChargedCostTap;
use App\AI\StructuredOutput\StructuredOutputCapability;
use App\AI\StructuredOutput\StructuredOutputDialect;
use App\AI\StructuredOutput\StructuredOutputTranslator;
use App\AI\Vision\VisionReply;
use App\Model\ProviderReportedCost;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * OpenRouter — one OpenAI-compatible key in front of many labs and hosts, at
 * https://openrouter.ai/api/v1.
 *
 * Synaplan chooses the task and the model; OpenRouter chooses the host for
 * that model. Every request therefore carries a routing policy
 * ({@see routingPolicy()}): only hosts OpenRouter lists as keeping no prompt
 * data, no host that trains on it, and none above the price cap. `zdr`
 * follows the account's Safety Retention choice: a self-serve account also
 * allows hosts that keep prompts for abuse checks until its privacy settings
 * say "ZDR only". No request field excludes them. Nothing else is sent: no
 * `HTTP-Referer` or `X-OpenRouter-Title` (they feed OpenRouter's public
 * rankings), no `user`, no plugin, no `sort`.
 *
 * Read live on 2026-12-09 (plan 20261209-model-library, STATUS W1 and OR0):
 *   - `GET /api/v1/models` answers without a key, so the key is checked
 *     with `GET /api/v1/key` (401 for a wrong key).
 *   - The OpenAI PHP client sends the `provider` object; a `max_price` below
 *     every host is refused with "No endpoints found that satisfy the max
 *     price for this request".
 *   - `usage.cost` is the charged amount in US dollars and equals
 *     `GET /api/v1/generation`'s `total_cost`. The client drops it from
 *     `toArray()`, so {@see ChargedCostTap} reads it off the wire and every
 *     answer's usage carries it as `provider_cost`. The usage row is billed
 *     at that amount; the catalog price is the estimate when it is missing.
 *   - Reasoning streams as `delta.reasoning`; a stream ends with a second
 *     chunk that repeats `finish_reason` and carries the usage.
 *
 * Host, region and price can differ per request, so no row is labelled with
 * a jurisdiction. LiteLLM prices the upstream lab, not the host that
 * answered, so it does not price these rows.
 *
 * @see https://openrouter.ai/docs/guides/routing/provider-selection
 * @see https://openrouter.ai/docs/guides/features/zdr
 */
#[AsAiProvider]
class OpenRouterProvider extends AbstractChatCompletionsCloudProvider
{
    private const PROVIDER_NAME = 'openrouter';
    private const BASE_URI = 'https://openrouter.ai/api/v1';
    private const DEFAULT_CHAT_MODEL = 'z-ai/glm-5.4';
    private const DEFAULT_FAST_MODEL = 'deepseek/deepseek-v4.1-flash';

    /**
     * USD per million tokens: no host above it answers. The workspace's price
     * limit replaces it once administrators can set one.
     */
    public const MAX_PRICE_PROMPT = 5.0;
    public const MAX_PRICE_COMPLETION = 15.0;

    /**
     * What OpenRouter charged for the call that just ended, in US dollars.
     * Every answer's usage carries it as `provider_cost`. The key is always
     * set: null says OpenRouter named no amount, so the usage row is billed
     * at the catalog price and says so.
     */
    private readonly ?ChargedCostTap $chargedCost;

    public function __construct(
        LoggerInterface $logger,
        ?string $apiKey = null,
        string $uploadDir = '/var/www/backend/var/uploads',
        ?ProviderKeyStore $keyStore = null,
        StructuredOutputTranslator $structuredOutputTranslator = new StructuredOutputTranslator(new StructuredOutputCapability()),
        ?HttpClientInterface $httpClient = null,
    ) {
        $this->chargedCost = null === $httpClient ? null : new ChargedCostTap($httpClient);

        parent::__construct($logger, $apiKey, $uploadDir, $keyStore, $structuredOutputTranslator, $this->chargedCost);
    }

    public static function descriptor(): ProviderDescriptor
    {
        return new ProviderDescriptor(
            name: self::PROVIDER_NAME,
            displayName: 'OpenRouter',
            capabilities: [ProviderCapability::Chat, ProviderCapability::Vision],
            endpoints: [ProviderEndpoint::chatCompletions(self::BASE_URI.'/chat/completions')],
            key: ProviderKeySpec::platform(
                envVar: 'OPENROUTER_API_KEY',
                consoleUrl: 'https://openrouter.ai/settings/keys',
                validation: ProviderKeyValidation::bearer(self::BASE_URI.'/key'),
                listOrder: 19,
                // `/key` proves the key and lists no model. What is served
                // comes from the public list (OpenRouterServedModels).
                modelListing: ModelListing::CredentialsOnly,
                fieldDescription: 'OpenRouter API key — one key for models of many labs; OpenRouter picks the host per request among those it lists as keeping no prompt data. Set "ZDR only" in the account\'s privacy settings to also exclude hosts that keep prompts for abuse checks. Hosts may be outside the EU. Create it at https://openrouter.ai/settings/keys',
                configSection: ProviderKeyPresentation::SECTION_CLOUD,
                configOrder: 15,
            ),
            dialects: new ProviderDialects(
                structuredOutput: StructuredOutputDialect::OPENAI_JSON_SCHEMA,
                // Models differ, so tool use is the row's `tool_use` feature.
                catalogToolUse: false,
            ),
            // The strong model answers and reads images; the fast one is the
            // routing summary model (SUMMARIZE, RoutingModelsService). Sort,
            // plan, tools and analyze stay with the provider that has them
            // until a recorded schema run on OpenRouter's hosts passes. Ranked
            // last: a provider with a fixed host is preferred.
            defaults: new ProviderDefaults(bindings: [
                'CHAT' => self::PROVIDER_NAME.':'.self::DEFAULT_CHAT_MODEL.':chat',
                'SUMMARIZE' => self::PROVIDER_NAME.':'.self::DEFAULT_FAST_MODEL.':chat',
                'PIC2TEXT' => self::PROVIDER_NAME.':'.self::DEFAULT_CHAT_MODEL.':pic2text',
            ], preferenceRank: 16),
            pricing: ProviderPricing::none(),
            liveVoiceSessions: null,
            // The host varies per request: the world flag, as for Hugging Face.
            branding: new ProviderBranding(icon: 'simple-icons:openrouter', helpKey: self::PROVIDER_NAME),
        );
    }

    /**
     * OpenRouter's `provider` object on every request: hosts with zero data
     * retention only, no host that may train on the data, and a price cap
     * in USD per million tokens. Hosts with Safety Retention count as zero
     * retention unless the account says "ZDR only".
     *
     * @return array{zdr: true, data_collection: 'deny', max_price: array{prompt: float, completion: float}}
     */
    public static function routingPolicy(): array
    {
        return [
            'zdr' => true,
            'data_collection' => 'deny',
            'max_price' => [
                'prompt' => self::MAX_PRICE_PROMPT,
                'completion' => self::MAX_PRICE_COMPLETION,
            ],
        ];
    }

    public function getName(): string
    {
        return self::PROVIDER_NAME;
    }

    public function getDisplayName(): string
    {
        return 'OpenRouter';
    }

    public function getDescription(): string
    {
        return 'OpenRouter — one key for models of many labs; OpenRouter picks a host it lists as keeping no prompt data.';
    }

    public function getCapabilities(): array
    {
        return ['chat', 'vision'];
    }

    public function getDefaultModels(): array
    {
        return ['chat' => self::DEFAULT_CHAT_MODEL, 'vision' => self::DEFAULT_CHAT_MODEL];
    }

    /**
     * @return array{content: string, usage: array{prompt_tokens: int, completion_tokens: int, total_tokens: int, cached_tokens: int, cache_creation_tokens: int, provider_cost: float|null}, response_id?: ?string, tool_calls?: list<array<string, mixed>>, finish_reason?: string}
     */
    public function chat(array $messages, array $options = []): array
    {
        $this->chargedCost?->take();
        $result = parent::chat($messages, $options);
        $result['usage'][ProviderReportedCost::USAGE_KEY] = $this->chargedCost?->take();

        return $result;
    }

    /**
     * @return array{usage: array{prompt_tokens: int, completion_tokens: int, total_tokens: int, cached_tokens: int, cache_creation_tokens: int, provider_cost: float|null}, response_id?: ?string, tool_calls?: list<array<string, mixed>>, finish_reason?: string}
     */
    public function chatStream(array $messages, callable $callback, array $options = []): array
    {
        $this->chargedCost?->take();
        $result = parent::chatStream($messages, $callback, $options);
        $result['usage'][ProviderReportedCost::USAGE_KEY] = $this->chargedCost?->take();

        return $result;
    }

    public function explainImageMetered(string $imageUrl, string $prompt = '', array $options = []): VisionReply
    {
        $this->chargedCost?->take();
        $reply = parent::explainImageMetered($imageUrl, $prompt, $options);

        return new VisionReply($reply->content, [...$reply->usage, ProviderReportedCost::USAGE_KEY => $this->chargedCost?->take()]);
    }

    protected function baseUri(): string
    {
        return self::BASE_URI;
    }

    protected function envVarName(): string
    {
        return 'OPENROUTER_API_KEY';
    }

    protected function envVarHint(): string
    {
        return 'Create an API key at https://openrouter.ai/settings/keys, then paste it under Admin → AI infrastructure → Providers & keys.';
    }

    protected function buildChatOptions(array $messages, array $options, bool $stream): array
    {
        $request = parent::buildChatOptions($messages, $options, $stream);
        $request['provider'] = self::routingPolicy();

        return $request;
    }

    protected function visionRequestOptions(string $model): array
    {
        return ['provider' => self::routingPolicy()];
    }

    protected function streamedReasoning(array $responseArray): ?string
    {
        $reasoning = $responseArray['choices'][0]['delta']['reasoning'] ?? null;

        return is_string($reasoning) && '' !== $reasoning ? $reasoning : null;
    }
}
