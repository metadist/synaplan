<?php

declare(strict_types=1);

namespace App\Service\Chat\Shared;

use App\Entity\Chat;
use App\Repository\ChatRepository;
use App\Repository\ChatTranscriptQuery;
use App\Service\Iam\ResourceKind\ConversationKind;

/** What the share dialog of a chat has to know before it offers "Can write". */
final readonly class WritingOffer
{
    public function __construct(
        private ChatRepository $chats,
        private WritableChats $writable,
        private ChatTranscriptQuery $transcript,
    ) {
    }

    /**
     * @return array{possible: bool, hasMessages: bool}|null null for anything but a chat, and while writing together is off
     */
    public function forResource(string $kind, string $resource): ?array
    {
        $chat = ConversationKind::KEY === $kind && ctype_digit($resource) ? $this->chats->find((int) $resource) : null;
        if (!$chat instanceof Chat || !$this->writable->isOnFor($chat)) {
            return null;
        }

        return [
            'possible' => $this->writable->takesPeople($chat),
            'hasMessages' => $this->transcript->count((int) $chat->getId()) > 0,
        ];
    }
}
