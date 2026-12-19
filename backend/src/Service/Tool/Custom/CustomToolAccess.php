<?php

declare(strict_types=1);

namespace App\Service\Tool\Custom;

use App\Entity\CustomTool;
use App\Service\Iam\Permission;
use App\Service\Iam\ResourceKind\ToolResourceKind;
use App\Service\Iam\SharedResourceIds;

/**
 * Who may run a custom tool: its owner, and an account a share reaches at
 * `use` or above, directly, through a group or through everyone. A `read`
 * share shows the tool and runs nothing. Running sends the request with the
 * owner's stored credential, so the registry and the call both ask here.
 */
final readonly class CustomToolAccess
{
    public function __construct(
        private SharedResourceIds $shared,
    ) {
    }

    /**
     * The tools of other people this account may run.
     *
     * @return list<int>
     */
    public function sharedIds(int $userId): array
    {
        return $userId < 1 ? [] : $this->shared->forUser($userId, ToolResourceKind::KEY, Permission::Use);
    }

    public function mayRun(int $actorId, CustomTool $tool): bool
    {
        if ($actorId < 1) {
            return false;
        }
        if ($tool->getOwnerId() === $actorId) {
            return true;
        }
        $id = $tool->getId();

        return null !== $id && in_array($id, $this->sharedIds($actorId), true);
    }
}
