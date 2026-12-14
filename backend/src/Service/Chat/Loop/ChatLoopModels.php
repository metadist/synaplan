<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\AI\Exception\ProviderException;
use App\AI\Interface\ChatProviderInterface;
use App\AI\Interface\ToolCallingChatProviderInterface;
use App\AI\Service\ProviderRegistry;
use App\AI\ToolCalling\ToolCallingCapability;
use App\Entity\Model;
use App\Repository\ModelRepository;

/**
 * Which chat models run on the loop, and how each is given the tools.
 *
 * Every chat model whose provider is available runs on the loop. A
 * provider named by {@see ToolCallingCapability::loops()} sends the tools
 * natively with all its models. Every other model needs both halves of
 * the tool gate for that: its row carries `tool_use`, and its provider
 * sends tools and says it honours them for this model. Any other model
 * (Ollama, Triton, Perplexity, a model without the flag) gets the tools
 * as text ({@see \App\AI\Tool\TextToolProtocol}). A provider that is not
 * available, such as one without a key, keeps today's path.
 */
final readonly class ChatLoopModels
{
    private const FEATURE = 'tool_use';

    public function __construct(
        private ToolCallingCapability $capability,
        private ProviderRegistry $registry,
        private ModelRepository $rows,
    ) {
    }

    /** The question at the start of a turn, with the model's own row. */
    public function loops(?Model $model): bool
    {
        if (null === $model) {
            return false;
        }

        return null !== $this->provider((string) $model->getService());
    }

    /**
     * Whether a call carries the tools natively. False means the tools go
     * as text: a run knows its provider and model by name only.
     */
    public function sendsTools(string $provider, ?string $model): bool
    {
        if ($this->capability->loops($provider)) {
            return true;
        }
        if (null === $model || '' === $model) {
            return false;
        }
        $chat = $this->provider($provider);
        if (!$chat instanceof ToolCallingChatProviderInterface || !$chat->supportsToolCalling($model)) {
            return false;
        }
        // A provider vouches for a model it does not list; the stored row decides then.
        $id = $this->rows->findChatIdByProvider($provider, $model);
        $row = null === $id ? null : $this->rows->find($id);

        return !$row instanceof Model || $row->hasFeature(self::FEATURE);
    }

    private function provider(string $name): ?ChatProviderInterface
    {
        try {
            return $this->registry->getChatProvider(strtolower($name));
        } catch (ProviderException) {
            return null;
        }
    }
}
