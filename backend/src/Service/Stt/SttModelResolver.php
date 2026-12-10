<?php

declare(strict_types=1);

namespace App\Service\Stt;

use App\Entity\Model;
use App\Repository\ModelRepository;
use App\Service\Iam\Policy\ModelAllowListGuard;
use App\Service\ModelConfigService;
use App\Service\Stt\Exception\SttModelNotFoundException;

/**
 * Resolves a SOUND2TEXT catalog row for an external transcription request.
 *
 * @phpstan-type ResolvedSttModel array{
 *     provider: string,
 *     providerModelId: string,
 *     displayModel: string,
 *     model_id: int
 * }
 */
final readonly class SttModelResolver
{
    public const TAG = 'sound2text';

    public function __construct(
        private ModelRepository $modelRepository,
        private ModelConfigService $modelConfigService,
        private ModelAllowListGuard $allowList,
    ) {
    }

    /**
     * @return ResolvedSttModel
     */
    public function resolve(?string $modelString, int $userId): array
    {
        if (null !== $modelString && '' !== trim($modelString)) {
            $model = $this->modelRepository->findActiveByTagAndIdentity(self::TAG, trim($modelString));
            if (null !== $model) {
                $this->allowList->assertAllowed($userId, $model, trim($modelString));

                return $this->toResolved($model);
            }

            throw new SttModelNotFoundException($modelString);
        }

        // The stored SOUND2TEXT row, not the live-model fallback. An unusable
        // cloud binding must not be replaced by another cloud provider that
        // happens to have a key — that is the same rule the chat recorder uses.
        $configuredId = $this->modelConfigService->getConfiguredDefaultModel('SOUND2TEXT', $userId);
        if (null !== $configuredId && $this->isUsableSttRow($configuredId)) {
            $model = $this->modelRepository->find($configuredId);
            if ($model instanceof Model && 1 === $model->getActive() && self::TAG === $model->getTag()) {
                return $this->toResolved($model);
            }
        }

        // No usable stored binding. Local whisper.cpp is the default the chat
        // recorder uses in that case, so the API must hit the same row.
        $whisper = null;
        foreach ($this->modelRepository->findActiveByTag(self::TAG) as $model) {
            if (!$this->isUsableSttRow((int) $model->getId())) {
                continue;
            }
            if ('whisper' === strtolower($model->getService())) {
                $whisper = $model;
                break;
            }
        }
        if ($whisper instanceof Model) {
            return $this->toResolved($whisper);
        }

        throw new SttModelNotFoundException($modelString);
    }

    /**
     * The models this caller may name: active SOUND2TEXT rows the group
     * allow-list accepts.
     *
     * @return list<array{id: string, object: string, created: int, owned_by: string, tag: string}>
     */
    public function listModels(int $userId): array
    {
        $data = [];
        foreach ($this->modelRepository->findActiveByTag(self::TAG) as $model) {
            if (!$this->allowList->isAllowed($userId, (int) $model->getId())) {
                continue;
            }
            $data[] = [
                'id' => $model->getProviderId() ?: $model->getName(),
                'object' => 'model',
                'created' => 1700000000,
                'owned_by' => strtolower($model->getService()),
                'tag' => $model->getTag(),
            ];
        }

        return $data;
    }

    private function isUsableSttRow(int $modelId): bool
    {
        return $modelId > 0 && $this->modelConfigService->isConfiguredModelUsable($modelId);
    }

    /**
     * @return ResolvedSttModel
     */
    private function toResolved(Model $model): array
    {
        $providerModelId = $model->getProviderId() ?: $model->getName();

        return [
            'provider' => strtolower($model->getService()),
            'providerModelId' => $providerModelId,
            'displayModel' => $providerModelId,
            'model_id' => (int) $model->getId(),
        ];
    }
}
