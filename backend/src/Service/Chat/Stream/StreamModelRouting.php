<?php

declare(strict_types=1);

namespace App\Service\Chat\Stream;

use App\Entity\Message;
use App\Entity\User;
use App\Service\ModelConfigService;
use App\Service\Prompt\PromptService;
use Psr\Log\LoggerInterface;

/**
 * Which chat model a streamed turn expects, and whether it can stream.
 *
 * The decision is made before classification, so it predicts the pick of
 * {@see \App\Service\Message\Chat\ChatModelSelector}: the requested model
 * ("Again" or override), the `aiModel` of a fixed task prompt, then the
 * person's default. Models without streaming (e.g. o1) take the buffered
 * path.
 */
final readonly class StreamModelRouting
{
    public function __construct(
        private ModelConfigService $modelConfigService,
        private PromptService $promptService,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The model the person intended: the requested one, else the default
     * chat model. An error reply shows it instead of "error".
     *
     * @return array{id: ?int, name: ?string, provider: ?string}
     */
    public function intendedChat(?int $modelId, User $user): array
    {
        $id = $modelId
            ?? $this->modelConfigService->getDefaultModel('chat', $user->getId())
            ?? $this->modelConfigService->getDefaultModel('chat', 0);

        if (!$id) {
            return ['id' => null, 'name' => null, 'provider' => null];
        }

        return [
            'id' => $id,
            'name' => $this->modelConfigService->getModelName($id),
            'provider' => $this->modelConfigService->getProviderForModel($id),
        ];
    }

    /**
     * "Continue response" names no model: the button belongs to the answer,
     * not to the model picker. The rest is written by the model that wrote
     * the start, so a cheap answer is not finished at the price of the
     * default model, and the answer keeps one model. The id is carried like
     * one the picker sent: ChatModelSelector asks whether the account still
     * reaches it, and follows a retired model to its successor.
     *
     * @param array<string, mixed> $processingOptions
     *
     * @return array<string, mixed>
     */
    public function withContinuedModel(array $processingOptions, ?Message $continued): array
    {
        if (null === $continued || isset($processingOptions['override_model_id']) || isset($processingOptions['model_id'])) {
            return $processingOptions;
        }

        $modelId = (int) $continued->getMeta('ai_chat_model_id');
        if ($modelId > 0) {
            $processingOptions['override_model_id'] = $modelId;
        }

        return $processingOptions;
    }

    /**
     * The model the turn will run on, as far as it can be known up front.
     *
     * @param array<string, mixed>                              $processingOptions
     * @param array{id: ?int, name: ?string, provider: ?string} $intendedChat
     */
    public function expectedModelId(StreamTurnRequest $turn, array $processingOptions, array $intendedChat): ?int
    {
        $explicitModelId = (int) ($turn->options->modelId ?: ($processingOptions['override_model_id'] ?? 0));
        if ($explicitModelId > 0) {
            return $explicitModelId;
        }

        $fixedTaskPromptTopic = $processingOptions['fixed_task_prompt'] ?? null;
        if (is_string($fixedTaskPromptTopic) && '' !== $fixedTaskPromptTopic) {
            $promptModelId = $this->promptModelId($fixedTaskPromptTopic, (int) $turn->caller->user->getId());
            if (null !== $promptModelId) {
                return $promptModelId;
            }
        }

        $defaultChatModelId = $intendedChat['id'] ?? null;

        return is_int($defaultChatModelId) && $defaultChatModelId > 0 ? $defaultChatModelId : null;
    }

    public function supportsStreaming(?int $modelId): bool
    {
        if (!$modelId) {
            return true;
        }

        $supportsStreaming = $this->modelConfigService->supportsStreaming($modelId);
        $this->logger->debug('StreamController: Resolved streaming support', [
            'model_id' => $modelId,
            'supports_streaming' => $supportsStreaming,
        ]);

        return $supportsStreaming;
    }

    /**
     * Best effort: an unresolvable prompt falls through to the default.
     */
    private function promptModelId(string $topic, int $userId): ?int
    {
        try {
            $promptData = $this->promptService->getPromptWithMetadata($topic, $userId);
            $promptModelId = (int) ($promptData['metadata']['aiModel'] ?? 0);

            return $promptModelId > 0 ? $promptModelId : null;
        } catch (\Throwable $e) {
            $this->logger->debug('StreamController: Could not pre-resolve prompt model for streaming routing', [
                'topic' => $topic,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
