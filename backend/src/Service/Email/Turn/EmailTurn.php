<?php

declare(strict_types=1);

namespace App\Service\Email\Turn;

use App\Model\AccountActivityChannel;
use App\Service\Auth\AccountActivityRecorder;

/**
 * An accepted inbound email, from the stored message to the reply: it counts
 * as the sender's activity, is stored in the sender's chat, checked for
 * prompt injection when the sender has no account, and answered.
 */
final readonly class EmailTurn
{
    public function __construct(
        private EmailConversation $conversation,
        private EmailInjectionReply $injection,
        private EmailReply $reply,
        private AccountActivityRecorder $activity,
    ) {
    }

    /**
     * @return array<string, mixed> the answer to the relay
     */
    public function answer(InboundEmail $email): array
    {
        $this->activity->record($email->user, AccountActivityChannel::Email);
        $stored = $this->conversation->store($email);

        return $this->injection->answer($email, $stored) ?? $this->reply->answer($email, $stored);
    }

    /**
     * @return array<string, mixed> the answer to the relay
     */
    public function failure(InboundEmail $email, \Exception $e): array
    {
        return $this->reply->failure($email, $e);
    }
}
