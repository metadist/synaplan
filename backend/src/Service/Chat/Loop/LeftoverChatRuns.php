<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Doctrine\ReadCommitted;
use App\Repository\ChatRepository;
use App\Repository\DeletedChatApprovals;
use App\Repository\RunRepository;
use App\Repository\RunStepRepository;
use App\Service\Chat\Erasure\ChatRunEraser;
use Doctrine\DBAL\Connection;

/**
 * Chat runs whose chat is gone. {@see ChatRunEraser} takes the runs of a chat
 * along when it is deleted. Left are those that earlier releases did not take,
 * and one that was opened while its chat was deleted, with the question the
 * person asked and what their tools read. What this deletes cannot be brought
 * back, so it deletes too little rather than too much:
 *
 * - A run is a leftover only below the highest chat there is. While a backup
 *   is played back, `BCHATS` can be empty or half full although `BRUNS` is not.
 * - A run whose chat a message still names is none. When a chat is deleted,
 *   its foreign key takes it out of every message (`ON DELETE SET NULL`), so
 *   there the chat is missing, not deleted.
 * - Nothing goes while the table of the chats, messages or runs is younger
 *   than a day. Playing back a dump makes the tables anew, and one that loads
 *   them in pieces and out of order can get past the two rules above.
 * - Choosing and deleting share one transaction. A table it has read cannot
 *   be dropped or truncated before it ends.
 */
final readonly class LeftoverChatRuns
{
    /** A run opens moments after its chat; a day is far from any run at work. */
    public const MIN_AGE_SECONDS = 86400;

    public const PAGE_SIZE = 100;

    /** Each look at the approvals reads their whole table. */
    private const COUNTED_AT_ONCE = 2000;

    private const SETTLED_AFTER_SECONDS = 86400;

    public function __construct(
        private Connection $db,
        private ChatRepository $chats,
        private RunRepository $runs,
        private RunStepRepository $steps,
        private ChatRunTraces $traces,
        private DeletedChatApprovals $approvals,
        private int $settledAfterSeconds = self::SETTLED_AFTER_SECONDS,
    ) {
    }

    /** False for a day after the tables were made anew: by a restore, or by an update that changed one of them. */
    public function mayDelete(): bool
    {
        return $this->runs->tablesAreOlderThan($this->settledAfterSeconds);
    }

    /**
     * @return array{runs: int, approvals: int} what is there to delete, and to empty
     */
    public function count(): array
    {
        $count = ['runs' => 0, 'approvals' => 0];
        $afterId = 0;
        do {
            $found = $this->runs->leftovers($this->chats->highestId(), time() - self::MIN_AGE_SECONDS, $afterId, self::COUNTED_AT_ONCE);
            $count['runs'] += \count($found);
            $count['approvals'] += $this->approvals->countToForget(self::requesters(array_values($found)));
            $afterId = array_key_last($found) ?? $afterId;
        } while (self::COUNTED_AT_ONCE === \count($found));

        return $count;
    }

    /**
     * @return array{runs: int, steps: int, approvals: int} what was deleted; the approvals are emptied
     */
    public function delete(int $atMost): array
    {
        $createdBefore = time() - self::MIN_AGE_SECONDS;
        $deleted = ['runs' => 0, 'steps' => 0, 'approvals' => 0];
        $afterId = 0;
        do {
            $limit = min(self::PAGE_SIZE, $atMost - $deleted['runs']);
            // Runs at work write their steps meanwhile; that must not refuse the deletion of others.
            [$found, $gone, $steps, $approvals] = ReadCommitted::during(
                $this->db,
                fn (): array => $this->db->transactional(fn (): array => $this->deletePage($afterId, $createdBefore, $limit)),
            );
            $this->traces->erase($gone);
            $deleted['runs'] += \count($gone);
            $deleted['steps'] += $steps;
            $deleted['approvals'] += $approvals;
            $afterId = array_key_last($found) ?? $afterId;
        } while ($limit === \count($found) && $deleted['runs'] < $atMost);

        return $deleted;
    }

    /**
     * @return array{array<int, string>, list<string>, int, int} the runs found, those deleted, how many steps went with them, and how many approvals were emptied
     */
    private function deletePage(int $afterId, int $createdBefore, int $limit): array
    {
        $highestChat = $this->chats->highestId();
        $found = $this->runs->leftovers($highestChat, $createdBefore, $afterId, $limit);
        if (!$this->mayDelete()) {
            return [[], [], 0, 0];
        }
        $gone = $this->runs->deleteLeftovers(array_keys($found), $highestChat, $createdBefore);

        $requesters = self::requesters($gone);
        $approvals = $this->approvals->countToForget($requesters);
        $this->approvals->forget($this->approvals->askedBy($requesters), time());

        return [$found, $gone, $this->steps->deleteForRuns($gone), $approvals];
    }

    /**
     * @param list<string> $runIds
     *
     * @return list<string> as an approval names them
     */
    private static function requesters(array $runIds): array
    {
        return array_map(ChatRunApprovals::requestedBy(...), $runIds);
    }
}
