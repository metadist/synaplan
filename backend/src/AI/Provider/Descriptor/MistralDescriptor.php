<?php

declare(strict_types=1);

namespace App\AI\Provider\Descriptor;

use App\AI\Catalog\Attribute\AsAiProvider;
use App\AI\Catalog\DescribesProviderInterface;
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
use App\AI\Provider\Mistral\MistralReasoning;
use App\AI\Provider\MistralProvider;
use App\AI\StructuredOutput\StructuredOutputDialect;

/**
 * The descriptor of {@see MistralProvider}, kept beside the adapter because
 * the adapter is frozen in the size ledger (`03_contracts.md` §2.3.3).
 */
#[AsAiProvider(adapter: MistralProvider::class)]
final class MistralDescriptor implements DescribesProviderInterface
{
    private const BASE_URL = 'https://api.mistral.ai/v1';

    public static function descriptor(): ProviderDescriptor
    {
        return new ProviderDescriptor(
            name: 'mistral',
            displayName: 'Mistral AI',
            capabilities: [ProviderCapability::Chat, ProviderCapability::Vision, ProviderCapability::SpeechToText, ProviderCapability::TextToSpeech],
            endpoints: [ProviderEndpoint::chatCompletions(MistralProvider::CHAT_ENDPOINT)],
            key: ProviderKeySpec::platform(
                envVar: 'MISTRAL_API_KEY',
                consoleUrl: 'https://console.mistral.ai/api-keys',
                validation: ProviderKeyValidation::bearer(self::BASE_URL.'/models'),
                listOrder: 5,
                modelListing: ModelListing::Lists,
                freeTier: true,
                displayName: 'Mistral',
                fieldDescription: 'Mistral API key — chat, vision and the Voxtral audio pair',
                configSection: ProviderKeyPresentation::SECTION_CLOUD,
                configOrder: 5,
            ),
            dialects: new ProviderDialects(
                structuredOutput: StructuredOutputDialect::OPENAI_JSON_SCHEMA,
                catalogToolUse: true,
                // Mistral 5 Flash and Nano take low|high|max, Large 4 low|medium|high.
                reasoning: ReasoningLadder::prefixes(MistralReasoning::LEVELS),
            ),
            defaults: new ProviderDefaults(bindings: [
                // Large 4 and Voxtral Mini Transcribe 3 are the alternatives
                // Mistral names for the deprecated Medium 3.5 and Voxtral Mini
                // Transcribe 2 (https://docs.mistral.ai/models).
                'CHAT' => 'mistral:mistral-large-4:chat',
                'TOOLS' => 'mistral:mistral-large-4:chat',
                'ANALYZE' => 'mistral:mistral-large-4:chat',
                'SORT' => 'mistral:mistral-large-4:chat',
                'PLAN' => 'mistral:mistral-large-4:chat',
                'SUMMARIZE' => 'mistral:mistral-large-4:chat',
                'PIC2TEXT' => 'mistral:mistral-large-4:pic2text',
                'SOUND2TEXT' => 'mistral:voxtral-mini-transcribe-3-0:sound2text',
            ], preferenceRank: 4),
            pricing: ProviderPricing::byServiceName(),
            liveVoiceSessions: null,
            branding: new ProviderBranding(icon: 'simple-icons:mistral', iconComponent: 'MistralIcon', flag: 'circle-flags:fr', helpKey: 'mistral'),
        );
    }
}
