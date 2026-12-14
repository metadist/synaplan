<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/** A guest asked a run to go on after the trial's messages were used up. */
final class GuestTrialUsedUp extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Your free messages are used up. Sign up to keep going.');
    }
}
