<?php

declare(strict_types=1);

namespace App\Service\WhatsApp\Turn;

use App\Entity\Message;
use App\Service\Disclosure\AiDisclosure;
use App\Service\Disclosure\ChannelReplyNotice;
use App\Service\Guard\GuardCatImage;
use App\Service\Guard\GuardChannel;
use App\Service\Guard\InjectionReply;
use App\Service\Guard\InjectionScreen;
use App\Service\Guard\InjectionTurnRecorder;
use App\Service\WhatsApp\WhatsAppService;
use Psr\Log\LoggerInterface;

/**
 * The injection check for a WhatsApp message from a sender without an
 * account. A held-back message gets a cat picture with the reply as its
 * caption, or the reply alone when the picture cannot be sent.
 */
final readonly class WhatsAppInjectionReply
{
    /** WhatsApp cuts media captions at 1024 characters. */
    private const MAX_CAPTION = 1024;

    public function __construct(
        private InjectionScreen $screen,
        private InjectionTurnRecorder $recorder,
        private WhatsAppService $whatsApp,
        private GuardCatImage $images,
        private LoggerInterface $logger,
        private ?ChannelReplyNotice $notices = null,
    ) {
    }

    /**
     * @return array<string, mixed>|null the webhook's answer, or null to answer as usual
     */
    public function answer(InboundWhatsApp $turn, StoredWhatsAppMessage $stored): ?array
    {
        if (!$turn->isAnonymous) {
            return null;
        }

        $dto = $turn->dto;
        $reply = $this->screen->screen(GuardChannel::WhatsApp, $dto->from, InjectionScreen::textOf($stored->message), $turn->user);
        if (null === $reply) {
            return null;
        }

        $externalId = '';
        $sent = false;
        $type = 'none';
        if (!$reply->silent) {
            [$sent, $externalId, $type] = $this->send($turn, $stored, $reply);
        }

        $meta = ['channel' => 'whatsapp', 'to_phone' => $dto->from, 'from_phone_number_id' => $dto->phoneNumberId];
        if ('' !== $externalId) {
            $meta['external_id'] = $externalId;
        }
        $this->recorder->record($turn->user, 'WHATSAPP', $stored->chat, $stored->message, $reply, $sent ? 'sent' : Message::STATUS_FAILED, $meta);

        return [
            'success' => true,
            'message_id' => $dto->messageId,
            'response_sent' => $sent,
            'response_type' => $sent ? $type : 'none',
        ];
    }

    /**
     * @return array{0: bool, 1: string, 2: string} whether it reached the phone, its WhatsApp id, and what was sent
     */
    private function send(InboundWhatsApp $turn, StoredWhatsAppMessage $stored, InjectionReply $reply): array
    {
        $dto = $turn->dto;
        $text = $reply->text;
        if (null !== $this->notices) {
            $text = $this->notices->prependIfDue(AiDisclosure::WHATSAPP, $turn->effectiveUserId, (int) $stored->chat->getId(), null, $reply->language, 'Synaplan', $text);
        }

        try {
            $this->whatsApp->markAsRead($dto->messageId, $dto->phoneNumberId);
            $url = null !== $reply->imagePath ? $this->images->publicUrl($reply->imagePath, $turn->effectiveUserId) : null;
            if (null !== $url && mb_strlen($text) <= self::MAX_CAPTION) {
                $result = $this->whatsApp->sendMedia($dto->from, 'image', $url, $dto->phoneNumberId, $text);
                if (!empty($result['success'])) {
                    return [true, (string) ($result['message_id'] ?? ''), 'image'];
                }
            }
            $result = $this->whatsApp->sendMessage($dto->from, $text, $dto->phoneNumberId);

            return [!empty($result['success']), (string) ($result['message_id'] ?? ''), 'text'];
        } catch (\Throwable $e) {
            // The class only: a send error can carry the phone number.
            $this->logger->error('Failed to send WhatsApp injection reply', ['error_class' => $e::class]);

            return [false, '', 'none'];
        }
    }
}
