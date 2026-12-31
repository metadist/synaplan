<?php

declare(strict_types=1);

namespace App\Service\Chat\Erasure;

use App\Doctrine\ReadCommitted;
use App\Repository\DeletedChatApprovals;
use App\Repository\LeftoverChatRows;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Loop\LeftoverChatRuns;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

/**
 * What is left of chats that are gone: rows that earlier releases did not take
 * along, and those that were written in the moment their chat was deleted. It
 * goes the way it goes with a chat, through the erasers.
 *
 * What this deletes cannot be brought back, so the rules of
 * {@see LeftoverChatRuns} hold here too: nothing younger than a day, nothing
 * that may only be missing while a backup is played back, nothing while the
 * tables are new, and choosing and deleting share one transaction.
 */
final readonly class ChatLeftovers
{
    public const RUNS = 'runs';
    public const STEPS = 'steps';
    public const APPROVALS = 'approvals';
    public const JOBS = 'jobs';
    public const DIGESTS = 'digests';
    public const SUMMARIES = 'summaries';
    public const SESSIONS = 'sessions';

    private const TABLES = [
        self::JOBS => 'BDESKTOPJOBS',
        self::DIGESTS => 'BMESSAGEDIGESTS',
        self::SUMMARIES => 'BCHATSUMMARIES',
        self::SESSIONS => 'BWIDGET_SESSIONS',
    ];

    public function __construct(
        private Connection $db,
        private LeftoverChatRuns $runs,
        private LeftoverChatRows $rows,
        private DeletedChatApprovals $approvals,
        private ChatDesktopJobEraser $jobs,
        private ChatDigestEraser $digests,
        private ChatSummaryEraser $summaries,
        private ChatWidgetSessionEraser $sessions,
        private LoggerInterface $logger,
        private int $pageSize = 100,
    ) {
    }

    /** False for a day after the tables were made anew ({@see LeftoverChatRuns::mayDelete()}). */
    public function mayDelete(): bool
    {
        return $this->runs->mayDelete();
    }

    /**
     * @return array<string, int> how many there are, by what they are
     */
    public function count(): array
    {
        $writtenBefore = $this->writtenBefore();

        return [
            self::RUNS => $this->runs->count(),
            self::APPROVALS => $this->approvals->countLeftovers(ChatRunDelivery::META, $writtenBefore),
            ...array_map(fn (string $table): int => $this->rows->count($table, $writtenBefore), self::TABLES),
        ];
    }

    /**
     * @param int $atMost of each kind; a chat that was begun is finished
     *
     * @return array<string, int> how many went, by what they are
     */
    public function delete(int $atMost): array
    {
        $runs = $this->runs->delete($atMost);

        return [
            ...$runs,
            self::APPROVALS => $runs['approvals'] + $this->emptyApprovals($atMost),
            self::JOBS => $this->eraseRows(self::TABLES[self::JOBS], $this->jobs, $atMost),
            self::DIGESTS => $this->eraseRows(self::TABLES[self::DIGESTS], $this->digests, $atMost),
            self::SUMMARIES => $this->eraseRows(self::TABLES[self::SUMMARIES], $this->summaries, $atMost),
            self::SESSIONS => $this->eraseRows(self::TABLES[self::SESSIONS], $this->sessions, $atMost),
        ];
    }

    private function emptyApprovals(int $atMost): int
    {
        $emptied = $afterId = 0;
        do {
            $limit = min($this->pageSize, $atMost - $emptied);
            $found = $this->inTransaction(function () use ($afterId, $limit): array {
                $found = $this->approvals->leftovers(ChatRunDelivery::META, $this->writtenBefore(), $afterId, $limit);
                if (!$this->mayDelete()) {
                    return [];
                }
                $this->approvals->forget($found, time());

                return $found;
            });
            $emptied += \count($found);
            $afterId = max([$afterId, ...$found]);
        } while ($limit === \count($found) && $emptied < $atMost);

        return $emptied;
    }

    /**
     * @param value-of<self::TABLES> $table
     *
     * @return int How many rows went. The row of a digest stays, without its
     *             title, until Qdrant has deleted its point. When that fails
     *             for a whole page, the rest waits for the next night.
     */
    private function eraseRows(string $table, ChatDataEraserInterface $eraser, int $atMost): int
    {
        $tried = $gone = $afterChat = 0;
        do {
            $erasure = new ChatErasure(0, [], [], [], []);
            $found = $this->inTransaction(function () use ($table, $eraser, $afterChat, $atMost, $tried, &$erasure): array {
                $found = self::upTo($atMost - $tried, $this->rows->byChat($table, $afterChat, $this->writtenBefore(), $this->pageSize));
                if ([] === $found || !$this->mayDelete()) {
                    return [];
                }
                $erasure = new ChatErasure(0, array_keys($found), [], [], []);
                $eraser->erase($erasure);

                return $found;
            });
            if ([] === $found) {
                break;
            }
            $this->cleanUpAfter($erasure);
            $tried += array_sum($found);
            $went = max(0, array_sum($found) - $this->rows->naming($table, $erasure->chatIds));
            $gone += $went;
            $afterChat = array_key_last($found);
        } while ($went > 0 && $tried < $atMost);

        return $gone;
    }

    /**
     * @param array<int, int> $rowsByChat
     *
     * @return array<int, int> the first of them, until $rows are reached
     */
    private static function upTo(int $rows, array $rowsByChat): array
    {
        $some = [];
        foreach ($rowsByChat as $chatId => $count) {
            if (array_sum($some) >= $rows) {
                break;
            }
            $some[$chatId] = $count;
        }

        return $some;
    }

    /** What fails here is found again the next night: its row still names the chat. */
    private function cleanUpAfter(ChatErasure $erasure): void
    {
        foreach ($erasure->pendingCleanups() as $cleanup) {
            try {
                $cleanup();
            } catch (\Throwable $e) {
                $this->logger->error('Cleaning up after leftovers of deleted chats failed', ['chat_ids' => $erasure->chatIds, 'exception' => $e]);
            }
        }
    }

    /**
     * People write into these tables meanwhile; that must not refuse the deletion of others.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    private function inTransaction(\Closure $work): mixed
    {
        return ReadCommitted::during($this->db, fn (): mixed => $this->db->transactional($work));
    }

    private function writtenBefore(): int
    {
        return time() - LeftoverChatRuns::MIN_AGE_SECONDS;
    }
}
