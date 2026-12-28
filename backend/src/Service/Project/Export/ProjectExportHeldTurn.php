<?php

declare(strict_types=1);

namespace App\Service\Project\Export;

use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Lock\LockInterface;

/** The turn of one export, from the first byte collected to the last one sent. */
final readonly class ProjectExportHeldTurn
{
    public function __construct(private LockInterface $shared, private ?LockInterface $onThisServer)
    {
    }

    /** A download that takes longer than the shared lock lives keeps its turn; losing it is no reason to stop. */
    public function keep(): void
    {
        try {
            $this->shared->refresh();
        } catch (LockException) {
        }
    }

    public function release(): void
    {
        try {
            $this->shared->release();
        } catch (LockException) {
            // It ran out or its store is away; the lock of this server is still given back.
        } finally {
            $this->onThisServer?->release();
        }
    }
}
