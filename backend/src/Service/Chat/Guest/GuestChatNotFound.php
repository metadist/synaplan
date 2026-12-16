<?php

declare(strict_types=1);

namespace App\Service\Chat\Guest;

/**
 * No open guest chat behind the session: unknown, expired, empty, or already
 * kept by an account.
 */
final class GuestChatNotFound extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Guest chat not found');
    }
}
