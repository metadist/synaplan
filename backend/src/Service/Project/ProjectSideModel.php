<?php

declare(strict_types=1);

namespace App\Service\Project;

use App\Service\ModelConfigService;

/**
 * The model of a project's side calls: the board's extraction and the
 * update of the brief. Both run on the person's chat model for now (owner,
 * 2026-12-21): one place, so a later choice of another purpose changes one
 * line. A model the person picked for a single chat does not count: a side
 * call belongs to the project, not to that chat.
 */
final readonly class ProjectSideModel
{
    private const PURPOSE = 'CHAT';

    public function __construct(
        private ModelConfigService $models,
    ) {
    }

    /**
     * @return array{model: ?string, provider: ?string, model_id: ?int}
     */
    public function for(int $userId): array
    {
        $modelId = $this->models->getDefaultModel(self::PURPOSE, $userId);
        if (null === $modelId) {
            return ['model' => null, 'provider' => null, 'model_id' => null];
        }

        return [
            'model' => $this->models->getModelName($modelId),
            'provider' => $this->models->getProviderForModel($modelId),
            'model_id' => $modelId,
        ];
    }
}
