<?php

declare(strict_types=1);

namespace App\Service\Iam\ResourceKind;

use App\Service\Iam\Exception\ShareNotAllowedException;
use App\Service\Iam\Permission;

/**
 * What a kind says about a grant, before the owner and the policies are
 * asked: whether the item can be shared at all, at this level, with this
 * audience.
 */
final class KindVeto
{
    /**
     * @param \Closure(): bool $mayShare whether the person who asks may share the item; to anybody else a level that depends on the item does not exist, because its refusal tells something about the item
     *
     * @throws ShareNotAllowedException
     */
    public static function assertAllows(ShareableResourceKindInterface $kind, string $resourceId, string $subjectType, Permission $level, \Closure $mayShare): void
    {
        $kind->assertShareable($resourceId);
        if (in_array($level, $kind->supportedPermissions(), true)) {
            return;
        }
        if (!$kind instanceof ChecksEachGrant || !$mayShare()) {
            throw self::unsupported($level);
        }
        $kind->assertGrantable($resourceId, $subjectType, $level);
    }

    public static function unsupported(Permission $level): ShareNotAllowedException
    {
        return new ShareNotAllowedException(sprintf('This item cannot be shared with "%s".', $level->value));
    }
}
