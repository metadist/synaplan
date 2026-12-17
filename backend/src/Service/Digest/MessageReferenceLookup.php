<?php

declare(strict_types=1);

namespace App\Service\Digest;

use App\Repository\MessageDigestRepository;
use App\Repository\OtherChatTailRepository;

/**
 * Resolves `[Message:ID]` badges of the web chat after a page reload.
 *
 * A turn cites two kinds of messages: digest hits and the tail of the
 * person's most recent other chat. A tail message often has no digest, so
 * it falls back to the message itself, with the title the live turn gave
 * it. Only the person's own messages resolve; any other id is left out.
 */
final readonly class MessageReferenceLookup
{
    public function __construct(
        private MessageDigestRepository $digests,
        private OtherChatTailRepository $tail,
    ) {
    }

    /**
     * @param list<int> $messageIds
     *
     * @return list<array{messageId: int, chatId: int, title: string, channel: string, sourceDate: int}>
     */
    public function resolve(int $userId, array $messageIds): array
    {
        $resolved = [];
        foreach ($this->digests->findActiveByUserAndMessageIds($userId, $messageIds) as $digest) {
            $resolved[$digest->getMessageId()] = [
                'messageId' => $digest->getMessageId(),
                'chatId' => $digest->getChatId(),
                'title' => $digest->getTitle(),
                'channel' => $digest->getChannel(),
                'sourceDate' => $digest->getSourceDate(),
            ];
        }

        $missing = array_values(array_filter(
            $messageIds,
            static fn (int $id): bool => !isset($resolved[$id]),
        ));
        foreach ($this->tail->findQuotable($userId, $missing) as $message) {
            $id = (int) $message->getId();
            $resolved[$id] = [
                'messageId' => $id,
                'chatId' => (int) $message->getChatId(),
                'title' => QuotedMessageText::title($message),
                'channel' => $message->getProviderIndex(),
                'sourceDate' => $message->getUnixTimestamp(),
            ];
        }

        return array_values($resolved);
    }
}
