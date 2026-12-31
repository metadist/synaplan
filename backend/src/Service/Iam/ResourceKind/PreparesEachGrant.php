<?php

declare(strict_types=1);

namespace App\Service\Iam\ResourceKind;

/**
 * A kind that changes something about the item in the same moment a share of
 * it is stored: neither happens without the other.
 */
interface PreparesEachGrant
{
    /**
     * @param \Closure(): void $store writes the share; called once
     */
    public function grant(string $resourceId, \Closure $store): void;
}
