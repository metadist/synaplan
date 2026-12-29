<?php

declare(strict_types=1);

namespace App\Service\Run;

/**
 * The claim one unit of a run holds while it runs.
 *
 * Renewing slides that same lease forward; it does not grant a longer one. A
 * call that cannot renew while it waits has to return inside waitMs(), so the
 * checkpoint still finds the claim held. A unit asks cancelled() before every
 * paid call.
 */
final class RunClaim
{
    /** Left after a call returns, so the unit can still checkpoint. */
    public const MARGIN_MS = 15_000;

    /** How often, and how many seconds apart, a silent store is asked before a unit goes on without its answer. */
    private const STORE_TRIES = 6;
    private const STORE_PAUSE_SECONDS = 3;

    private bool $lost = false;

    public function __construct(
        private readonly RunCheckpointStore $store,
        public readonly string $runId,
        public readonly int $seq,
        public readonly string $token,
        public readonly int $leaseMs,
        private readonly int $storePauseSeconds = self::STORE_PAUSE_SECONDS,
    ) {
        self::assertToken($token);
    }

    public static function newToken(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function isToken(string $token): bool
    {
        return 1 === preg_match('/^[0-9a-f]{32}$/D', $token);
    }

    public static function assertToken(string $token): void
    {
        if (!self::isToken($token)) {
            throw new \InvalidArgumentException('A run claim needs a token.');
        }
    }

    /** False when this token no longer holds the unit. */
    public function renew(): bool
    {
        $held = $this->store->renew($this->runId, $this->seq, $this->token, $this->leaseMs);
        $this->lost = !$held;

        return $held;
    }

    /**
     * Whether the unit is still ours, asked before anything is written or
     * paid. A store that does not answer is waited for, because what comes
     * next needs it. When it stays silent the claim counts as held: silence
     * says nothing about who holds the unit, and the checkpoint decides.
     */
    public function held(): bool
    {
        for ($try = 1;; ++$try) {
            try {
                return $this->renew();
            } catch (RunStoreUnavailable) {
                if ($try >= self::STORE_TRIES) {
                    return true;
                }
                sleep($this->storePauseSeconds);
            }
        }
    }

    /**
     * @throws RunClaimLost when another worker holds the unit now
     */
    public function keep(): void
    {
        if (!$this->held()) {
            throw new RunClaimLost($this->runId);
        }
    }

    /** What the last renewal said, without asking the store. */
    public function isLost(): bool
    {
        return $this->lost;
    }

    /** How long a call may block before it renews again or returns. */
    public function waitMs(): int
    {
        return max(self::MARGIN_MS, $this->leaseMs - self::MARGIN_MS);
    }

    /** True once someone asked the run to stop. Checked before every paid call. */
    public function cancelled(): bool
    {
        return $this->store->cancelRequested($this->runId);
    }
}
