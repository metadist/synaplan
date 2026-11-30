<?php

declare(strict_types=1);

namespace App\Service\Email\Turn;

use App\Service\Email\InternalEmailService;
use App\Service\Guard\GuardChannel;
use App\Service\Guard\InjectionScreen;
use App\Service\Guard\InjectionTurnRecorder;
use Psr\Log\LoggerInterface;

/**
 * The injection check for an email from a sender without an account. A
 * held-back email gets a cat by mail instead of an AI answer.
 */
final readonly class EmailInjectionReply
{
    public function __construct(
        private InjectionScreen $screen,
        private InjectionTurnRecorder $recorder,
        private InternalEmailService $mailer,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<string, mixed>|null the answer to the relay, or null to answer as usual
     */
    public function answer(InboundEmail $email, StoredInboundEmail $stored): ?array
    {
        if (!$email->isAnonymous) {
            return null;
        }

        $reply = $this->screen->screen(GuardChannel::Email, $email->fromEmail, InjectionScreen::textOf($stored->message), $email->user);
        if (null === $reply) {
            return null;
        }

        $this->recorder->record($email->user, 'EMAIL', $stored->chat, $stored->message, $reply, 'complete');

        if (!$reply->silent) {
            try {
                $this->mailer->sendAiResponseEmail(
                    $email->fromEmail,
                    $email->subject,
                    $reply->text,
                    $email->thread->messageId,
                    attachmentPath: $reply->imagePath,
                    originalRecipient: $email->toEmail,
                    mediaType: null !== $reply->imagePath ? 'image' : null,
                    locale: $reply->language,
                    ownerId: (int) $email->user->getId(),
                );
            } catch (\Exception $e) {
                // The class only: a mailer error can carry the recipient address.
                $this->logger->error('Failed to send injection reply email', ['error_class' => $e::class]);
            }
        }

        return [
            'success' => true,
            'message_id' => $stored->message->getId(),
            'chat_id' => $stored->chat->getId(),
        ];
    }
}
