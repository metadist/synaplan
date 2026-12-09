<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * "Keep going" was asked of a run that cannot go on: it still works, it
 * ended with an answer or on the budget, its checkpoint expired, the chat
 * moved on, or it was continued already.
 */
final class ChatRunNotContinuable extends \RuntimeException
{
    public function __construct(public readonly string $runId)
    {
        parent::__construct('This answer cannot be continued any more. Send a new message instead.');
    }
}
