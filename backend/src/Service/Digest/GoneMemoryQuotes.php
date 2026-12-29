<?php

declare(strict_types=1);

namespace App\Service\Digest;

use App\Repository\OtherChatTailRepository;
use App\Repository\UserMemoryRepository;
use App\Service\Knowledge\CitationTags;
use Psr\Log\LoggerInterface;

/**
 * Finds the older messages that were written from a memory the account no
 * longer has (#3527).
 *
 * An answer cites the memories it used. When one of them is deleted, the
 * answer still states its value. Quoted into another chat it brings that
 * value back as if it held, and no memory is left that could correct it.
 * Such a message is not quoted. A memory that was only changed is still in
 * the prompt, and its line there is the current state.
 */
final readonly class GoneMemoryQuotes
{
    /** From this length on a cited id may be the start of a stored one: models cut long ids short. */
    private const PREFIX_MIN_DIGITS = 10;

    public function __construct(
        private UserMemoryRepository $memories,
        private OtherChatTailRepository $messages,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<int> $messageIds
     *
     * @return array<int, true> the ids of the messages that cite a memory which is gone
     */
    public function amongMessages(int $userId, array $messageIds): array
    {
        try {
            $texts = $this->messages->findTextsCitingAMemory($userId, $messageIds);
        } catch (\Throwable $e) {
            return $this->unchecked($userId, $e);
        }

        return $this->among($userId, $texts);
    }

    /**
     * @param array<int, string> $texts message id => its stored text
     *
     * @return array<int, true> the ids of the messages that cite a memory which is gone
     */
    public function among(int $userId, array $texts): array
    {
        $cited = [];
        foreach ($texts as $messageId => $text) {
            $ids = CitationTags::memoryIds($text);
            if ([] !== $ids) {
                $cited[$messageId] = $ids;
            }
        }
        if ([] === $cited) {
            return [];
        }

        try {
            $stored = array_map(strval(...), $this->memories->findActiveIds($userId));
        } catch (\Throwable $e) {
            return $this->unchecked($userId, $e);
        }

        $gone = [];
        foreach ($cited as $messageId => $ids) {
            foreach ($ids as $id) {
                if (!self::isStored($id, $stored)) {
                    $gone[$messageId] = true;
                    break;
                }
            }
        }

        return $gone;
    }

    /**
     * @param list<string> $stored
     */
    private static function isStored(string $id, array $stored): bool
    {
        $id = ltrim($id, '0');
        if (in_array($id, $stored, true)) {
            return true;
        }
        if (strlen($id) < self::PREFIX_MIN_DIGITS) {
            return false;
        }

        foreach ($stored as $storedId) {
            if (str_starts_with($storedId, $id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Without the check a turn quotes what it quoted before the check
     * existed. That is better than a turn that fails on it.
     *
     * @return array<int, true>
     */
    private function unchecked(int $userId, \Throwable $e): array
    {
        $this->logger->warning('Could not check older messages for deleted memories, they are quoted as they are', [
            'user_id' => $userId,
            'error' => $e->getMessage(),
        ]);

        return [];
    }
}
