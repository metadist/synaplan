<?php

declare(strict_types=1);

namespace App\Service\Project\Export;

use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\FlockStore;

/**
 * How many exports one server sends at the same time (§0 #152).
 *
 * A download holds a worker of the pool for long answers until its reader
 * has taken the last byte, and every person may hold one. So all exports of
 * a server together take at most a quarter of that pool, and at least one:
 * the chat answers keep the rest, however many people export large projects
 * over slow lines.
 *
 * A place is a numbered file lock on this server. The system holds it until
 * the request ends, however it ends. Its file goes with the release; after a
 * process that was killed an empty one waits for the next export that takes
 * that number.
 */
final readonly class ProjectExportPlaces
{
    private const DEFAULT_STREAM_WORKERS = 16;
    private const SHARE_OF_THE_POOL = 4;

    /**
     * @param ?string $folder        for the lock files of this server; null is the temporary folder of the system
     * @param ?string $streamWorkers FRANKENPHP_STREAM_WORKER_NUM as the web server got it; the entrypoint sets it in worker mode
     */
    public function __construct(
        private LoggerInterface $logger,
        private ?string $folder = null,
        private ?string $streamWorkers = null,
    ) {
    }

    public function count(): int
    {
        $workers = (int) trim((string) $this->streamWorkers);

        return max(1, intdiv($workers > 0 ? $workers : self::DEFAULT_STREAM_WORKERS, self::SHARE_OF_THE_POOL));
    }

    /** @phpstan-impure */
    public function areTaken(): bool
    {
        return false === $this->look(false);
    }

    /**
     * @return LockInterface|false|null the place, false when all are taken, null when this server cannot count them
     *
     * @phpstan-impure
     */
    public function take(): LockInterface|false|null
    {
        return $this->look(true);
    }

    /**
     * One request at a time looks through the places. A request that only asks
     * (`areTaken`) holds a free place for a moment; without the turn, an
     * export that came at that moment would find none and be refused.
     *
     * @return LockInterface|false|null a free place, given back before the next request looks unless it is kept
     */
    private function look(bool $keep): LockInterface|false|null
    {
        try {
            $locks = new LockFactory(new FlockStore($this->folder, true));
            // Held for a few lock calls that never wait; the system gives it back when the process ends.
            $turn = $locks->createLock('project-export-places');
            $turn->acquire(true);
            try {
                for ($number = 1; $number <= $this->count(); ++$number) {
                    $place = $locks->createLock('project-export-place-'.$number);
                    if ($place->acquire()) {
                        if (!$keep) {
                            $place->release();
                        }

                        return $place;
                    }
                }
            } finally {
                $turn->release();
            }
        } catch (LockException $e) {
            // An export is not refused for a folder that cannot be written.
            $this->logger->warning('The project export cannot count its places on this server', ['exception' => $e]);

            return null;
        }

        return false;
    }
}
