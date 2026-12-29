<?php

declare(strict_types=1);

namespace App\Service\Project\Export;

use App\Service\Project\ProjectException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

/**
 * One export at a time per person (§0 #152): a large download holds a
 * worker until it is through.
 *
 * Two locks say so. The shared one counts on every server. It has a
 * lifetime, so that a server that died gives the turn back, and it is
 * renewed between two pieces. That holds as long as the web server gives up
 * a piece nobody takes sooner than the lifetime ends (FrankenPHP does after
 * a minute), which nothing here sets. The lock on this server does not
 * depend on it: it is a file lock, and the system holds it until the request
 * ends, however it ends. So a person never holds two workers of one server.
 *
 * With the turn comes one of the places this server has for exports
 * ({@see ProjectExportPlaces}), and goes with it.
 */
final readonly class ProjectExportTurn
{
    private const TTL_SECONDS = 300;

    /** @param ?string $folder for the lock files of this server; null is the temporary folder of the system */
    public function __construct(
        private LockFactory $locks,
        private LoggerInterface $logger,
        private ProjectExportPlaces $places,
        private ?string $folder = null,
    ) {
    }

    /** Whether an export of this person runs; it takes no place of the server. */
    public function isTaken(int $userId): bool
    {
        try {
            $this->own($userId)->release();
        } catch (ProjectException) {
            return true;
        }

        return false;
    }

    /** @throws ProjectException while another export of this person runs, or while this server sends as many exports as it may */
    public function take(int $userId): ProjectExportHeldTurn
    {
        $own = $this->own($userId);
        $place = $this->places->take();
        if (false === $place) {
            // The person's own turn goes back: they are not waiting for an export of theirs.
            $own->release();

            throw ProjectException::exportBusy();
        }

        return $own->with($place);
    }

    /** @throws ProjectException while another export of this person runs */
    private function own(int $userId): ProjectExportHeldTurn
    {
        $shared = $this->locks->createLock('project-export-'.$userId, self::TTL_SECONDS);
        if (!$shared->acquire()) {
            throw ProjectException::exportRunning();
        }
        try {
            // The file goes with the release, so the folder does not fill up.
            $here = (new LockFactory(new FlockStore($this->folder, true)))->createLock('project-export-here-'.$userId);
            $free = $here->acquire();
        } catch (LockException $e) {
            // The shared turn still counts; an export is not refused for a folder that cannot be written.
            $this->logger->warning('The project export has no lock on this server', ['exception' => $e]);

            return new ProjectExportHeldTurn($shared, null);
        }
        if (!$free) {
            $shared->release();

            throw ProjectException::exportRunning();
        }

        return new ProjectExportHeldTurn($shared, $here);
    }
}
