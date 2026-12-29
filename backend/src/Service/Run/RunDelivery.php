<?php

declare(strict_types=1);

namespace App\Service\Run;

/**
 * Delivers a finished run into its chat, on the server: the person does not
 * need the tab open. The worker, a duplicate delivery and the reaper may all
 * reach the end of a run; the first one delivers.
 *
 * The mark says at first only that somebody is at it, and for a short time.
 * It says delivered once that is true. A worker that died in between, or a
 * mark Redis wrote after the caller had given up, so costs a wait and not the
 * answer: the reaper asks again. What is delivered must bear a second time.
 */
final readonly class RunDelivery
{
    /** Longer than a delivery takes: a few rows and the jobs it queues, no model call. */
    public const DELIVERING_SECONDS = 120;

    private const DELIVERING = 'delivering';
    private const DELIVERED = 'delivered';

    public function __construct(
        private RunKeys $keys,
        private RunKeyspace $keyspace,
        private int $retentionSeconds = RunCheckpointStore::DEFAULT_RETENTION_HOURS * 3600,
    ) {
        if ($retentionSeconds < 1) {
            throw new \InvalidArgumentException('A delivery mark needs a lifetime.');
        }
    }

    /**
     * Run $deliver unless the run was delivered already or somebody is at it.
     * A delivery that fails clears the mark, so the next caller tries again.
     *
     * @param \Closure(): void $deliver
     *
     * @return bool true when this call delivered; {@see wasDelivered()} tells the two other cases apart
     */
    public function once(string $runId, \Closure $deliver): bool
    {
        $mark = $this->keyspace->delivered($runId);
        if (!$this->keys->setIfAbsent($mark, self::DELIVERING, self::DELIVERING_SECONDS)) {
            return false;
        }
        try {
            $deliver();
        } catch (\Throwable $e) {
            $this->keys->delete($mark);

            throw $e;
        }
        $this->keys->set($mark, self::DELIVERED, $this->retentionSeconds);

        return true;
    }

    public function wasDelivered(string $runId): bool
    {
        // Any other value counts: a mark from before there were two of them says '1'.
        return !\in_array($this->keys->get($this->keyspace->delivered($runId)), [null, self::DELIVERING], true);
    }
}
