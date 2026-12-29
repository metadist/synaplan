<?php

declare(strict_types=1);

namespace App\Service\Run;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Exception\TransportException;

/**
 * Starts and stops runs of one kind. A start with the same idempotency key
 * within 24 hours returns the run the first call opened, so a retried click
 * never pays twice. A stop is a flag the running unit reads before its next
 * paid call, and a chat run during it; stopping twice is the same as stopping once.
 */
final readonly class RunService
{
    public const IDEMPOTENCY_SECONDS = 86_400;
    public const MAX_IDEMPOTENCY_KEY_LENGTH = 64;
    private const QUEUE_TRIES = 2;

    /** How long a start key names a run that is not in the store yet; after a failed start it is free again by then. */
    private const UNCONFIRMED_KEY_SECONDS = 60;

    public function __construct(
        private RunKeys $keys,
        private RunCheckpointStore $store,
        private RunUnitBus $bus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param \Closure(string): RunState $open       builds the new run for an id; it is called only when this call opens the run
     * @param int                        $keySeconds how long the start key keeps naming its run
     *
     * @throws RunStoreUnavailable when the key's earlier run cannot be read back
     */
    public function start(int $userId, ?string $idempotencyKey, string $firstUnit, \Closure $open, int $keySeconds = self::IDEMPOTENCY_SECONDS): RunStart
    {
        $keyspace = $this->store->keyspace();
        $runId = RunIds::newId($this->clock);
        if (!$keyspace->isValid($runId)) {
            throw new \LogicException('Only runs addressed by a ULID start here.');
        }
        $redisKey = null;
        if (null !== $idempotencyKey) {
            self::assertIdempotencyKey($idempotencyKey);
            $redisKey = $keyspace->idempotency($userId, $idempotencyKey);
            if (!$this->keys->setIfAbsent($redisKey, $runId, self::UNCONFIRMED_KEY_SECONDS)) {
                $existing = $this->keys->get($redisKey);
                if (null === $existing || !$keyspace->isValid($existing)) {
                    throw new RunStoreUnavailable();
                }

                return new RunStart($existing, false);
            }
        }

        try {
            $state = $open($runId);
            if ($state->runId() !== $runId || $state->isTerminal() || 1 !== $state->expectedSeq()) {
                throw new \LogicException('A new run starts at its first unit with the id it was given.');
            }
            $this->store->open($state);
            if (null !== $redisKey) {
                $this->keys->expire($redisKey, max(1, min($keySeconds, self::IDEMPOTENCY_SECONDS)));
            }
            $this->queue($runId, $firstUnit);
        } catch (\Throwable $e) {
            $this->discard($runId, $userId, $idempotencyKey);

            throw $e;
        }

        return new RunStart($runId, true);
    }

    /**
     * A queue that does not answer is no failed start: the run exists, and the
     * reaper queues what nobody works on, so the answer would come beside the
     * error. The reaper waits ten minutes, so it is tried twice here. A unit
     * that was queued both times runs once.
     */
    private function queue(string $runId, string $unit): void
    {
        for ($try = 1; $try <= self::QUEUE_TRIES; ++$try) {
            try {
                $this->bus->dispatch($runId, $unit, 1, 0);

                return;
            } catch (TransportException|InvalidArgumentException|\RedisException $e) {
                $this->logger->warning('The first unit of a run was not queued', ['run_id' => $runId, 'try' => $try, 'exception' => $e]);
            }
        }
    }

    /**
     * A failed start leaves no run: the store may have kept one it did not
     * confirm in time. The run goes first, and the key only after it. When
     * the store does not answer here either, the key runs out by itself
     * ({@see self::UNCONFIRMED_KEY_SECONDS}).
     */
    private function discard(string $runId, int $userId, ?string $idempotencyKey): void
    {
        try {
            $this->store->forget($runId);
            if (null !== $idempotencyKey) {
                $this->store->forgetStart($userId, $idempotencyKey, $runId);
            }
        } catch (RunStoreUnavailable $e) {
            $this->logger->warning('A run that failed to start may be left in the store', ['run_id' => $runId, 'exception' => $e]);
        }
    }

    public function stop(string $runId): void
    {
        $this->store->requestCancel($runId);
    }

    private static function assertIdempotencyKey(string $key): void
    {
        if ('' === $key || \strlen($key) > self::MAX_IDEMPOTENCY_KEY_LENGTH || 1 !== preg_match('/^[\x21-\x7E]+$/D', $key)) {
            throw new \InvalidArgumentException('An idempotency key is 1 to 64 visible ASCII characters.');
        }
    }
}
