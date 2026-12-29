<?php

declare(strict_types=1);

namespace App\Service\Memory;

use App\Entity\Message;
use App\Repository\UserMemoryRepository;
use App\Service\Knowledge\CitationTags;
use App\Service\Project\ProjectMemoryWall;
use Psr\Log\LoggerInterface;

/**
 * Takes `[Memory:ID]` citations of memories the account no longer has out
 * of an answer before it is stored (#3527).
 *
 * A model copies such an id from an earlier answer in the thread. The
 * memory behind it was deleted since, so the badge has nothing to show
 * and the citation claims a source that is not there. A citation of a
 * memory the turn loaded is kept without a lookup. Any other id is checked
 * against the stored memories in one query: a memory that still exists
 * keeps its citation, also when this turn did not load it.
 *
 * Behind the project wall no memory is read, not even to see whether one
 * exists: there the answer stays as it is.
 */
final readonly class MemoryCitationFilter
{
    /** A longer number is no id the store can hold. */
    private const MAX_ID_DIGITS = 18;

    /** From this length on a cited id may be the start of a loaded one: models cut long ids short. */
    private const PREFIX_MIN_DIGITS = 10;

    public function __construct(
        private UserMemoryRepository $memories,
        private ProjectMemoryWall $wall,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param Message                          $question the message the answer replies to
     * @param array<int, array<string, mixed>> $loaded   the memories the turn put into the prompt
     */
    public function dropGone(string $text, Message $question, array $loaded): string
    {
        $cited = CitationTags::memoryIds($text);
        if ([] === $cited) {
            return $text;
        }

        $loadedIds = [];
        foreach ($loaded as $memory) {
            if (is_scalar($memory['id'] ?? null)) {
                $loadedIds[] = (string) $memory['id'];
            }
        }

        $unknown = array_values(array_filter($cited, static fn (string $id): bool => !self::isLoaded($id, $loadedIds)));
        if ([] === $unknown || $this->wall->holds($question)) {
            return $text;
        }

        $userId = Message::personOf($question);
        $storable = array_values(array_filter($unknown, static fn (string $id): bool => strlen($id) <= self::MAX_ID_DIGITS));
        try {
            $stored = [] === $storable ? [] : $this->memories->filterActiveIds($userId, array_map(intval(...), $storable));
        } catch (\Throwable $e) {
            // The answer matters more than its citations.
            $this->logger->warning('Could not check the memory citations of an answer, they stay', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);

            return $text;
        }

        $gone = array_values(array_filter(
            $unknown,
            static fn (string $id): bool => strlen($id) > self::MAX_ID_DIGITS || !in_array((int) $id, $stored, true),
        ));
        if ([] === $gone) {
            return $text;
        }

        $this->logger->info('Answer cited memories the account does not have, citations removed', [
            'user_id' => $userId,
            'count' => count($gone),
        ]);

        return CitationTags::withoutMemories($text, $gone);
    }

    /**
     * @param list<string> $loadedIds
     */
    private static function isLoaded(string $id, array $loadedIds): bool
    {
        if (in_array($id, $loadedIds, true)) {
            return true;
        }
        if (strlen($id) < self::PREFIX_MIN_DIGITS) {
            return false;
        }

        foreach ($loadedIds as $loadedId) {
            if (str_starts_with($loadedId, $id)) {
                return true;
            }
        }

        return false;
    }
}
