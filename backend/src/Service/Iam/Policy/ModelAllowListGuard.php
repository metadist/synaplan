<?php

declare(strict_types=1);

namespace App\Service\Iam\Policy;

use App\Entity\Model;

/**
 * Checks a model the caller named in an API request against the group
 * allow-list (`MODELS.ALLOWED`).
 *
 * Only named models are checked. A default comes from ModelConfigService,
 * which already applies the allow-list unless an admin locked that default.
 */
final readonly class ModelAllowListGuard
{
    public function __construct(private GroupPolicyService $policy)
    {
    }

    /**
     * @throws ModelNotAllowedException
     */
    public function assertAllowed(int $userId, Model $model, string $requested): void
    {
        if (!$this->isAllowed($userId, (int) $model->getId())) {
            throw new ModelNotAllowedException($requested);
        }
    }

    public function isAllowed(int $userId, int $modelId): bool
    {
        return $this->policy->isModelAllowed($userId, $modelId);
    }
}
