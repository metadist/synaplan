<?php

declare(strict_types=1);

namespace App\Model;

/**
 * A change an administrator confirms before it reaches an account that its
 * sign-in manages. The value names the change in the audit row
 * `admin.managed_account_change`.
 */
enum ManagedAccountAction: string
{
    case Level = 'level';
    case RemoveAdminGrant = 'remove_admin_grant';
    case MarkVerified = 'mark_verified';
    case ResendVerification = 'resend_verification';
    case Delete = 'delete';
    case Status = 'status';
}
