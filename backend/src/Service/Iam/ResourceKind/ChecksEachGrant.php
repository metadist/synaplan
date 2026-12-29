<?php

declare(strict_types=1);

namespace App\Service\Iam\ResourceKind;

use App\Service\Iam\Exception\ShareNotAllowedException;
use App\Service\Iam\Permission;

/**
 * A kind with a level that depends on the single item, or on who receives it.
 * {@see ShareableResourceKindInterface::supportedPermissions()} leaves it out.
 */
interface ChecksEachGrant
{
    /**
     * @throws ShareNotAllowedException
     */
    public function assertGrantable(string $resourceId, string $subjectType, Permission $level): void;
}
