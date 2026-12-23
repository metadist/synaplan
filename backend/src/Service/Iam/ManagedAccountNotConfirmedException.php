<?php

declare(strict_types=1);

namespace App\Service\Iam;

use App\Model\ManagedAccount;

/**
 * A change to an account its sign-in manages arrived without the
 * confirmation. `ManagedAccountSubscriber` answers it with 409 and the code
 * `MANAGED_ACCOUNT`, and nothing was changed.
 */
final class ManagedAccountNotConfirmedException extends \RuntimeException
{
    public function __construct(public readonly int $userId)
    {
        parent::__construct(sprintf(
            'This account signs in through single sign-on, and its next sign-in may overwrite this change. Nothing was changed. To change it anyway, send the header %s: %d.',
            ManagedAccount::CONFIRM_HEADER,
            $userId,
        ));
    }
}
