<?php

declare(strict_types=1);

namespace App\Model;

/**
 * The wire names of the confirmation that a change to an account its
 * sign-in manages needs (`App\Service\Iam\ManagedAccountGuard`).
 */
final class ManagedAccount
{
    /** Names the account whose change the administrator confirmed. */
    public const CONFIRM_HEADER = 'X-Synaplan-Confirm-Managed';

    /** The `code` of the 409 when the confirmation is missing. */
    public const ERROR_CODE = 'MANAGED_ACCOUNT';
}
