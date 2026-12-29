<?php

declare(strict_types=1);

namespace App\Service\Digest;

use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Repository\OtherChatTailRepository;
use App\Repository\UserMemoryRepository;
use App\Service\Knowledge\CitationTags;
use App\Service\Message\AiResponseSanitizer;
use Psr\Log\LoggerInterface;

/**
 * Finds the older messages that were written from a memory which has
 * changed or is gone since (#3527).
 *
 * An answer cites the memories it used, and it states their values as they
 * were then. Quoted into another chat it brings such a value back as if it
 * held. So an answer is not quoted when a memory it cites is deleted, and
 * not when that memory was changed after the answer was written: the turn
 * that quotes it may not have the memory in its prompt to set it right.
 *
 * Only what the person was shown counts: a citation in the model's
 * scratchpad is not one. A citation the model cut short does not say which
 * memory it meant, so it proves no memory: such an answer is not quoted
 * either.
 *
 * A web chat reply also notes the memories its turn had in the prompt
 * ({@see MessageMeta::KEY_MEMORIES_LOADED}). It may state one without
 * citing it, so it is not quoted once one of them is deleted. A change does
 * not take such a reply away: whether it states that memory at all is not
 * known, and the memory's line in the prompt is there to set it right.
 */
final readonly class GoneMemoryQuotes
{
    public function __construct(
        private UserMemoryRepository $memories,
        private OtherChatTailRepository $messages,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<int> $messageIds
     *
     * @return array<int, true> the ids of the messages that cite a memory which changed since or is gone
     */
    public function amongMessages(int $userId, array $messageIds): array
    {
        try {
            $written = $this->messages->findWrittenFromMemories($userId, $messageIds);
        } catch (\Throwable $e) {
            return $this->unchecked($userId, $e);
        }

        return $this->among($userId, $written);
    }

    /**
     * @param list<Message> $messages
     *
     * @return array<int, true> the ids of the messages that cite a memory which changed since or is gone
     */
    public function among(int $userId, array $messages): array
    {
        $cited = [];
        $loaded = [];
        $written = [];
        foreach ($messages as $message) {
            $messageId = $message->getId();
            if (null === $messageId) {
                continue;
            }
            $cited[$messageId] = CitationTags::memoryIds(AiResponseSanitizer::transcriptText(
                $message->getText(),
                $message->getDirection(),
                $message->getProviderIndex(),
            ));
            $loaded[$messageId] = array_filter(explode(',', (string) $message->getMeta(MessageMeta::KEY_MEMORIES_LOADED)));
            $written[$messageId] = $message->getUnixTimestamp();
        }
        if ([] === array_filter($cited) && [] === array_filter($loaded)) {
            return [];
        }

        try {
            $changed = $this->memories->findActiveChangeTimes($userId);
        } catch (\Throwable $e) {
            return $this->unchecked($userId, $e);
        }

        $gone = [];
        foreach ($written as $messageId => $writtenAt) {
            foreach ($cited[$messageId] as $id) {
                // Array keys of whole numbers are integers, so the digits are looked up as one.
                $changedAt = $changed[ltrim($id, '0')] ?? null;
                if (null === $changedAt || $changedAt > $writtenAt) {
                    $gone[$messageId] = true;
                    break;
                }
            }
            foreach ($loaded[$messageId] as $id) {
                if (!isset($changed[$id])) {
                    $gone[$messageId] = true;
                    break;
                }
            }
        }

        return $gone;
    }

    /**
     * Without the check a turn quotes what it quoted before the check
     * existed. That is better than a turn that fails on it.
     *
     * @return array<int, true>
     */
    private function unchecked(int $userId, \Throwable $e): array
    {
        $this->logger->warning('Could not check older messages for changed or deleted memories, they are quoted as they are', [
            'user_id' => $userId,
            'error' => $e->getMessage(),
        ]);

        return [];
    }
}
