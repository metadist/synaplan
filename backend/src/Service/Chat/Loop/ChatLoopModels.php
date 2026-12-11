<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\AI\Exception\ProviderException;
use App\AI\Interface\ToolCallingChatProviderInterface;
use App\AI\Service\ProviderRegistry;
use App\AI\ToolCalling\ToolCallingCapability;
use App\Entity\Model;

/**
 * Which chat models run on the loop: every model that calls tools.
 *
 * A provider named by {@see ToolCallingCapability::loops()} runs with all
 * its models, as before. Every other model needs both halves of the tool
 * gate: its row carries `tool_use`, and its provider sends tools and says
 * it honours them for this model. A provider without a key, without tools
 * (Ollama, Triton, Perplexity) or a model without the flag keeps today's
 * path.
 */
final readonly class ChatLoopModels
{
    private const FEATURE = 'tool_use';

    public function __construct(
        private ToolCallingCapability $capability,
        private ProviderRegistry $registry,
    ) {
    }

    /** The question at the start of a turn, with the model's own row. */
    public function loops(?Model $model): bool
    {
        if (null === $model) {
            return false;
        }
        $provider = strtolower((string) $model->getService());
        if ($this->capability->loops($provider)) {
            return true;
        }

        return $model->hasFeature(self::FEATURE) && $this->sendsTools($provider, (string) $model->getProviderId());
    }

    /**
     * Whether a call of a run that already started carries tools: the turn
     * passed {@see self::loops()}, a run knows its provider and model by name.
     */
    public function sendsTools(string $provider, ?string $model): bool
    {
        if ($this->capability->loops($provider)) {
            return true;
        }
        if (null === $model || '' === $model) {
            return false;
        }
        try {
            $chat = $this->registry->getChatProvider(strtolower($provider));
        } catch (ProviderException) {
            return false;
        }

        return $chat instanceof ToolCallingChatProviderInterface && $chat->supportsToolCalling($model);
    }
}
