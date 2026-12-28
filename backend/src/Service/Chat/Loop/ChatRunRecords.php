<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\Run;
use App\Repository\RunRepository;
use App\Service\Chat\Incognito\IncognitoSessions;
use App\Service\Chat\Shared\ChatWriters;
use Psr\Clock\ClockInterface;

/**
 * The durable `BRUNS` row of a chat run: written when the run opens and
 * after every unit, so a run is visible after Redis forgot it.
 */
final readonly class ChatRunRecords
{
    public const ORIGIN = 'web_chat';
    public const NOT_STARTED = 'not_started';

    public function __construct(
        private RunRepository $runs,
        private ClockInterface $clock,
        private IncognitoSessions $incognito,
        private ChatWriters $writers,
    ) {
    }

    /**
     * An incognito run gets no row: it lives in Redis only, and its session
     * lists it ({@see ChatRunState::$incognito}).
     */
    public function open(ChatRunState $state, int $startedBy, string $job, ?string $idempotencyKey): void
    {
        if (null !== $state->incognito) {
            $this->incognito->addRun($state->incognito, $state->runId);
            if (null !== $idempotencyKey) {
                $this->incognito->addStart($state->incognito, $state->runId, $idempotencyKey);
            }

            return;
        }
        $now = $this->clock->now()->getTimestamp();
        $run = new Run($state->runId, Run::KIND_CHAT, $state->userId, self::ORIGIN, mb_substr($job, 0, Run::MAX_JOB_LENGTH), $now);
        $run->setStartedBy($startedBy);
        $run->setChatId($state->chatId);
        $run->setIdempotency($idempotencyKey);
        $run->progress(Run::STATUS_RUNNING, null, 0, 0, null, $now);
        $this->runs->save($run);
    }

    /** The run never got its checkpoint: close the row, so it does not look like work in progress. */
    public function abandon(string $runId): void
    {
        $run = $this->runs->findOneByUuid($runId);
        if (!$run instanceof Run || Run::KIND_CHAT !== $run->getKind() || $run->isTerminal()) {
            return;
        }
        $run->progress(Run::STATUS_FAILED, null, 0, 0, self::NOT_STARTED, $this->clock->now()->getTimestamp());
        $this->runs->save($run);
    }

    public function sync(ChatRunState $state): void
    {
        if (null !== $state->incognito) {
            return;
        }
        $run = $this->runs->findOneByUuid($state->runId);
        if (!$run instanceof Run || Run::KIND_CHAT !== $run->getKind()) {
            return;
        }
        $run->progress(
            $state->status->value,
            $state->waitReason,
            $state->steps,
            $state->costMicro,
            $state->end?->value,
            // A run settled late (by the reaper) ended when its checkpoint said so, not now.
            $state->isTerminal() && $state->updatedAt() > 0 ? $state->updatedAt() : $this->clock->now()->getTimestamp(),
        );
        if (null !== $state->notes) {
            $run->setNotes($state->notes->json());
        }
        $this->runs->save($run);
    }

    /**
     * The run when $userId started it (a row without a starter: its owner);
     * null for everyone else, and for somebody who was taken out of its chat.
     */
    public function forCaller(string $runId, int $userId): ?Run
    {
        $run = $this->runs->findOneByUuid($runId);
        if (!$run instanceof Run || Run::KIND_CHAT !== $run->getKind()) {
            return null;
        }
        $starter = $run->getStartedBy() ?? $run->getUserId();

        return $starter === $userId && $this->writers->stillReads($userId, $run->getChatId()) ? $run : null;
    }

    /** @return list<Run> the runs this person started in a chat, the newest first */
    public function startedBy(int $userId, int $chatId, int $limit): array
    {
        return $this->writers->stillReads($userId, $chatId) ? $this->runs->chatRunsStartedBy($userId, $chatId, $limit) : [];
    }
}
