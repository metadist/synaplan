<?php

declare(strict_types=1);

namespace App\Attribute\OpenApi\Iam;

use App\Model\ManagedAccount;
use OpenApi\Attributes as OA;

/**
 * The 409 of a change to an account its sign-in manages that came without
 * the header `X-Synaplan-Confirm-Managed`. A route that already answers 409
 * for another reason passes that reason, so both share the one response.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class ManagedAccountConflict extends OA\Response
{
    public function __construct(string $otherReason = '')
    {
        $managed = 'The account signs in through single sign-on and the change was not confirmed (code MANAGED_ACCOUNT, nothing changed)';

        parent::__construct(
            response: 409,
            description: '' === $otherReason ? $managed : $otherReason.', or: '.lcfirst($managed),
            content: new OA\JsonContent(
                required: ['error'],
                properties: [
                    new OA\Property(property: 'error', type: 'string', example: 'This account signs in through single sign-on, and its next sign-in may overwrite this change.'),
                    new OA\Property(property: 'code', type: 'string', example: ManagedAccount::ERROR_CODE),
                    new OA\Property(property: 'userId', type: 'integer', example: 12),
                ],
            ),
        );
    }
}
