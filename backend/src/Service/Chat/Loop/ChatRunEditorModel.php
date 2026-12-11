<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Service\ModelConfigService;

/**
 * The model that changes a document for a run. The document tools need
 * native tool calling over several rounds, so a chat model without it
 * does not do the change itself: the model set for tools does, then the
 * default chat model. The chat model still writes the answer.
 */
final readonly class ChatRunEditorModel
{
    public function __construct(
        private ChatLoopModels $models,
        private ModelConfigService $config,
    ) {
    }

    /**
     * @return array{provider: string, model: string}|null null when no model here can change a document
     */
    public function pick(ChatRunState $state): ?array
    {
        $candidates = [['provider' => $state->provider, 'model' => $state->model]];
        $candidates[] = $this->config->getToolsModelConfig($state->userId);
        $chat = $this->config->getDefaultModel('CHAT', $state->userId);
        if (null !== $chat) {
            $candidates[] = ['provider' => $this->config->getProviderForModel($chat), 'model' => $this->config->getModelName($chat)];
        }
        foreach ($candidates as $candidate) {
            $provider = $candidate['provider'];
            $model = $candidate['model'];
            if (\is_string($provider) && '' !== $provider && \is_string($model) && '' !== $model && $this->models->sendsTools($provider, $model)) {
                return ['provider' => $provider, 'model' => $model];
            }
        }

        return null;
    }
}
