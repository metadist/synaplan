<?php

declare(strict_types=1);

namespace App\Service\Http;

use App\Service\Exception\StreamCancelledException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Keeps something alive for as long as an outgoing request is open.
 *
 * A model can think for minutes and send nothing its provider class would
 * pass on, so the text it writes cannot show that a call still works. The
 * HTTP client can: it reports on an open request at least once a second,
 * whatever the other side sends ({@see HeartbeatHttpClient}).
 *
 * The same report ends a request whose answer nobody wants any more
 * ({@see stoppable()}).
 */
final class ConnectionHeartbeat
{
    /** @var (\Closure(): bool)|null */
    private ?\Closure $beat = null;
    private int $everySeconds = 0;
    private int $maxSeconds = 0;
    private int $lastAt = 0;

    /** @var (\Closure(): bool)|null */
    private ?\Closure $stopped = null;
    private int $askedAt = 0;
    private ?StreamCancelledException $stop = null;

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Runs $work and calls $beat while one of its requests is open.
     *
     * @template T
     *
     * @param \Closure(): bool $beat       false when there is nothing left to keep; it is not called again then
     * @param int              $maxSeconds how long one request of $work may take in all, so one that hangs is not kept for ever
     * @param \Closure(): T    $work
     *
     * @return T
     */
    public function during(\Closure $beat, int $everySeconds, int $maxSeconds, \Closure $work): mixed
    {
        $outer = [$this->beat, $this->everySeconds, $this->maxSeconds, $this->lastAt];
        $this->beat = $beat;
        $this->everySeconds = $everySeconds;
        $this->maxSeconds = $maxSeconds;
        $this->lastAt = $this->now();
        try {
            return $work();
        } finally {
            [$this->beat, $this->everySeconds, $this->maxSeconds, $this->lastAt] = $outer;
        }
    }

    /**
     * Runs $work and ends it soon after $stopped says so, also while the
     * other side is silent. It is asked at most once a second.
     *
     * @template T
     *
     * @param \Closure(): bool $stopped
     * @param \Closure(): T    $work
     *
     * @return T
     *
     * @throws StreamCancelledException when it was stopped, unless what sent the request lost it ({@see stop()})
     */
    public function stoppable(\Closure $stopped, \Closure $work): mixed
    {
        $outer = [$this->stopped, $this->askedAt, $this->stop];
        [$this->stopped, $this->askedAt, $this->stop] = [$stopped, $this->now(), null];
        try {
            return $work();
        } finally {
            [$this->stopped, $this->askedAt, $this->stop] = $outer;
        }
    }

    /**
     * The Stop that ended a request of the {@see stoppable()} work under way.
     * A client library that reads the answer through a PHP stream loses it:
     * the stream only says that it broke, or simply ends.
     */
    public function stop(): ?StreamCancelledException
    {
        return $this->stop;
    }

    /**
     * The options of a request that reports while it is open; unchanged outside {@see during()} and {@see stoppable()}.
     * After a Stop no further request is sent, such as a provider's own retry.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     *
     * @throws StreamCancelledException
     */
    public function on(array $options): array
    {
        if (null !== $this->stop) {
            throw $this->stop;
        }
        if (null === $this->beat && null === $this->stopped) {
            return $options;
        }
        $own = $options['on_progress'] ?? null;
        $options['on_progress'] = function (mixed ...$progress) use ($own): void {
            $this->tick();
            // An exception in here aborts the request.
            $this->endIfStopped();
            if (\is_callable($own)) {
                $own(...$progress);
            }
        };
        if (null !== $this->beat) {
            $limit = (float) ($options['max_duration'] ?? 0);
            $options['max_duration'] = $limit > 0 ? min($limit, $this->maxSeconds) : $this->maxSeconds;
        }

        return $options;
    }

    /**
     * Asks whether the work is still wanted. A question that fails counts as
     * yes: an outage of the store must not end a call that is being paid for.
     *
     * @throws StreamCancelledException
     */
    public function endIfStopped(): void
    {
        if (null !== $this->stop) {
            throw $this->stop;
        }
        if (null === $this->stopped || $this->now() === $this->askedAt) {
            return;
        }
        $this->askedAt = $this->now();
        try {
            $stop = ($this->stopped)();
        } catch (\Throwable $e) {
            $this->logger->warning('Whether an open request is still wanted could not be read', ['exception' => $e]);

            return;
        }
        if ($stop) {
            throw $this->stop = new StreamCancelledException('The request was stopped while it was open.');
        }
    }

    /** Never throws: an exception in here would abort the request it is there to protect. */
    public function tick(): void
    {
        if (null === $this->beat || $this->now() - $this->lastAt < $this->everySeconds) {
            return;
        }
        $this->lastAt = $this->now();
        try {
            if (!($this->beat)()) {
                $this->beat = null;
            }
        } catch (\Throwable $e) {
            $this->logger->warning('A heartbeat of an open request failed and is tried again', ['exception' => $e]);
        }
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}
