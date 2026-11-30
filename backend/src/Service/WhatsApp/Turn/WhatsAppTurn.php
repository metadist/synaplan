<?php

namespace App\Service\WhatsApp\Turn;

use App\DTO\WhatsApp\IncomingMessageDto;
use App\Entity\User;

/**
 * One inbound WhatsApp message as a turn: the intake admits it or answers
 * early, the conversation stores it with its media, a sender without an
 * account is checked for prompt injection, and the reply answers. A text is
 * answered with text, a voice note with a spoken reply, an image with a
 * description (or the answer to its caption), and a video with an answer to
 * its audio track.
 */
final readonly class WhatsAppTurn
{
    public function __construct(
        private WhatsAppIntake $intake,
        private WhatsAppConversation $conversation,
        private WhatsAppReply $reply,
        private WhatsAppInjectionReply $injection,
    ) {
    }

    /**
     * @return array<string, mixed> the webhook's answer for this message
     */
    public function handle(IncomingMessageDto $dto, User $user, bool $isAnonymous): array
    {
        try {
            $turn = $this->intake->admit($dto, $user, $isAnonymous);

            $stored = $this->conversation->store($turn);

            return $this->injection->answer($turn, $stored) ?? $this->reply->answer($turn, $stored);
        } catch (WhatsAppMessageAnswered $answered) {
            return $answered->answer;
        }
    }
}
