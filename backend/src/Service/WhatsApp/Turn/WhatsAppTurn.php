<?php

namespace App\Service\WhatsApp\Turn;

use App\DTO\WhatsApp\IncomingMessageDto;
use App\Entity\User;
use App\Model\AccountActivityChannel;
use App\Service\Auth\AccountActivityRecorder;

/**
 * One inbound WhatsApp message as a turn: the intake admits it or answers
 * early, an admitted message counts as the sender's activity, the
 * conversation stores it with its media, a sender without an account is
 * checked for prompt injection, and the reply answers. A text is answered
 * with text, a voice note with a spoken reply, an image with a description
 * (or the answer to its caption), and a video with an answer to its audio
 * track.
 */
final readonly class WhatsAppTurn
{
    public function __construct(
        private WhatsAppIntake $intake,
        private WhatsAppConversation $conversation,
        private WhatsAppReply $reply,
        private WhatsAppInjectionReply $injection,
        private AccountActivityRecorder $activity,
    ) {
    }

    /**
     * @return array<string, mixed> the webhook's answer for this message
     */
    public function handle(IncomingMessageDto $dto, User $user, bool $isAnonymous): array
    {
        try {
            $turn = $this->intake->admit($dto, $user, $isAnonymous);
            $this->activity->record($user, AccountActivityChannel::WhatsApp);

            $stored = $this->conversation->store($turn);

            return $this->injection->answer($turn, $stored) ?? $this->reply->answer($turn, $stored);
        } catch (WhatsAppMessageAnswered $answered) {
            return $answered->answer;
        }
    }
}
