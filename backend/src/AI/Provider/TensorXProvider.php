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
use App\AI\StructuredOutput\StructuredOutputDialect;

/**
 * TensorX — OpenAI-compatible inference hosted in the EU, at
 * https://api.tensorx.ai/v1.
 *
 * Read live on 2026-12-09 (plan 20261209-model-library, STATUS W2 and TX0):
 *   - `GET /v1/models` answers 401 without a key and lists the models with
 *     one, so it proves the key and names the models.
 *   - Reasoning streams as `delta.reasoning_content`; the OpenAI PHP client
 *     hands it on as `delta.reasoning`.
 *   - The usage chunk carries tokens and no cost: a call costs its tokens
 *     times the row's price.
 *   - `json_schema` works but `strict: true` is accepted and not enforced,
 *     so no model asks for strict.
 *   - 60 requests per minute and 2,000,000 tokens per minute per key.
 *
 * The prices come from TensorX's own list, not from LiteLLM. Only the
 * OpenAI-compatible endpoint is used; the Anthropic-compatible one is not.
 *
 * @see https://docs.tensorx.ai/
 */
#[AsAiProvider]
class TensorXProvider extends AbstractChatCompletionsCloudProvider
{
    private const PROVIDER_NAME = 'tensorx';
    private const BASE_URI = 'https://api.tensorx.ai/v1';
    private const DEFAULT_CHAT_MODEL = 'z-ai/glm-5.3';
    private const DEFAULT_FAST_MODEL = 'z-ai/glm-5.3-flash';

    public static function descriptor(): ProviderDescriptor
    {
        return new ProviderDescriptor(
            name: self::PROVIDER_NAME,
            displayName: 'TensorX',
            // Vision is `z-ai/glm-5.3-flash`; `z-ai/glm-5.3` reads no images.
            capabilities: [ProviderCapability::Chat, ProviderCapability::Vision],
            endpoints: [ProviderEndpoint::chatCompletions(self::BASE_URI.'/chat/completions')],
            key: ProviderKeySpec::platform(
                envVar: 'TENSORX_API_KEY',
                consoleUrl: 'https://app.tensorx.ai',
                validation: ProviderKeyValidation::bearer(self::BASE_URI.'/models'),
                listOrder: 18,
                modelListing: ModelListing::Lists,
                fieldDescription: 'TensorX API key — models hosted in the EU (GLM, DeepSeek, Kimi, MiniMax, Qwen); TensorX says it keeps no prompt data. 60 requests per minute per key. Create it at https://app.tensorx.ai',
                configSection: ProviderKeyPresentation::SECTION_CLOUD,
                configOrder: 14,
            ),
            dialects: new ProviderDialects(
                structuredOutput: StructuredOutputDialect::OPENAI_JSON_SCHEMA,
                // `strict: true` is accepted and not enforced, so no model is listed.
                strictSchemaModels: [],
                // Tool use is the row's `tool_use` feature.
                catalogToolUse: false,
            ),
            // The strong model answers; the fast one reads images and is the
            // routing summary model (SUMMARIZE, RoutingModelsService).
            // Document and conversation summaries follow ANALYZE, then CHAT.
            // Sort, plan, tools and analyze need a schema the model keeps, and
            // TensorX does not enforce `strict`: they stay with the provider
            // that has them until a recorded run says otherwise.
            defaults: new ProviderDefaults(bindings: [
                'CHAT' => self::PROVIDER_NAME.':'.self::DEFAULT_CHAT_MODEL.':chat',
                'SUMMARIZE' => self::PROVIDER_NAME.':'.self::DEFAULT_FAST_MODEL.':chat',
                'PIC2TEXT' => self::PROVIDER_NAME.':'.self::DEFAULT_FAST_MODEL.':pic2text',
            ], preferenceRank: 15),
            pricing: ProviderPricing::none(),
            liveVoiceSessions: null,
            branding: new ProviderBranding(icon: 'mdi:chip', flag: 'circle-flags:eu', helpKey: self::PROVIDER_NAME),
        );
    }

    public function getName(): string
    {
        return self::PROVIDER_NAME;
    }

    public function getDisplayName(): string
    {
        return 'TensorX';
    }

    public function getDescription(): string
    {
        return 'TensorX — OpenAI-compatible models hosted in the EU with zero data retention.';
    }

    public function getCapabilities(): array
    {
        return ['chat', 'vision'];
    }

    public function getDefaultModels(): array
    {
        return [
            'chat' => self::DEFAULT_CHAT_MODEL,
            'vision' => self::DEFAULT_FAST_MODEL,
        ];
    }

    protected function baseUri(): string
    {
        return self::BASE_URI;
    }

    protected function envVarName(): string
    {
        return 'TENSORX_API_KEY';
    }

    protected function envVarHint(): string
    {
        return 'Create an API key at https://app.tensorx.ai, then paste it under Admin → AI infrastructure → Providers & keys.';
    }

    protected function streamedReasoning(array $responseArray): ?string
    {
        $reasoning = $responseArray['choices'][0]['delta']['reasoning'] ?? null;

        return is_string($reasoning) && '' !== $reasoning ? $reasoning : null;
    }
}
