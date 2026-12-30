<?php

declare(strict_types=1);

namespace App\Service\Chat\Erasure;

/**
 * The chats being erased, what hangs on them, and the cleanups to run once
 * their rows are committed away. Collected once, while the chats are locked:
 * after the first eraser nothing would lead from a chat to its messages.
 */
final class ChatErasure
{
    /** @var list<\Closure(): void> */
    private array $afterCommit = [];

    /** @var list<string> */
    private array $storedFiles = [];

    /**
     * @param int          $ownerId    whose chats these are
     * @param list<int>    $chatIds
     * @param list<int>    $messageIds
     * @param list<int>    $people     the owner and everybody else who wrote in the chats
     * @param list<string> $runIds     the runs that worked in the chats, whoever started them
     */
    public function __construct(
        public readonly int $ownerId,
        public readonly array $chatIds,
        public readonly array $messageIds,
        public readonly array $people,
        public readonly array $runIds,
    ) {
    }

    /**
     * The chat ids as tables that point at many kinds of things store them.
     *
     * @return list<string>
     */
    public function chatRefs(): array
    {
        return array_map(strval(...), $this->chatIds);
    }

    /** @param \Closure(): void $cleanup */
    public function afterCommit(\Closure $cleanup): void
    {
        $this->afterCommit[] = $cleanup;
    }

    /** @return list<\Closure(): void> in the order the erasers queued them */
    public function pendingCleanups(): array
    {
        return $this->afterCommit;
    }

    /**
     * Stored files that may have lost their last name with the messages. The
     * check reads whole tables, so whoever deletes many chats makes it once
     * for all of them, after the other cleanups ({@see UnnamedStoredFiles}).
     *
     * @param list<string> $paths
     */
    public function checkStoredFiles(array $paths): void
    {
        $this->storedFiles = [...$this->storedFiles, ...$paths];
    }

    /** @return list<string> */
    public function storedFilesToCheck(): array
    {
        return $this->storedFiles;
    }
}
