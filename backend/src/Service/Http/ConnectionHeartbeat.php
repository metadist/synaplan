<?php

declare(strict_types=1);

namespace App\Service\Http;

use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Keeps something alive for as long as an outgoing request is open.
 *
 * A model can think for minutes and send nothing its provider class would
 * pass on, so the text it writes cannot show that a call still works. The
 * HTTP client can: it reports on an open request at least once a second,
 * whatever the other side sends ({@see HeartbeatHttpClient}).
 */
final class ConnectionHeartbeat
{
    /** @var (\Closure(): bool)|null */
    private ?\Closure $beat = null;
    private int $everySeconds = 0;
    private int $maxSeconds = 0;
    private int $lastAt = 0;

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
     * The options of a request that beats while it is open; unchanged outside {@see during()}.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public function on(array $options): array
    {
        if (null === $this->beat) {
            return $options;
        }
        $own = $options['on_progress'] ?? null;
        $options['on_progress'] = function (mixed ...$progress) use ($own): void {
            $this->tick();
            if (\is_callable($own)) {
                $own(...$progress);
            }
        };
        $limit = (float) ($options['max_duration'] ?? 0);
        $options['max_duration'] = $limit > 0 ? min($limit, $this->maxSeconds) : $this->maxSeconds;

        return $options;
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
