<?php

declare(strict_types=1);

namespace App\Attribute\OpenApi\Iam;

use App\Model\ManagedAccount;
use OpenApi\Attributes as OA;

/**
 * The header with which an administrator confirms a change to an account
 * its sign-in manages (`ManagedAccountGuard`).
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class ConfirmManagedHeader extends OA\Parameter
{
    public function __construct()
    {
        parent::__construct(
            name: ManagedAccount::CONFIRM_HEADER,
            description: 'The id of the account, when its sign-in manages it (single sign-on). Without it such a change answers 409 MANAGED_ACCOUNT. A request with an API key needs no header. A local account ignores it.',
            in: 'header',
            required: false,
            schema: new OA\Schema(type: 'integer', example: 12),
        );
    }
}
