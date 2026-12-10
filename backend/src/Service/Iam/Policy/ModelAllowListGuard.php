<?php

declare(strict_types=1);

namespace App\Service\Iam\Policy;

use App\Entity\Model;
use App\Service\ModelConfigService;

/**
 * Checks a model the caller named in an API request against the group
 * allow-list (`MODELS.ALLOWED`).
 *
 * Only named models are checked. A default comes from ModelConfigService,
 * which already applies the allow-list unless an admin locked that default.
 * Naming that locked default is accepted as well: the same model must not
 * run when the request omits it and answer 403 when the request names it.
 */
final readonly class ModelAllowListGuard
{
    public function __construct(
        private GroupPolicyService $policy,
        private ModelConfigService $modelConfig,
    ) {
    }

    /**
     * @param string      $requested  the id the caller sent, quoted back in the error
     * @param string|null $capability DEFAULTMODEL capability (e.g. `CHAT`) whose configured default is also accepted
     *
     * @throws ModelNotAllowedException
     */
    public function assertAllowed(int $userId, Model $model, string $requested, ?string $capability = null): void
    {
        if (!$this->isAllowed($userId, (int) $model->getId(), $capability)) {
            throw new ModelNotAllowedException($requested);
        }
    }

    public function isAllowed(int $userId, int $modelId, ?string $capability = null): bool
    {
        if ($this->policy->isModelAllowed($userId, $modelId)) {
            return true;
        }

        return null !== $capability && $modelId === $this->modelConfig->getConfiguredDefaultModel($capability, $userId);
    }

    /**
     * The models the allow-list accepts, in their given order. Resolves the
     * allow-list once instead of once per model.
     *
     * @param list<Model> $models
     *
     * @return list<Model>
     */
    public function filterAllowed(int $userId, array $models): array
    {
        $rows = array_map(static fn (Model $model): array => [
            'id' => (int) $model->getId(),
            'service' => $model->getService(),
            'providerId' => $model->getProviderId(),
            'tag' => $model->getTag(),
        ], $models);
        $allowed = array_flip(array_map(
            static fn (array $row): int => (int) $row['id'],
            $this->policy->filterModelsByAllowList($userId, $rows),
        ));

        return array_values(array_filter($models, static fn (Model $model): bool => isset($allowed[(int) $model->getId()])));
    }
}
