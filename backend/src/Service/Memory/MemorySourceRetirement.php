<?php

declare(strict_types=1);

namespace App\Service\Memory;

use App\Entity\UserMemory;
use App\Service\Digest\MessageDigestMaintenance;

/**
 * The message a memory was taken from says what the memory said then. Once
 * the person changes the value or deletes the memory, that message states
 * what no longer holds, and it stops coming back as older context: its
 * digest leaves the index, it gets no new one, and another chat does not
 * quote it (#3527).
 *
 * A change of the key or the category alone leaves the statement true. A
 * feedback entry is no statement of the person: its message is the answer
 * that was rated, and that one stays.
 */
final readonly class MemorySourceRetirement
{
    public function __construct(
        private MessageDigestMaintenance $digests,
    ) {
    }

    /**
     * The message this change makes stale. Asked before the memory is
     * changed or removed; without a new value the change is a delete.
     *
     * `$newSource` is the message the new value comes from. When that is the
     * message the memory already names, it states the new value and stays.
     * When it is another message, the memory names that one from now on and
     * the one it named is followed no longer: a later change would retire
     * only the new one. So the earlier one goes now, also when the value is
     * the same.
     */
    public function staleSource(UserMemory $memory, ?string $newValue = null, ?int $newSource = null): ?int
    {
        if (in_array($memory->getCategory(), UserMemoryService::HIDDEN_CATEGORIES, true)) {
            return null;
        }
        if (null !== $newValue) {
            $namesAnother = null !== $newSource && $newSource !== $memory->getMessageId();
            if (!$namesAnother && ($newValue === $memory->getValue() || null !== $newSource)) {
                return null;
            }
        }

        return $memory->getMessageId();
    }

    /**
     * Runs before the memory change is stored. When the mark cannot be
     * written the change fails with it and the person repeats it: a memory
     * that changed while its old statement stays quotable is the case this
     * class is there to prevent, and nothing would repair it later. A mark
     * without the change only takes one message out of older context.
     */
    public function retire(int $userId, ?int $messageId): void
    {
        if (null === $messageId || $messageId <= 0) {
            return;
        }

        $this->digests->retireSupersededMessage($userId, $messageId);
    }
}
