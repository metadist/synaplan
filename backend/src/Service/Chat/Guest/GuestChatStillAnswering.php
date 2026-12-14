<?php

declare(strict_types=1);

namespace App\Service\Chat\Guest;

/**
 * A turn of the guest chat is still being written; the chat moves once it
 * has answered.
 */
final class GuestChatStillAnswering extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('The guest chat is still answering. Try again in a moment.');
    }
}
