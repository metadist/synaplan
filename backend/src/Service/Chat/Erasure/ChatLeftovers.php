<?php

declare(strict_types=1);

namespace App\Service\Chat\Erasure;

use App\Doctrine\ReadCommitted;
use App\Repository\DeletedChatApprovals;
use App\Repository\LeftoverChatRows;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Loop\LeftoverChatRuns;
use App\Service\Digest\MessageDigestMaintenance;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

/**
 * What is left of chats that are gone: rows that earlier releases did not take
 * along, and those that were written in the moment their chat was deleted.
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
    public const SUMMARIES = 'summaries';
    public const SESSIONS = 'sessions';
    public const DIGESTS = 'digests';

    private const TABLES = [
        self::JOBS => 'BDESKTOPJOBS',
        self::SUMMARIES => 'BCHATSUMMARIES',
        self::SESSIONS => 'BWIDGET_SESSIONS',
        self::DIGESTS => 'BMESSAGEDIGESTS',
    ];

    public function __construct(
        private Connection $db,
        private LeftoverChatRuns $runs,
        private LeftoverChatRows $rows,
        private DeletedChatApprovals $approvals,
        private ChatDesktopJobEraser $jobs,
        private ChatSummaryEraser $summaries,
        private ChatWidgetSessionEraser $sessions,
        private MessageDigestMaintenance $digests,
        private LoggerInterface $logger,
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
        $runs = $this->runs->count();

        return [
            self::RUNS => $runs['runs'],
            self::APPROVALS => $runs['approvals'] + $this->approvals->countLeftovers(ChatRunDelivery::META, $writtenBefore),
            ...array_map(fn (string $table): int => $this->rows->count($table, $writtenBefore), self::TABLES),
        ];
    }

    /**
     * The digests last, because they alone wait for another service.
     *
     * @param int $atMost of each kind; what hangs on one run or chat goes together
     *
     * @return array<string, int|null> how many went, by what they are, or null when it failed
     */
    public function delete(int $atMost): array
    {
        $runs = $this->attempt(self::RUNS, fn (): array => $this->runs->delete($atMost));
        $ofRuns = $runs['approvals'] ?? 0;
        $ofOthers = $this->attempt(self::APPROVALS, fn (): int => $this->emptyApprovals($atMost - $ofRuns));

        return [
            self::RUNS => $runs['runs'] ?? null,
            self::STEPS => $runs['steps'] ?? null,
            self::APPROVALS => null === $ofOthers ? null : $ofRuns + $ofOthers,
            self::JOBS => $this->attempt(self::JOBS, fn (): int => $this->eraseRows(self::TABLES[self::JOBS], $this->jobs, $atMost)),
            self::SUMMARIES => $this->attempt(self::SUMMARIES, fn (): int => $this->eraseRows(self::TABLES[self::SUMMARIES], $this->summaries, $atMost)),
            self::SESSIONS => $this->attempt(self::SESSIONS, fn (): int => $this->eraseRows(self::TABLES[self::SESSIONS], $this->sessions, $atMost)),
            self::DIGESTS => $this->attempt(self::DIGESTS, fn (): int => $this->eraseDigests($atMost)),
        ];
    }

    /**
     * A kind that fails is no reason for the others to stay. It is tried again
     * the next night.
     *
     * @template T
     *
     * @param \Closure(): T $delete
     *
     * @return T|null
     */
    private function attempt(string $kind, \Closure $delete): mixed
    {
        try {
            return $delete();
        } catch (\Throwable $e) {
            $this->logger->error('Leftovers of deleted chats not pruned', ['kind' => $kind, 'exception' => $e]);

            return null;
        }
    }

    private function emptyApprovals(int $atMost): int
    {
        if ($atMost < 1) {
            return 0;
        }

        return $this->inTransaction(function () use ($atMost): int {
            $found = $this->approvals->leftovers(ChatRunDelivery::META, $this->writtenBefore(), $atMost);
            if ([] === $found || !$this->mayDelete()) {
                return 0;
            }
            $left = $this->approvals->stillLeft($found, ChatRunDelivery::META, $this->writtenBefore());
            $this->approvals->forget($left, time());

            return \count($left);
        });
    }

    /**
     * The way it goes with its chat, so all rows of a chat go that left one
     * older than a day.
     *
     * @param value-of<self::TABLES> $table
     */
    private function eraseRows(string $table, ChatDataEraserInterface $eraser, int $atMost): int
    {
        [$rows, $erasure] = $this->inTransaction(function () use ($table, $eraser, $atMost): array {
            $rows = $this->rows->byChat($table, $this->writtenBefore(), $atMost);
            if ([] === $rows || !$this->mayDelete()) {
                return [[], null];
            }
            $rows = array_intersect_key($rows, array_flip($this->rows->stillGone(array_keys($rows))));
            $erasure = new ChatErasure(0, array_keys($rows), [], [], []);
            $eraser->erase($erasure);

            return [$rows, $erasure];
        });
        foreach ($erasure?->pendingCleanups() ?? [] as $cleanup) {
            $cleanup();
        }

        return array_sum($rows);
    }

    /**
     * A digest goes once Qdrant has deleted its point; until then its row
     * stays without the title, and is found again the next night.
     *
     * Unlike {@see ChatDigestEraser}, nothing is looked up after the commit:
     * whoever restores a backup may have waited for exactly that commit.
     */
    private function eraseDigests(int $atMost): int
    {
        $owners = $this->inTransaction(function () use ($atMost): array {
            $found = $this->rows->digests($this->writtenBefore(), $atMost);
            if ([] === $found || !$this->mayDelete()) {
                return [];
            }
            $owners = $this->rows->digestsStillLeft(array_keys($found), $this->writtenBefore());
            $this->digests->forget(array_keys($owners));

            return $owners;
        });

        return $this->digests->deleteForgotten($owners);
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
